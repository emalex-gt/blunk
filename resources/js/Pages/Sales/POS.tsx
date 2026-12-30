import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import BlunkAssistant from '@/Components/Assistant/BlunkAssistant';
import GuatemalaLocationSelects from '@/Components/GuatemalaLocationSelects';
import Toast from '@/Components/Toast';
import { getProductImageUrl } from '@/lib/cloudinary';
import { evaluateAssistantPricing } from '@/lib/assistantPricing';
import { useToast } from '@/hooks/useToast';
import { t } from '@/lib/i18n';
import { clearDraft, loadDraft, makeDraftKey, saveDraft } from '@/lib/draftStorage';
import { forgetPosCheckout, persistPosCheckout, readPosCheckout, type FrozenPosCheckout } from '@/lib/posCheckoutStorage';
import { recoverPosCustomerIdentity } from '@/lib/posCustomerIdentity';
import { conflictsWithParkedFel, editableClassicFelDraft, parkedFelKey, parkedFelKeys, parkFelSnapshot, POS_FEL_WAIT_SECONDS, watchClassicFel } from '@/lib/posFelWatch';
import { reservationInvoiceContract } from '@/lib/reservationInvoiceContract';
import { editReservationLine, lineDiscountFormFor, matchReservationPreview, reservationDraftPrices, reservationLineKey } from '@/lib/posReservationLines';
import { discardOperationDraft, formatOperationDraftUpdatedAt, listOperationDrafts, OperationDraftRecord, saveOperationDraft } from '@/lib/operationDrafts';
import { formatCurrency } from '@/utils/currency';
import { limitDecimalPlaces } from '@/utils/decimalInput';
import { addQuantity, canonicalQuantity, compareQuantity, formatQuantity, subtractQuantity } from '@/utils/quantity';
import { confirmPosDecimalQuantity, decimalQuantityMessage, integerQuantityMessage, normalizeQuantity, quantityError } from '@/utils/posQuantity';
import { multiplyMoney, percentageMoney } from '@/utils/money';
import type { Errors } from '@inertiajs/core';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    FormEvent,
    KeyboardEvent,
    useCallback,
    useEffect,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react';

type Product = {
    id: number;
    business_id?: number | string | null;
    category_id: number | null;
    brand_id?: number | null;
    category_name?: string | null;
    brand_name?: string | null;
    name: string;
    code: string | null;
    barcode: string | null;
    cost_price?: string;
    sale_price: string;
    allow_decimal_quantity?: boolean;
    stock: string;
    physical_stock?: string;
    reserved_stock?: string;
    reserved_total?: string;
    reserved_pre_sales?: string;
    reserved_credit_reservations?: string;
    reserved_other?: string;
    available_stock?: string;
    min_stock: string | null;
    location: string | null;
    image_url: string | null;
    prices?: ProductPrice[];
    branch_price_applied?: boolean;
    other_branch_availability?: OtherBranchAvailability[];
};

type OtherBranchAvailability = {
    branch_id: number;
    branch_name: string;
    physical_stock: string;
    reserved_total: string;
    available_stock: string;
};

type ProductPrice = {
    id: number | null;
    product_id: number;
    price_type_id: number;
    price: string | number;
};

type PosProductSearchPayload = {
    products?: Product[];
    exact_barcode_matches?: Product[];
    exact_code_matches?: Product[];
    message?: string;
};

type PosDraftRecoveryStatus = {
    status: string;
    fiscal_intent_id?: number;
    can_accept_provisional?: boolean;
    provisional_accepted?: boolean;
    provisional_receipt_url?: string | null;
    sale_id?: number;
    document_type?: string;
    sale_url?: string;
    document_url?: string;
    receipt_url?: string | null;
    safe_to_edit?: boolean;
    message?: string;
};

type PosFiscalRecoveryState = {
    idempotencyKey: string;
    branchId: number | string | null;
    status: PosDraftRecoveryStatus;
};

type ClassicFelOperation = {
    parkedKey?: string;
    scope: string;
    source: string | null;
    key: string;
    branchId: number;
    draft: PosDraft;
    restored: boolean;
    watch?: ReturnType<typeof watchClassicFel>;
    cancel?: () => void;
    checking?: boolean;
    submitting?: boolean;
    error?: string;
};

function readClassicFelSnapshot(storageKey: string) {
    const snapshot = localStorage.getItem(storageKey);
    if (snapshot === null) return null;
    return JSON.parse(snapshot) as Pick<ClassicFelOperation, 'draft' | 'source'>;
}

function isSignedFelPrintUrl(saleId: number | undefined | null, url: string | undefined | null, traceId?: string) {
    if (!saleId || !Number.isSafeInteger(saleId) || saleId < 1 || !url) return false;
    try {
        const document = new URL(url, window.location.href);
        const expected = new URL(route('sales.fel-document', { sale: saleId }), window.location.href);
        return document.origin === window.location.origin && document.pathname === expected.pathname
            && Boolean(document.searchParams.get('signature'))
            && Number(document.searchParams.get('expires')) > Date.now() / 1000
            && (!traceId || document.searchParams.get('trace_id') === traceId);
    } catch {
        return false;
    }
}

function hasPendingPosSubmission(draft: PosDraft) {
    return Boolean(draft.pending_v2_submission || draft.pending_json_checkout);
}

function safePosRecoveryStatus(status: PosDraftRecoveryStatus, pending: boolean, json: boolean): PosDraftRecoveryStatus {
    if (status.status === 'failed' && status.safe_to_edit !== true) {
        return { ...status, status: 'unresolved' };
    }
    if (pending && json && status.status === 'fiscal_rejected' && status.safe_to_edit !== true) {
        return { ...status, status: 'unresolved' };
    }

    return unresolvedV2SubmissionStatus(status, pending);
}

function unresolvedV2SubmissionStatus(status: PosDraftRecoveryStatus, pending: boolean): PosDraftRecoveryStatus {
    // The receipt transaction may still be uncommitted when the status is read.
    return pending && status.status === 'not_found' ? { status: 'unresolved' } : status;
}

function isDefiniteV2CheckoutRejection(errors: Record<string, string>, documentType: 'invoice' | 'receipt') {
    if (errors.fiscal_intent_status === 'rejected') return true;

    const fields = Object.keys(errors);
    return fields.length > 0 && fields.every((field) => (
        /^(?:reservation_preview_fingerprint|reservation_invoice_version|items|customer|doc_number|discount|payments|cash_register|branch_id|payment_condition|due_date|note)(?:\.|$)/.test(field)
        || (documentType === 'receipt' && field === 'document_type')
    ));
}

function createPosTraceBuffer(url: string, trace: { id: string; startedAt: number }) {
    let events: { phase: string; duration_ms: number }[] = [];
    let timer: number | undefined;
    const flush = () => {
        window.clearTimeout(timer);
        timer = undefined;
        window.removeEventListener('pagehide', flush);
        if (!events.length) return;
        const batch = events;
        events = [];
        void fetch(url, {
            method: 'POST', credentials: 'same-origin', keepalive: true,
            headers: {
                Accept: 'application/json', 'Content-Type': 'application/json',
                ...posCsrfHeaders(),
            },
            body: JSON.stringify({ trace_id: trace.id, events: batch }),
        }).catch(() => undefined);
    };

    return (phase: string, traceId = trace.id) => {
        if (traceId !== trace.id) return;
        const duration_ms = Number((performance.now() - trace.startedAt).toFixed(2));
        if (duration_ms > 300_000) return;
        events.push({ phase, duration_ms });
        if (events.length === 8) flush();
        else if (timer === undefined) {
            window.addEventListener('pagehide', flush);
            timer = window.setTimeout(flush, 650);
        }
    };
}

function observePosPrintLoad(popup: Window, loaded: () => void) {
    const expires = performance.now() + 15_000;
    const interval = window.setInterval(() => {
        try {
            if (popup.closed || performance.now() >= expires) {
                window.clearInterval(interval);
            } else if (popup.location.href !== 'about:blank' && popup.document.readyState === 'complete') {
                const root = popup.document.querySelector('[data-pos-print-document], [data-requires-fel-qr]');
                const qr = root?.querySelector<HTMLImageElement>('[data-fel-qr]');
                if (root && (!root.hasAttribute('data-requires-fel-qr') || (qr?.complete && qr.naturalWidth > 0))) {
                    window.clearInterval(interval);
                    loaded();
                }
            }
        } catch {
            window.clearInterval(interval);
        }
    }, 100);
}

type ProductViewMode = 'grid' | 'list';

type PriceType = {
    id: number;
    name: string;
    is_default: boolean;
};

type ManualPricePercentageMode = 'cost_markup' | 'price_discount' | 'none';

type ManualPricePolicyConfig = {
    mode: ManualPricePercentageMode;
    minMarkupPercent: number;
    maxDiscountPercent: number;
    steps: number[];
};

type Category = {
    id: number;
    name: string;
};

type Customer = {
    id: number;
    name: string;
    commercial_name: string | null;
    doc_type: string | null;
    doc_number: string | null;
    tax_condition: string | null;
    address: string | null;
    address_reference: string | null;
    department: string | null;
    municipality: string | null;
    phone: string | null;
    country: string;
    is_final_consumer?: boolean;
    name_locked?: boolean;
    tax_lookup_verified_at?: string | null;
    tax_lookup_verified_doc_number?: string | null;
    credit_account?: {
        credit_limit: string | number | null;
        current_balance: string | number;
        is_blocked: boolean;
    } | null;
};

type CustomerForm = {
    id: number | null;
    consumidor_final: boolean;
    doc_type: string;
    doc_number: string;
    tax_condition: string;
    name: string;
    commercial_name: string;
    address: string;
    address_reference: string;
    department: string;
    municipality: string;
    phone: string;
    country: string;
    name_locked: boolean;
    tax_lookup_verified_at: string | null;
    tax_lookup_verified_doc_number: string | null;
};

type PaymentLine = {
    method: string;
    amount: string;
    reference: string;
    details: PaymentDetails;
};

type PaymentDetails = {
    authorization: string;
    bank: string;
    transfer_reference: string;
    check_number: string;
    mercadopago_reference: string;
};

type ReservationCommercialChanges = {
    unit_price?: string;
    line_discount?: SaleDiscount;
};

function reservationMoney(value: string) {
    const [whole, fraction = ''] = value.split('.');
    return `${whole.replace(/^0+(?=\d)/, '')}.${fraction.padEnd(2, '0')}`;
}

type ReservationV2Money = {
    unit_price: string;
    gross: string;
    line_discount: string;
    original_general_discount: string;
    replacement_general_discount?: string;
    additional_general_discount: string;
    net: string;
};

type ReservationCartPreview = {
    fingerprint: string;
    lines: {
        definitive: ReservationV2Money;
        plan: {
            credit_line_id: number;
            product_id: number;
            quantity: string;
            original?: Omit<CreditReservationCommercial, 'quantity'> & { unit_price: string };
        } | null;
    }[];
    totals: Omit<ReservationV2Money, 'unit_price'>;
};

type CartItem = {
    cart_line_id: string;
    product: Product;
    quantity: string;
    unit_price: string;
    original_price: string;
    price_type_id: number | null;
    price_source: 'price_list' | 'last_customer_price' | 'manual' | 'credit_reservation';
    manual_price: boolean;
    price_warning: string | null;
    credit_line_id?: number | null;
    max_quantity?: number | string | null;
    credit_reserved_quantity?: number | string | null;
    credit_receipt_number?: string | null;
    locked_credit_line?: boolean;
    quotation_item_id?: number | null;
    line_discount_amount?: string;
    line_discount_reason?: string;
    reservation_commercial?: ReservationCommercialChanges;
};

type ManualPriceDraft = {
    cartLineId: string;
    unitPrice: string;
    percentage: string;
};

type CheckoutType = 'invoice' | 'receipt' | 'credit';

type CreditInvoicePayload = {
    source: 'credit';
    customer: CustomerForm;
    lines: {
        credit_line_id: number;
        product_id: number;
        quantity: number | string;
        max_quantity: number | string;
        reserved_quantity: number | string;
        unit_price: number;
        receipt_number: string;
    }[];
};

type CreditReservationCommercial = {
    quantity: string;
    gross: string;
    line_discount: string;
    general_discount: string;
    net: string;
};

type CreditInvoiceContractLine = {
    credit_receipt_id: number;
    credit_line_id: number;
    branch_id: number;
    product: {
        id: number;
        name: string;
        allow_decimal_quantity: boolean;
    };
    snapshot_version: number | null;
    quantity: {
        original: string;
        pending: string;
        invoiced: string;
    };
    unit_price: string;
    commercial: {
        monetary_allocation_state: 'complete' | 'incomplete' | 'historical';
        original: CreditReservationCommercial | null;
        pending: CreditReservationCommercial | null;
    };
};

type CreditInvoicePreview = {
    quantity: string;
    status: 'loading' | 'ready' | 'error';
    commercial: CreditReservationCommercial | null;
    error?: string;
};

type QuotationSource = {
    id: number;
    number: string;
    branch_id: number | null;
    expired: boolean;
    expired_confirmed: boolean;
    note: string | null;
    customer: Partial<CustomerForm>;
    items: Array<{
        quotation_item_id: number;
        product_id: number;
        quantity: number | string;
        unit_price: number;
        original_price: number;
        price_type_id: number | null;
        line_discount_amount?: number;
        line_discount_reason?: string | null;
    }>;
    discount: SaleDiscount | null;
};

type QuotationEditSource = {
    id: number;
    number: string;
    branch_id: number | null;
    valid_until: string | null;
    note: string | null;
    customer: Partial<CustomerForm>;
    items: Array<{
        quotation_item_id: number;
        product_id: number;
        quantity: number | string;
        unit_price: number;
        original_price: number;
        price_type_id: number | null;
        line_discount_amount?: number;
        line_discount_reason?: string | null;
        price_source: CartItem['price_source'];
        manual_price: boolean;
    }>;
    discount: SaleDiscount | null;
};

type SaleDiscount = {
    type: 'fixed' | 'percent';
    value: string;
    reason: string;
};

type HeldSale = {
    branch_id?: number | string | null;
    cart: CartItem[];
    customer: CustomerForm;
};

type PosDraft = {
    business_id?: number | string | null;
    user_id?: number | string | null;
    branch_id?: number | string | null;
    idempotency_key?: string | null;
    failed_submission?: boolean;
    pending_v2_submission?: boolean;
    pending_json_checkout?: boolean;
    checkout_type?: CheckoutType;
    reservation_invoice_version?: 2;
    reservation_general_discount?: SaleDiscount;
    cart: {
        cart_line_id?: string;
        product_id: number;
        quantity: number | string;
        unit_price?: string;
        original_price?: string;
        price_type_id?: number | null;
        price_source?: CartItem['price_source'];
        manual_price?: boolean;
        credit_line_id?: number | null;
        max_quantity?: number | string | null;
        credit_reserved_quantity?: number | string | null;
        credit_receipt_number?: string | null;
        locked_credit_line?: boolean;
        quotation_item_id?: number | null;
        line_discount_amount?: string;
        line_discount_reason?: string;
        reservation_commercial?: ReservationCommercialChanges;
    }[];
    customer: CustomerForm;
    note: string;
    payments: PaymentLine[];
    document_type: 'invoice' | 'receipt';
    payment_condition?: 'paid' | 'credit';
    selected_category_id: number | null;
    main_payment_method: string;
    split_payment: boolean;
    discount_type: 'fixed' | 'percent' | null;
    discount_value: string;
    discount_reason: string;
};

const cartLineId = (item: Pick<CartItem, 'cart_line_id'>) => item.cart_line_id;
const newCartLineId = (productId: number) => `product-${productId}-${makeOperationKey()}`;

const unsafeRecentProductsKey = 'pos_recent_products';

function makeOperationKey() {
    if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) {
        return crypto.randomUUID();
    }

    return `pos-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

const basePaymentMethods = [
    { value: 'cash', label: 'Efectivo' },
    { value: 'card', label: 'Tarjeta' },
    { value: 'transfer', label: 'Transferencia' },
    { value: 'deposit', label: 'Depósito' },
    { value: 'check', label: 'Cheque' },
];

const arDocTypes = ['DNI', 'CUIT', 'CUIL', 'Consumidor Final'];
const arTaxConditions = ['Consumidor Final', 'Monotributo', 'Responsable Inscripto', 'Exento'];

const emptyPaymentDetails = (): PaymentDetails => ({
    authorization: '',
    bank: '',
    transfer_reference: '',
    check_number: '',
    mercadopago_reference: '',
});

const paymentLine = (method: string, amount: string): PaymentLine => ({
    method,
    amount,
    reference: '',
    details: emptyPaymentDetails(),
});

function loadJson<T>(key: string, fallback: T): T {
    try {
        const value = localStorage.getItem(key);

        return value ? (JSON.parse(value) as T) : fallback;
    } catch {
        return fallback;
    }
}

function loadProductViewMode(key: string): ProductViewMode {
    try {
        const value = localStorage.getItem(key);

        return value === 'grid' || value === 'list' ? value : 'list';
    } catch {
        return 'list';
    }
}

function uniqueRecentProductIds(items: Array<number | { id?: number | string | null }>): number[] {
    const ids = items
        .map((item) => typeof item === 'number' ? item : Number(item.id ?? 0))
        .filter((id) => Number.isInteger(id) && id > 0);

    return Array.from(new Set(ids)).slice(0, 8);
}

function emptyCustomer(country: string): CustomerForm {
    return {
        id: null,
        consumidor_final: country === 'GT',
        doc_type: country === 'AR' ? 'DNI' : 'CF',
        doc_number: country === 'GT' ? 'CF' : '',
        tax_condition: country === 'AR' ? 'Consumidor Final' : '',
        name: country === 'GT' ? 'Consumidor Final' : '',
        commercial_name: '',
        address: '',
        address_reference: '',
        department: '',
        municipality: '',
        phone: '',
        country,
        name_locked: false,
        tax_lookup_verified_at: null,
        tax_lookup_verified_doc_number: null,
    };
}

function sanitizeNit(value: string) {
    return value.replace(/[\s-]/g, '').replace(/[^A-Za-z0-9]/g, '');
}

function sanitizeGuatemalaIdentity(docType: string, value: string) {
    const sanitized = sanitizeNit(value);

    return docType === 'CUI' ? sanitized.replace(/\D/g, '') : sanitized;
}

function normalizedFiscalNit(value: string | null | undefined) {
    return sanitizeNit(String(value ?? '')).toUpperCase();
}

function normalizedSavedIdentityDocument(value: string) {
    return value.trim().replace(/[\s\-/]+/g, '').toUpperCase();
}

function hasCurrentVerifiedGuatemalaIdentity(customer: Partial<CustomerForm>): boolean {
    const docType = String(customer.doc_type ?? '').toUpperCase();
    const currentDocument = normalizedFiscalNit(customer.doc_number);
    const verifiedDocument = normalizedFiscalNit(customer.tax_lookup_verified_doc_number);

    return ['NIT', 'CUI'].includes(docType)
        && Boolean(customer.name_locked)
        && Boolean(customer.tax_lookup_verified_at)
        && currentDocument !== ''
        && currentDocument === verifiedDocument;
}

function normalizeCustomerValidationState(
    customer: Partial<CustomerForm> | null | undefined,
    country: string,
    allowServerVerification = false,
): CustomerForm {
    const normalized = {
        ...emptyCustomer(country),
        ...(customer ?? {}),
    };
    const docType = String(normalized.doc_type ?? (country === 'GT' ? 'CF' : ''));
    const docNumber = String(normalized.doc_number ?? '');
    const consumidorFinal = Boolean(normalized.consumidor_final)
        || docType === 'CF'
        || docType === 'Consumidor Final';

    const normalizedCustomer = {
        ...normalized,
        id: normalized.id ?? null,
        consumidor_final: consumidorFinal,
        doc_type: country === 'GT' && consumidorFinal ? 'CF' : docType,
        doc_number: country === 'GT' && consumidorFinal ? 'CF' : docNumber,
        tax_condition: String(normalized.tax_condition ?? ''),
        name: String(normalized.name ?? ''),
        commercial_name: String(normalized.commercial_name ?? ''),
        address: String(normalized.address ?? ''),
        address_reference: String(normalized.address_reference ?? ''),
        department: String(normalized.department ?? ''),
        municipality: String(normalized.municipality ?? ''),
        phone: String(normalized.phone ?? ''),
        country: String(normalized.country ?? country),
        name_locked: Boolean(normalized.name_locked),
        tax_lookup_verified_at: normalized.tax_lookup_verified_at ?? null,
        tax_lookup_verified_doc_number: normalized.tax_lookup_verified_doc_number ?? null,
    };

    const mayUseVerification = allowServerVerification
        && country === 'GT'
        && hasCurrentVerifiedGuatemalaIdentity(normalizedCustomer);

    return {
        ...normalizedCustomer,
        name_locked: mayUseVerification && normalizedCustomer.name_locked,
        tax_lookup_verified_at: mayUseVerification ? normalizedCustomer.tax_lookup_verified_at : null,
        tax_lookup_verified_doc_number: mayUseVerification ? normalizedCustomer.tax_lookup_verified_doc_number : null,
    };
}

async function readJsonResponse(response: globalThis.Response) {
    const text = await response.text();

    if (!text) {
        return null;
    }

    try {
        return JSON.parse(text);
    } catch {
        return {
            message: 'No se pudo consultar la identidad fiscal. Intenta nuevamente.',
        };
    }
}

// Inertia navigation may retain an older HTML CSRF meta tag. Prefer Laravel's
// current XSRF-TOKEN cookie for POS JSON POST requests, as Axios already does.
function posCsrfHeaders(): Record<string, string> {
    const cookie = document.cookie.split(';').map((part) => part.trim())
        .find((part) => part.startsWith('XSRF-TOKEN='));

    if (cookie) {
        const value = cookie.slice('XSRF-TOKEN='.length);
        try {
            return { 'X-XSRF-TOKEN': decodeURIComponent(value) };
        } catch {
            return { 'X-XSRF-TOKEN': value };
        }
    }

    const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
    return token ? { 'X-CSRF-TOKEN': token } : {};
}

async function sendFrozenPosCheckout(envelope: FrozenPosCheckout, signal: AbortSignal, isCurrent: () => boolean) {
    const options = () => ({
        method: 'POST', credentials: 'same-origin' as const, redirect: 'error' as const, signal,
        headers: {
            Accept: 'application/json', 'Content-Type': 'application/json', 'X-POS-Checkout': '1',
            'X-POS-Checkout-Sealed': '1', ...posCsrfHeaders(),
        },
        body: envelope.body,
    });
    const prepared = await fetch(route('sales.checkout.prepare'), options());
    if (prepared.status !== 204) {
        const error = await prepared.json().catch(() => null);
        throw new Error(error?.message ?? 'No se pudo preparar el envío original. Revisa la sesión y la operación.');
    }
    if (!isCurrent()) throw new DOMException('El contexto de la venta cambió.', 'AbortError');
    return fetch(route('sales.store'), options());
}

function cleanPaymentDetails(method: string, details: PaymentDetails): Partial<PaymentDetails> {
    const allowed: Record<string, (keyof PaymentDetails)[]> = {
        card: ['authorization'],
        transfer: ['bank', 'transfer_reference'],
        deposit: ['bank', 'transfer_reference'],
        check: ['bank', 'check_number'],
        mercadopago: ['mercadopago_reference'],
    };

    return (allowed[method] ?? []).reduce<Partial<PaymentDetails>>((payload, key) => {
        const value = details[key].trim();

        if (value !== '') {
            payload[key] = value;
        }

        return payload;
    }, {});
}

function isMeaningfulCustomer(customer: CustomerForm) {
    if (customer.country === 'GT' && customer.consumidor_final) {
        return false;
    }

    return Boolean(
        customer.id ||
        customer.doc_number.trim() ||
        customer.name.trim() ||
        customer.commercial_name.trim() ||
        customer.address.trim() ||
        customer.address_reference.trim() ||
        customer.department.trim() ||
        customer.municipality.trim() ||
        customer.phone.trim(),
    );
}

function normalizedQuantityForSubmission(value: number | string | null | undefined) {
    const normalized = normalizeQuantity(value);

    return canonicalQuantity(normalized) ?? normalized;
}

function sanitizeQuantityInput(value: number | string | null | undefined, allowDecimal = false): string | null {
    const raw = String(value ?? '');

    if (allowDecimal) {
        return /^\d*(?:[.,]\d*)?$/.test(raw) ? raw : null;
    }

    return /^\d*$/.test(raw) ? raw : null;
}

function quantityForMoney(value: number | string | null | undefined, allowDecimal = false) {
    return quantityError(value, allowDecimal) ? 0 : Number(normalizeQuantity(value));
}

function validPhysicalQuantity(value: number | string | null | undefined) {
    return canonicalQuantity(value) ?? '0';
}

function canonicalQuantityForProduct(value: number | string | null | undefined, allowDecimal = false): string | null {
    const canonical = canonicalQuantity(normalizeQuantity(value));

    return canonical !== null && !quantityError(canonical, allowDecimal) ? canonical : null;
}

function reservedCreditQuantity(item: Pick<CartItem, 'credit_reserved_quantity'>) {
    const quantity = validPhysicalQuantity(item.credit_reserved_quantity);

    return compareQuantity(quantity, '0') === -1 ? '0' : quantity;
}

function unreservedQuantityForProduct(items: CartItem[], productId: number) {
    return items
        .filter((item) => item.product.id === productId)
        .reduce((total, item) => {
            const requested = quantityError(item.quantity, Boolean(item.product.allow_decimal_quantity))
                ? '0'
                : validPhysicalQuantity(item.quantity);
            const unreserved = subtractQuantity(requested, reservedCreditQuantity(item)) ?? '0';

            return addQuantity(total, compareQuantity(unreserved, '0') === -1 ? '0' : unreserved) ?? total;
        }, '0');
}

function fiscalCustomerPayload(customer: CustomerForm) {
    const { commercial_name: _commercialName, tax_lookup_verified_doc_number: _verifiedDocNumber, ...payload } = customer;

    return customer.country === 'GT' && customer.consumidor_final
        ? { ...payload, doc_type: 'CF', doc_number: 'CF', consumidor_final: true }
        : payload;
}

function roundMoney(value: number) {
    return Math.round(value * 100) / 100;
}

function cartSubtotal(items: CartItem[]) {
    return roundMoney(items.reduce(
        (sum, item) => sum + lineSubtotal(item),
        0,
    ));
}

function lineSubtotal(item: CartItem) {
    const allowDecimal = Boolean(item.product.allow_decimal_quantity);

    if (quantityError(item.quantity, allowDecimal)) {
        return 0;
    }

    return multiplyMoney(
        item.unit_price ?? item.product.sale_price,
        normalizeQuantity(item.quantity),
    );
}

function lineDiscountAmount(item: CartItem) {
    const amount = Number(item.line_discount_amount || 0);

    return Number.isFinite(amount) && amount > 0 ? roundMoney(amount) : 0;
}

function cartLineDiscountTotal(items: CartItem[]) {
    return roundMoney(items.reduce((sum, item) => sum + lineDiscountAmount(item), 0));
}

function cartSubtotalAfterLineDiscount(items: CartItem[]) {
    return roundMoney(items.reduce((sum, item) => sum + Math.max(0, lineSubtotal(item) - lineDiscountAmount(item)), 0));
}

function priceFromList(product: Product, priceTypeId: number | null, defaultPriceTypeId: number | null) {
    const selectedPrice = priceTypeId
        ? product.prices?.find((price) => Number(price.price_type_id) === Number(priceTypeId))
        : null;

    if (selectedPrice) {
        return {
            price: String(selectedPrice.price),
            priceTypeId,
            warning: null,
        };
    }

    const defaultPrice = defaultPriceTypeId
        ? product.prices?.find((price) => Number(price.price_type_id) === Number(defaultPriceTypeId))
        : null;

    return {
        price: String(defaultPrice?.price ?? product.sale_price ?? '0'),
        priceTypeId: defaultPrice?.price_type_id ?? priceTypeId ?? defaultPriceTypeId,
        warning: selectedPrice === undefined && priceTypeId && priceTypeId !== defaultPriceTypeId
            ? 'Usando precio de lista predeterminada.'
            : null,
    };
}

function priceSourceLabel(source: CartItem['price_source']) {
    return {
        price_list: 'Lista',
        last_customer_price: 'Último cliente',
        manual: 'Manual',
        credit_reservation: 'Reserva',
    }[source];
}

function productCost(product: Product): number | null {
    if (product.cost_price === undefined || product.cost_price === null || product.cost_price.trim() === '') {
        return null;
    }

    const cost = Number(product.cost_price);

    return Number.isFinite(cost) ? cost : null;
}

function manualPercentageSteps() {
    return [2, 5, 10, 15, 20, 25];
}

function minimumManualPrice(item: CartItem, policy: ManualPricePolicyConfig) {
    if (policy.mode === 'price_discount') {
        const basePrice = Number(item.original_price);

        return Number.isFinite(basePrice) && basePrice > 0
            ? roundMoney(basePrice * (1 - (Math.max(0, policy.maxDiscountPercent) / 100)))
            : 0;
    }

    const cost = productCost(item.product);

    if (cost === null) {
        return null;
    }

    return cost > 0
        ? roundMoney(cost * (1 + Math.max(0, policy.minMarkupPercent) / 100))
        : 0;
}

function priceFromManualPercentage(item: CartItem, percent: number, policy: ManualPricePolicyConfig) {
    if (!Number.isFinite(percent) || percent < 0 || percent >= 100) {
        return { price: null, error: 'Ingresa un porcentaje válido.' };
    }

    if (policy.mode === 'price_discount' && percent > policy.maxDiscountPercent) {
        return { price: null, error: `El descuento máximo permitido es ${policy.maxDiscountPercent}%.` };
    }

    const basePrice = Number(item.original_price);

    if (!Number.isFinite(basePrice) || basePrice <= 0) {
        return { price: null, error: 'Este producto no tiene precio principal configurado.' };
    }

    const minimum = minimumManualPrice(item, policy);

    if (minimum === null) {
        return { price: roundMoney(basePrice * (1 - (percent / 100))), error: null };
    }

    const price = roundMoney(basePrice * (1 - (percent / 100)));

    return minimum > 0 && price < minimum
        ? { price: null, error: 'Este precio no está permitido.' }
        : { price, error: null };
}

function manualPriceError(item: CartItem, policy: ManualPricePolicyConfig) {
    if (!item.manual_price) {
        return null;
    }

    const price = Number(item.unit_price);

    if (!Number.isFinite(price) || price <= 0) {
        return 'Este precio no está permitido.';
    }

    const cost = productCost(item.product);

    if (policy.mode !== 'price_discount') {
        if (cost === null) {
            return null;
        }

        if (cost <= 0) {
            return 'Este producto no tiene costo configurado.';
        }
    }

    const minimum = minimumManualPrice(item, policy);

    if (minimum !== null && minimum > 0 && price < minimum) {
        return 'Este precio no está permitido.';
    }

    return null;
}

function calculateDiscountAmount(discount: SaleDiscount | null, subtotal: number) {
    if (!discount) {
        return 0;
    }

    const value = Number(discount.value);

    if (!Number.isFinite(value) || value <= 0) {
        return 0;
    }

    return discount.type === 'percent'
        ? percentageMoney(subtotal, value)
        : multiplyMoney(value, 1);
}

function discountError(discount: SaleDiscount | null, subtotal: number) {
    if (!discount) {
        return null;
    }

    const value = Number(discount.value);

    if (!Number.isFinite(value) || value <= 0) {
        return 'Ingresa un valor de descuento válido.';
    }

    if (discount.reason.trim() === '') {
        return 'El motivo del descuento es obligatorio.';
    }

    if (calculateDiscountAmount(discount, subtotal) >= subtotal) {
        return 'El descuento no puede ser mayor o igual al total.';
    }

    return null;
}

function isMeaningfulPosDraft(draft: PosDraft) {
    return (draft.cart?.length ?? 0) > 0
        || (draft.customer ? isMeaningfulCustomer(draft.customer) : false)
        || Boolean(draft.discount_type && draft.discount_value);
}

function otherBranchStockSummary(product: Product) {
    const branches = (product.other_branch_availability ?? [])
        .filter((branch) => canonicalQuantity(branch.available_stock) !== null)
        .sort((a, b) => compareQuantity(b.available_stock, a.available_stock) ?? 0);

    if (branches.length === 0) {
        return null;
    }

    const visible = branches.slice(0, 2);
    const extra = branches.length - visible.length;
    const summary = visible
        .map((branch) => `${branch.branch_name} ${formatQuantity(branch.available_stock)}`)
        .join(', ');

    return extra > 0 ? `${summary}, +${extra} más` : summary;
}

export default function POS({
    products = [],
    categories,
    customers,
    hasOpenCashRegister,
    fel,
    price_types = [],
    default_price_type_id = null,
    price_settings = { allow_manual_price: false, remember_last_customer_product_price: false },
    available_document_types = ['receipt'],
    credit_available = false,
    credit_sales_available = false,
    allow_negative_stock = false,
    credit_invoice = null,
    reservation_invoice_context = null,
    reservation_commercial_v2 = false,
    quotation_source = null,
    quotation_edit_source = null,
    diagnostics = { pos_trace_enabled: false, pos_trace_id: null },
    json_checkout = false,
    use_product_images = true,
}: {
    products?: Product[];
    categories: Category[];
    customers: Customer[];
    hasOpenCashRegister: boolean;
    price_types?: PriceType[];
    default_price_type_id?: number | null;
    price_settings?: {
        allow_manual_price: boolean;
        manual_price_min_margin_percent?: number;
        manual_price_percentage_mode?: ManualPricePercentageMode;
        manual_price_min_markup_percent?: number;
        manual_price_max_discount_percent?: number;
        manual_price_percentage_steps?: number[];
        can_use_manual_price?: boolean;
        remember_last_customer_product_price: boolean;
    };
    available_document_types?: ('invoice' | 'receipt')[];
    credit_available?: boolean;
    credit_sales_available?: boolean;
    allow_negative_stock?: boolean;
    show_other_branches_stock_in_pos?: boolean;
    credit_invoice?: CreditInvoicePayload | null;
    reservation_invoice_context?: string | null;
    reservation_commercial_v2?: boolean;
    quotation_source?: QuotationSource | null;
    quotation_edit_source?: QuotationEditSource | null;
    diagnostics?: {
        pos_trace_enabled?: boolean;
        pos_trace_id?: string | null;
    };
    json_checkout?: boolean;
    fel?: {
        module_enabled: boolean;
        enabled: boolean;
        configured: boolean;
        available: boolean;
        provider: string;
        environment: string;
    };
    use_product_images?: boolean;
}) {
    const pageProps = usePage().props as {
        business?: { id?: number | null; country?: string | null } | null;
        current_business_id?: number | null;
        auth?: {
            user?: { id?: number | null; is_super_admin?: boolean | null } | null;
            permissions?: string[];
        };
        enabled_modules?: string[];
        branches_enabled?: boolean;
        active_branch?: {
            id: number;
            name: string;
            code: string | null;
            department?: string | null;
            municipality?: string | null;
        } | null;
    };
    const business = pageProps.business ?? null;
    const businessId = pageProps.current_business_id ?? business?.id ?? null;
    const userId = pageProps.auth?.user?.id ?? null;
    const activeBranchId = pageProps.active_branch?.id ?? null;
    const canApplyDiscount = (pageProps.enabled_modules ?? []).includes('discounts')
        && (Boolean(pageProps.auth?.user?.is_super_admin)
            || (pageProps.auth?.permissions ?? []).includes('sales.discount.apply'));
    const canViewAssistantCosts = Boolean(pageProps.auth?.user?.is_super_admin)
        || (pageProps.auth?.permissions ?? []).some((permission) => [
            'products.create',
            'products.update',
            'reports.profit.view',
        ].includes(permission));
    const canUseManualPrice = Boolean(price_settings.allow_manual_price)
        && (Boolean(price_settings.can_use_manual_price)
            || Boolean(pageProps.auth?.user?.is_super_admin)
            || (pageProps.auth?.permissions ?? []).includes('pos.manual_price'));
    const manualPricePolicy = useMemo<ManualPricePolicyConfig>(() => ({
        mode: price_settings.manual_price_percentage_mode ?? 'cost_markup',
        minMarkupPercent: Number(
            price_settings.manual_price_min_markup_percent
                ?? price_settings.manual_price_min_margin_percent
                ?? 0,
        ),
        maxDiscountPercent: Number(price_settings.manual_price_max_discount_percent ?? 0),
        steps: (price_settings.manual_price_percentage_steps ?? [])
            .map((step) => Number(step))
            .filter((step) => Number.isFinite(step) && step >= 0),
    }), [
        price_settings.manual_price_max_discount_percent,
        price_settings.manual_price_min_margin_percent,
        price_settings.manual_price_min_markup_percent,
        price_settings.manual_price_percentage_mode,
        price_settings.manual_price_percentage_steps,
    ]);
    const country = business?.country ?? 'GT';
    const defaultCustomer = useMemo(
        () => emptyCustomer(country),
        [country],
    );
    const draftKey = useMemo(() => makeDraftKey('pos', businessId, userId, activeBranchId), [activeBranchId, businessId, userId]);
    const checkoutStorageKey = `${draftKey}:original-checkout`;
    const classicFelStorageKey = `${draftKey}:pending-fel`;
    const checkoutIdentity = { businessId: Number(businessId), userId: Number(userId), branchId: Number(activeBranchId) };
    const [frozenCheckoutPending, setFrozenCheckoutPending] = useState(false);
    const [checkoutRecoveryMessage, setCheckoutRecoveryMessage] = useState('');
    useEffect(() => {
        const refresh = () => {
            try {
                setFrozenCheckoutPending(localStorage.getItem(checkoutStorageKey) !== null);
            } catch {
                // New JSON sales still require durable storage before sending.
            }
        };
        refresh();
        setCheckoutRecoveryMessage('');
        window.addEventListener('storage', refresh);
        return () => window.removeEventListener('storage', refresh);
    }, [checkoutStorageKey]);
    // Computed during render: do not autosave an old cart using a new branch key.
    const initializedDraftScopeRef = useRef(draftKey);
    const draftScopeIsChanging = initializedDraftScopeRef.current !== draftKey;
    const isQuotationEditMode = Boolean(quotation_edit_source);
    // An incoming reservation or quotation takes priority over any locally recovered POS sale.
    const incomingSourceKey = credit_invoice
        ? `credit:${credit_invoice.lines.map((line) => `${line.credit_line_id}:${line.quantity}`).join('|')}`
        : quotation_source ? `quotation:${quotation_source.id}` : null;
    const recentProductsKey = useMemo(
        () => `pos_recent_products:${businessId ?? 'unknown'}:${userId ?? 'unknown'}:${activeBranchId ?? 'default'}`,
        [activeBranchId, businessId, userId],
    );
    const productViewModeKey = useMemo(
        () => `pos_product_view:${businessId ?? 'unknown'}:${userId ?? 'unknown'}`,
        [businessId, userId],
    );
    const heldSaleKey = useMemo(() => `${draftKey}_held`, [draftKey]);
    const draftBranchId = activeBranchId ?? 'default';
    const [search, setSearch] = useState('');
    const [selectedCategoryId, setSelectedCategoryId] = useState<number | null>(null);
    const [cart, setCart] = useState<CartItem[]>([]);
    const [quantityEdits, setQuantityEdits] = useState<Record<string, { text: string; error: string | null }>>({});
    const [message, setMessage] = useState('');
    const [errorMessage, setErrorMessage] = useState('');
    const [provisionalIntent, setProvisionalIntent] = useState<{ id: number } | null>(null);
    const [acceptingProvisionalReceipt, setAcceptingProvisionalReceipt] = useState(false);
    const [felSlowNotice, setFelSlowNotice] = useState(false);
    const [checkingFelStatus, setCheckingFelStatus] = useState(false);
    const [felStatusMessage, setFelStatusMessage] = useState('');
    const [felSubmissionBranchId, setFelSubmissionBranchId] = useState<number | null>(null);
    const [recentProductIds, setRecentProductIds] = useState<number[]>([]);
    const [productViewMode, setProductViewMode] = useState<ProductViewMode>(() => loadProductViewMode(productViewModeKey));
    const [hasHeldSale, setHasHeldSale] = useState(false);
    const [showCheckoutModal, setShowCheckoutModal] = useState(false);
    const [checkoutFingerprint, setCheckoutFingerprint] = useState<string | null>(null);
    const [restoredReservationV2, setRestoredReservationV2] = useState(false);
    const [classicReservationCheckout, setClassicReservationCheckout] = useState(false);
    const [reservationPreviewRevision, setReservationPreviewRevision] = useState(0);
    const reservationPreviewSequence = useRef(0);
    const [reservationPreviewScope, setReservationPreviewScope] = useState<{ key: string | null; revision: number }>({ key: null, revision: 0 });
    const [reservationPreviewState, setReservationPreviewState] = useState<{
        scope: typeof reservationPreviewScope;
        data: ReservationCartPreview | null;
        error?: string;
    } | null>(null);
    const [showQuotationModal, setShowQuotationModal] = useState(false);
    const [quotationValidUntil, setQuotationValidUntil] = useState('');
    const [quotationNote, setQuotationNote] = useState('');
    const [quotationSaving, setQuotationSaving] = useState(false);
    const [quotationError, setQuotationError] = useState('');
    const [splitPayment, setSplitPayment] = useState(false);
    const [mainPaymentMethod, setMainPaymentMethod] = useState('cash');
    const [paymentCondition, setPaymentCondition] = useState<'paid' | 'credit'>('paid');
    const [documentType, setDocumentType] = useState<CheckoutType>('receipt');
    const [creditProcessing, setCreditProcessing] = useState(false);
    const [openingFelPrint, setOpeningFelPrint] = useState(false);
    const [jsonCheckoutProcessing, setJsonCheckoutProcessing] = useState(false);
    const [pendingPrintUrl, setPendingPrintUrl] = useState<string | null>(null);
    const [nitLookupLoading, setNitLookupLoading] = useState(false);
    const [nitLookupMessage, setNitLookupMessage] = useState('');
    const [customerSearchResults, setCustomerSearchResults] = useState<Customer[]>([]);
    const [customerSuggestionsOpen, setCustomerSuggestionsOpen] = useState(false);
    const [activeCustomerSuggestion, setActiveCustomerSuggestion] = useState(0);
    const [customerEditing, setCustomerEditing] = useState(false);
    const [loadedProducts, setLoadedProducts] = useState<Product[]>(products);
    const [productSearchResults, setProductSearchResults] = useState<Product[]>([]);
    const [productSearchLoading, setProductSearchLoading] = useState(false);
    const [productSearchTouched, setProductSearchTouched] = useState(false);
    const [payments, setPayments] = useState<PaymentLine[]>([
        paymentLine('cash', '0.00'),
    ]);
    const [cashReceived, setCashReceived] = useState('');
    const [restoreDraft, setRestoreDraft] = useState<PosDraft | null>(null);
    const [recoveredCompletedSale, setRecoveredCompletedSale] = useState<PosDraftRecoveryStatus | null>(null);
    const [fiscalRecoveryState, setFiscalRecoveryState] = useState<PosFiscalRecoveryState | null>(null);
    const [idempotencyKey, updateIdempotencyKey] = useState(() => {
        try {
            const pending = readClassicFelSnapshot(classicFelStorageKey);
            return pending ? pending.draft.idempotency_key ?? '' : makeOperationKey();
        } catch {
            // The scope initialization below blocks an unreadable recovery record.
            return '';
        }
    });
    const checkoutOperationKeyRef = useRef(idempotencyKey);
    const [classicFel, setClassicFel] = useState<ClassicFelOperation | null>(null);
    const classicFelRef = useRef<ClassicFelOperation | null>(null);
    const [classicFelStorageError, setClassicFelStorageError] = useState(false);
    const [parkedFel, setParkedFel] = useState<{ storageKey: string; draft: PosDraft }[]>([]);
    const [parkedFelOpen, setParkedFelOpen] = useState(false);
    const [parkedFelStatuses, setParkedFelStatuses] = useState<Record<string, PosDraftRecoveryStatus>>({});
    const parkedFelChecks = useRef(new Set<string>());
    function setIdempotencyKey(key: string) {
        if (classicFelRef.current && classicFelRef.current.key !== key) return;
        checkoutOperationKeyRef.current = key;
        updateIdempotencyKey(key);
    }
    const [failedSubmission, setFailedSubmission] = useState(false);
    const [draftReady, setDraftReady] = useState(false);
    const [readySourceKey, setReadySourceKey] = useState<string | null>(null);
    const [sourceGateTimedOut, setSourceGateTimedOut] = useState(false);
    const [savingPreviousSale, setSavingPreviousSale] = useState(false);
    const [unsafePreviousSale, setUnsafePreviousSale] = useState(false);
    const [recheckingPreviousSale, setRecheckingPreviousSale] = useState(false);
    const [previousSaleVerificationMessage, setPreviousSaleVerificationMessage] = useState<string | null>(null);
    const automaticPreviousSaleVerificationRef = useRef<string | null>(null);
    const [showClearSaleModal, setShowClearSaleModal] = useState(false);
    const [activeOperationDraftId, setActiveOperationDraftId] = useState<number | null>(null);
    const [savedDraftsOpen, setSavedDraftsOpen] = useState(false);
    const activeFiscalOperationBranchId = felSubmissionBranchId ?? activeBranchId;
    const fiscalBranchRef = useRef(activeFiscalOperationBranchId);
    fiscalBranchRef.current = activeFiscalOperationBranchId;
    const activeDraftRecoveryStatus = fiscalRecoveryState !== null
        && fiscalRecoveryState.idempotencyKey === idempotencyKey
        && String(fiscalRecoveryState.branchId ?? '') === String(activeFiscalOperationBranchId ?? '')
        ? fiscalRecoveryState.status
        : null;
    const fiscalDraftRecoveryBlocked = activeDraftRecoveryStatus !== null
        && !['not_found', 'finalized', 'fiscal_rejected', 'failed'].includes(activeDraftRecoveryStatus.status);
    const draftVerificationUnavailable = activeDraftRecoveryStatus?.status === 'verification_unavailable';
    const [savedDrafts, setSavedDrafts] = useState<OperationDraftRecord<PosDraft>[]>([]);
    const [draftListLoading, setDraftListLoading] = useState(false);
    const [draftSaving, setDraftSaving] = useState(false);
    const [showDiscountModal, setShowDiscountModal] = useState(false);
    const [lineDiscountForm, setLineDiscountForm] = useState<ReturnType<typeof lineDiscountFormFor> | null>(null);
    const selectedDiscountLine = lineDiscountForm && cart.find((item) => cartLineId(item) === lineDiscountForm.lineId);
    const [lineDiscountFormError, setLineDiscountFormError] = useState('');
    const [duplicateProductChoices, setDuplicateProductChoices] = useState<Product[]>([]);
    const [duplicateProductSearchTerm, setDuplicateProductSearchTerm] = useState('');
    const [duplicateProductSelectionMode, setDuplicateProductSelectionMode] = useState<'exact-enter' | 'normal'>('normal');
    const [manualPriceProductId, setManualPriceProductId] = useState<string | null>(null);
    const [manualPriceDraft, setManualPriceDraft] = useState<ManualPriceDraft | null>(null);
    const [showCategoryPicker, setShowCategoryPicker] = useState(false);
    const [categorySearch, setCategorySearch] = useState('');
    const [discount, setDiscount] = useState<SaleDiscount | null>(null);
    const [reservationGeneralDiscount, setReservationGeneralDiscount] = useState<SaleDiscount | null>(null);
    const [editingInheritedGeneral, setEditingInheritedGeneral] = useState(false);
    const [discountForm, setDiscountForm] = useState<SaleDiscount>({
        type: 'fixed',
        value: '',
        reason: '',
    });
    const [discountFormError, setDiscountFormError] = useState('');
    const [creditInvoiceContracts, setCreditInvoiceContracts] = useState<Record<number, CreditInvoiceContractLine>>({});
    const [creditInvoiceContractStatus, setCreditInvoiceContractStatus] = useState<'idle' | 'loading' | 'ready' | 'error'>('idle');
    const [creditInvoiceContractError, setCreditInvoiceContractError] = useState('');
    const [creditInvoicePreviews, setCreditInvoicePreviews] = useState<Record<number, CreditInvoicePreview>>({});
    const [creditInvoiceContractRefresh, setCreditInvoiceContractRefresh] = useState(0);
    const [creditInvoiceContractsLoadedFor, setCreditInvoiceContractsLoadedFor] = useState('');
    const hasReservationCartLines = cart.some((item) => item.credit_line_id != null);
    const [restoredInvoiceContext, setRestoredInvoiceContext] = useState<{ draftKey: string; id: string } | null>(null);
    const reservationInvoiceContext = restoredInvoiceContext?.draftKey === draftKey
        ? restoredInvoiceContext.id : reservation_invoice_context;
    const reservationInvoiceActive = Boolean(reservationInvoiceContext || credit_invoice || hasReservationCartLines);
    const canGenerateCreditReservation = credit_available && !reservationInvoiceActive;
    // A saved POS draft restores credit_line_id without the Inertia credit_invoice prop.
    // Fetch contracts for the active cart too; quantity edits must not refetch them.
    const creditInvoiceLineIdsKey = useMemo(() => {
        const cartLineIds = cart.filter((item) => item.credit_line_id != null)
            .map((item) => item.credit_line_id!);
        const lineIds = cartLineIds.length > 0 || cart.length > 0
            ? cartLineIds
            : (credit_invoice?.lines ?? []).map((line) => line.credit_line_id);
        return [...new Set(lineIds)].sort((a, b) => a - b).join(',');
    }, [cart, credit_invoice]);
    const creditInvoiceContractRequestKey = `${businessId}:${activeBranchId}:${creditInvoiceLineIdsKey}:${creditInvoiceContractRefresh}`;
    const creditInvoiceContractsVerified = creditInvoiceContractStatus === 'ready'
        && creditInvoiceContractsLoadedFor === creditInvoiceContractRequestKey;
    const toast = useToast();
    const searchInputRef = useRef<HTMLInputElement>(null);
    const cartRef = useRef<CartItem[]>([]);
    const quantityEditsRef = useRef(quantityEdits);
    const pendingQuantityAction = useRef<{
        cart: CartItem[];
        action: 'checkout' | 'openQuotation' | 'saveQuotation' | 'submitSale' | 'holdSale';
    } | null>(null);
    const messageTimerRef = useRef<number | null>(null);
    const saleSubmitLockedRef = useRef(false);
    const pendingV2SubmissionKeyRef = useRef<string | null>(null);
    const pendingJsonCheckoutRef = useRef(false);
    const lastSubmittedReservationFingerprint = useRef<string | null>(null);
    const latestSubmitSucceededRef = useRef(false);
    const latestSubmitFailureHandledRef = useRef(false);
    const creditInvoiceLoadedRef = useRef(false);
    const creditInvoiceContractRequestRef = useRef(0);
    const creditInvoicePreviewRequestRef = useRef<Record<number, number>>({});
    const creditReservationCustomerLocked = cart.some((item) => item.credit_line_id != null)
        || Boolean(credit_invoice && !creditInvoiceLoadedRef.current);
    const quotationLoadedRef = useRef(false);
    const quotationEditLoadedRef = useRef(false);
    const identityLookupRequestRef = useRef(0);
    const customerSearchRequestRef = useRef(0);
    const draftLoadInitializedRef = useRef(false);
    const fiscalStatusRequestRef = useRef(0);
    const draftRecoveryRequestRef = useRef(0);
    const latestDraftRef = useRef<PosDraft | null>(null);
    const preservedUnverifiableDraftKeyRef = useRef<string | null>(null);
    const productSearchRequestRef = useRef(0);
    const productCacheRevisionRef = useRef(0);
    const productScopeRef = useRef(draftKey);
    productScopeRef.current = draftKey;
    const checkoutScope = `${draftKey}:${incomingSourceKey ?? ''}:${reservation_invoice_context ?? ''}`;
    const checkoutScopeRef = useRef(checkoutScope);
    checkoutScopeRef.current = checkoutScope;
    const checkoutRefreshRef = useRef<{ cancel: () => void } | null>(null);
    const closingPosSourceRef = useRef(false);
    useEffect(() => () => checkoutRefreshRef.current?.cancel(), [draftKey]);
    const draftProductFetchKeyRef = useRef<string | null>(null);
    const recentProductFetchKeyRef = useRef<string | null>(null);

    const { data, setData, post, processing: inertiaProcessing, reset, transform, errors, clearErrors, setError } = useForm<{
        note: string;
        branch_id: number | string | null;
        customer: CustomerForm;
        document_type: 'invoice' | 'receipt';
        payment_condition: 'paid' | 'credit';
        payments: { method: string; amount: number; reference: string | null; details: Partial<PaymentDetails> }[];
        items: {
            product_id: number;
            quantity: number;
            price_type_id?: number | null;
            unit_price?: number;
            price_source?: 'price_list' | 'last_customer_price' | 'manual';
            manual_price?: boolean;
            credit_line_id?: number | null;
            line_discount_amount?: number;
            line_discount_reason?: string | null;
        }[];
        discount: { type: 'fixed' | 'percent'; value: number; reason: string } | null;
    }>({
        note: '',
        branch_id: activeBranchId,
        customer: defaultCustomer,
        document_type: 'receipt',
        payment_condition: 'paid',
        payments: [],
        items: [],
        discount: null,
    });
    const processing = inertiaProcessing || jsonCheckoutProcessing;
    const availableCheckoutTypes = useMemo<CheckoutType[]>(
        () => [...available_document_types, ...(canGenerateCreditReservation ? ['credit' as const] : [])],
        [available_document_types, canGenerateCreditReservation],
    );
    const availableDocumentTypesKey = availableCheckoutTypes.join('|');
    const documentOptions = useMemo(() => {
        const labels: Record<CheckoutType, { title: string; description: string }> = {
            receipt: {
                title: 'Comprobante',
                description: 'Genera impresión al finalizar.',
            },
            invoice: {
                title: 'Factura',
                description: 'Certifica FEL con Digifact.',
            },
            credit: {
                title: 'Reserva de crédito',
                description: 'Reserva productos sin facturar.',
            },
        };

        return availableCheckoutTypes.map((type) => ({
            type,
            ...labels[type],
        }));
    }, [availableDocumentTypesKey]);
    const singleDocumentType = availableCheckoutTypes.length === 1 ? availableCheckoutTypes[0] : null;
    const effectiveCheckoutType = singleDocumentType ?? documentType;
    const effectiveDocumentType: 'invoice' | 'receipt' = effectiveCheckoutType === 'credit' ? 'receipt' : effectiveCheckoutType;
    const noAvailableDocumentTypes = availableCheckoutTypes.length === 0;

    useEffect(() => {
        if (singleDocumentType) {
            setDocumentType(singleDocumentType);
            return;
        }

        if (availableCheckoutTypes.length > 0 && !availableCheckoutTypes.includes(documentType)) {
            setDocumentType(availableCheckoutTypes[0]);
        }
    }, [availableCheckoutTypes, availableDocumentTypesKey, documentType, singleDocumentType]);

    const paymentMethods = useMemo(
        () =>
            country === 'AR'
                ? [...basePaymentMethods, { value: 'mercadopago', label: 'MercadoPago' }]
                : basePaymentMethods,
        [country],
    );

    const mergeProducts = useCallback((nextProducts: Product[]) => {
        if (nextProducts.length === 0) {
            return;
        }

        setLoadedProducts((current) => {
            const map = new Map(current.map((product) => [product.id, product]));
            nextProducts.forEach((product) => map.set(product.id, product));

            return Array.from(map.values());
        });
    }, []);

    useEffect(() => {
        mergeProducts(products);
    }, [mergeProducts, products]);

    const fetchPosProducts = useCallback(async ({
        q = '',
        ids = [],
        categoryId = null,
        limit = 30,
        signal,
    }: {
        q?: string;
        ids?: number[];
        categoryId?: number | null;
        limit?: number;
        signal?: AbortSignal;
    }): Promise<PosProductSearchPayload> => {
        const revision = productCacheRevisionRef.current;
        const params = new URLSearchParams();
        const trimmed = q.trim();

        if (trimmed !== '') {
            params.set('q', trimmed);
        }

        if (ids.length > 0) {
            params.set('ids', ids.join(','));
        }

        if (categoryId) {
            params.set('category_id', String(categoryId));
        }

        params.set('limit', String(limit));

        const response = await fetch(`${route('sales.products.search')}?${params.toString()}`, {
            headers: { Accept: 'application/json' },
            signal,
        });
        const payload = await readJsonResponse(response) as PosProductSearchPayload | null;

        if (!response.ok) {
            throw new Error(payload?.message ?? 'No se pudieron buscar productos.');
        }

        const nextProducts = payload?.products ?? [];
        if (revision !== productCacheRevisionRef.current || draftKey !== productScopeRef.current) {
            return { products: [], exact_barcode_matches: [], exact_code_matches: [] };
        }
        mergeProducts([
            ...nextProducts,
            ...(payload?.exact_barcode_matches ?? []),
            ...(payload?.exact_code_matches ?? []),
        ]);

        return {
            products: nextProducts,
            exact_barcode_matches: payload?.exact_barcode_matches ?? [],
            exact_code_matches: payload?.exact_code_matches ?? [],
        };
    }, [draftKey, mergeProducts]);

    useEffect(() => {
        const value = search.trim();

        if (value === '' && !selectedCategoryId) {
            setProductSearchResults([]);
            setProductSearchLoading(false);
            setProductSearchTouched(false);
            return;
        }

        const requestId = productSearchRequestRef.current + 1;
        productSearchRequestRef.current = requestId;
        const controller = new AbortController();
        const timer = window.setTimeout(async () => {
            setProductSearchLoading(true);
            setProductSearchTouched(true);

            try {
                const payload = await fetchPosProducts({
                    q: value,
                    categoryId: selectedCategoryId,
                    signal: controller.signal,
                });

                if (productSearchRequestRef.current === requestId) {
                    setProductSearchResults(payload.products ?? []);
                }
            } catch (error) {
                if (!controller.signal.aborted && productSearchRequestRef.current === requestId) {
                    setProductSearchResults([]);
                }
            } finally {
                if (!controller.signal.aborted && productSearchRequestRef.current === requestId) {
                    setProductSearchLoading(false);
                }
            }
        }, value === '' ? 0 : 250);

        return () => {
            controller.abort();
            window.clearTimeout(timer);
        };
    }, [fetchPosProducts, search, selectedCategoryId]);

    const productsById = useMemo(
        () => new Map(loadedProducts.map((product) => [product.id, product])),
        [loadedProducts],
    );
    const productsByIdRef = useRef(productsById);

    useEffect(() => {
        productsByIdRef.current = productsById;
    }, [productsById]);

    const currentRecentProducts = useMemo(
        () =>
            recentProductIds
                .map((id) => productsById.get(id))
                .filter((product): product is Product => Boolean(product))
                .filter((product) => !product.business_id || String(product.business_id) === String(businessId))
                .slice(0, 8)
                .sort((a, b) =>
                    (a.name ?? '').localeCompare(b.name ?? '', 'es', {
                        sensitivity: 'base',
                        numeric: true,
                    }),
                ),
        [businessId, productsById, recentProductIds],
    );

    useEffect(() => {
        const missingIds = recentProductIds.filter((id) => !productsById.has(id));
        const fetchKey = `${recentProductsKey}:${missingIds.join(',')}`;

        if (missingIds.length === 0 || recentProductFetchKeyRef.current === fetchKey) {
            return;
        }

        recentProductFetchKeyRef.current = fetchKey;
        void fetchPosProducts({ ids: missingIds, limit: 30 }).catch(() => undefined);
    }, [fetchPosProducts, productsById, recentProductIds, recentProductsKey]);

    useEffect(() => {
        if (!credit_invoice || creditInvoiceLoadedRef.current) {
            return;
        }

        const missingIds = [...new Set(credit_invoice.lines
            .map((line) => line.product_id)
            .filter((id) => !productsById.has(id)))];

        if (missingIds.length === 0) {
            return;
        }

        void fetchPosProducts({ ids: missingIds.slice(0, 50), limit: 50 })
            .then((payload) => {
                const returnedIds = new Set([
                    ...(payload.products ?? []),
                    ...(payload.exact_barcode_matches ?? []),
                    ...(payload.exact_code_matches ?? []),
                ].map((product) => product.id));

                if (missingIds.slice(0, 50).some((id) => !returnedIds.has(id))) {
                    showError('No se pudieron cargar todos los productos seleccionados de la reserva. No se cargó ninguna línea al POS.');
                }
            })
            .catch(() => showError('No se pudieron cargar todos los productos seleccionados de la reserva. No se cargó ninguna línea al POS.'));
    }, [credit_invoice, fetchPosProducts, productsById]);

    useEffect(() => {
        const requestId = ++creditInvoiceContractRequestRef.current;
        if (!creditInvoiceLineIdsKey) {
            setCreditInvoiceContracts({});
            setCreditInvoicePreviews({});
            setCreditInvoiceContractsLoadedFor('');
            setCreditInvoiceContractStatus('idle');
            setCreditInvoiceContractError('');
            return;
        }

        const lineIds = creditInvoiceLineIdsKey.split(',').map(Number);
        const controller = new AbortController();
        const query = new URLSearchParams();
        lineIds.forEach((lineId) => query.append('line_ids[]', String(lineId)));
        setCreditInvoiceContracts({});
        setCreditInvoicePreviews({});
        setCreditInvoiceContractsLoadedFor('');
        setCreditInvoiceContractStatus('loading');
        setCreditInvoiceContractError('');

        void fetch(`${route('credits.invoice-lines')}?${query.toString()}`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: controller.signal,
        })
            .then(async (response) => {
                const payload = await readJsonResponse(response) as {
                    data?: { lines?: CreditInvoiceContractLine[] };
                    message?: string;
                } | null;
                if (!response.ok || !payload?.data?.lines) {
                    throw new Error(payload?.message ?? 'No se pudo cargar el detalle monetario de la reserva.');
                }

                return payload.data.lines;
            })
            .then((lines) => {
                if (requestId !== creditInvoiceContractRequestRef.current) {
                    return;
                }

                const contracts = lines.reduce<Record<number, CreditInvoiceContractLine>>((current, line) => {
                    current[line.credit_line_id] = line;
                    return current;
                }, {});
                if (lines.length !== lineIds.length || lineIds.some((id) => !contracts[id])
                    || (activeBranchId !== null && lines.some((line) => line.branch_id !== activeBranchId))) {
                    throw new Error('No se pudo cargar el detalle completo de la reserva.');
                }

                setCreditInvoiceContracts(contracts);
                setCreditInvoiceContractsLoadedFor(creditInvoiceContractRequestKey);
                setCreditInvoiceContractStatus('ready');
            })
            .catch((error: unknown) => {
                if (controller.signal.aborted || requestId !== creditInvoiceContractRequestRef.current) {
                    return;
                }

                setCreditInvoiceContractStatus('error');
                setCreditInvoiceContractError(error instanceof Error ? error.message : 'No se pudo cargar el detalle monetario de la reserva.');
            });

        return () => controller.abort();
    }, [creditInvoiceContractRequestKey]);

    const reservationIdentityMismatch = creditInvoiceContractsVerified && cart.some((item) => {
        if (item.credit_line_id == null) return false;
        const contract = creditInvoiceContracts[item.credit_line_id];
        if (!contract || contract.product.id !== item.product.id) return true;
        // Historical lines could store the selected list price as the manual price reference.
        if (contract.snapshot_version === null && (item.manual_price || item.price_source === 'price_list')) return false;
        return reservationMoney(contract.unit_price) !== reservationMoney(item.original_price);
    });
    const snapshotCreditItems = useMemo(
        () => creditInvoiceContractsVerified
            ? cart.filter((item) => item.credit_line_id != null && creditInvoiceContracts[item.credit_line_id]?.snapshot_version === 1)
            : [],
        [cart, creditInvoiceContracts, creditInvoiceContractsVerified],
    );
    const hasNewCreditReservationSnapshot = snapshotCreditItems.length > 0;
    const hasV2Draft = hasReservationCartLines && (restoredReservationV2 || reservationGeneralDiscount !== null || cart.some((item) => item.reservation_commercial));
    const existingReservationVersion = hasV2Draft ? 2 : classicReservationCheckout && hasReservationCartLines ? 1 : null;
    const reservationContract = reservationInvoiceContract(
        reservation_commercial_v2 && !quotation_source && !quotation_edit_source,
        hasNewCreditReservationSnapshot,
        existingReservationVersion,
    );
    const reservationV2Blocked = reservationContract === 'blocked';
    const useReservationV2 = reservationContract === 'v2';

    useEffect(() => {
        if (!creditInvoiceContractsVerified || reservationContract !== 'classic') {
            return;
        }

        const timers: number[] = [];
        const controllers: AbortController[] = [];
        const activeLineIds = new Set<number>();

        cart.forEach((item) => {
            const creditLineId = item.credit_line_id ?? null;
            const contract = creditLineId ? creditInvoiceContracts[creditLineId] : null;
            if (!creditLineId || !contract || contract.snapshot_version !== 1 || contract.commercial.monetary_allocation_state !== 'complete') {
                return;
            }

            activeLineIds.add(creditLineId);
            const quantity = canonicalQuantity(item.quantity);
            if (quantity === null || compareQuantity(quantity, '0') !== 1) {
                setCreditInvoicePreviews((current) => ({
                    ...current,
                    [creditLineId]: { quantity: item.quantity, status: 'error', commercial: null, error: 'Ingresa una cantidad válida para obtener la vista previa.' },
                }));
                return;
            }

            if (compareQuantity(quantity, contract.quantity.pending) === 0) {
                setCreditInvoicePreviews((current) => {
                    if (!(creditLineId in current)) {
                        return current;
                    }
                    const next = { ...current };
                    delete next[creditLineId];
                    return next;
                });
                return;
            }

            const requestId = (creditInvoicePreviewRequestRef.current[creditLineId] ?? 0) + 1;
            creditInvoicePreviewRequestRef.current[creditLineId] = requestId;
            setCreditInvoicePreviews((current) => ({
                ...current,
                [creditLineId]: { quantity, status: 'loading', commercial: null },
            }));

            timers.push(window.setTimeout(() => {
                const controller = new AbortController();
                controllers.push(controller);
                void fetch(route('credits.invoice-preview'), {
                    method: 'POST',
                    credentials: 'same-origin',
                    signal: controller.signal,
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        ...posCsrfHeaders(),
                    },
                    body: JSON.stringify({ line_id: creditLineId, quantity }),
                })
                    .then(async (response) => {
                        const payload = await readJsonResponse(response) as {
                            data?: { commercial?: CreditReservationCommercial };
                            message?: string;
                            errors?: Record<string, string[]>;
                        } | null;
                        if (!response.ok || !payload?.data?.commercial) {
                            const errorMessage = payload?.errors?.quantity?.[0]
                                ?? payload?.errors?.line_id?.[0]
                                ?? payload?.message
                                ?? 'No se pudo calcular la vista previa de la reserva.';
                            throw new Error(errorMessage);
                        }
                        return payload.data.commercial;
                    })
                    .then((commercial) => {
                        if (creditInvoicePreviewRequestRef.current[creditLineId] !== requestId) {
                            return;
                        }
                        setCreditInvoicePreviews((current) => ({
                            ...current,
                            [creditLineId]: { quantity, status: 'ready', commercial },
                        }));
                    })
                    .catch((error: unknown) => {
                        if (controller.signal.aborted || creditInvoicePreviewRequestRef.current[creditLineId] !== requestId) {
                            return;
                        }
                        setCreditInvoicePreviews((current) => ({
                            ...current,
                            [creditLineId]: {
                                quantity,
                                status: 'error',
                                commercial: null,
                                error: error instanceof Error ? error.message : 'No se pudo calcular la vista previa de la reserva.',
                            },
                        }));
                    });
            }, 300));
        });

        setCreditInvoicePreviews((current) => Object.fromEntries(
            Object.entries(current).filter(([lineId]) => activeLineIds.has(Number(lineId))),
        ));

        return () => {
            timers.forEach((timer) => window.clearTimeout(timer));
            controllers.forEach((controller) => controller.abort());
        };
    }, [cart, creditInvoiceContractsVerified, creditInvoiceContracts, reservationContract]);

    useEffect(() => {
        if (!quotation_source || quotationLoadedRef.current) {
            return;
        }

        const missingIds = quotation_source.items
            .map((line) => line.product_id)
            .filter((id) => !productsById.has(id));

        if (missingIds.length > 0) {
            void fetchPosProducts({ ids: missingIds, limit: 50 }).catch(() => undefined);
        }
    }, [fetchPosProducts, productsById, quotation_source]);

    useEffect(() => {
        if (!quotation_edit_source || quotationEditLoadedRef.current) {
            return;
        }

        const missingIds = quotation_edit_source.items
            .map((line) => line.product_id)
            .filter((id) => !productsById.has(id));

        if (missingIds.length > 0) {
            void fetchPosProducts({ ids: missingIds, limit: 50 }).catch(() => undefined);
        }
    }, [fetchPosProducts, productsById, quotation_edit_source]);

    useEffect(() => {
        if (!credit_invoice || creditInvoiceLoadedRef.current || !draftReady || restoreDraft || readySourceKey !== incomingSourceKey) {
            return;
        }

        if (cartRef.current.length > 0 || isMeaningfulCustomer(data.customer)) {
            creditInvoiceLoadedRef.current = true;
            showError('No se cargó la reserva porque ya existe un trabajo en edición en el POS.');
            return;
        }

        const missingProducts = credit_invoice.lines.filter((line) => !productsById.has(line.product_id));
        if (missingProducts.length > 0) {
            return;
        }

        const invalidQuantityLine = credit_invoice.lines.find((line) => {
            const product = productsById.get(line.product_id);
            const allowDecimal = Boolean(product?.allow_decimal_quantity);

            return !canonicalQuantityForProduct(line.quantity, allowDecimal)
                || !canonicalQuantityForProduct(line.max_quantity, allowDecimal);
        });

        if (invalidQuantityLine) {
            creditInvoiceLoadedRef.current = true;
            showError('La reserva contiene una cantidad incompatible con el producto y no se cargó al POS.');
            return;
        }

        const usedCartLineIds = new Set<string>();
        const creditItems = credit_invoice.lines
            .map((line) => {
                const product = productsById.get(line.product_id);

                if (!product) {
                    return null;
                }

                const key = reservationLineKey(line.credit_line_id, usedCartLineIds);
                if (!key || !Number.isFinite(line.unit_price) || line.unit_price < 0) return null;
                return {
                    cart_line_id: key,
                    product,
                    quantity: canonicalQuantityForProduct(line.quantity, Boolean(product.allow_decimal_quantity))!,
                    unit_price: String(line.unit_price),
                    original_price: String(line.unit_price),
                    price_type_id: null,
                    price_source: 'credit_reservation' as CartItem['price_source'],
                    manual_price: false,
                    price_warning: null,
                    credit_line_id: line.credit_line_id,
                    max_quantity: canonicalQuantityForProduct(line.max_quantity, Boolean(product.allow_decimal_quantity))!,
                    credit_reserved_quantity: line.reserved_quantity,
                    credit_receipt_number: line.receipt_number,
                    locked_credit_line: false,
                };
            })
            .filter(Boolean) as CartItem[];

        if (creditItems.length !== credit_invoice.lines.length) {
            creditInvoiceLoadedRef.current = true;
            showError('No se pudieron cargar todos los productos seleccionados de la reserva. No se cargó ninguna línea al POS.');
            return;
        }

        creditInvoiceLoadedRef.current = true;
        setCart(creditItems);
        cartRef.current = creditItems;
        // credit_invoice is generated by the authenticated server-side reservation payload.
        // Keep an exact verified NIT/CUI from that source; local draft restoration
        // intentionally continues to clear verification markers.
        setData('customer', normalizeCustomerValidationState(credit_invoice.customer, country, true));
        setDiscount(null);
        setReservationGeneralDiscount(null);
        setDocumentType(singleDocumentType ?? (available_document_types[0] ?? 'receipt'));
        showMessage('Productos de reserva cargados con su precio histórico. Puedes ajustar la venta según tus permisos.');
    }, [available_document_types, country, credit_invoice, draftReady, incomingSourceKey, productsById, readySourceKey, restoreDraft, setData, singleDocumentType]);

    useEffect(() => {
        if (!quotation_source || quotationLoadedRef.current || productsById.size === 0
            || !draftReady || restoreDraft || readySourceKey !== incomingSourceKey) {
            return;
        }

        if (cartRef.current.length > 0 || isMeaningfulCustomer(data.customer)) {
            quotationLoadedRef.current = true;
            showError('No se reemplazó el trabajo que ya empezaste con la cotización.');

            return;
        }

        const quotationItems = quotation_source.items.reduce<CartItem[]>((items, line) => {
            const product = productsById.get(line.product_id);
            if (!product) {
                return items;
            }

            const quantity = canonicalQuantityForProduct(line.quantity, Boolean(product.allow_decimal_quantity));
            if (quantity === null) {
                return items;
            }

            items.push({
                cart_line_id: `quotation-${line.quotation_item_id}`,
                product,
                quantity,
                unit_price: Number(line.unit_price).toFixed(2),
                original_price: Number(line.original_price).toFixed(2),
                price_type_id: line.price_type_id,
                price_source: 'price_list',
                manual_price: false,
                price_warning: null,
                quotation_item_id: line.quotation_item_id,
                line_discount_amount: line.line_discount_amount ? Number(line.line_discount_amount).toFixed(2) : '',
                line_discount_reason: line.line_discount_reason ?? '',
            });

            return items;
        }, []);

        if (quotationItems.length !== quotation_source.items.length) {
            showError('Uno o más productos de la cotización ya no están disponibles o tienen una cantidad incompatible.');
            return;
        }

        const quotedCustomer = normalizeCustomerValidationState({
            ...defaultCustomer,
            ...quotation_source.customer,
            id: quotation_source.customer.id ?? null,
            consumidor_final: quotation_source.customer.doc_type === 'CF',
        }, country, true);

        quotationLoadedRef.current = true;
        setCart(quotationItems);
        cartRef.current = quotationItems;
        setData('customer', quotedCustomer);
        setData('note', quotation_source.note ?? '');
        setDiscount(quotation_source.discount);
        setErrorMessage('');
        setMessage(`Carrito cargado desde ${quotation_source.number}. Revisa la venta antes de confirmar.`);
        toast.info(`Carrito cargado desde ${quotation_source.number}.`);
    }, [country, data.customer, defaultCustomer, draftReady, incomingSourceKey, productsById, quotation_source, readySourceKey, restoreDraft, setData, toast]);

    useEffect(() => {
        if (!quotation_edit_source || quotationEditLoadedRef.current || productsById.size === 0) {
            return;
        }

        if (cartRef.current.length > 0 || isMeaningfulCustomer(data.customer)) {
            quotationEditLoadedRef.current = true;
            showError('No se reemplazó el trabajo que ya empezaste al editar la cotización.');

            return;
        }

        const quotationItems = quotation_edit_source.items.reduce<CartItem[]>((items, line) => {
            const product = productsById.get(line.product_id);
            if (!product) {
                return items;
            }

            const quantity = canonicalQuantityForProduct(line.quantity, Boolean(product.allow_decimal_quantity));
            if (quantity === null) {
                return items;
            }

            items.push({
                cart_line_id: `quotation-${line.quotation_item_id}`,
                product,
                quantity,
                unit_price: Number(line.unit_price).toFixed(2),
                original_price: Number(line.original_price).toFixed(2),
                price_type_id: line.price_type_id,
                price_source: line.price_source,
                manual_price: line.manual_price,
                price_warning: null,
                quotation_item_id: line.quotation_item_id,
                line_discount_amount: line.line_discount_amount ? Number(line.line_discount_amount).toFixed(2) : '',
                line_discount_reason: line.line_discount_reason ?? '',
            });

            return items;
        }, []);

        if (quotationItems.length !== quotation_edit_source.items.length) {
            showError('No se puede editar la cotización porque uno o más productos no están disponibles o tienen una cantidad incompatible.');
            return;
        }

        const quotedCustomer = normalizeCustomerValidationState({
            ...defaultCustomer,
            ...quotation_edit_source.customer,
            id: quotation_edit_source.customer.id ?? null,
            consumidor_final: quotation_edit_source.customer.doc_type === 'CF',
        }, country, true);

        quotationEditLoadedRef.current = true;
        setCart(quotationItems);
        cartRef.current = quotationItems;
        setData('customer', quotedCustomer);
        setData('note', quotation_edit_source.note ?? '');
        setDiscount(quotation_edit_source.discount);
        setQuotationValidUntil(quotation_edit_source.valid_until ?? '');
        setQuotationNote(quotation_edit_source.note ?? '');
        setErrorMessage('');
        setMessage(`Editando cotización ${quotation_edit_source.number}.`);
    }, [country, data.customer, defaultCustomer, productsById, quotation_edit_source, setData]);

    const customerSearchTerm = useMemo(() => {
        if (country === 'GT' && data.customer.consumidor_final && data.customer.doc_type === 'CF') {
            return [
                data.customer.commercial_name,
                data.customer.name,
                data.customer.phone,
                data.customer.address,
            ].find((value) => value.trim() !== '')?.trim() ?? '';
        }

        return [
            data.customer.doc_number,
            data.customer.commercial_name,
            data.customer.name,
        ].join(' ').trim();
    }, [country, data.customer.address, data.customer.address_reference, data.customer.commercial_name, data.customer.consumidor_final, data.customer.doc_number, data.customer.doc_type, data.customer.name, data.customer.phone]);

    const isPristineGenericFinalConsumer = useMemo(() => (
        country === 'GT' &&
        data.customer.consumidor_final &&
        data.customer.doc_type === 'CF' &&
        data.customer.doc_number === 'CF' &&
        data.customer.name.trim().toLowerCase() === 'consumidor final' &&
        data.customer.commercial_name.trim() === ''
    ), [country, data.customer.commercial_name, data.customer.consumidor_final, data.customer.doc_number, data.customer.doc_type, data.customer.name]);

    useEffect(() => {
        if (!customerSearchTerm || isPristineGenericFinalConsumer || data.customer.id) {
            customerSearchRequestRef.current += 1;
            setCustomerSearchResults([]);
            return;
        }

        const controller = new AbortController();
        const requestId = customerSearchRequestRef.current + 1;
        customerSearchRequestRef.current = requestId;
        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(`${route('customers.search')}?search=${encodeURIComponent(customerSearchTerm)}`, {
                    headers: { Accept: 'application/json' },
                    signal: controller.signal,
                });
                const result = await readJsonResponse(response);

                if (customerSearchRequestRef.current === requestId && response.ok && Array.isArray(result?.customers)) {
                    setCustomerSearchResults(result.customers);
                }
            } catch (error) {
                if (customerSearchRequestRef.current === requestId && !(error instanceof DOMException && error.name === 'AbortError')) {
                    setCustomerSearchResults([]);
                }
            }
        }, 350);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [customerSearchTerm, data.customer.id, isPristineGenericFinalConsumer]);

    const customerMatches = useMemo(() => {
        const value = customerSearchTerm.toLowerCase();

        if (!value || isPristineGenericFinalConsumer) {
            return [];
        }

        const seen = new Set<number>();
        const sourceCustomers = [...customerSearchResults, ...customers].filter((customer) => {
            if (seen.has(customer.id)) {
                return false;
            }

            seen.add(customer.id);
            return true;
        });

        return sourceCustomers
            .filter((customer) => customer.name.trim() !== '')
            .filter((customer) =>
                [customer.commercial_name, customer.name, customer.doc_number, customer.phone, customer.address, customer.address_reference, customer.department, customer.municipality]
                    .filter(Boolean)
                    .some((field) => field!.toLowerCase().includes(value)),
            )
            .slice(0, 5);
    }, [customerSearchResults, customerSearchTerm, customers, isPristineGenericFinalConsumer]);
    const selectedCreditAccount = useMemo(
        () => [...customerSearchResults, ...customers].find((customer) => customer.id === data.customer.id)?.credit_account ?? null,
        [customerSearchResults, customers, data.customer.id],
    );

    const cartItemsCount = useMemo(
        () => cart.reduce((sum, item) => {
            const quantity = quantityError(item.quantity, Boolean(item.product.allow_decimal_quantity))
                ? '0'
                : validPhysicalQuantity(item.quantity);

            return addQuantity(sum, quantity) ?? sum;
        }, '0'),
        [cart],
    );

    const legacySubtotalBeforeDiscount = useMemo(() => cartSubtotal(cart), [cart]);
    const legacyLineDiscountTotal = useMemo(() => cartLineDiscountTotal(cart), [cart]);
    const creditInvoiceCommercialFor = useCallback((item: CartItem): CreditReservationCommercial | null => {
        if (!creditInvoiceContractsVerified) {
            return null;
        }
        const creditLineId = item.credit_line_id;
        if (creditLineId === null || creditLineId === undefined) {
            return null;
        }

        const contract = creditInvoiceContracts[creditLineId];
        if (!contract || contract.snapshot_version !== 1 || contract.commercial.monetary_allocation_state !== 'complete') {
            return null;
        }

        const quantity = canonicalQuantity(item.quantity);
        if (quantity === null) {
            return null;
        }

        if (compareQuantity(quantity, contract.quantity.pending) === 0) {
            return contract.commercial.pending;
        }

        const preview = creditInvoicePreviews[creditLineId];
        return preview?.status === 'ready' && preview.quantity === quantity ? preview.commercial : null;
    }, [creditInvoiceContracts, creditInvoiceContractsVerified, creditInvoicePreviews]);
    const reservationFiscalLocked = Boolean(classicFel) || frozenCheckoutPending || pendingV2SubmissionKeyRef.current === idempotencyKey
        || ((useReservationV2 || hasV2Draft) && (fiscalDraftRecoveryBlocked || activeDraftRecoveryStatus?.status === 'finalized'));
    const identityCustomerId = data.customer.id;
    const identityDocType = data.customer.doc_type.trim().toUpperCase();
    const identityDocument = normalizedSavedIdentityDocument(data.customer.doc_number);
    const identityScope = JSON.stringify([checkoutScope, identityCustomerId, identityDocType, identityDocument, data.customer.consumidor_final]);
    const identityScopeRef = useRef(identityScope);
    identityScopeRef.current = identityScope;
    const needsSavedIdentity = canGenerateCreditReservation && !reservationFiscalLocked && country === 'GT'
        && Boolean(identityCustomerId) && !data.customer.consumidor_final
        && (identityDocType === 'CUI' ? /^\d{13}$/.test(identityDocument)
            : identityDocType === 'NIT' && /^[A-Z0-9]+$/.test(identityDocument) && identityDocument !== 'CF')
        && !hasCurrentVerifiedGuatemalaIdentity(data.customer);
    const [identityRecovery, setIdentityRecovery] = useState<{ scope: string; status: 'unverified' | 'unavailable' } | null>(null);
    const [identityRecoveryRetry, setIdentityRecoveryRetry] = useState(0);
    const identityRecoveryStatus = identityRecovery?.scope === identityScope ? identityRecovery.status : 'checking';
    const identityRecoveryMessage = identityRecoveryStatus === 'checking'
        ? 'Comprobando la identidad fiscal guardada del cliente.'
        : 'No se pudo recuperar la identidad fiscal guardada. Intenta nuevamente. El carrito se conserva.';

    useEffect(() => {
        if (!needsSavedIdentity || nitLookupLoading || !identityCustomerId || (identityDocType !== 'NIT' && identityDocType !== 'CUI')) return;

        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 8_000);
        let active = true;
        const isCurrent = () => active && identityScopeRef.current === identityScope;
        setIdentityRecovery(null);
        void recoverPosCustomerIdentity(route('credits.receipts.customer-identity'), {
            customer_id: identityCustomerId,
            doc_type: identityDocType,
            doc_number: identityDocument,
        }, controller.signal, isCurrent).then((result) => {
            window.clearTimeout(timeout);
            if (!result || !isCurrent()) return;
            if (result.status !== 'verified') {
                setIdentityRecovery({ scope: identityScope, status: result.status });
                return;
            }
            setNitLookupMessage('');
            setData((current) => {
                const customer = current.customer;
                if (!isCurrent() || customer.id !== identityCustomerId || customer.consumidor_final
                    || customer.doc_type.trim().toUpperCase() !== identityDocType
                    || normalizedSavedIdentityDocument(customer.doc_number) !== identityDocument) return current;

                return { ...current, customer: {
                    ...customer,
                    name: result.name,
                    name_locked: true,
                    tax_lookup_verified_at: result.tax_lookup_verified_at,
                    tax_lookup_verified_doc_number: identityDocument,
                } };
            });
        });

        return () => {
            active = false;
            window.clearTimeout(timeout);
            controller.abort();
        };
    }, [identityCustomerId, identityDocType, identityDocument, identityRecoveryRetry, identityScope, needsSavedIdentity, nitLookupLoading, setData]);

    useEffect(() => setNitLookupLoading(false), [identityScope]);

    const isSnapshotItem = (item: CartItem) => item.credit_line_id != null
        && creditInvoiceContracts[item.credit_line_id]?.snapshot_version === 1;
    const canEditReservationTerms = (item: CartItem) => useReservationV2 && creditInvoiceContractsVerified && !reservationIdentityMismatch
        && !reservationFiscalLocked && !processing
        && isSnapshotItem(item)
        && creditInvoiceContracts[item.credit_line_id!]?.commercial.monetary_allocation_state === 'complete';
    const canEditReservationGeneral = canApplyDiscount && snapshotCreditItems.length > 0
        && snapshotCreditItems.every(canEditReservationTerms);
    const reservationGeneralPayload = hasNewCreditReservationSnapshot && reservationGeneralDiscount
        ? { reservation_general_discount: reservationGeneralDiscount } : {};

    useEffect(() => {
        if (!hasReservationCartLines) {
            setReservationGeneralDiscount(null);
            setClassicReservationCheckout(false);
        }
    }, [hasReservationCartLines]);

    const commercialDiscountPayload = discount ? {
        type: discount.type, value: discount.value.trim(), reason: discount.reason.trim(),
    } : null;
    const commercialItems = cart.map((item) => {
        const base = {
            product_id: item.product.id,
            quantity: normalizedQuantityForSubmission(item.quantity),
            credit_line_id: item.credit_line_id ?? null,
        };
        if (isSnapshotItem(item) || item.reservation_commercial) {
            return { ...base, ...(item.reservation_commercial ? { reservation_commercial: item.reservation_commercial } : {}) };
        }
        return {
            ...base,
            price_type_id: item.price_type_id,
            unit_price: item.unit_price,
            price_source: item.price_source,
            manual_price: item.manual_price,
            line_discount_amount: (item.line_discount_amount || '0'),
            line_discount_reason: item.line_discount_reason?.trim() || null,
        };
    });
    const reservationPreviewBody = useReservationV2 && creditInvoiceContractsVerified && !quotation_source && data.customer.id
        && !reservationFiscalLocked && !draftVerificationUnavailable && !reservationIdentityMismatch
        && cart.every((item) => !quantityError(item.quantity, Boolean(item.product.allow_decimal_quantity)))
        ? JSON.stringify({
            reservation_invoice_version: 2,
            branch_id: activeBranchId,
            customer_id: data.customer.id,
            items: commercialItems,
            discount: commercialDiscountPayload,
            ...reservationGeneralPayload,
        }) : null;
    const reservationPreviewKey = reservationPreviewBody === null ? null : JSON.stringify([
        businessId, activeBranchId, fiscalCustomerPayload(data.customer), creditInvoiceContractRequestKey, reservationPreviewBody,
        cart.map(cartLineId),
    ]);

    const reservationScopeIsCurrent = reservationPreviewScope.key === reservationPreviewKey
        && reservationPreviewScope.revision === reservationPreviewRevision;
    if (!reservationScopeIsCurrent) {
        setReservationPreviewScope({ key: reservationPreviewKey, revision: reservationPreviewRevision });
    }

    useEffect(() => {
        if (!reservationScopeIsCurrent || reservationPreviewKey === null || reservationPreviewBody === null) return;
        const requestId = ++reservationPreviewSequence.current;
        const controller = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(route('credits.invoice-preview'), {
                    method: 'POST',
                    credentials: 'same-origin',
                    signal: controller.signal,
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...posCsrfHeaders() },
                    body: reservationPreviewBody,
                });
                const payload = await readJsonResponse(response) as {
                    data?: ReservationCartPreview;
                    errors?: Record<string, string[]>;
                    message?: string;
                } | null;
                if (!response.ok || !payload?.data?.fingerprint) {
                    throw new Error(Object.values(payload?.errors ?? {})[0]?.[0]
                        ?? payload?.message ?? 'No se pudo calcular la vista previa comercial.');
                }
                if (!controller.signal.aborted && reservationPreviewSequence.current === requestId) {
                    const lines = matchReservationPreview(commercialItems, payload.data.lines,
                        (left, right) => compareQuantity(left, right) === 0);
                    if (!lines) throw new Error('La vista previa no corresponde a las líneas de la reserva. Vuelve a verificarla.');
                    setReservationPreviewState({ scope: reservationPreviewScope, data: { ...payload.data, lines } });
                }
            } catch (error) {
                if (!controller.signal.aborted && reservationPreviewSequence.current === requestId) {
                    setReservationPreviewState({
                        scope: reservationPreviewScope, data: null,
                        error: error instanceof Error ? error.message : 'No se pudo calcular la vista previa comercial.',
                    });
                }
            }
        }, 250);
        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [reservationPreviewBody, reservationPreviewKey, reservationPreviewScope, reservationScopeIsCurrent]);

    const currentReservationPreview = reservationScopeIsCurrent && reservationPreviewKey !== null
        && reservationPreviewState?.scope === reservationPreviewScope ? reservationPreviewState : null;
    const reservationPreview = currentReservationPreview?.data ?? null;
    const reservationPreviewError = reservationIdentityMismatch
        ? 'El producto o precio original no coincide con la reserva. Revisa la selección o el borrador.'
        : reservationFiscalLocked
        ? 'Consulta el estado de la operación original antes de continuar.'
        : reservationV2Blocked
        ? 'Este borrador requiere la edición comercial de reservas v2. Vuelve a habilitarla para continuar.'
        : currentReservationPreview?.error;
    const checkoutNeedsReview = showCheckoutModal && useReservationV2
        && reservationPreview?.fingerprint !== checkoutFingerprint;
    const definitiveByLine = useMemo(() => new Map(cart.flatMap((item, index) => {
        const line = reservationPreview?.lines[index];
        return line ? [[cartLineId(item), line] as const] : [];
    })), [cart, reservationPreview]);
    const definitiveFor = (item: CartItem) => definitiveByLine.get(cartLineId(item));
    const awaitingCartPreview = (useReservationV2 || reservationV2Blocked) && !reservationPreview;
    const displayedMoney = (value: number) => awaitingCartPreview ? '—' : formatCurrency(value, country);

    const creditInvoiceTotals = useMemo(() => {
        if (snapshotCreditItems.length === 0) {
            return null;
        }

        // A pending preview or an incomplete snapshot never supplies authoritative money.
        const commercialLines = snapshotCreditItems.map(creditInvoiceCommercialFor);
        if (commercialLines.some((line) => line === null)) {
            return null;
        }

        return commercialLines.reduce((totals, line) => ({
            gross: roundMoney(totals.gross + Number(line!.gross)),
            lineDiscount: roundMoney(totals.lineDiscount + Number(line!.line_discount)),
            generalDiscount: roundMoney(totals.generalDiscount + Number(line!.general_discount)),
            net: roundMoney(totals.net + Number(line!.net)),
        }), { gross: 0, lineDiscount: 0, generalDiscount: 0, net: 0 });
    }, [snapshotCreditItems, creditInvoiceCommercialFor]);
    const snapshotCommercialUnavailable = reservationIdentityMismatch || reservationV2Blocked
        || (useReservationV2 ? !reservationPreview : hasNewCreditReservationSnapshot && creditInvoiceTotals === null);
    // The backend excludes commercial snapshot lines from any new POS discount.
    const discountEligibleSubtotal = useMemo(() => cartSubtotalAfterLineDiscount(cart.filter((item) =>
        item.credit_line_id == null || (creditInvoiceContractsVerified
            && creditInvoiceContracts[item.credit_line_id]?.snapshot_version !== 1),
    )), [cart, creditInvoiceContracts, creditInvoiceContractsVerified]);
    const activeDiscountError = useMemo(
        () => useReservationV2 ? null : discountError(discount, discountEligibleSubtotal),
        [discount, discountEligibleSubtotal, useReservationV2],
    );
    const legacyDiscountAmount = useMemo(
        () => activeDiscountError ? 0 : calculateDiscountAmount(discount, discountEligibleSubtotal),
        [activeDiscountError, discount, discountEligibleSubtotal],
    );
    const legacyTotal = useMemo(() => roundMoney(Math.max(0,
        discountEligibleSubtotal - legacyDiscountAmount + (creditInvoiceTotals?.net ?? 0),
    )), [legacyDiscountAmount, discountEligibleSubtotal, creditInvoiceTotals]);
    const subtotalBeforeDiscount = useReservationV2 ? Number(reservationPreview?.totals.gross ?? 0) : legacySubtotalBeforeDiscount;
    const lineDiscountTotal = useReservationV2 ? Number(reservationPreview?.totals.line_discount ?? 0) : legacyLineDiscountTotal;
    const inheritedGeneralDiscount = Number(reservationPreview?.totals.original_general_discount ?? 0);
    const discountAmount = useReservationV2 ? Number(reservationPreview?.totals.additional_general_discount ?? 0) : legacyDiscountAmount;
    const total = useReservationV2 || reservationV2Blocked ? Number(reservationPreview?.totals.net ?? 0) : legacyTotal;
    const requiresCreditInvoiceContractVerification = hasReservationCartLines
        && !creditInvoiceContractsVerified;
    const assistantPricingAlerts = useMemo(() => {
        if (!canViewAssistantCosts || cart.length === 0 || awaitingCartPreview) {
            return [];
        }

        return cart.flatMap((item) => {
            const quantity = quantityForMoney(item.quantity, Boolean(item.product.allow_decimal_quantity));
            const unitPrice = Number(item.unit_price);
            const rawLineSubtotal = unitPrice * quantity;
            const discountedLineSubtotal = Math.max(0, rawLineSubtotal - lineDiscountAmount(item));
            const contract = item.credit_line_id != null ? creditInvoiceContracts[item.credit_line_id] : null;
            const snapshotCommercial = contract?.snapshot_version === 1 ? creditInvoiceCommercialFor(item) : null;
            const allocatedDiscount = contract?.snapshot_version !== 1 && discountEligibleSubtotal > 0
                ? discountAmount * (discountedLineSubtotal / discountEligibleSubtotal)
                : 0;
            const definitive = definitiveByLine.get(cartLineId(item))?.definitive;
            const net = definitive ? Number(definitive.net)
                : snapshotCommercial ? Number(snapshotCommercial.net) : discountedLineSubtotal - allocatedDiscount;
            const effectiveUnitPrice = quantity > 0
                ? net / quantity
                : unitPrice;
            const priceType = price_types.find((type) => type.id === item.price_type_id);
            const label = item.manual_price || item.reservation_commercial?.unit_price !== undefined
                ? 'Precio manual efectivo'
                : priceType
                    ? `Lista: ${priceType.name}`
                    : 'Precio efectivo';

            return evaluateAssistantPricing(item.product.cost_price, [{
                productId: item.product.id,
                productName: item.product.name,
                price: effectiveUnitPrice,
                label,
            }]);
        });
    }, [awaitingCartPreview, canViewAssistantCosts, cart, creditInvoiceCommercialFor, creditInvoiceContracts, definitiveByLine, discountAmount, discountEligibleSubtotal, price_types]);

    const paidTotal = useMemo(
        () =>
            (splitPayment ? payments : [{ method: mainPaymentMethod, amount: total.toFixed(2), reference: '' }])
                .reduce((sum, payment) => sum + Number(payment.amount || 0), 0),
        [mainPaymentMethod, payments, splitPayment, total],
    );

    const cashPaymentAmount = useMemo(
        () => {
            if (paymentCondition !== 'paid') {
                return 0;
            }

            if (splitPayment) {
                return roundMoney(payments
                    .filter((payment) => payment.method === 'cash')
                    .reduce((sum, payment) => sum + Number(payment.amount || 0), 0));
            }

            return mainPaymentMethod === 'cash' ? total : 0;
        },
        [mainPaymentMethod, paymentCondition, payments, splitPayment, total],
    );
    const cashReceivedAmount = Number(cashReceived || 0);
    const cashReceivedIsValid = cashPaymentAmount <= 0
        || cashReceived.trim() === ''
        || (Number.isFinite(cashReceivedAmount) && roundMoney(cashReceivedAmount) >= cashPaymentAmount);
    const cashChange = cashReceived.trim() !== '' && cashReceivedIsValid && cashPaymentAmount > 0
        ? roundMoney(cashReceivedAmount - cashPaymentAmount)
        : 0;
    const pendingAmount = Number((total - paidTotal).toFixed(2));
    const paymentIsBalanced = Math.round(paidTotal * 100) === Math.round(total * 100);
    const hasInvalidCartQuantities = useMemo(
        () => cart.some((item) => Boolean(quantityError(item.quantity, Boolean(item.product.allow_decimal_quantity)))),
        [cart],
    );

    function validateCartQuantities(action: NonNullable<typeof pendingQuantityAction.current>['action']) {
        for (const item of cartRef.current) {
            const lineId = cartLineId(item);
            if (!confirmQuantityEdit(lineId, true)) return false;
        }

        if (cart !== cartRef.current) {
            pendingQuantityAction.current = { cart: cartRef.current, action };
            return false;
        }

        if (!hasInvalidCartQuantities) {
            return true;
        }

        const message = cart
            .map((item) => quantityError(item.quantity, Boolean(item.product.allow_decimal_quantity)))
            .find(Boolean) ?? integerQuantityMessage;
        showError(message);
        toast.error(message);

        return false;
    }

    function validateDecimalOperationScope() {
        const fractionalLine = cart.find((item) => {
            const quantity = normalizeQuantity(item.quantity);
            const canonical = canonicalQuantity(quantity);

            return !quantityError(quantity, Boolean(item.product.allow_decimal_quantity))
                && Boolean(canonical?.includes('.'));
        });

        if (!fractionalLine) {
            return true;
        }

        return true;
    }

    function validateCartPrices() {
        const applicable = useReservationV2 ? cart.filter((item) => !isSnapshotItem(item)) : cart;
        if (applicable.some((item) => item.manual_price) && !canUseManualPrice) {
            const message = 'No tienes permiso para aplicar precio manual.';
            showError(message);
            toast.error(message);

            return false;
        }

        const error = applicable
            .map((item) => manualPriceError(item, manualPricePolicy))
            .find(Boolean);

        if (!error) {
            return true;
        }

        showError(error);
        toast.error(error);

        return false;
    }

    function validateDiscount() {
        if (!discount || useReservationV2) {
            return true;
        }

        const error = discountError(discount, discountEligibleSubtotal);

        if (!error) {
            return true;
        }

        showError(error);
        toast.error(error);

        return false;
    }

    function validateLineDiscounts() {
        const invalid = cart.find((item) => {
            if (useReservationV2 && isSnapshotItem(item)) return false;
            const amount = lineDiscountAmount(item);

            return amount > 0 && (amount >= lineSubtotal(item) || item.line_discount_reason?.trim() === '');
        });

        if (!invalid) {
            return true;
        }

        const error = 'Revisa el monto y motivo del descuento de línea.';
        showError(error);
        toast.error(error);

        return false;
    }

    function focusSearch() {
        requestAnimationFrame(() => {
            searchInputRef.current?.focus();
            searchInputRef.current?.select();
        });
    }

    function buildDraft(): PosDraft {
        return {
            business_id: businessId,
            user_id: userId,
            branch_id: draftBranchId,
            idempotency_key: idempotencyKey,
            failed_submission: failedSubmission,
            ...(pendingV2SubmissionKeyRef.current === idempotencyKey
                ? (pendingJsonCheckoutRef.current ? { pending_json_checkout: true } : { pending_v2_submission: true })
                : {}),
            checkout_type: effectiveCheckoutType,
            ...(useReservationV2 || hasV2Draft ? { reservation_invoice_version: 2 as const } : {}),
            ...(hasReservationCartLines && reservationGeneralDiscount ? { reservation_general_discount: reservationGeneralDiscount } : {}),
            cart: cart.map((item) => ({
                cart_line_id: cartLineId(item),
                product_id: item.product.id,
                quantity: item.quantity,
                unit_price: item.unit_price,
                original_price: item.original_price,
                price_type_id: item.price_type_id,
                price_source: item.price_source,
                manual_price: item.manual_price,
                quotation_item_id: item.quotation_item_id ?? null,
                credit_line_id: item.credit_line_id ?? null,
                max_quantity: item.max_quantity ?? null,
                credit_reserved_quantity: item.credit_reserved_quantity ?? null,
                credit_receipt_number: item.credit_receipt_number ?? null,
                // Legacy drafts marked reservation lines as locked. A reservation is
                // now only a traceable source line, not a commercial price lock.
                locked_credit_line: false,
                line_discount_amount: item.line_discount_amount ?? '',
                line_discount_reason: item.line_discount_reason ?? '',
                reservation_commercial: item.reservation_commercial,
            })),
            customer: data.customer,
            note: data.note,
            payments,
            document_type: effectiveDocumentType,
            payment_condition: paymentCondition,
            selected_category_id: selectedCategoryId,
            main_payment_method: mainPaymentMethod,
            split_payment: splitPayment,
            discount_type: discount?.type ?? null,
            discount_value: discount?.value ?? '',
            discount_reason: discount?.reason ?? '',
        };
    }

    function persistV2Submission(pending: boolean, json = pendingJsonCheckoutRef.current) {
        pendingV2SubmissionKeyRef.current = pending ? idempotencyKey : null;
        pendingJsonCheckoutRef.current = pending && json;
        const draft = { ...buildDraft(), failed_submission: true };
        latestDraftRef.current = draft;
        saveDraft(draftKey, draft);
    }

    function preparePosDraftRestore(draft: PosDraft, productMap = productsById) {
        const issues: string[] = [];
        const customer = normalizeCustomerValidationState(draft.customer, country);

        if (String(draft.branch_id ?? 'default') !== String(draftBranchId)) {
            return {
                cart: [] as CartItem[],
                customer,
                issues: ['Este borrador pertenece a otra sucursal.'],
            };
        }

        const usedCartLineIds = new Set<string>();
        const cart = (draft.cart ?? []).reduce<CartItem[]>((items, item) => {
            const product = productMap.get(item.product_id);

            if (!product) {
                issues.push(`Producto ${item.product_id} ya no está disponible.`);
                return items;
            }

            const quantity = canonicalQuantityForProduct(item.quantity, Boolean(product.allow_decimal_quantity));

            if (quantity === null) {
                issues.push(`Producto ${product.name} tiene una cantidad inválida en el borrador.`);
                return items;
            }

            const availableStock = validPhysicalQuantity(product.available_stock ?? product.stock);

            if (!allow_negative_stock && !item.credit_line_id && compareQuantity(quantity, availableStock) === 1) {
                issues.push(`Producto ${product.name}: cantidad guardada ${formatQuantity(quantity)}, disponible ${formatQuantity(availableStock)}.`);
                return items;
            }

            const reserved = item.credit_line_id != null;
            const reservationPrices = reserved ? reservationDraftPrices(item) : null;
            const restoredCartLineId = reserved
                ? reservationLineKey(item.credit_line_id!, usedCartLineIds)
                : item.cart_line_id || newCartLineId(product.id);
            if (!restoredCartLineId || (reserved && (!reservationPrices
                    || (item.cart_line_id?.startsWith('credit-') && item.cart_line_id !== restoredCartLineId)))
                || (!reserved && (usedCartLineIds.has(restoredCartLineId) || restoredCartLineId.startsWith('credit-')
                    || item.price_source === 'credit_reservation' || item.reservation_commercial || item.credit_receipt_number
                    || item.max_quantity != null || item.credit_reserved_quantity != null))) {
                issues.push(`El borrador contiene una línea ambigua o incompleta de ${product.name}. No se restauró la operación.`);
                return items;
            }
            usedCartLineIds.add(restoredCartLineId);
            const price = priceFromList(product, item.price_type_id ?? default_price_type_id, default_price_type_id);
            if (reservationPrices?.price_source === 'price_list'
                && (!item.price_type_id || reservationMoney(price.price) !== reservationMoney(reservationPrices.unit_price))) {
                issues.push(`El precio seleccionado para ${product.name} cambió. Revisa el borrador antes de continuar.`);
                return items;
            }
            const manualPrice = Boolean(item.manual_price);

            items.push({
                cart_line_id: restoredCartLineId,
                product,
                quantity,
                unit_price: reservationPrices?.unit_price ?? (manualPrice ? item.unit_price ?? price.price : price.price),
                original_price: reservationPrices?.original_price ?? (manualPrice ? item.original_price ?? item.unit_price ?? price.price : price.price),
                price_type_id: reserved ? item.price_type_id ?? null : item.price_type_id ?? price.priceTypeId ?? null,
                price_source: reservationPrices?.price_source ?? item.price_source ?? 'price_list',
                manual_price: reserved ? reservationPrices?.price_source === 'manual' : manualPrice,
                price_warning: reserved ? null : price.warning,
                credit_line_id: item.credit_line_id ?? null,
                max_quantity: item.max_quantity ?? null,
                credit_reserved_quantity: item.credit_reserved_quantity ?? null,
                credit_receipt_number: item.credit_receipt_number ?? null,
                locked_credit_line: false,
                quotation_item_id: item.quotation_item_id ?? null,
                line_discount_amount: item.line_discount_amount ?? '',
                line_discount_reason: item.line_discount_reason ?? '',
                reservation_commercial: item.reservation_commercial,
            });

            return items;
        }, []);

        return { cart, customer, issues };
    }

    async function applyPosDraftRestore(draft: PosDraft, prepared: ReturnType<typeof preparePosDraftRestore>) {
        if (classicFelRef.current || checkoutScopeRef.current !== checkoutScope) return false;
        if (hasParkedFelConflict(draft)) return false;
        const lineIds = [...new Set(prepared.cart.flatMap((item) => item.credit_line_id == null ? [] : [item.credit_line_id]))];
        if (lineIds.length > 0) {
            try {
                const response = await fetch(route('credits.invoice-selection'), {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...posCsrfHeaders() },
                    body: JSON.stringify({ line_ids: lineIds }),
                });
                const result = await readJsonResponse(response);
                if (classicFelRef.current || checkoutScopeRef.current !== checkoutScope) return false;
                if (!response.ok || typeof result?.reservation_invoice_context !== 'string') {
                    throw new Error(result?.message ?? 'No se pudo reactivar la facturación de la reserva.');
                }
                setRestoredInvoiceContext({ draftKey, id: result.reservation_invoice_context });
            } catch (error) {
                toast.error(error instanceof Error ? error.message : 'No se pudo reactivar la facturación de la reserva.');
                return false;
            }
        }
        const restoredDiscount = draft.discount_type && draft.discount_value
            ? {
                type: draft.discount_type,
                value: draft.discount_value,
                reason: draft.discount_reason ?? '',
            }
            : null;

        setLineDiscountForm(null);
        cartRef.current = prepared.cart;
        setCart(prepared.cart);
        // Every draft recovery must revalidate current reservation balances, even
        // when the same credit line was already loaded in the previous cart.
        setCreditInvoiceContractRefresh((version) => version + 1);
        const draftUsesV2 = draft.reservation_invoice_version === 2 || Boolean(draft.pending_v2_submission);
        setRestoredReservationV2(draftUsesV2);
        setClassicReservationCheckout(lineIds.length > 0 && !draftUsesV2);
        setReservationGeneralDiscount(draft.reservation_invoice_version === 2 ? draft.reservation_general_discount ?? null : null);
        setCheckoutFingerprint(null);
        lastSubmittedReservationFingerprint.current = null;
        setDiscount(draft.reservation_invoice_version === 2
            ? restoredDiscount
            : restoredDiscount && !discountError(restoredDiscount, cartSubtotal(prepared.cart)) ? restoredDiscount : null);
        setData('customer', prepared.customer);
        setData('note', draft.note ?? '');
        pendingV2SubmissionKeyRef.current = hasPendingPosSubmission(draft) ? draft.idempotency_key ?? null : null;
        pendingJsonCheckoutRef.current = Boolean(draft.pending_json_checkout);
        if (hasPendingPosSubmission(draft)) {
            latestDraftRef.current = draft;
            saveDraft(draftKey, draft);
        }
        setIdempotencyKey(draft.idempotency_key || makeOperationKey());
        setFailedSubmission(Boolean(draft.failed_submission));
        setPayments(draft.payments?.length ? draft.payments.map((payment) => ({
            method: payment.method ?? 'cash',
            amount: payment.amount ?? '0.00',
            reference: payment.reference ?? '',
            details: { ...emptyPaymentDetails(), ...(payment.details ?? {}) },
        })) : [paymentLine('cash', cartSubtotal(prepared.cart).toFixed(2))]);
        const restoredCheckoutType = draft.checkout_type ?? draft.document_type;
        setDocumentType(singleDocumentType ?? (
            availableCheckoutTypes.includes(restoredCheckoutType) ? restoredCheckoutType : (availableCheckoutTypes[0] ?? 'receipt')
        ));
        setSelectedCategoryId(draft.selected_category_id ?? null);
        setMainPaymentMethod(draft.main_payment_method ?? 'cash');
        setPaymentCondition(draft.payment_condition === 'credit' && credit_sales_available ? 'credit' : 'paid');
        setSplitPayment(Boolean(draft.split_payment));
        return true;
    }

    async function restorePosDraft(draft: PosDraft, productMap = productsById) {
        const prepared = preparePosDraftRestore(draft, productMap);

        if (prepared.issues.length > 0 || prepared.cart.length !== (draft.cart ?? []).length) {
            toast.warning(prepared.issues[0] ?? 'No se pudo recuperar el borrador completo.');
            return false;
        }

        return applyPosDraftRestore(draft, prepared);
    }

    function resetPaymentsForNewSale() {
        setMainPaymentMethod('cash');
        setPayments([paymentLine('cash', '0.00')]);
    }

    function clearFiscalRecoveryState() {
        // Invalidate every in-flight status lookup before giving the POS a new operation key.
        fiscalStatusRequestRef.current += 1;
        draftRecoveryRequestRef.current += 1;
        setFiscalRecoveryState(null);
        setRecoveredCompletedSale(null);
        setFelStatusMessage('');
        setFelSubmissionBranchId(null);
        setFelSlowNotice(false);
        setCheckingFelStatus(false);
    }

    function rememberFiscalStatus(status: PosDraftRecoveryStatus, operationKey: string, branchId: number | string | null) {
        setFiscalRecoveryState({
            idempotencyKey: operationKey,
            branchId,
            status,
        });
    }

    function isCurrentFiscalOperation(operationKey: string, branchId: number | string | null) {
        return checkoutScopeRef.current === checkoutScope && operationKey === checkoutOperationKeyRef.current
            && String(branchId ?? '') === String(fiscalBranchRef.current ?? '');
    }

    function resetQuantityEdits() {
        pendingQuantityAction.current = null;
        quantityEditsRef.current = {};
        setQuantityEdits({});
    }

    function clearSaleState() {
        if (classicFelRef.current) return;
        setLineDiscountForm(null);
        resetQuantityEdits();
        clearFiscalRecoveryState();
        pendingV2SubmissionKeyRef.current = null;
        pendingJsonCheckoutRef.current = false;
        setCart([]);
        setRestoredReservationV2(false);
        setClassicReservationCheckout(false);
        setReservationGeneralDiscount(null);
        setCheckoutFingerprint(null);
        lastSubmittedReservationFingerprint.current = null;
        setSearch('');
        setErrorMessage('');
        setMessage('');
        setProvisionalIntent(null);
        setData('note', '');
        setData('branch_id', activeBranchId);
        setData('customer', defaultCustomer);
        setShowCheckoutModal(false);
        setSplitPayment(false);
        setPaymentCondition('paid');
        setDocumentType(singleDocumentType ?? (availableCheckoutTypes[0] ?? 'receipt'));
        resetPaymentsForNewSale();
        setCashReceived('');
        setDiscount(null);
        setCustomerEditing(false);
        setActiveOperationDraftId(null);
        setIdempotencyKey(makeOperationKey());
        setFailedSubmission(false);
    }

    function renewOperationKeyAfterFailedMutation() {
        if (
            !failedSubmission
            || processing
            || creditProcessing
            || saleSubmitLockedRef.current
            || classicFelRef.current
            || pendingV2SubmissionKeyRef.current === idempotencyKey
            || fiscalDraftRecoveryBlocked
            || draftVerificationUnavailable
            || reservationFiscalLocked
        ) {
            return;
        }

        clearFiscalRecoveryState();
        setIdempotencyKey(makeOperationKey());
        setFailedSubmission(false);
    }

    function handleOperationSubmitError(errors: Record<string, string>, fallback: string) {
        const idempotencyError = errors.idempotency_key;
        const fiscalIntentRejected = errors.fiscal_intent_status === 'rejected';
        const message = idempotencyError ?? errors.document_type ?? Object.values(errors)[0] ?? fallback;

        latestSubmitFailureHandledRef.current = true;

        if (fiscalIntentRejected || idempotencyError === 'La venta cambió después del intento anterior. Intenta confirmar nuevamente.') {
            clearFiscalRecoveryState();
            setIdempotencyKey(makeOperationKey());
            setFailedSubmission(false);
        } else {
            setFailedSubmission(true);
        }

        showError(message);
        toast.error(message);
    }

    function beginOperationSubmit() {
        latestSubmitSucceededRef.current = false;
        latestSubmitFailureHandledRef.current = false;
    }

    function finalizeOperationSubmit() {
        if (!latestSubmitSucceededRef.current && !latestSubmitFailureHandledRef.current) {
            setFailedSubmission(true);
        }
    }

    function clearPosDraftAndState() {
        if (classicFelRef.current) return;
        clearSaleState();
        clearCurrentPosDraft();
        focusSearch();
    }

    function clearCurrentPosDraft() {
        if (classicFelRef.current) return;
        if (preservedUnverifiableDraftKeyRef.current !== draftKey) {
            clearDraft(draftKey);
        }

        latestDraftRef.current = null;
    }

    function releaseAcceptedProvisionalOperationForNewSale() {
        clearFiscalRecoveryState();
    }

    async function posSaleStatusForKey(operationKey: string, branchId = activeBranchId, signal?: AbortSignal): Promise<PosDraftRecoveryStatus> {
        if (!operationKey || !branchId) {
            return { status: 'not_found' };
        }

        const response = await fetch(route('operation-drafts.pos-sale-status', {
            idempotency_key: operationKey,
            branch_id: branchId,
        }), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            cache: 'no-store',
            signal,
        });

        if (!response.ok) {
            throw new Error('No se pudo verificar el estado del borrador.');
        }

        return await response.json() as PosDraftRecoveryStatus;
    }

    function isCurrentClassicFel(operation: ClassicFelOperation) {
        return classicFelRef.current === operation && operation.scope === productScopeRef.current
            && operation.key === checkoutOperationKeyRef.current && operation.branchId === activeBranchId;
    }

    function startClassicFel() {
        if (!businessId || !userId || !activeBranchId || !draftReady || restoreDraft || draftScopeIsChanging) {
            showError('Espera a que se identifique la sucursal y se verifique el borrador antes de facturar.');
            return null;
        }
        const draft = buildDraft();
        if (useReservationV2) draft.pending_v2_submission = true;
        const operation: ClassicFelOperation = {
            scope: draftKey, source: incomingSourceKey, key: idempotencyKey,
            branchId: activeBranchId, draft, restored: false, submitting: true,
        };
        try {
            // This snapshot must survive ordinary draft expiry and best-effort autosaves.
            if (localStorage.getItem(classicFelStorageKey) !== null) {
                restoreClassicFel();
                return null;
            }
            const snapshot = JSON.stringify({ draft, source: operation.source });
            operation.parkedKey = parkFelSnapshot(localStorage, draftKey, operation.key, snapshot);
            if (loadDraft<PosDraft>(draftKey)?.idempotency_key === operation.key) clearDraft(draftKey);
        } catch {
            showError('No se pudo guardar la operación FEL para su recuperación. La factura no se envió.');
            return null;
        }
        latestDraftRef.current = draft;
        draftRecoveryRequestRef.current++;
        fiscalStatusRequestRef.current++;
        classicFelRef.current = operation;
        setClassicFel(operation);
        setFelStatusMessage(`Si la certificación sigue en curso después de ${POS_FEL_WAIT_SECONDS} segundos, consultaremos el estado de la factura.`);
        setPendingPrintUrl(null);
        clearErrors();
        return operation;
    }

    function readParkedFel() {
        return parkedFelKeys(localStorage, draftKey).map(storageKey => {
            const draft = readClassicFelSnapshot(storageKey)?.draft;
            if (!draft?.idempotency_key || !draft.cart?.length || draft.document_type !== 'invoice'
                || normalizedDraftBranchId(draft) !== activeBranchId
                || makeDraftKey('pos', draft.business_id, draft.user_id, draft.branch_id) !== draftKey
                || parkedFelKey(draftKey, draft.idempotency_key) !== storageKey) {
                throw new Error('El pendiente FEL no coincide con esta operación.');
            }
            return { storageKey, draft };
        });
    }

    function refreshParkedFel() {
        try {
            setParkedFel(readParkedFel());
        } catch {
            setClassicFelStorageError(true);
        }
    }

    function hasParkedFelConflict(draft: PosDraft) {
        try {
            if (!readParkedFel().some(item => conflictsWithParkedFel(item.draft, draft))) return false;
            toast.warning('Esta operación o reserva está pendiente de verificación FEL. Revísala antes de continuar.');
        } catch {
            // A damaged record must not authorize its own replay or release a reservation.
            if (draft.document_type !== 'invoice' && !draft.cart.some(item => item.credit_line_id != null)) return false;
            toast.warning('No se pudieron verificar los pendientes FEL de esta sucursal.');
        }
        return true;
    }

    function restoreClassicFel(storageKey = classicFelStorageKey) {
        const snapshot = readClassicFelSnapshot(storageKey);
        if (snapshot === null) return;
        const { draft, source } = snapshot;
        const branchId = normalizedDraftBranchId(draft);
        if (!draft.idempotency_key || !draft.cart?.length || !branchId || branchId !== activeBranchId || draft.document_type !== 'invoice'
            || makeDraftKey('pos', draft.business_id, draft.user_id, branchId) !== draftKey) {
            throw new Error('El registro de recuperación FEL no coincide con esta sucursal.');
        }
        const operation: ClassicFelOperation = {
            scope: draftKey, source, key: draft.idempotency_key, branchId, draft, restored: true,
            parkedKey: storageKey === classicFelStorageKey ? undefined : storageKey,
        };
        draftRecoveryRequestRef.current++;
        fiscalStatusRequestRef.current++;
        latestDraftRef.current = draft;
        classicFelRef.current = operation;
        setIdempotencyKey(operation.key);
        setClassicFel(operation);
        setFelStatusMessage('Verificando la factura de la operación original…');
        setFelSubmissionBranchId(branchId);
        setRestoreDraft(null);
        setDraftReady(false);
        setRecheckingPreviousSale(false);
        setCheckingFelStatus(false);
        setProvisionalIntent(null);
        setPendingPrintUrl(null);
    }

    function releaseClassicFel(operation: ClassicFelOperation, correction?: PosDraft, keepParked = false) {
        if (!isCurrentClassicFel(operation)) return false;
        try {
            const storageKey = operation.parkedKey ?? classicFelStorageKey;
            const snapshot = localStorage.getItem(storageKey);
            if (snapshot !== JSON.stringify({ draft: operation.draft, source: operation.source })) {
                setFelStatusMessage('La operación cambió en otra pestaña. Recarga el POS para verificarla.');
                return false;
            }
            const saved = loadDraft<PosDraft>(draftKey);
            if (correction && saved && saved.idempotency_key !== operation.key && saved.idempotency_key !== correction.idempotency_key) {
                setFelStatusMessage('Hay otro borrador en esta sucursal. Recarga el POS para revisar la operación.');
                return false;
            }
            if (correction) {
                saveDraft(draftKey, correction);
                if (loadDraft<PosDraft>(draftKey)?.idempotency_key !== correction.idempotency_key) throw new Error();
            } else if (saved?.idempotency_key === operation.key) {
                clearDraft(draftKey);
                if (localStorage.getItem(draftKey) !== null) throw new Error();
            }
            if (!keepParked) localStorage.removeItem(storageKey);
        } catch {
            setFelStatusMessage('No se pudo actualizar el borrador. Vuelve a consultar el estado de la factura.');
            return false;
        }
        operation.watch?.stop();
        classicFelRef.current = null;
        setClassicFel(null);
        saleSubmitLockedRef.current = false;
        operation.cancel?.();
        latestDraftRef.current = correction ?? null;
        clearErrors();
        clearFiscalRecoveryState();
        setProvisionalIntent(null);
        refreshParkedFel();
        return true;
    }

    async function parkPendingV2(draft: PosDraft) {
        if (classicFelRef.current || processing || saleSubmitLockedRef.current || acceptingProvisionalReceipt
            || !draft.pending_v2_submission || draft.pending_json_checkout || frozenCheckoutPending
            || draft.document_type !== 'invoice' || !draft.idempotency_key || !draft.cart?.length
            || normalizedDraftBranchId(draft) !== activeBranchId
            || makeDraftKey('pos', draft.business_id, draft.user_id, draft.branch_id) !== draftKey) return;
        if (draft !== restoreDraft && (latestDraftRef.current !== draft || pendingV2SubmissionKeyRef.current !== draft.idempotency_key)) return;
        try {
            const storageKey = parkFelSnapshot(localStorage, draftKey, draft.idempotency_key,
                JSON.stringify({ draft, source: incomingSourceKey }));
            restoreClassicFel(storageKey);
            if (classicFelRef.current) await parkClassicFel(classicFelRef.current);
        } catch {
            toast.warning('No se pudo guardar la factura pendiente. Conserva el borrador original.');
        }
    }

    async function parkClassicFel(operation: ClassicFelOperation) {
        if (!isCurrentClassicFel(operation) || acceptingProvisionalReceipt) return;
        try {
            const snapshot = JSON.stringify({ draft: operation.draft, source: operation.source });
            if (localStorage.getItem(operation.parkedKey ?? classicFelStorageKey) !== snapshot) {
                throw new Error('La operación cambió. Vuelve a verificarla antes de apartarla.');
            }
            parkFelSnapshot(localStorage, draftKey, operation.key, snapshot);
        } catch {
            setFelStatusMessage('No se pudo guardar el pendiente. Conserva la operación y vuelve a intentarlo.');
            return;
        }
        if (!releaseClassicFel(operation, undefined, Boolean(operation.parkedKey))) return;
        clearSaleState();
        setRestoredInvoiceContext(null);
        cartRef.current = [];
        setRestoreDraft(null);
        setReadySourceKey(incomingSourceKey);
        setDraftReady(true);
        creditInvoiceLoadedRef.current = true;
        quotationLoadedRef.current = true;
        setParkedFelOpen(false);
        if (reservationInvoiceContext) await leaveReservationInvoice();
        if (incomingSourceKey || reservation_invoice_context) {
            closingPosSourceRef.current = true;
            router.replace({
                url: route('sales.create'),
                props: props => ({ ...props, credit_invoice: null, reservation_invoice_context: null,
                    quotation_source: null, quotation_edit_source: null }),
            });
        }
    }

    async function consultParkedFel(storageKey: string, draft: PosDraft) {
        if (!draft.idempotency_key || !activeBranchId || parkedFelChecks.current.has(storageKey)) return;
        parkedFelChecks.current.add(storageKey);
        try {
            const snapshot = localStorage.getItem(storageKey);
            if (!snapshot) return refreshParkedFel();
            if (readClassicFelSnapshot(storageKey)?.draft.idempotency_key !== draft.idempotency_key) return refreshParkedFel();
            const status = await posSaleStatusForKey(draft.idempotency_key, activeBranchId);
            if (checkoutScopeRef.current !== checkoutScope || localStorage.getItem(storageKey) !== snapshot) return;
            setParkedFelStatuses(current => ({ ...current, [storageKey]: safePosRecoveryStatus(status, true, false) }));
        } catch {
            if (checkoutScopeRef.current === checkoutScope) toast.warning('No se pudo verificar el pendiente. Conserva la operación original.');
        } finally {
            parkedFelChecks.current.delete(storageKey);
        }
    }

    function resumeParkedFel(storageKey: string) {
        if (classicFelRef.current || processing || saleSubmitLockedRef.current || restoreDraft || !draftReady
            || cart.length || discount || data.note.trim() || isMeaningfulCustomer(data.customer)
            || incomingSourceKey || reservationInvoiceContext || frozenCheckoutPending) {
            toast.warning('Guarda o termina la venta actual antes de recuperar el pendiente.');
            return;
        }
        try {
            const pending = readParkedFel().find(item => item.storageKey === storageKey);
            if (!pending) return refreshParkedFel();
            const saved = loadDraft<PosDraft>(draftKey);
            if (saved && isMeaningfulPosDraft(saved) && saved.idempotency_key !== pending.draft.idempotency_key) {
                toast.warning('Hay otro borrador en esta sucursal. Revísalo antes de recuperar el pendiente.');
                return;
            }
            setParkedFelOpen(false);
            restoreClassicFel(storageKey);
        } catch {
            toast.warning('No se pudo leer el pendiente. Revisa el almacenamiento de esta sucursal.');
        }
    }

    function applyClassicFelStatus(operation: ClassicFelOperation, status: PosDraftRecoveryStatus) {
        if (status.provisional_accepted && status.fiscal_intent_id && status.provisional_receipt_url
            && status.provisional_receipt_url === route('fiscal-intents.provisional-receipt', status.fiscal_intent_id)) {
            finishProvisionalReceipt(status.provisional_receipt_url, operation);
            return;
        }
        if (status.status === 'finalized' && status.document_type === 'invoice'
            && isSignedFelPrintUrl(status.sale_id, status.document_url)) {
            if (!releaseClassicFel(operation)) return;
            clearSaleState();
            cartRef.current = [];
            setRestoredInvoiceContext(null);
            setReadySourceKey(incomingSourceKey);
            setDraftReady(true);
            if (incomingSourceKey !== operation.source) {
                creditInvoiceLoadedRef.current = false;
                quotationLoadedRef.current = false;
            } else if (incomingSourceKey || reservation_invoice_context) {
                creditInvoiceLoadedRef.current = true;
                quotationLoadedRef.current = true;
                closingPosSourceRef.current = true;
                router.replace({
                    url: route('sales.create'),
                    props: (props) => ({
                        ...props, credit_invoice: null, reservation_invoice_context: null,
                        quotation_source: null, quotation_edit_source: null,
                    }),
                    preserveState: true, preserveScroll: true,
                });
            }
            const url = status.document_url!;
            setPendingPrintUrl(url);
            try {
                window.open(url, '_blank');
            } catch {
                // The signed link stays available in the POS.
            }
            const message = `Factura FEL certificada. Venta ${status.sale_id} recuperada.`;
            showMessage(message);
            toast.success(message, { persistent: true });
            focusSearch();
            return;
        }
        const correction = editableClassicFelDraft(operation.draft, status, operation.restored, makeOperationKey);
        if (correction) {
            if (!releaseClassicFel(operation, correction)) return;
            setIdempotencyKey(correction.idempotency_key);
            setFailedSubmission(correction.failed_submission);
            setShowCheckoutModal(false);
            const message = status.status === 'fiscal_rejected'
                ? 'Digifact rechazó la factura. Revisa los datos antes de volver a confirmar.'
                : status.message || operation.error || 'La validación falló. Revisa los datos antes de volver a confirmar.';
            setError('document_type', message);
            if (operation.restored) {
                setRestoreDraft(correction);
                setUnsafePreviousSale(false);
                setPreviousSaleVerificationMessage(message);
                if (!incomingSourceKey) void restoreFailedClassicFel(correction);
            }
            showError(message);
            toast.error(message);
            return;
        }
        setProvisionalIntent(null);
        if (status.status === 'fiscal_unknown' && status.can_accept_provisional && status.fiscal_intent_id) {
            setProvisionalIntent({ id: status.fiscal_intent_id });
        }
        setFelStatusMessage(status.status === 'finalized'
            ? 'No se pudo verificar la factura y su enlace de impresión. Vuelve a consultar el estado.'
            : 'Verificación pendiente. Conserva la operación y vuelve a consultar su estado.');
    }

    async function restoreFailedClassicFel(draft: PosDraft) {
        const requestId = ++draftRecoveryRequestRef.current;
        const current = () => requestId === draftRecoveryRequestRef.current && checkoutScopeRef.current === checkoutScope
            && !classicFelRef.current && latestDraftRef.current === draft;
        const products = new Map(productsByIdRef.current);
        const missing = [...new Set(draft.cart.map(item => item.product_id).filter(id => !products.has(id)))];
        setRecheckingPreviousSale(true);
        try {
            if (missing.length) {
                const payload = await fetchPosProducts({ ids: missing, limit: 50 });
                payload.products?.forEach(product => products.set(product.id, product));
            }
            if (!current() || !await restorePosDraft(draft, products) || !current()) return;
            setRestoreDraft(null);
            setReadySourceKey(incomingSourceKey);
            setDraftReady(true);
        } catch {
            if (current()) toast.warning('No se pudo cargar el carrito. Conserva el borrador y vuelve a intentar.');
        } finally {
            if (requestId === draftRecoveryRequestRef.current) setRecheckingPreviousSale(false);
        }
    }

    async function recoverOriginalPosCheckout() {
        if (saleSubmitLockedRef.current || processing) return;
        const isCurrent = () => checkoutScopeRef.current === checkoutScope;
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 60_000);
        saleSubmitLockedRef.current = true;
        setJsonCheckoutProcessing(true);
        setCheckoutRecoveryMessage('');
        try {
            const original = await readPosCheckout(checkoutStorageKey, checkoutIdentity);
            if (!original || !isCurrent()) return;

            let status = safePosRecoveryStatus(await posSaleStatusForKey(original.key, original.scope.branchId, controller.signal), true, true);
            if (!isCurrent()) return;
            if (status.status === 'not_found') {
                // Absence permits only this explicit replay of the preserved bytes and key.
                const response = await sendFrozenPosCheckout(original, controller.signal, isCurrent);
                const result = await response.json().catch(() => null);
                if (!isCurrent()) return;
                if (response.ok && result?.status === 'finalized' && result.document_type === original.documentType
                    && Number.isSafeInteger(result.sale_id) && result.sale_id > 0) {
                    const printUrl = typeof result.print_url === 'string'
                        && new URL(result.print_url, window.location.href).origin === window.location.origin ? result.print_url : undefined;
                    status = { status: 'finalized', sale_id: result.sale_id, document_type: result.document_type,
                        ...(original.documentType === 'invoice' ? { document_url: printUrl } : { receipt_url: printUrl }) };
                } else if (response.status === 422 && result?.safe_to_edit === true
                    && ['validation_failed', 'fiscal_rejected'].includes(result.status)) {
                    status = { status: result.status === 'fiscal_rejected' ? 'fiscal_rejected' : 'failed', safe_to_edit: true };
                } else if (response.status === 202 || response.status === 409) {
                    status = await posSaleStatusForKey(original.key, original.scope.branchId, controller.signal);
                } else {
                    throw new Error(result?.message ?? 'No se pudo confirmar el envío original. Revisa la sesión y consulta de nuevo.');
                }
            }
            if (!isCurrent()) return;

            if (status.status === 'finalized' || status.status === 'failed'
                || (status.status === 'fiscal_rejected' && status.safe_to_edit === true)) {
                const cleared = await forgetPosCheckout(checkoutStorageKey, original);
                if (!isCurrent()) return;
                setFrozenCheckoutPending(!cleared);
                if (status.status === 'finalized') {
                    if (checkoutOperationKeyRef.current === original.key) clearPosDraftAndState();
                    else if (loadDraft<PosDraft>(draftKey)?.idempotency_key === original.key) clearDraft(draftKey);
                    setRecoveredCompletedSale(status);
                    productCacheRevisionRef.current++;
                    productSearchRequestRef.current++;
                    customerSearchRequestRef.current++;
                    recentProductFetchKeyRef.current = null;
                    setLoadedProducts([]);
                    setProductSearchResults([]);
                    setCustomerSearchResults([]);
                } else {
                    if (checkoutOperationKeyRef.current === original.key) {
                        persistV2Submission(false);
                        setFailedSubmission(true);
                    } else {
                        const saved = loadDraft<PosDraft>(draftKey);
                        if (saved?.idempotency_key === original.key) {
                            saveDraft(draftKey, { ...saved, failed_submission: true, pending_json_checkout: false });
                        }
                    }
                    showMessage('El servidor confirmó que la operación quedó sin efecto. Revisa los datos antes de continuar.');
                }
                return;
            }

            applyFiscalStatus(status, original.key, original.scope.branchId);
            setCheckoutRecoveryMessage(status.status === 'fiscal_certified'
                ? `La intención ${status.fiscal_intent_id ?? ''} requiere finalización local por Super Admin.`
                : 'La operación sigue sin resolución. Conserva el envío original para consultar de nuevo.');
        } catch (error) {
            if (isCurrent()) {
                setCheckoutRecoveryMessage(error instanceof Error ? error.message : 'El envío original requiere revisión.');
            }
        } finally {
            window.clearTimeout(timeout);
            saleSubmitLockedRef.current = false;
            setJsonCheckoutProcessing(false);
        }
    }

    function normalizedDraftBranchId(draft: PosDraft): number | null {
        const branchId = typeof draft.branch_id === 'number'
            ? draft.branch_id
            : Number(draft.branch_id);

        return Number.isSafeInteger(branchId) && branchId > 0 ? branchId : null;
    }

    async function posSaleStatusForDraft(draft: PosDraft, branchId = normalizedDraftBranchId(draft)): Promise<PosDraftRecoveryStatus> {
        if (branchId === null) {
            throw new Error('El borrador no tiene una sucursal válida para verificar su estado.');
        }

        const status = await posSaleStatusForKey(draft.idempotency_key ?? '', branchId);
        return safePosRecoveryStatus(status, hasPendingPosSubmission(draft), Boolean(draft.pending_json_checkout));
    }

    function hasVerifiableDraftOperation(draft: PosDraft) {
        return Boolean(draft.idempotency_key?.trim())
            && normalizedDraftBranchId(draft) !== null;
    }

    function applyFiscalStatus(
        status: PosDraftRecoveryStatus,
        operationKey: string,
        branchId: number | string | null,
    ) {
        if (!isCurrentFiscalOperation(operationKey, branchId)) {
            return;
        }

        const pendingV2 = pendingV2SubmissionKeyRef.current === operationKey;
        status = safePosRecoveryStatus(status, pendingV2, pendingJsonCheckoutRef.current);
        if (pendingV2 && ['failed', 'fiscal_rejected'].includes(status.status)) {
            persistV2Submission(false);
            setFailedSubmission(true);
        }
        rememberFiscalStatus(status, operationKey, branchId);

        if (status.status === 'finalized') {
            if (pendingV2) {
                setShowCheckoutModal(false);
            }
            setRecoveredCompletedSale(status);
            setFelStatusMessage('La venta ya fue registrada. No la reenvíes.');
            return;
        }

        if (status.status === 'fiscal_unknown') {
            setFelStatusMessage(status.can_accept_provisional
                ? 'La certificación sigue en verificación. Puedes decidir registrar la operación comercial con una constancia provisional no fiscal.'
                : 'La certificación sigue en verificación. No reenvíes la factura.');
            if (status.can_accept_provisional && status.fiscal_intent_id) {
                setProvisionalIntent({
                    id: status.fiscal_intent_id,
                });
            }
            return;
        }

        const messages: Record<string, string> = {
            fiscal_pending: 'Digifact todavía está procesando la certificación. No reenvíes la factura.',
            fiscal_certified: `La factura fue certificada. Solicita a Super Admin la finalización local de la intención ${status.fiscal_intent_id ?? ''}. Conserva esta operación.`,
            fiscal_retryable: 'La certificación requiere revisión administrativa antes de cualquier reintento.',
            fiscal_rejected: 'Digifact rechazó la factura. El carrito se conserva para corregir los datos.',
            failed: 'El intento anterior falló sin registrar una venta. Puedes revisar y corregir el carrito.',
            unresolved: pendingV2
                ? 'El resultado sigue sin confirmarse. Conserva el carrito y vuelve a consultar el estado de la operación original.'
                : 'No se pudo confirmar el resultado fiscal. Conserva el carrito y no reenvíes la factura.',
            not_found: 'No se encontró una intención fiscal registrada para esta operación.',
        };
        const message = status.status === 'failed' && status.message
            ? status.message : messages[status.status] ?? 'No se pudo determinar el estado fiscal de la operación.';
        if (status.status === 'failed') setError('document_type', message);
        setFelStatusMessage(message);
    }

    async function consultFelStatus(operationKey = idempotencyKey, branchId = felSubmissionBranchId ?? activeBranchId, background = false) {
        const operation = classicFelRef.current;
        if (operation) {
            if (!isCurrentClassicFel(operation) || operation.key !== operationKey || operation.branchId !== branchId
                || operation.checking || acceptingProvisionalReceipt) return;
            const firstCheck = operation.submitting;
            operation.submitting = false;
            operation.checking = true;
            if (firstCheck || !background) setFelStatusMessage('Verificando la factura de la operación original…');
        } else if (checkingFelStatus || !isCurrentFiscalOperation(operationKey, branchId)) return;

        const requestId = ++fiscalStatusRequestRef.current;
        const controller = operation ? new AbortController() : undefined;
        const remaining = operation?.watch?.remaining() ?? 0;
        const timeout = controller ? window.setTimeout(() => controller.abort(), remaining || 2500) : undefined;
        if (!background) setCheckingFelStatus(true);
        try {
            const status = safePosRecoveryStatus(
                await posSaleStatusForKey(operationKey, branchId, controller?.signal),
                Boolean(operation || pendingV2SubmissionKeyRef.current === operationKey),
                pendingJsonCheckoutRef.current,
            );
            if (requestId !== fiscalStatusRequestRef.current) {
                return;
            }

            if (operation) {
                if (isCurrentClassicFel(operation)) {
                    applyClassicFelStatus(operation, status);
                    operation.watch?.observe(status);
                }
            } else {
                applyFiscalStatus(status, operationKey, branchId);
            }
        } catch {
            if (operation && requestId === fiscalStatusRequestRef.current && isCurrentClassicFel(operation)) {
                operation.watch?.stop();
                setFelStatusMessage('Verificación pendiente. No se pudo consultar la factura. Vuelve a consultar su estado.');
            } else if (!operation && requestId === fiscalStatusRequestRef.current && isCurrentFiscalOperation(operationKey, branchId)) {
                setFelStatusMessage(pendingV2SubmissionKeyRef.current === operationKey
                    ? 'No se pudo consultar la operación original. Conserva el carrito y vuelve a comprobar su estado.'
                    : 'No se pudo verificar el estado en este momento. Conserva el carrito y no reenvíes la factura.');
            }
        } finally {
            window.clearTimeout(timeout);
            if (operation) operation.checking = false;
            if (!background && requestId === fiscalStatusRequestRef.current) {
                setCheckingFelStatus(false);
            }
        }
    }

    function finishProvisionalReceipt(receiptUrl: string, operation: ClassicFelOperation | null) {
        if (operation && !releaseClassicFel(operation)) return;
        releaseAcceptedProvisionalOperationForNewSale();
        setProvisionalIntent(null);
        clearPosDraftAndState();
        if (operation) {
            setDraftReady(true);
            setReadySourceKey(incomingSourceKey);
        }
        try {
            if (!window.open(receiptUrl, '_blank')) setPendingPrintUrl(receiptUrl);
        } catch {
            setPendingPrintUrl(receiptUrl);
        }
        showMessage('Constancia provisional de operación generada. La certificación FEL sigue en verificación.');
        toast.warning('Constancia provisional generada. No reenvíes la factura mientras se concilia.', { persistent: true });
    }

    function acceptProvisionalReceipt() {
        const operation = classicFelRef.current;
        if (!provisionalIntent || acceptingProvisionalReceipt || operation?.checking) {
            return;
        }

        setAcceptingProvisionalReceipt(true);
        router.post(route('fiscal-intents.provisional-receipt.accept', provisionalIntent.id), {}, {
            preserveScroll: true,
            onSuccess: (page) => {
                if (operation && !isCurrentClassicFel(operation)) return;
                const flash = page.props.flash as { provisional_receipt_url?: string | null } | undefined;
                const receiptUrl = flash?.provisional_receipt_url;
                if (receiptUrl && receiptUrl === route('fiscal-intents.provisional-receipt', provisionalIntent.id)) {
                    finishProvisionalReceipt(receiptUrl, operation);
                    return;
                }
                // A late certification or a lost flash must be verified by the original key.
                setProvisionalIntent(null);
                void consultFelStatus(operation?.key ?? idempotencyKey, operation?.branchId ?? felSubmissionBranchId ?? activeBranchId);
            },
            onError: (errors) => {
                showError(Object.values(errors)[0] ?? 'No se pudo registrar la constancia provisional.');
                if (operation && isCurrentClassicFel(operation)) {
                    setProvisionalIntent(null);
                    void consultFelStatus(operation.key, operation.branchId);
                }
            },
            onCancel: () => {
                if (operation && isCurrentClassicFel(operation)) {
                    setProvisionalIntent(null);
                    void consultFelStatus(operation.key, operation.branchId);
                }
            },
            onFinish: () => setAcceptingProvisionalReceipt(false),
        });
    }

    function closeQuotationStateAfterSave() {
        clearPosDraftAndState();
        setShowQuotationModal(false);
        setQuotationError('');
        setQuotationNote('');
        setQuotationValidUntil('');
    }

    function requestClearSale() {
        if (classicFelRef.current) return;
        if (reservationFiscalLocked && activeDraftRecoveryStatus?.status !== 'finalized') return;
        if (reservationInvoiceActive || cart.length > 0 || isMeaningfulCustomer(data.customer) || data.note.trim() !== '' || discount) {
            setShowClearSaleModal(true);
            return;
        }

        clearPosDraftAndState();
    }

    async function leaveReservationInvoice() {
        if (!reservationInvoiceContext) return;
        const response = await fetch(route('credits.invoice-selection.cancel'), {
            method: 'DELETE',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...posCsrfHeaders() },
            body: JSON.stringify({ context: reservationInvoiceContext }),
        });
        if (!response.ok) {
            throw new Error('No se pudo salir de la facturación de la reserva. Intenta nuevamente.');
        }
        setRestoredInvoiceContext(null);
        router.reload({ only: ['credit_invoice', 'credit_available', 'reservation_invoice_context'] });
    }

    async function confirmClearSale() {
        if (classicFelRef.current) return;
        try {
            await leaveReservationInvoice();
            setShowClearSaleModal(false);
            clearPosDraftAndState();
        } catch (error) {
            toast.error(error instanceof Error ? error.message : 'No se pudo salir de la facturación de la reserva.');
        }
    }

    function openDiscountModal(inherited = false) {
        setEditingInheritedGeneral(inherited);
        setDiscountForm((inherited ? reservationGeneralDiscount : discount) ?? {
            type: 'fixed',
            value: '',
            reason: '',
        });
        setDiscountFormError('');
        setShowDiscountModal(true);
    }

    function applyDiscount() {
        if (useReservationV2 && (!canApplyDiscount || reservationFiscalLocked)) return;
        if (editingInheritedGeneral && !canEditReservationGeneral) return;
        const nextDiscount = {
            ...discountForm,
            value: limitDecimalPlaces(discountForm.value.trim(), 2),
            reason: discountForm.reason.trim(),
        };
        const error = useReservationV2
            ? (!/^\d+(?:\.\d{1,2})?$/.test(nextDiscount.value) || (!editingInheritedGeneral && Number(nextDiscount.value) <= 0)
                || (nextDiscount.type === 'percent' && Number(nextDiscount.value) >= 100) || !nextDiscount.reason
                ? 'Ingresa un descuento válido y un motivo.' : null)
            : discountError(nextDiscount, discountEligibleSubtotal);

        if (error) {
            setDiscountFormError(error);
            toast.error(error);
            return;
        }

        if (useReservationV2) nextDiscount.value = reservationMoney(nextDiscount.value);
        if (editingInheritedGeneral) {
            renewOperationKeyAfterFailedMutation();
            setReservationGeneralDiscount(nextDiscount);
            setShowDiscountModal(false);
            return;
        }
        if (!useReservationV2 || JSON.stringify(discount) !== JSON.stringify(nextDiscount)) {
            renewOperationKeyAfterFailedMutation();
        }
        setDiscount(nextDiscount);
        setShowDiscountModal(false);
        setDiscountFormError('');
        showMessage('Descuento aplicado.');
    }

    function openLineDiscountModal(lineId: string) {
        const item = cart.find((cartItem) => cartLineId(cartItem) === lineId);

        if (!item) {
            return;
        }

        const inherited = isSnapshotItem(item) ? definitiveFor(item)?.plan?.original?.line_discount : undefined;
        if (isSnapshotItem(item) && inherited === undefined) {
            showError('Espera a que se verifique el descuento de esta línea.');
            return;
        }
        setLineDiscountForm(lineDiscountFormFor(item, inherited));
        setLineDiscountFormError('');
    }

    function applyLineDiscount() {
        if (reservationFiscalLocked || !selectedDiscountLine || !lineDiscountForm || !canApplyDiscount) return;
        const item = selectedDiscountLine;
        if (canEditReservationTerms(item)) {
            const value = lineDiscountForm.amount.trim();
            const reason = lineDiscountForm.reason.trim();
            if (!/^\d+(?:\.\d{1,2})?$/.test(value) || !reason
                || (lineDiscountForm.type === 'percent' && Number(value) > 100)) {
                setLineDiscountFormError('Ingresa un descuento válido y un motivo. Usa cero para eliminar el descuento definitivo.');
                return;
            }
            updateReservationTerms(item, { line_discount: { type: lineDiscountForm.type, value: reservationMoney(value), reason } });
            setLineDiscountForm(null);
            return;
        }
        if (item.credit_line_id != null && (!creditInvoiceContractsVerified || reservationIdentityMismatch || isSnapshotItem(item))) return;
        const amount = roundMoney(Number(lineDiscountForm.amount));
        const reason = lineDiscountForm.reason.trim();

        if (!Number.isFinite(amount) || amount <= 0 || amount >= lineSubtotal(item) || reason === '') {
            setLineDiscountFormError('Ingresa un monto mayor que cero, menor que el subtotal y un motivo.');
            return;
        }

        renewOperationKeyAfterFailedMutation();
        setCart((items) => items.map((cartItem) => cartLineId(cartItem) === cartLineId(item)
            ? {
                ...cartItem,
                line_discount_amount: amount.toFixed(2),
                line_discount_reason: reason,
            }
            : cartItem));
        setLineDiscountForm(null);
        setLineDiscountFormError('');
    }

    function updateReservationTerms(item: CartItem, changes: ReservationCommercialChanges) {
        if (Object.entries(changes).every(([field, value]) =>
            JSON.stringify(item.reservation_commercial?.[field as keyof ReservationCommercialChanges]) === JSON.stringify(value))) return;
        renewOperationKeyAfterFailedMutation();
        setCart((items) => editReservationLine(items, cartLineId(item), changes));
    }

    function restoreReservationTerm(item: CartItem, field: keyof ReservationCommercialChanges) {
        updateReservationTerms(item, { [field]: undefined });
    }

    function clearLineDiscount(lineId: string) {
        if (reservationFiscalLocked) return;
        renewOperationKeyAfterFailedMutation();
        setCart((items) => items.map((item) => cartLineId(item) === lineId
            ? { ...item, line_discount_amount: '', line_discount_reason: '' }
            : item));
    }

    function clearAfterSuccessfulExactEnterAdd() {
        productSearchRequestRef.current += 1;
        setSearch('');
        setProductSearchResults([]);
        setProductSearchTouched(false);
        setProductSearchLoading(false);
        setTimeout(() => {
            searchInputRef.current?.focus();
        }, 0);
    }

    function showMessage(value: string) {
        setMessage(value);
        setErrorMessage('');
    }

    function showError(value: string) {
        setErrorMessage(value);
        setMessage('');
    }

    function clearCustomerTypeErrors() {
        clearErrors(
            'customer.doc_type',
            'customer.doc_number',
            'customer.name',
            'customer.department',
            'customer.municipality',
            'document_type',
        );
        setErrorMessage('');
    }

    function clearSearch() {
        setSearch('');
        focusSearch();
    }

    function normalizeProductIdentifier(value: string | null | undefined) {
        return (value ?? '').trim().replace(/\s+/g, ' ').toLowerCase();
    }

    function exactProductIdentifierMatches(value: string): Product[] {
        const normalized = normalizeProductIdentifier(value);

        if (!normalized) {
            return [];
        }

        return loadedProducts
            .filter((product) =>
                [product.code, product.barcode]
                    .filter(Boolean)
                    .some((identifier) => normalizeProductIdentifier(identifier) === normalized),
            )
            .slice(0, 20);
    }

    function clearSearchAndFeedback() {
        setSearch('');
        setErrorMessage('');
        focusSearch();
    }

    function saveRecentProduct(product: Product) {
        setRecentProductIds((current) => {
            const next = [
                product.id,
                ...current.filter((id) => id !== product.id),
            ].slice(0, 8);

            localStorage.setItem(recentProductsKey, JSON.stringify(next));

            return next;
        });
    }

    function setCustomerField<K extends keyof CustomerForm>(field: K, value: CustomerForm[K]) {
        if (creditReservationCustomerLocked) return;
        renewOperationKeyAfterFailedMutation();
        const invalidatesSelectedCustomer = ['name', 'commercial_name', 'doc_type', 'doc_number', 'consumidor_final', 'country'].includes(field);
        if (invalidatesSelectedCustomer) {
            identityLookupRequestRef.current += 1;
            setNitLookupLoading(false);
        }
        setData('customer', {
            ...data.customer,
            id: invalidatesSelectedCustomer ? null : data.customer.id,
            [field]: value,
        });
        if (invalidatesSelectedCustomer) {
            setCustomerSuggestionsOpen(true);
            setActiveCustomerSuggestion(0);
        }
    }

    function setCustomerLocation(department: string, municipality: string) {
        if (creditReservationCustomerLocked) return;
        renewOperationKeyAfterFailedMutation();
        setData('customer', {
            ...data.customer,
            department,
            municipality,
        });
    }

    function setCustomerDocument(value: string) {
        if (creditReservationCustomerLocked) return;
        renewOperationKeyAfterFailedMutation();
        const docType = data.customer.doc_type === 'CUI' ? 'CUI' : 'NIT';
        const cleanValue = country === 'GT' ? sanitizeGuatemalaIdentity(docType, value) : value.replace(/[\s-]/g, '');

        if (country !== 'GT') {
            identityLookupRequestRef.current += 1;
            setData('customer', {
                ...data.customer,
                doc_number: cleanValue,
                name_locked: false,
                tax_lookup_verified_at: null,
                tax_lookup_verified_doc_number: null,
            });
            setNitLookupMessage('');

            return;
        }

        const normalizedValue = normalizedFiscalNit(cleanValue);
        const currentValue = normalizedFiscalNit(sanitizeGuatemalaIdentity(docType, data.customer.doc_number));
        const verifiedValue = normalizedFiscalNit(data.customer.tax_lookup_verified_doc_number);
        const documentChanged = normalizedValue !== currentValue;
        const keepValidation = !documentChanged
            && hasCurrentVerifiedGuatemalaIdentity(data.customer)
            && normalizedValue !== ''
            && normalizedValue === verifiedValue;

        if (documentChanged) {
            identityLookupRequestRef.current += 1;
            setNitLookupMessage('');
        }

        setData('customer', {
            ...data.customer,
            id: documentChanged ? null : data.customer.id,
            doc_number: cleanValue,
            name: documentChanged ? '' : data.customer.name,
            name_locked: keepValidation ? data.customer.name_locked : false,
            tax_lookup_verified_at: keepValidation ? data.customer.tax_lookup_verified_at : null,
            tax_lookup_verified_doc_number: keepValidation ? data.customer.tax_lookup_verified_doc_number : null,
        });
        if (documentChanged) {
            setCustomerSuggestionsOpen(true);
            setActiveCustomerSuggestion(0);
        }
    }

    function selectCustomer(customer: Customer) {
        if (creditReservationCustomerLocked || reservationFiscalLocked) return;
        renewOperationKeyAfterFailedMutation();
        identityLookupRequestRef.current += 1;
        setNitLookupLoading(false);
        setData('customer', normalizeCustomerValidationState({
            id: customer.id,
            consumidor_final: customer.doc_type === 'CF' || customer.doc_type === 'Consumidor Final',
            doc_type: customer.doc_type ?? (country === 'AR' ? 'DNI' : 'NIT'),
            doc_number: customer.doc_type === 'CF' || customer.doc_type === 'Consumidor Final'
                ? (customer.doc_number || 'CF')
                : (customer.doc_number ?? ''),
            tax_condition: customer.tax_condition ?? (country === 'AR' ? 'Consumidor Final' : ''),
            name: customer.name,
            commercial_name: customer.commercial_name ?? '',
            address: customer.address ?? '',
            address_reference: customer.address_reference ?? '',
            department: customer.department ?? '',
            municipality: customer.municipality ?? '',
            phone: customer.phone ?? '',
            country: customer.country ?? country,
            name_locked: Boolean(customer.name_locked),
            tax_lookup_verified_at: customer.tax_lookup_verified_at ?? null,
            tax_lookup_verified_doc_number: customer.tax_lookup_verified_doc_number ?? null,
        }, country, true));
        setCustomerSearchResults([]);
        setCustomerSuggestionsOpen(false);
        setActiveCustomerSuggestion(0);
        setNitLookupMessage('');
        setCustomerEditing(false);
    }

    function handleCustomerKeyDown(event: KeyboardEvent<HTMLInputElement | HTMLSelectElement>) {
        if (event.key === 'Escape') {
            setCustomerSuggestionsOpen(false);
            return;
        }

        if (customerMatches.length === 0 || !customerSuggestionsOpen) {
            return;
        }

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            setActiveCustomerSuggestion((current) => {
                const direction = event.key === 'ArrowDown' ? 1 : -1;
                return (current + direction + customerMatches.length) % customerMatches.length;
            });
            return;
        }

        if (event.key !== 'Enter') return;

        event.preventDefault();
        selectCustomer(customerMatches[activeCustomerSuggestion] ?? customerMatches[0]);
    }

    function renderCustomerSuggestions() {
        if (creditReservationCustomerLocked || !customerSuggestionsOpen || customerMatches.length === 0) {
            return null;
        }

        return (
            <div role="listbox" className="absolute left-0 z-40 mt-1 max-h-56 w-[min(32rem,calc(100vw-2rem))] overflow-x-hidden overflow-y-auto rounded-xl border border-slate-200 bg-white p-1 shadow-lg">
                {customerMatches.map((customer, index) => (
                    <button
                        key={customer.id}
                        type="button"
                        role="option"
                        aria-selected={index === activeCustomerSuggestion}
                        onMouseDown={(event) => event.preventDefault()}
                        onClick={() => selectCustomer(customer)}
                        className={`block w-full whitespace-normal break-words rounded-lg px-3 py-2 text-left text-sm ${index === activeCustomerSuggestion ? 'bg-orange-50 text-orange-800' : 'text-slate-700 hover:bg-slate-50'}`}
                    >
                        <span className="block whitespace-normal break-words font-semibold">{customer.commercial_name || customer.name}</span>
                        <span className="block whitespace-normal break-words text-xs text-slate-500">{customer.doc_type ?? 'Cliente'}{customer.doc_number ? ` · ${customer.doc_number}` : ''}</span>
                    </button>
                ))}
            </div>
        );
    }

    async function lookupGuatemalaIdentity() {
        if (creditReservationCustomerLocked) return;
        const docType = data.customer.doc_type;
        const docNumber = sanitizeGuatemalaIdentity(docType, data.customer.doc_number);

        if (!docNumber || country !== 'GT' || !['NIT', 'CUI'].includes(docType)) {
            return;
        }

        if (hasCurrentVerifiedGuatemalaIdentity(data.customer)) {
            setNitLookupMessage('La identidad fiscal del cliente ya está verificada.');
            return;
        }
        if (needsSavedIdentity && identityRecoveryStatus !== 'unverified') {
            if (identityRecoveryStatus === 'unavailable') {
                setIdentityRecovery(null);
                setIdentityRecoveryRetry((retry) => retry + 1);
            }
            setNitLookupMessage(identityRecoveryMessage);
            return;
        }

        renewOperationKeyAfterFailedMutation();

        if (docType === 'CUI' && !/^\d{13}$/.test(docNumber)) {
            const message = 'El CUI/DPI debe tener 13 dígitos.';
            setNitLookupMessage(message);
            showError(message);

            return;
        }

        const requestId = identityLookupRequestRef.current + 1;
        identityLookupRequestRef.current = requestId;
        const isCurrent = () => identityLookupRequestRef.current === requestId && identityScopeRef.current === identityScope;
        setData('customer', {
            ...data.customer,
            doc_number: docNumber,
        });
        setNitLookupLoading(true);
        setNitLookupMessage('');

        try {
            const response = await fetch(`${route('customers.gt.identity-lookup')}?doc_type=${encodeURIComponent(docType)}&doc_number=${encodeURIComponent(docNumber)}`);
            const result = await readJsonResponse(response);

            if (!response.ok) {
                const message = result?.errors?.doc_number?.[0] || result?.errors?.doc_type?.[0] || result?.message || `No se pudo consultar el ${docType}.`;
                throw new Error(message);
            }

            if (!isCurrent()) {
                return;
            }

            const resolvedCustomer = normalizeCustomerValidationState({
                ...data.customer,
                consumidor_final: false,
                doc_type: result.doc_type ?? docType,
                doc_number: result.doc_number ?? docNumber,
                id: result.customer?.id ?? data.customer.id,
                name: result.customer?.name || result.name || '',
                commercial_name: data.customer.commercial_name,
                address: result.customer?.address || result.address || data.customer.address,
                address_reference: result.customer?.address_reference || data.customer.address_reference,
                department: result.customer?.department || data.customer.department,
                municipality: result.customer?.municipality || data.customer.municipality,
                phone: result.customer?.phone || result.phone || data.customer.phone,
                country: 'GT',
                name_locked: Boolean(result.customer?.name_locked ?? result.name),
                tax_lookup_verified_at: result.customer?.tax_lookup_verified_at ?? result.tax_lookup_verified_at ?? null,
                tax_lookup_verified_doc_number: result.customer?.tax_lookup_verified_at || result.tax_lookup_verified_at
                    ? normalizedFiscalNit(result.doc_number ?? docNumber)
                    : null,
            }, country, true);
            setData('customer', resolvedCustomer);
            setNitLookupMessage(result.name ? 'Nombre obtenido automáticamente' : `No se encontró nombre para el ${docType}.`);
            setCustomerEditing(false);
        } catch (error) {
            if (!isCurrent()) {
                return;
            }
            const message = error instanceof Error ? error.message : `No se pudo consultar el ${docType}.`;
            setNitLookupMessage(message);
            showError(message);
        } finally {
            if (isCurrent()) {
                setNitLookupLoading(false);
            }
        }
    }

    function buildCartItem(product: Product, quantity = '1'): CartItem {
        const price = priceFromList(product, default_price_type_id, default_price_type_id);

        return {
            cart_line_id: newCartLineId(product.id),
            product,
            quantity,
            unit_price: price.price,
            original_price: price.price,
            price_type_id: price.priceTypeId ?? null,
            price_source: 'price_list',
            manual_price: false,
            price_warning: price.warning,
            credit_line_id: null,
            max_quantity: null,
            credit_reserved_quantity: null,
            credit_receipt_number: null,
            locked_credit_line: false,
        };
    }

    function requestLastCustomerPrice(product: Product, lineId: string) {
        if (!price_settings.remember_last_customer_product_price || !data.customer.id || data.customer.doc_number === 'CF' || data.customer.consumidor_final) {
            return;
        }

        fetch(route('customers.products.last-price', { customer: data.customer.id, product: product.id }), {
            headers: { Accept: 'application/json' },
        })
            .then(async (response) => {
                const text = await response.text();
                const payload = text ? JSON.parse(text) : {};

                if (!response.ok || !payload.price) {
                    return;
                }

                setCart((items) => items.map((item) => (
                    cartLineId(item) === lineId && item.credit_line_id == null
                        && item.product.id === product.id && item.price_source === 'price_list'
                        ? {
                            ...item,
                            unit_price: String(payload.price),
                            price_type_id: payload.price_type_id ?? item.price_type_id,
                            price_source: 'last_customer_price',
                            manual_price: false,
                            price_warning: null,
                        }
                        : item
                )));
            })
            .catch(() => undefined);
    }

    function addProduct(product: Product): boolean {
        if (closingPosSourceRef.current) return false;
        if (reservationFiscalLocked) return false;
        const availableStock = validPhysicalQuantity(product.available_stock ?? product.stock);

        if (!allow_negative_stock && compareQuantity(availableStock, '0') !== 1) {
            showError(`${product.name}: ${t('pos.out_of_stock_for')}`);
            return false;
        }

        const items = cartRef.current;
        const productItems = items.filter((item) => item.product.id === product.id);
        const normalLine = productItems.find((item) => !item.credit_line_id);
        const existing = normalLine ?? null;
        const nextItems = existing
            ? items.map((item) => (
                cartLineId(item) === cartLineId(existing)
                    ? { ...item, quantity: addQuantity(validPhysicalQuantity(item.quantity), '1') ?? item.quantity }
                    : item
            ))
            : [buildCartItem(
                product,
                product.allow_decimal_quantity && compareQuantity(availableStock, '1') === -1 ? availableStock : '1',
            ), ...items];

        if (!allow_negative_stock && compareQuantity(unreservedQuantityForProduct(nextItems, product.id), availableStock) === 1) {
            showError(
                `${product.name}: ${t('pos.stock_insufficient')} ${formatQuantity(availableStock)}.`,
            );
            return false;
        }

        renewOperationKeyAfterFailedMutation();
        cartRef.current = nextItems;
        setCart(nextItems);
        setErrorMessage('');
        saveRecentProduct(product);
        if (!existing) {
            requestLastCustomerPrice(product, cartLineId(nextItems[0]));
        }

        return true;
    }

    function removeProduct(lineId: string) {
        if (reservationFiscalLocked) return;
        if (quantityEditsRef.current[lineId]) setQuantityEdit(lineId, null);
        renewOperationKeyAfterFailedMutation();
        setCart((items) => items.filter((item) => cartLineId(item) !== lineId));
        focusSearch();
    }

    function updateQuantity(lineId: string, quantity: number | string) {
        if (reservationFiscalLocked) return false;
        const items = cartRef.current;
        const target = items.find((item) => cartLineId(item) === lineId);
        if (!target) return false;

        const allowDecimal = Boolean(target.product.allow_decimal_quantity);
        const sanitizedQuantity = sanitizeQuantityInput(quantity, allowDecimal);
        if (sanitizedQuantity === null) {
            const message = allowDecimal ? decimalQuantityMessage : integerQuantityMessage;
            showError(message);
            toast.error(message);
            return false;
        }

        const nextItems = items.map((item) => cartLineId(item) === lineId
            ? { ...item, quantity: sanitizedQuantity } : item);
        const isTransient = sanitizedQuantity === '' || sanitizedQuantity === '0'
            || (allowDecimal && (sanitizedQuantity.endsWith('.') || sanitizedQuantity.endsWith(',')));

        if (!isTransient) {
            if (quantityError(sanitizedQuantity, allowDecimal)) {
                showError(allowDecimal ? decimalQuantityMessage : integerQuantityMessage);
                return false;
            }

            const currentContract = target.credit_line_id && creditInvoiceContractsVerified
                ? creditInvoiceContracts[target.credit_line_id] : null;
            const reservationMaximum = validPhysicalQuantity(currentContract?.quantity.pending ?? target.max_quantity);
            if (target.credit_line_id && compareQuantity(reservationMaximum, '0') === 1 && compareQuantity(sanitizedQuantity, reservationMaximum) === 1) {
                showError(`Esta línea tiene un máximo de ${formatQuantity(reservationMaximum)} unidades pendientes en la reserva. Para vender unidades adicionales, busca y agrega el producto desde el POS.`);
                return false;
            }

            const availableStock = validPhysicalQuantity(target.product.available_stock ?? target.product.stock);
            if (!allow_negative_stock && compareQuantity(unreservedQuantityForProduct(nextItems, target.product.id), availableStock) === 1) {
                showError(`${target.product.name}: ${t('pos.stock_insufficient')} ${formatQuantity(availableStock)}.`);
                return false;
            }

            if ((!useReservationV2 || !lastSubmittedReservationFingerprint.current)
                && canonicalQuantity(target.quantity) !== canonicalQuantity(sanitizedQuantity)) {
                renewOperationKeyAfterFailedMutation();
            }
        } else if (!useReservationV2 && target.quantity !== sanitizedQuantity) {
            renewOperationKeyAfterFailedMutation();
        }

        setErrorMessage('');
        if (target.quantity !== sanitizedQuantity) {
            cartRef.current = nextItems;
            setCart(nextItems);
        }
        return true;
    }

    function setQuantityEdit(lineId: string, edit: (typeof quantityEdits)[string] | null) {
        const next = { ...quantityEditsRef.current };
        if (edit) {
            next[lineId] = edit;
        } else {
            delete next[lineId];
        }
        quantityEditsRef.current = next;
        setQuantityEdits(next);
    }

    function confirmQuantityEdit(lineId: string, reportError = false) {
        const edit = quantityEditsRef.current[lineId];
        if (!edit) return true;

        const quantity = confirmPosDecimalQuantity(edit.text);
        if (quantity === null) {
            setQuantityEdit(lineId, { ...edit, error: decimalQuantityMessage });
            if (reportError) showError(decimalQuantityMessage);
            return false;
        }
        if (!updateQuantity(lineId, quantity)) return false;

        setQuantityEdit(lineId, null);
        return true;
    }

    function changeLinePriceType(lineId: string, priceTypeId: number) {
        if (reservationFiscalLocked) return;
        renewOperationKeyAfterFailedMutation();
        setCart((items) => items.map((item) => {
            if (cartLineId(item) !== lineId) {
                return item;
            }

            const price = priceFromList(item.product, priceTypeId, default_price_type_id);

            return {
                ...item,
                unit_price: price.price,
                original_price: item.credit_line_id == null ? price.price : item.original_price,
                price_type_id: price.priceTypeId ?? priceTypeId,
                price_source: 'price_list',
                manual_price: false,
                price_warning: price.warning,
            };
        }));
    }

    function enableManualPrice(lineId: string) {
        renewOperationKeyAfterFailedMutation();
        setCart((items) => items.map((item) => (
            cartLineId(item) === lineId
                ? { ...item, price_source: 'manual', manual_price: true, price_warning: null }
                : item
        )));
    }

    function openManualPriceModal(lineId: string) {
        const item = cart.find((cartItem) => cartLineId(cartItem) === lineId);

        if (!item) {
            return;
        }

        setManualPriceDraft({
            cartLineId: lineId,
            unitPrice: item.reservation_commercial?.unit_price ?? item.unit_price,
            percentage: '',
        });
        setManualPriceProductId(lineId);
    }

    function closeManualPriceModal() {
        setManualPriceProductId(null);
        setManualPriceDraft(null);
    }

    function resetLinePrice(lineId: string) {
        if (reservationFiscalLocked) return;
        renewOperationKeyAfterFailedMutation();
        setCart((items) => items.map((item) => {
            if (cartLineId(item) !== lineId) {
                return item;
            }

            if (item.credit_line_id != null) {
                return { ...item, unit_price: item.original_price, price_type_id: null,
                    price_source: 'credit_reservation', manual_price: false, price_warning: null };
            }
            const price = priceFromList(item.product, item.price_type_id, default_price_type_id);

            return {
                ...item,
                unit_price: price.price,
                original_price: price.price,
                price_type_id: price.priceTypeId ?? item.price_type_id,
                price_source: 'price_list',
                manual_price: false,
                price_warning: price.warning,
            };
        }));
    }

    function applyManualPriceDraft() {
        if (!manualPriceDraft || reservationFiscalLocked) {
            return;
        }

        const lineId = manualPriceDraft.cartLineId;
        const item = cart.find((line) => cartLineId(line) === lineId);
        if (item && isSnapshotItem(item)) {
            const unit_price = manualPriceDraft.unitPrice.trim();
            if (!canUseManualPrice || !canEditReservationTerms(item) || !/^\d+(?:\.\d{1,2})?$/.test(unit_price) || Number(unit_price) <= 0) return;
            updateReservationTerms(item, { unit_price: reservationMoney(unit_price) });
            closeManualPriceModal();
            return;
        }

        renewOperationKeyAfterFailedMutation();
        setCart((items) => items.map((item) => (
            cartLineId(item) === lineId
                ? { ...item, unit_price: manualPriceDraft.unitPrice, price_source: 'manual', manual_price: true, price_warning: null }
                : item
        )));
        closeManualPriceModal();
    }

    function updateManualPrice(lineId: string, value: string) {
        if (reservationFiscalLocked) return;
        const normalizedPrice = limitDecimalPlaces(value);

        renewOperationKeyAfterFailedMutation();
        setCart((items) => items.map((item) => (
            cartLineId(item) === lineId
                ? { ...item, unit_price: normalizedPrice, price_source: 'manual', manual_price: true, price_warning: null }
                : item
        )));
    }

    function applyManualPercentage(lineId: string, percent: number) {
        renewOperationKeyAfterFailedMutation();
        setCart((items) => items.map((item) => {
            if (cartLineId(item) !== lineId) {
                return item;
            }

            const result = priceFromManualPercentage(item, percent, manualPricePolicy);

            if (result.error || result.price === null) {
                const message = result.error || 'Este precio no está permitido.';
                showError(message);
                toast.error(message);

                return item;
            }

            return {
                ...item,
                unit_price: result.price.toFixed(2),
                price_source: 'manual',
                manual_price: true,
                price_warning: null,
            };
        }));
    }

    function previewManualPercentage(item: CartItem, percent: number) {
        const result = priceFromManualPercentage(item, percent, manualPricePolicy);

        if (result.error || result.price === null) {
            const message = result.error || 'Este precio no está permitido.';
            showError(message);
            toast.error(message);
            return;
        }

        setManualPriceDraft({
            cartLineId: cartLineId(item),
            unitPrice: result.price.toFixed(2),
            percentage: String(percent),
        });
    }

    function changeQuantity(lineId: string, difference: number) {
        if (!confirmQuantityEdit(lineId)) return;
        const item = cartRef.current.find((cartItem) => cartLineId(cartItem) === lineId);

        if (!item) {
            return;
        }

        const allowDecimal = Boolean(item.product.allow_decimal_quantity);
        const step = allowDecimal ? '0.0001' : '1';
        const currentQuantity = canonicalQuantityForProduct(item.quantity, allowDecimal);

        if (currentQuantity === null) {
            showError(allowDecimal ? decimalQuantityMessage : integerQuantityMessage);
            return;
        }

        const nextQuantity = difference > 0
            ? addQuantity(currentQuantity, step)
            : subtractQuantity(currentQuantity, step);
        updateQuantity(lineId, !nextQuantity || compareQuantity(nextQuantity, step) === -1 ? step : nextQuantity);
    }

    function cancelSale(force = false) {
        if (classicFelRef.current) return;
        if (reservationFiscalLocked && activeDraftRecoveryStatus?.status !== 'finalized') return;
        if (cart.length > 0 && !force && !window.confirm(t('pos.cancel_current_sale'))) {
            focusSearch();
            return;
        }

        clearPosDraftAndState();
    }

    async function recheckPreviousSaleForDiscard() {
        if (!restoreDraft || savingPreviousSale || recheckingPreviousSale) return;

        const branchId = normalizedDraftBranchId(restoreDraft);
        if (!hasVerifiableDraftOperation(restoreDraft) || branchId === null) {
            setUnsafePreviousSale(true);
            setPreviousSaleVerificationMessage('Este borrador no tiene una clave y sucursal verificables. No se puede autorizar el descarte automáticamente.');
            return;
        }

        // Invalidate any previous in-flight recovery check, but leave the draft untouched.
        const requestId = ++draftRecoveryRequestRef.current;
        setRecheckingPreviousSale(true);
        setUnsafePreviousSale(true);
        setPreviousSaleVerificationMessage('Consultando si esta operación llegó a registrarse en el servidor...');
        let timeoutId: number | null = null;
        try {
            const status = await Promise.race([
                posSaleStatusForDraft(restoreDraft, branchId),
                new Promise<PosDraftRecoveryStatus>((_, reject) => {
                    timeoutId = window.setTimeout(() => reject(new Error('La consulta excedió el tiempo de espera.')), 8000);
                }),
            ]);
            if (requestId !== draftRecoveryRequestRef.current) return;

            if (hasPendingPosSubmission(restoreDraft) && status.status === 'finalized' && !incomingSourceKey) {
                clearPosDraftAndState();
                setRestoreDraft(null);
                setDraftReady(true);
                setRecoveredCompletedSale(status);
                return;
            }
            if (['not_found', 'failed', 'fiscal_rejected'].includes(status.status)) {
                if (hasPendingPosSubmission(restoreDraft)) {
                    setRestoreDraft({ ...restoreDraft, pending_v2_submission: false, pending_json_checkout: false, failed_submission: true });
                }
                setUnsafePreviousSale(false);
                setPreviousSaleVerificationMessage(
                    status.status === 'not_found'
                        ? 'Verificado: no hay ninguna operación registrada con esta clave. Puedes descartar este borrador sin afectar ventas ni FEL.'
                        : 'Verificado: no existe una operación pendiente de finalizar para esta clave. Puedes descartar el borrador.',
                );
            } else {
                setUnsafePreviousSale(true);
                setPreviousSaleVerificationMessage(
                    status.status === 'finalized'
                        ? 'El servidor confirma que esta venta ya fue registrada. No vuelvas a enviarla.'
                        : 'El servidor informa el estado "' + status.status + '". No se permite descartar mientras no esté resuelto.',
                );
            }
        } catch (error) {
            if (requestId !== draftRecoveryRequestRef.current) return;
            setUnsafePreviousSale(true);
            setPreviousSaleVerificationMessage(
                (error instanceof Error ? error.message : 'No se pudo verificar la operación.')
                + ' Conserva o guarda el borrador y vuelve a comprobar.',
            );
        } finally {
            if (timeoutId !== null) window.clearTimeout(timeoutId);
            if (requestId === draftRecoveryRequestRef.current) setRecheckingPreviousSale(false);
        }
    }

    useEffect(() => {
        if (!incomingSourceKey || !restoreDraft) {
            automaticPreviousSaleVerificationRef.current = null;
            return;
        }
        if (!unsafePreviousSale || recheckingPreviousSale) {
            return;
        }

        const verificationIdentity = [
            draftKey,
            incomingSourceKey,
            restoreDraft.idempotency_key ?? '',
            normalizedDraftBranchId(restoreDraft) ?? '',
        ].join('|');

        if (automaticPreviousSaleVerificationRef.current === verificationIdentity) {
            return;
        }
        automaticPreviousSaleVerificationRef.current = verificationIdentity;
        // Same safe verification as the manual retry; never discard by itself.
        void recheckPreviousSaleForDiscard();
    }, [draftKey, incomingSourceKey, restoreDraft, unsafePreviousSale, recheckingPreviousSale]);

    function discardPreviousSaleAndContinue() {
        if (!restoreDraft || !incomingSourceKey || savingPreviousSale) {
            return;
        }

        if (unsafePreviousSale) {
            const error = 'No es seguro descartar esta venta: su estado anterior no se pudo verificar. Guárdala como borrador para continuar.';
            showError(error);
            toast.warning(error);
            return;
        }

        draftRecoveryRequestRef.current += 1;
        clearDraft(draftKey);
        preservedUnverifiableDraftKeyRef.current = null;
        latestDraftRef.current = null;
        clearFiscalRecoveryState();
        setRestoreDraft(null);
        setReadySourceKey(incomingSourceKey);
        setDraftReady(true);
    }

    async function savePreviousSaleAndContinue() {
        if (!restoreDraft || !incomingSourceKey || savingPreviousSale) {
            return;
        }

        if (!hasVerifiableDraftOperation(restoreDraft)) {
            const error = 'Este trabajo no tiene una identificación verificable; no puede guardarse como borrador recuperable.';
            showError(error);
            toast.error(error);
            return;
        }

        setSavingPreviousSale(true);
        try {
            await saveOperationDraft({
                type: 'pos_sale',
                title: restoreDraft.customer?.name?.trim() || `Venta pendiente ${new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}`,
                branch_id: activeBranchId,
                customer_id: restoreDraft.customer?.id ?? null,
                payload: restoreDraft,
                payload_version: 1,
            });
            // Do not delete the local copy until the server has confirmed persistence.
            draftRecoveryRequestRef.current += 1;
            clearDraft(draftKey);
            preservedUnverifiableDraftKeyRef.current = null;
            latestDraftRef.current = null;
            clearFiscalRecoveryState();
            setRestoreDraft(null);
            setReadySourceKey(incomingSourceKey);
            setDraftReady(true);
            setHasHeldSale(true);
            toast.success('Trabajo anterior guardado. Ahora puedes continuar con la operación seleccionada.');
        } catch (error) {
            const message = error instanceof Error ? error.message : 'No se pudo guardar el trabajo anterior.';
            showError(message);
            toast.error(message);
        } finally {
            setSavingPreviousSale(false);
        }
    }

    async function holdSale() {
        if (reservationFiscalLocked) return;
        if (!validateCartQuantities('holdSale')) {
            return;
        }

        const draft = buildDraft();

        if (!isMeaningfulPosDraft(draft)) {
            showError('No hay datos para guardar como borrador.');
            toast.info('No hay datos para guardar como borrador.');
            return;
        }

        setDraftSaving(true);

        try {
            await saveOperationDraft({
                type: 'pos_sale',
                title: data.customer?.name?.trim() || `Venta pausada ${new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}`,
                branch_id: activeBranchId,
                customer_id: data.customer?.id ?? null,
                payload: draft,
                payload_version: 1,
            });
            clearPosDraftAndState();
            setHasHeldSale(true);
            await leaveReservationInvoice();
            showMessage(t('pos.sale_held'));
            toast.success('Borrador guardado.');
        } catch (error) {
            const errorMessage = error instanceof Error ? error.message : 'No se pudo guardar el borrador.';
            showError(errorMessage);
            toast.error(errorMessage);
        } finally {
            setDraftSaving(false);
        }
    }

    async function recoverSale() {
        setDraftListLoading(true);
        setSavedDraftsOpen(true);

        try {
            const payload = await listOperationDrafts<PosDraft>('pos_sale', { branchId: activeBranchId });
            setSavedDrafts(payload.drafts);
            setHasHeldSale(payload.drafts.length > 0);
        } catch (error) {
            const errorMessage = error instanceof Error ? error.message : 'No se pudieron cargar los borradores.';
            showError(errorMessage);
            toast.error(errorMessage);
        } finally {
            setDraftListLoading(false);
        }
    }

    async function restoreSavedSaleDraft(draft: OperationDraftRecord<PosDraft>) {
        if (reservationFiscalLocked && activeDraftRecoveryStatus?.status !== 'finalized') return;
        if (draft.payload_version !== 1) {
            showError('Este borrador fue creado con una versión anterior y no se puede recuperar automáticamente.');
            toast.error('Este borrador fue creado con una versión anterior y no se puede recuperar automáticamente.');
            return;
        }

        if (isMeaningfulPosDraft(buildDraft()) && !window.confirm('Hay datos sin guardar en la pantalla actual. Si recuperas este borrador, se reemplazarán. ¿Deseas continuar?')) {
            return;
        }

        const draftBranchId = normalizedDraftBranchId(draft.payload);
        if (!hasVerifiableDraftOperation(draft.payload) || draftBranchId === null) {
            const message = 'No se puede verificar con seguridad este borrador porque le falta la identificación de la operación. No se restauró.';
            showError(message);
            toast.error(message);
            return;
        }

        // The selected draft replaces the current operation only after its status is known.
        // Ignore late status responses from the operation currently on screen meanwhile.
        fiscalStatusRequestRef.current += 1;
        const recoveryRequestId = ++draftRecoveryRequestRef.current;
        let fiscalStatus: PosDraftRecoveryStatus;

        try {
            fiscalStatus = await posSaleStatusForDraft(draft.payload, draftBranchId);
        } catch {
            fiscalStatus = { status: 'verification_unavailable' };
        }

        if (recoveryRequestId !== draftRecoveryRequestRef.current) {
            return;
        }

        if (fiscalStatus.status === 'finalized') {
            if (hasPendingPosSubmission(draft.payload)) setRecoveredCompletedSale(fiscalStatus);
            const message = 'Este borrador ya fue registrado y no se restauró para evitar una duplicación.';
            showMessage(message);
            toast.info(message);
            return;
        }

        const missingProductIds = (draft.payload.cart ?? [])
            .map((item) => item.product_id)
            .filter((productId) => !productsByIdRef.current.has(productId));
        const restoreProductMap = new Map(productsByIdRef.current);
        let productRecoveryFailed = false;

        if (missingProductIds.length > 0) {
            try {
                const payload = await fetchPosProducts({ ids: missingProductIds, limit: 50 });
                [
                    ...(payload.products ?? []),
                    ...(payload.exact_barcode_matches ?? []),
                    ...(payload.exact_code_matches ?? []),
                ].forEach((product) => restoreProductMap.set(product.id, product));
            } catch {
                productRecoveryFailed = true;
            }
        }

        if (recoveryRequestId !== draftRecoveryRequestRef.current) {
            return;
        }

        const unresolvedProductIds = missingProductIds.filter((productId) => !restoreProductMap.has(productId));

        if (productRecoveryFailed || unresolvedProductIds.length > 0) {
            const errorMessage = productRecoveryFailed
                ? 'No se pudieron recuperar todos los productos del borrador. Inténtalo nuevamente.'
                : 'Algunos productos del borrador ya no están disponibles para recuperarse.';
            showError(errorMessage);
            toast.error(errorMessage);
            return;
        }

        const prepared = preparePosDraftRestore(draft.payload, restoreProductMap);

        if (prepared.issues.length > 0 || prepared.cart.length !== (draft.payload.cart ?? []).length) {
            const errorMessage = prepared.issues[0] ?? 'No se pudo recuperar el borrador completo.';
            showError(errorMessage);
            toast.error(errorMessage);
            return;
        }

        clearFiscalRecoveryState();
        const resolvedFailure = ['failed', 'fiscal_rejected'].includes(fiscalStatus.status);
        const restored = await applyPosDraftRestore(hasPendingPosSubmission(draft.payload) && resolvedFailure
            ? { ...draft.payload, pending_v2_submission: false, pending_json_checkout: false, failed_submission: true }
            : draft.payload, prepared);
        if (!restored) return;
        if (!['not_found', 'fiscal_rejected'].includes(fiscalStatus.status)) {
            rememberFiscalStatus(fiscalStatus, draft.payload.idempotency_key ?? '', draftBranchId);
        }
        setActiveOperationDraftId(draft.id);
        setSavedDraftsOpen(false);
        setSearch('');
        const recoveredMessage = `Borrador recuperado: ${prepared.cart.length} productos.`;
        showMessage(recoveredMessage);
        toast.success(recoveredMessage);
        focusSearch();
    }

    async function discardSavedSaleDraft(draft: OperationDraftRecord<PosDraft>) {
        if (classicFelRef.current) return;
        if (!window.confirm('¿Descartar este borrador?')) {
            return;
        }

        try {
            if (hasPendingPosSubmission(draft.payload)) {
                const status = await posSaleStatusForDraft(draft.payload);
                if (!['failed', 'fiscal_rejected', 'finalized'].includes(status.status)) {
                    toast.warning('Conserva este borrador hasta que se confirme el resultado de la operación original.');
                    return;
                }
            }
            await discardOperationDraft(draft.id);
            setSavedDrafts((current) => current.filter((item) => item.id !== draft.id));
            setHasHeldSale(savedDrafts.length > 1);
            if (activeOperationDraftId === draft.id) {
                setActiveOperationDraftId(null);
            }
            toast.success('Borrador descartado.');
        } catch (error) {
            toast.error(error instanceof Error ? error.message : 'No se pudo descartar el borrador.');
        }
    }

    function handleHoldShortcut() {
        if (cart.length > 0) {
            void holdSale();
            return;
        }

        void recoverSale();
    }

    async function handleSearchKeyDown(event: KeyboardEvent<HTMLInputElement>) {
        if (event.key !== 'Enter') {
            return;
        }

        event.preventDefault();

        const value = search.trim();
        let results = productSearchResults;
        let exactBarcodeMatches: Product[] = [];
        let exactCodeMatches: Product[] = [];

        if (value !== '') {
            try {
                setProductSearchLoading(true);
                const payload = await fetchPosProducts({ q: value, categoryId: selectedCategoryId, limit: 30 });
                results = payload.products ?? [];
                exactBarcodeMatches = payload.exact_barcode_matches ?? [];
                exactCodeMatches = payload.exact_code_matches ?? [];
                setProductSearchResults(results);
                setProductSearchTouched(true);
            } catch {
                results = [];
            } finally {
                setProductSearchLoading(false);
            }
        }

        const exactMatches = exactBarcodeMatches.length > 0 ? exactBarcodeMatches : exactCodeMatches;

        if (exactMatches.length > 1) {
            setDuplicateProductChoices(exactMatches);
            setDuplicateProductSearchTerm(search.trim());
            setDuplicateProductSelectionMode('exact-enter');
            showMessage('Hay varios productos con este código. Selecciona cuál deseas vender.');
            return;
        }

        const product = exactMatches[0];

        if (!product) {
            if (value !== '') {
                showMessage(results.length > 0 ? 'Selecciona un producto de los resultados.' : '');
            }
            return;
        }

        const added = addProduct(product);

        if (added) {
            clearAfterSuccessfulExactEnterAdd();
        }
    }

    function handleProductResultClick(product: Product) {
        addProduct(product);
    }

    function changeProductViewMode(mode: ProductViewMode) {
        setProductViewMode(mode);

        try {
            localStorage.setItem(productViewModeKey, mode);
        } catch {
            // Keep the in-memory preference when browser storage is unavailable.
        }
    }

    function selectDuplicateProduct(product: Product) {
        const added = addProduct(product);

        if (added) {
            setDuplicateProductChoices([]);
            setDuplicateProductSearchTerm('');
            setDuplicateProductSelectionMode('normal');

            if (duplicateProductSelectionMode === 'exact-enter') {
                clearAfterSuccessfulExactEnterAdd();
            }
        }
    }

    function openCheckout(event?: FormEvent) {
        event?.preventDefault();

        if (cart.length === 0 || processing || creditProcessing || frozenCheckoutPending) {
            focusSearch();
            return;
        }

        if (requiresCreditInvoiceContractVerification || snapshotCommercialUnavailable) {
            const message = 'Espera a que se verifiquen las cantidades y los importes de las reservas antes de cobrar.';
            showError(message);
            toast.warning(message);
            return;
        }

        if (!validateCartQuantities('checkout')) {
            return;
        }

        if (!validateCartPrices()) {
            return;
        }

        if (!validateDiscount()) {
            return;
        }

        if (!hasOpenCashRegister && !credit_available && !credit_sales_available) {
            showError('No hay caja abierta. Abre caja para registrar ventas.');
            toast.error('No hay caja abierta. Abre caja para registrar ventas.');
            return;
        }

        if (noAvailableDocumentTypes) {
            const error = 'No hay ningún tipo de documento habilitado para esta empresa.';
            showError(error);
            toast.error(error);
            return;
        }

        if (!useReservationV2) {
            setSplitPayment(false);
            setPayments([paymentLine(mainPaymentMethod, total.toFixed(2))]);
        }
        if (reservationPreview && lastSubmittedReservationFingerprint.current
            && lastSubmittedReservationFingerprint.current !== reservationPreview.fingerprint) {
            renewOperationKeyAfterFailedMutation();
        }
        setCheckoutFingerprint(reservationPreview?.fingerprint ?? null);
        setShowCheckoutModal(true);
    }

    function openQuotation() {
        if (validateCartQuantities('openQuotation')) setShowQuotationModal(true);
    }

    function saveQuotation() {
        if (cart.length === 0 || !quotationValidUntil || quotationSaving || !validateCartQuantities('saveQuotation') || !validateCartPrices() || !validateLineDiscounts() || !validateDiscount()) return;
        setQuotationError('');
        setQuotationSaving(true);
        const payload = {
            branch_id: activeBranchId,
            ...(quotation_edit_source ? {} : { draft_id: activeOperationDraftId }),
            customer: data.customer,
            items: cart.map((item) => ({
                quotation_item_id: item.quotation_item_id ?? null,
                product_id: item.product.id,
                quantity: normalizedQuantityForSubmission(item.quantity),
                price_type_id: item.price_type_id,
                unit_price: Number(item.unit_price),
                line_discount_amount: lineDiscountAmount(item),
                line_discount_reason: item.line_discount_reason?.trim() || null,
                price_source: item.price_source,
                manual_price: item.manual_price,
            })),
            discount,
            valid_until: quotationValidUntil,
            note: quotationNote,
        };
        const options = {
            preserveScroll: true,
            onSuccess: quotation_edit_source ? undefined : closeQuotationStateAfterSave,
            onError: (errors: Errors) => setQuotationError(Object.values(errors)[0] ?? 'No se pudo guardar la cotización.'),
            onFinish: () => setQuotationSaving(false),
        };

        if (quotation_edit_source) {
            router.patch(route('quotations.update', quotation_edit_source.id), payload, options);
        } else {
            router.post(route('quotations.store'), payload, options);
        }
    }

    function submitSale() {
        const submittedAt = performance.now();
        if (classicFelRef.current || checkoutOperationKeyRef.current !== idempotencyKey || checkoutScopeRef.current !== checkoutScope) return;
        if (cart.length === 0 || processing || creditProcessing || saleSubmitLockedRef.current || closingPosSourceRef.current) {
            return;
        }

        if (frozenCheckoutPending || pendingJsonCheckoutRef.current || pendingV2SubmissionKeyRef.current === idempotencyKey) return;
        try {
            if (localStorage.getItem(checkoutStorageKey) !== null) {
                setFrozenCheckoutPending(true);
                return;
            }
        } catch {
            if (json_checkout) {
                showError('No se pudo acceder al almacenamiento de recuperación del POS.');
                return;
            }
        }

        if (fiscalDraftRecoveryBlocked || draftVerificationUnavailable) {
            const message = draftVerificationUnavailable
                ? 'No se pudo verificar el estado de este borrador. No confirmes una nueva venta hasta comprobar la operación anterior.'
                : 'No se puede confirmar esta venta mientras la operación anterior requiere verificación.';
            showError(message);
            toast.warning(message, { persistent: true });
            return;
        }

        if (requiresCreditInvoiceContractVerification) {
            const message = creditInvoiceContractStatus === 'loading'
                ? 'Estamos verificando el detalle monetario de la reserva. Espera antes de finalizar.'
                : creditInvoiceContractError || 'No se pudo verificar el detalle monetario de la reserva. Intenta nuevamente antes de finalizar.';
            showError(message);
            toast.warning(message);
            return;
        }

        if (snapshotCommercialUnavailable || checkoutNeedsReview) {
            const message = reservationPreviewError ?? 'Revisa la vista previa comercial actualizada antes de confirmar.';
            showError(message);
            toast.warning(message);
            return;
        }

        if (!validateCartQuantities('submitSale')) {
            return;
        }

        if (!validateDecimalOperationScope()) {
            return;
        }

        if (!validateDiscount()) {
            return;
        }

        if (!validateLineDiscounts()) {
            return;
        }

        if (effectiveCheckoutType === 'credit') {
            if (!canGenerateCreditReservation) {
                toast.warning('Sal de la facturación de la reserva antes de generar otra.');
                return;
            }
            const docType = data.customer.doc_type.trim().toUpperCase();
            const docNumber = data.customer.doc_number.trim().toUpperCase();
            const normalizedCui = docNumber.replace(/[\s\-/]+/g, '');

            const isFinalConsumer = data.customer.consumidor_final || docType === 'CF' || docNumber === 'CF';
            const normalizedCustomerName = data.customer.name.trim().replace(/\s+/g, ' ').toLocaleLowerCase();

            if (isFinalConsumer && (normalizedCustomerName === '' || normalizedCustomerName === 'consumidor final')) {
                const message = 'Para reservar crédito debes seleccionar o registrar un cliente identificable; Consumidor Final no está permitido.';
                showError(message);
                toast.error(message);
                return;
            }

            const hasValidCreditIdentity = docType === 'CUI'
                ? /^\d{13}$/.test(normalizedCui)
                : docType === 'NIT' && docNumber !== '';

            if (!isFinalConsumer && !hasValidCreditIdentity) {
                const message = docType === 'CUI'
                    ? 'Para crédito debes ingresar un CUI/DPI válido de 13 dígitos.'
                    : 'Para crédito debes ingresar un NIT válido.';
                showError(message);
                toast.error(message);
                return;
            }

            if (!isFinalConsumer && needsSavedIdentity && identityRecoveryStatus !== 'unverified') {
                if (identityRecoveryStatus === 'unavailable') {
                    setIdentityRecovery(null);
                    setIdentityRecoveryRetry((retry) => retry + 1);
                }
                showError(identityRecoveryMessage);
                return;
            }

            if (!isFinalConsumer && (!hasCurrentVerifiedGuatemalaIdentity(data.customer) || data.customer.name.trim() === '')) {
                const documentLabel = docType === 'CUI' ? 'CUI/DPI' : 'NIT';
                const message = data.customer.name.trim() === ''
                    ? 'La reserva de crédito requiere el nombre del cliente validado.'
                    : `Valida el ${documentLabel} antes de registrar la reserva de crédito.`;
                showError(message);
                toast.error(message);
                return;
            }

            saleSubmitLockedRef.current = true;
            beginOperationSubmit();
            setCreditProcessing(true);
            router.post(route('credits.receipts.store'), {
                idempotency_key: idempotencyKey,
                note: data.note,
                branch_id: activeBranchId,
                draft_id: activeOperationDraftId,
                customer: fiscalCustomerPayload(data.customer),
                items: cart.map((item) => ({
                    product_id: item.product.id,
                    quantity: normalizedQuantityForSubmission(item.quantity),
                    unit_price: Number(item.unit_price),
                    line_discount_amount: lineDiscountAmount(item),
                    line_discount_reason: item.line_discount_reason?.trim() || null,
                })),
                discount: discount ? {
                    type: discount.type,
                    value: Number(discount.value),
                    reason: discount.reason.trim() || null,
                } : null,
            }, {
                preserveScroll: true,
                onSuccess: (page) => {
                    latestSubmitSucceededRef.current = true;
                    const flash = page.props.flash as {
                        credit_print_url?: string | null;
                    } | undefined;
                    const successMessage = 'Crédito registrado correctamente.';

                    resetQuantityEdits();
                    setCart([]);
                    setSearch('');
                    setErrorMessage('');
                    setShowCheckoutModal(false);
                    setSplitPayment(false);
                    setDiscount(null);
                    setCashReceived('');
                    resetPaymentsForNewSale();
                    setActiveOperationDraftId(null);
                    clearFiscalRecoveryState();
                    setIdempotencyKey(makeOperationKey());
                    setFailedSubmission(false);
                    clearCurrentPosDraft();
                    reset();
                    setData('branch_id', activeBranchId);
                    setData('customer', defaultCustomer);
                    setCustomerEditing(false);
                    focusSearch();

                    if (flash?.credit_print_url) {
                        window.open(flash.credit_print_url, '_blank');
                    }

                    showMessage(successMessage);
                    toast.success(successMessage, { persistent: true });
                },
                onError: (errors) => {
                    handleOperationSubmitError(errors as Record<string, string>, 'No se pudo registrar el crédito.');
                },
                onFinish: () => {
                    finalizeOperationSubmit();
                    saleSubmitLockedRef.current = false;
                    setCreditProcessing(false);
                },
            });
            return;
        }

        if (paymentCondition === 'credit') {
            const docType = data.customer.doc_type.trim().toUpperCase();
            const docNumber = data.customer.doc_number.trim().toUpperCase();
            const isGenericFinalConsumer = data.customer.consumidor_final
                && docType === 'CF'
                && docNumber === 'CF'
                && data.customer.name.trim().toLocaleLowerCase() === 'consumidor final'
                && data.customer.commercial_name.trim() === '';

            if (isGenericFinalConsumer) {
                const message = 'Para una venta al crédito debes identificar un cliente distinto de Consumidor Final.';
                showError(message);
                toast.error(message);
                return;
            }
        }

        if (paymentCondition === 'paid' && !hasOpenCashRegister) {
            showError('No hay caja abierta. Abre caja para registrar ventas.');
            toast.error('No hay caja abierta. Abre caja para registrar ventas.');
            return;
        }

        if (paymentCondition === 'paid' && !paymentIsBalanced) {
            toast.warning('El total pagado debe coincidir con el total de la venta.');
            return;
        }

        if (paymentCondition === 'paid' && cashPaymentAmount > 0 && cashReceived.trim() !== '' && !cashReceivedIsValid) {
            const message = 'El efectivo recibido no cubre el monto en efectivo.';
            showError(message);
            toast.error(message);
            return;
        }

        if (invoiceIdentityBlocksCheckout) {
            showError(invoiceIdentityVerificationMessage);
            toast.error(invoiceIdentityVerificationMessage);
            return;
        }

        const finalPayments = splitPayment
            ? payments
            : [{
                ...(payments[0]?.method === mainPaymentMethod
                    ? payments[0]
                    : paymentLine(mainPaymentMethod, total.toFixed(2))),
                method: mainPaymentMethod,
                amount: total.toFixed(2),
            }];

        if (classicFelStorageError && effectiveDocumentType === 'invoice') {
            showError('Revisa el registro FEL que no se pudo leer antes de emitir otra factura.');
            return;
        }
        if (hasParkedFelConflict(buildDraft())) return;
        const submittedBranchId = activeBranchId;
        const inertiaInvoice = !json_checkout && effectiveDocumentType === 'invoice';
        const operation = inertiaInvoice ? startClassicFel() : null;
        if (inertiaInvoice && !operation) return;
        let verificationStarted = false;
        const verifyOperationOutcome = () => {
            if (operation) {
                if (!isCurrentClassicFel(operation) || verificationStarted) return;
                verificationStarted = true;
                operation.watch?.verify();
                return;
            }
            if (useReservationV2 || json_checkout) {
                rememberFiscalStatus({ status: 'verification_unavailable' }, idempotencyKey, submittedBranchId);
                void consultFelStatus(idempotencyKey, submittedBranchId);
            }
        };
        const posTrace = diagnostics.pos_trace_enabled
            ? { id: makeOperationKey(), startedAt: performance.now() }
            : null;
        // The signed print URL echoes this request's trace even when timing collection is disabled.
        const printTraceId = operation ? posTrace?.id ?? window.crypto?.randomUUID?.() : undefined;
        const tracePosSale = posTrace ? createPosTraceBuffer(route('sales.trace.timing'), posTrace) : () => undefined;
        tracePosSale('submit_clicked');
        const autoRegisteredCreditCustomer = paymentCondition === 'credit'
            && !data.customer.id
            && data.customer.consumidor_final
            && data.customer.doc_type.trim().toUpperCase() === 'CF'
            && data.customer.doc_number.trim().toUpperCase() === 'CF'
            && data.customer.name.trim().toLocaleLowerCase() !== 'consumidor final';

        if (effectiveDocumentType === 'invoice' || json_checkout) {
            setFelSubmissionBranchId(submittedBranchId);
        }
        if (effectiveDocumentType === 'invoice') {
            showMessage('Certificando factura FEL...');
        }

        saleSubmitLockedRef.current = true;
        checkoutRefreshRef.current?.cancel();
        if (json_checkout) clearErrors();
        beginOperationSubmit();
        lastSubmittedReservationFingerprint.current = reservationPreview?.fingerprint ?? null;
        if (hasReservationCartLines && !useReservationV2) setClassicReservationCheckout(true);
        if (useReservationV2 && !json_checkout && !operation) persistV2Submission(true, json_checkout);
        const submission = {
            idempotency_key: idempotencyKey,
            ...(useReservationV2 && reservationPreview ? {
                reservation_invoice_version: 2,
                reservation_preview_fingerprint: reservationPreview.fingerprint,
                ...reservationGeneralPayload,
            } : {}),
            trace_id: printTraceId ?? posTrace?.id ?? null,
            note: data.note,
            branch_id: json_checkout ? checkoutIdentity.branchId : activeBranchId,
            ...(json_checkout ? {
                checkout_context: { business_id: checkoutIdentity.businessId, user_id: checkoutIdentity.userId },
                checkout_expected_total: total.toFixed(2),
            } : {}),
            draft_id: activeOperationDraftId,
            quotation_id: quotation_source?.id ?? null,
            quotation_expired_confirmed: Boolean(quotation_source?.expired_confirmed),
            customer: fiscalCustomerPayload(data.customer),
            document_type: effectiveDocumentType,
            payment_condition: paymentCondition,
            payments: (paymentCondition === 'credit' ? [] : finalPayments).map((payment) => ({
                method: payment.method,
                amount: Number(payment.amount || 0),
                reference: payment.reference.trim() || null,
                details: cleanPaymentDetails(payment.method, payment.details),
            })),
            items: useReservationV2 ? commercialItems : cart.map((item) => ({
                product_id: item.product.id,
                quantity: normalizedQuantityForSubmission(item.quantity),
                price_type_id: item.price_type_id,
                unit_price: Number(item.unit_price),
                price_source: item.price_source,
                manual_price: item.manual_price,
                quotation_item_id: item.quotation_item_id ?? null,
                credit_line_id: item.credit_line_id ?? null,
                line_discount_amount: lineDiscountAmount(item),
                line_discount_reason: item.line_discount_reason?.trim() || null,
            })),
            discount: useReservationV2 ? commercialDiscountPayload : discount ? {
                type: discount.type,
                value: Number(discount.value),
                reason: discount.reason.trim(),
            } : null,
        };

        type SaleFlash = {
            receipt_sale_id?: number | null;
            fel_print_sale_id?: number | null;
            fel_print_url?: string | null;
            fel_success_message?: string | null;
            warning?: string | null;
            fiscal_intent_id?: number | null;
            provisional_receipt_url?: string | null;
        };
        const completeCheckout = (flash: SaleFlash | undefined, traceId?: string, jsonPrint?: {
            url: string | null; replayed: boolean; popup: Window | null;
        }) => {
            const receiptSaleId = flash?.receipt_sale_id;
            const felPrintSaleId = flash?.fel_print_sale_id;

            if (operation) {
                if (!isCurrentClassicFel(operation)) return;
                if (!printTraceId || !isSignedFelPrintUrl(felPrintSaleId, flash?.fel_print_url, printTraceId)
                    || flash?.warning || flash?.fiscal_intent_id || flash?.receipt_sale_id) {
                    verifyOperationOutcome();
                    return;
                }
                if (!releaseClassicFel(operation)) {
                    verifyOperationOutcome();
                    return;
                }
            }
            if (useReservationV2 && effectiveDocumentType === 'receipt' && !receiptSaleId) {
                latestSubmitFailureHandledRef.current = true;
                setFailedSubmission(true);
                verifyOperationOutcome();
                return;
            }
            if (effectiveDocumentType === 'invoice' && !felPrintSaleId) {
                const fiscalMessage = flash?.warning
                    ?? (flash?.fiscal_intent_id
                        ? 'La certificación FEL está pendiente de finalización local. Conserva la operación y no la reenvíes.'
                        : 'La factura FEL no fue confirmada. Conserva la operación y revisa el estado antes de reintentar.');

                latestSubmitSucceededRef.current = false;
                latestSubmitFailureHandledRef.current = true;
                setFailedSubmission(true);
                showError(fiscalMessage);
                toast.warning(fiscalMessage, { persistent: true });
                if (useReservationV2) {
                    verifyOperationOutcome();
                } else if (flash?.fiscal_intent_id) {
                    void consultFelStatus(idempotencyKey, submittedBranchId);
                }

                return;
            }

            latestSubmitSucceededRef.current = true;
            pendingV2SubmissionKeyRef.current = null;
            pendingJsonCheckoutRef.current = false;
            setRestoredInvoiceContext(null);

            resetQuantityEdits();
            setCart([]);
            setRestoredReservationV2(false);
            setClassicReservationCheckout(false);
            setReservationGeneralDiscount(null);
            setCheckoutFingerprint(null);
            lastSubmittedReservationFingerprint.current = null;
            setSearch('');
            setErrorMessage('');
            setShowCheckoutModal(false);
            setSplitPayment(false);
            setPaymentCondition('paid');
            setDocumentType(singleDocumentType ?? (availableCheckoutTypes[0] ?? 'receipt'));
            setDiscount(null);
            setCashReceived('');
            resetPaymentsForNewSale();
            setActiveOperationDraftId(null);
            if (!operation) clearCurrentPosDraft();
            const successMessage = effectiveDocumentType === 'invoice'
                ? (flash?.fel_success_message ?? 'Factura FEL certificada correctamente.')
                : 'Venta guardada correctamente.';
            const completionMessage = autoRegisteredCreditCustomer
                ? `${successMessage} Cliente registrado automáticamente.`
                : successMessage;
            reset();
            setData('branch_id', activeBranchId);
            setData('customer', defaultCustomer);
            setCustomerEditing(false);
            clearFiscalRecoveryState();
            setIdempotencyKey(makeOperationKey());
            setFailedSubmission(false);
            setProvisionalIntent(null);
            focusSearch();

            if (jsonPrint) {
                setPendingPrintUrl(jsonPrint.url);
                if (!jsonPrint.url || jsonPrint.replayed || !jsonPrint.popup || jsonPrint.popup.closed) {
                    jsonPrint.popup?.close();
                } else {
                    try {
                        jsonPrint.popup.location.replace(jsonPrint.url);
                        tracePosSale('print_open_started', traceId);
                        if (posTrace) observePosPrintLoad(jsonPrint.popup, () => tracePosSale('print_document_loaded', traceId));
                    } catch {
                        jsonPrint.popup.close();
                    }
                }

                const changedIds = new Set(submission.items.map((item) => item.product_id));
                productCacheRevisionRef.current++;
                productSearchRequestRef.current++;
                customerSearchRequestRef.current++;
                recentProductFetchKeyRef.current = null;
                setLoadedProducts((products) => products.filter((product) => !changedIds.has(product.id)));
                setProductSearchResults([]);
                setCustomerSearchResults([]);
                const refreshCheckoutProps = () => {
                    if (productScopeRef.current !== draftKey) return;
                    // This visit only merges operational data. Source props and the
                    // in-progress cart are never reconstructed from a late refresh.
                    router.reload({
                        only: ['hasOpenCashRegister', 'credit_available', 'credit_sales_available',
                            ...(paymentCondition === 'credit' || autoRegisteredCreditCustomer ? ['customers'] : [])],
                        onCancelToken: (token) => { checkoutRefreshRef.current = token; },
                    });
                };
                if (incomingSourceKey || reservation_invoice_context) {
                    closingPosSourceRef.current = true;
                    router.replace({
                        url: route('sales.create'),
                        props: (props) => ({
                            ...props, credit_invoice: null, reservation_invoice_context: null,
                            quotation_source: null, quotation_edit_source: null,
                        }),
                        preserveState: true, preserveScroll: true,
                        onSuccess: refreshCheckoutProps,
                    });
                } else {
                    refreshCheckoutProps();
                }
                showMessage(completionMessage);
                toast.success(completionMessage, { persistent: true });
                return;
            }

            if (effectiveDocumentType === 'receipt' && receiptSaleId) {
                showMessage(completionMessage);
                toast.success(completionMessage, { persistent: true });
                const url = route('sales.receipt', receiptSaleId);
                const printWindow = window.open(url, '_blank');
                if (printWindow) tracePosSale('print_open_started', traceId);
                if (printWindow && posTrace) observePosPrintLoad(printWindow, () => tracePosSale('print_document_loaded', traceId));
                if (!printWindow) setPendingPrintUrl(url);
                return;
            }

            if (effectiveDocumentType === 'invoice' && felPrintSaleId) {
                setOpeningFelPrint(true);
                showMessage('Factura certificada. Abriendo impresión...');

                try {
                    const url = flash?.fel_print_url ?? route('sales.fel-document', { sale: felPrintSaleId, trace_id: traceId });
                    let printWindow: Window | null = null;
                    try {
                        printWindow = window.open(url, '_blank');
                    } catch {
                        setPendingPrintUrl(url);
                    }
                    if (printWindow) tracePosSale('print_open_started', traceId);
                    if (printWindow && posTrace) observePosPrintLoad(printWindow, () => tracePosSale('print_document_loaded', traceId));
                    if (!printWindow) setPendingPrintUrl(url);
                    showMessage(completionMessage);
                    toast.success(completionMessage, { persistent: true });
                } finally {
                    setOpeningFelPrint(false);
                }
                return;
            }

            showMessage(completionMessage);
            toast.success(completionMessage, { persistent: true });
        };
        const handleCheckoutErrors = (errors: Record<string, string>, definite = false) => {
            if (operation) {
                if (!isCurrentClassicFel(operation)) return;
                // Preserve the V2 form's explicit pre-dispatch validation path.
                if (!useReservationV2 || errors.fiscal_intent_status || !isDefiniteV2CheckoutRejection(errors, effectiveDocumentType)) {
                    operation.error = errors.document_type ?? Object.values(errors)[0];
                    verifyOperationOutcome();
                    return;
                }
                if (!releaseClassicFel(operation)) return;
            }
            if (useReservationV2) {
                if (!definite && !isDefiniteV2CheckoutRejection(errors, effectiveDocumentType)) {
                    latestSubmitFailureHandledRef.current = true;
                    setFailedSubmission(true);
                    verifyOperationOutcome();
                    return;
                }
                persistV2Submission(false);
            }
            if (useReservationV2 && (errors.reservation_preview_fingerprint || errors.items || errors['customer.id'])) {
                setCheckoutFingerprint(null);
                setReservationPreviewRevision((revision) => revision + 1);
                if (errors.items || errors['customer.id']) {
                    setCreditInvoiceContractRefresh((version) => version + 1);
                }
            }
            handleOperationSubmitError(errors, 'No se pudo completar la venta. Revisa los datos.');
        };
        const finishCheckout = () => {
            if (operation) {
                operation.cancel = undefined;
                if (isCurrentClassicFel(operation)) verifyOperationOutcome();
                return;
            }
            if (classicFelRef.current) return;
            if (!latestSubmitSucceededRef.current && !latestSubmitFailureHandledRef.current) {
                verifyOperationOutcome();
            }
            finalizeOperationSubmit();
            saleSubmitLockedRef.current = false;
        };

        tracePosSale('post_started');
        if (!json_checkout) {
            if (operation) {
                operation.watch = watchClassicFel(submittedAt, () => {
                    if (isCurrentClassicFel(operation)) void consultFelStatus(operation.key, operation.branchId, true);
                });
            }
            transform(() => submission);
            post(route('sales.store'), {
                preserveScroll: true,
                onCancelToken: (token) => {
                    if (operation) operation.cancel = () => token.cancel();
                },
                onCancel: () => {
                    if (operation) verifyOperationOutcome();
                },
                onSuccess: (page) => {
                    if (operation ? !isCurrentClassicFel(operation) : classicFelRef.current) return;
                    if (operation) operation.cancel = undefined;
                    const traceId = (page.props.diagnostics as { pos_trace_id?: string | null } | undefined)?.pos_trace_id ?? posTrace?.id;
                    tracePosSale('inertia_on_success', traceId);
                    requestAnimationFrame(() => tracePosSale('destination_first_frame', traceId));
                    completeCheckout(page.props.flash as SaleFlash | undefined, traceId);
                },
                onError: (errors) => {
                    if (operation ? !isCurrentClassicFel(operation) : classicFelRef.current) return;
                    if (operation) operation.cancel = undefined;
                    tracePosSale('inertia_on_error');
                    handleCheckoutErrors(errors as Record<string, string>);
                },
                onFinish: () => {
                    tracePosSale('inertia_on_finish');
                    finishCheckout();
                },
            });
            return;
        }

        let popup: Window | null = null;
        try {
            popup = window.open('about:blank', '_blank');
            if (popup) {
                popup.opener = null;
                popup.document.title = 'Venta en curso';
                if (popup.document.body) popup.document.body.textContent = 'Confirmando la venta…';
            }
        } catch {
            popup?.close();
            popup = null;
        }
        setJsonCheckoutProcessing(true);
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 60_000);
        let frozen: FrozenPosCheckout | null = null;
        const isCurrent = () => checkoutScopeRef.current === checkoutScope && checkoutOperationKeyRef.current === idempotencyKey;
        void persistPosCheckout(checkoutStorageKey, checkoutIdentity, JSON.stringify(submission)).then((original) => {
            frozen = original;
            if (!isCurrent()) throw new DOMException('El contexto de la venta cambió.', 'AbortError');
            setFrozenCheckoutPending(true);
            persistV2Submission(true, json_checkout);
            return sendFrozenPosCheckout(original, controller.signal, isCurrent);
        }).then(async (response) => {
            const result = await response.json().catch(() => null) as {
                status?: string; sale_id?: number; document_type?: string; print_url?: string | null;
                replayed?: boolean; trace_id?: string; message?: string; safe_to_edit?: boolean; errors?: Record<string, string[]>;
            } | null;
            if (!isCurrent()) {
                popup?.close();
                return;
            }
            if (response.ok && result?.status === 'finalized' && typeof result.sale_id === 'number'
                && Number.isSafeInteger(result.sale_id) && result.sale_id > 0 && result.document_type === effectiveDocumentType
                && typeof result.replayed === 'boolean' && (result.print_url === null
                    || (typeof result.print_url === 'string' && new URL(result.print_url, window.location.href).origin === window.location.origin))) {
                const cleared = frozen ? await forgetPosCheckout(checkoutStorageKey, frozen) : false;
                if (!isCurrent()) { popup?.close(); return; }
                setFrozenCheckoutPending(!cleared);
                tracePosSale('json_on_success');
                requestAnimationFrame(() => tracePosSale('destination_first_frame'));
                completeCheckout({
                    receipt_sale_id: effectiveDocumentType === 'receipt' ? result.sale_id : null,
                    fel_print_sale_id: effectiveDocumentType === 'invoice' ? result.sale_id : null,
                    fel_success_message: result.message,
                }, posTrace?.id, { url: result.print_url, replayed: result.replayed, popup });
                return;
            }
            if (response.status === 422 && result?.safe_to_edit === true && result.errors
                && (result.status === 'validation_failed' || result.status === 'fiscal_rejected')) {
                const fieldErrors = Object.fromEntries(Object.entries(result.errors)
                    .filter(([, value]) => Array.isArray(value) && typeof value[0] === 'string')
                    .map(([field, value]) => [field, value[0]]));
                if (Object.keys(fieldErrors).length) {
                    const cleared = frozen ? await forgetPosCheckout(checkoutStorageKey, frozen) : false;
                    if (!isCurrent()) { popup?.close(); return; }
                    setFrozenCheckoutPending(!cleared);
                    popup?.close();
                    tracePosSale('json_on_error');
                    persistV2Submission(false);
                    setError(fieldErrors as typeof errors);
                    handleCheckoutErrors(fieldErrors, true);
                    return;
                }
            }
            throw new Error(result?.message ?? 'La operación requiere consultar su estado.');
        }).catch((failure: unknown) => {
            if (latestSubmitSucceededRef.current) return;
            popup?.close();
            if (!isCurrent()) return;
            tracePosSale('json_on_error');
            latestSubmitFailureHandledRef.current = true;
            if (!frozen) {
                showError('No se pudo guardar el envío original. La venta no se envió.');
                return;
            }
            setFailedSubmission(true);
            showError(failure instanceof Error && failure.name !== 'AbortError' && failure.message
                ? failure.message : 'El resultado sigue sin confirmarse. Consulta la operación original.');
            verifyOperationOutcome();
        }).finally(() => {
            window.clearTimeout(timeout);
            tracePosSale('json_on_finish');
            setJsonCheckoutProcessing(false);
            if (isCurrent()) finishCheckout();
            else saleSubmitLockedRef.current = false;
        });
    }

    useEffect(() => {
        localStorage.removeItem(unsafeRecentProductsKey);
        setRecentProductIds(uniqueRecentProductIds(loadJson<Array<number | { id?: number | string | null }>>(recentProductsKey, [])));
        setHasHeldSale(Boolean(localStorage.getItem(heldSaleKey)));
    }, [heldSaleKey, recentProductsKey]);

    useEffect(() => {
        setProductViewMode(loadProductViewMode(productViewModeKey));
    }, [productViewModeKey]);

    useEffect(() => {
        setData('branch_id', activeBranchId);
    }, [activeBranchId, setData]);

    useLayoutEffect(() => {
        setClassicFel(null);
        setClassicFelStorageError(false);
        refreshParkedFel();
        const recover = () => {
            if (classicFelRef.current) return;
            try {
                restoreClassicFel();
            } catch {
                setClassicFelStorageError(true);
            }
        };
        const onStorage = (event: StorageEvent) => {
            if (event.key === null || event.key.startsWith(parkedFelKey(draftKey, ''))) refreshParkedFel();
            if (event.key === classicFelStorageKey && event.newValue !== null && !cartRef.current.length
                && !latestDraftRef.current) recover();
        };
        recover();
        window.addEventListener('storage', onStorage);
        return () => {
            window.removeEventListener('storage', onStorage);
            const operation = classicFelRef.current;
            if (!operation) return;
            classicFelRef.current = null;
            latestDraftRef.current = null;
            fiscalStatusRequestRef.current++;
            operation.watch?.stop();
            operation.cancel?.();
            saleSubmitLockedRef.current = false;
        };
    }, [draftKey]);

    useEffect(() => {
        setParkedFelOpen(false);
        setParkedFelStatuses({});
    }, [draftKey]);

    useEffect(() => {
        if (classicFel?.restored && isCurrentClassicFel(classicFel)) {
            void consultFelStatus(classicFel.key, classicFel.branchId);
        }
    }, [classicFel]);

    useEffect(() => {
        if (classicFelRef.current) {
            initializedDraftScopeRef.current = draftKey;
            draftLoadInitializedRef.current = true;
            return;
        }
        if (quotation_edit_source) {
            setRestoreDraft(null);
            setReadySourceKey(null);
            setDraftReady(true);
            return;
        }

        const isBranchChange = draftLoadInitializedRef.current;
        if (draftScopeIsChanging) {
            const previousScope = initializedDraftScopeRef.current;
            const pendingPreviousDraft = latestDraftRef.current;
            if (pendingPreviousDraft && isMeaningfulPosDraft(pendingPreviousDraft)
                && makeDraftKey('pos', businessId, userId, pendingPreviousDraft.branch_id) === previousScope) {
                saveDraft(previousScope, pendingPreviousDraft);
            }
            initializedDraftScopeRef.current = draftKey;
        }
        clearFiscalRecoveryState();
        const recoveryRequestId = ++draftRecoveryRequestRef.current;
        setRestoreDraft(null);
        setReadySourceKey(null);
        setUnsafePreviousSale(false);
        setPreviousSaleVerificationMessage(null);
        setDraftReady(false);
        // An Inertia visit can reuse this component. Capture the most recent sale before
        // resetting the POS, even if its debounced localStorage write has not run yet.
        const inMemoryDraft = latestDraftRef.current;
        const draft = incomingSourceKey && inMemoryDraft
            && String(inMemoryDraft.branch_id ?? 'default') === String(draftBranchId)
            && isMeaningfulPosDraft(inMemoryDraft)
            ? inMemoryDraft : loadDraft<PosDraft>(draftKey);
        if (draftScopeIsChanging) {
            // The target draft is already captured. Remove the previous scope's UI
            // before starting async verification or restoring target-scope data.
            latestDraftRef.current = null;
            cartRef.current = [];
            clearSaleState();
        }
        if (incomingSourceKey) {
            if (draft && isMeaningfulPosDraft(draft)) {
                saveDraft(draftKey, draft);
                // Show the choice immediately instead of waiting for a continuation
                // that React may cancel. Discard stays locked until verified.
                setUnsafePreviousSale(true);
                setPreviousSaleVerificationMessage('Consultando el estado de este borrador. La clave de operación no significa que exista una factura.');
                setRestoreDraft(draft);
            }
            // Never let the previous cart block loading the requested source.
            latestDraftRef.current = null;
            cartRef.current = [];
            creditInvoiceLoadedRef.current = false;
            quotationLoadedRef.current = false;
            clearSaleState();
        }
        let recoverableDraft = draft;
        const finishDraftInitialization = () => {
            draftLoadInitializedRef.current = true;
            focusSearch();
        };
        const restoreDraftWithProducts = (_productMap = productsByIdRef.current) => {
            // A saved draft belongs only to its branch. On branch navigation, behave
            // exactly like a full POS reload: offer Recover / Discard explicitly.
            // The operation-status check still decides whether Discard is safe.
            setRestoreDraft(recoverableDraft);
            finishDraftInitialization();
        };

        if (draft && isMeaningfulPosDraft(draft)) {
            // A rejected checkout can lose its one-shot reservation prop.
            // Do not mistake the active cart for an earlier operation.
            const isDraftOfCurrentCheckout = !incomingSourceKey
                && !draftScopeIsChanging
                && typeof draft.idempotency_key === 'string'
                && draft.idempotency_key === idempotencyKey
                && latestDraftRef.current?.idempotency_key === idempotencyKey
                && String(draft.branch_id ?? 'default') === String(draftBranchId)
                && cartRef.current.length > 0;

            let cancelled = false;
            const recoverAfterVerification = async () => {
                const draftBranchId = normalizedDraftBranchId(draft);
                if (!hasVerifiableDraftOperation(draft) || draftBranchId === null) {
                    if (!cancelled && recoveryRequestId === draftRecoveryRequestRef.current) {
                        const message = 'No se puede verificar con seguridad el borrador local porque le falta la identificación de la operación. Se conservó sin restaurarlo.';
                        preservedUnverifiableDraftKeyRef.current = draftKey;
                        showError(message);
                        toast.warning(message, { persistent: true });
                        setUnsafePreviousSale(true);
                        setPreviousSaleVerificationMessage(message);
                        setRestoreDraft(draft);
                        finishDraftInitialization();
                    }
                    return;
                }

                let verificationTimeout: number | null = null;
                try {
                    const status = await Promise.race([
                        posSaleStatusForDraft(draft, draftBranchId),
                        new Promise<PosDraftRecoveryStatus>((_, reject) => {
                            verificationTimeout = window.setTimeout(
                                () => reject(new Error('POS draft verification timeout')),
                                10000,
                            );
                        }),
                    ]);

                    if (cancelled || recoveryRequestId !== draftRecoveryRequestRef.current) {
                        return;
                    }

                    if (isDraftOfCurrentCheckout && ['not_found', 'failed'].includes(status.status)) {
                        // Same checkout, verified as not registered on the server.
                        // Preserve the cart and validation error without a recovery modal.
                        setUnsafePreviousSale(false);
                        setPreviousSaleVerificationMessage(null);
                        if (status.status === 'failed' && status.message) setError('document_type', status.message);
                        setRestoreDraft(null);
                        setDraftReady(true);
                        finishDraftInitialization();
                        return;
                    }

                    if (['not_found', 'failed', 'fiscal_rejected'].includes(status.status)) {
                        setUnsafePreviousSale(false);
                        setPreviousSaleVerificationMessage(status.message ?? 'Verificado por el servidor: no existe una venta pendiente de finalizar con esta clave. Puedes recuperar o descartar el borrador.');
                    } else {
                        setUnsafePreviousSale(true);
                        setPreviousSaleVerificationMessage(
                            status.status === 'finalized'
                                ? 'El servidor confirma que esta venta ya se registró. No debe repetirse.'
                                : 'Estado del servidor: ' + status.status + '. Conserva el borrador y no repitas la operación hasta resolverlo.',
                        );
                    }

                    if (status.status === 'finalized') {
                        setRestoreDraft(null);
                        clearDraft(draftKey);
                        latestDraftRef.current = null;
                        clearSaleState();
                        setReadySourceKey(incomingSourceKey);
                        setDraftReady(true);
                        if (incomingSourceKey) {
                            showMessage('El trabajo anterior ya estaba registrado. Se abrirá la operación seleccionada.');
                        } else {
                            setRecoveredCompletedSale(status);
                            showMessage('La operación ya fue registrada. No se recuperó el carrito.');
                            toast.success('La operación ya fue registrada. No se recuperó el carrito.', { persistent: true });
                        }
                        finishDraftInitialization();
                        return;
                    }

                    if (status.status === 'failed' || (hasPendingPosSubmission(draft) && status.status === 'fiscal_rejected')) {
                        // The server confirmed there is no fiscal intent or sale.
                        // Preserve the cart but use a fresh operation key.
                        recoverableDraft = {
                            ...draft,
                            idempotency_key: makeOperationKey(),
                            failed_submission: false,
                            pending_v2_submission: false,
                            pending_json_checkout: false,
                        };
                    } else if (!['not_found', 'fiscal_rejected'].includes(status.status)) {
                        rememberFiscalStatus(status, draft.idempotency_key ?? '', draftBranchId);
                        if (incomingSourceKey) {
                            setUnsafePreviousSale(true);
                        }
                    }
                } catch {
                    if (!cancelled && recoveryRequestId === draftRecoveryRequestRef.current) {
                        rememberFiscalStatus({ status: 'verification_unavailable' }, draft.idempotency_key ?? '', draftBranchId);
                        setUnsafePreviousSale(true);
                        setPreviousSaleVerificationMessage('No se pudo verificar el estado de esta operación. El borrador se conserva; vuelve a comprobar antes de descartarlo.');
                    }
                } finally {
                    if (verificationTimeout !== null) {
                        window.clearTimeout(verificationTimeout);
                    }
                }

                if (cancelled || recoveryRequestId !== draftRecoveryRequestRef.current) {
                    return;
                }

                if (incomingSourceKey) {
                    restoreDraftWithProducts();
                    return;
                }

                const productMap = productsByIdRef.current;
                const missingProductIds = (draft.cart ?? [])
                    .map((item) => Number(item.product_id))
                    .filter((id) => id > 0 && !productMap.has(id));
                const missingKey = missingProductIds.sort().join(',');

                if (missingProductIds.length > 0 && draftProductFetchKeyRef.current !== `${draftKey}:${missingKey}`) {
                    draftProductFetchKeyRef.current = `${draftKey}:${missingKey}`;
                    void fetchPosProducts({ ids: missingProductIds, limit: 50 })
                        .then((payload) => {
                            if (cancelled || recoveryRequestId !== draftRecoveryRequestRef.current) return;
                            const hydratedMap = new Map(productsByIdRef.current);
                            [
                                ...(payload.products ?? []),
                                ...(payload.exact_barcode_matches ?? []),
                                ...(payload.exact_code_matches ?? []),
                            ].forEach((product) => hydratedMap.set(product.id, product));
                            restoreDraftWithProducts(hydratedMap);
                        })
                        .catch(() => {
                            if (!cancelled && recoveryRequestId === draftRecoveryRequestRef.current) {
                                restoreDraftWithProducts(productsByIdRef.current);
                            }
                        });
                    return;
                }

                restoreDraftWithProducts(productMap);
            };

            void recoverAfterVerification();

            return () => {
                cancelled = true;
            };
        } else {
            clearSaleState();
            setReadySourceKey(incomingSourceKey);
            setDraftReady(true);
            if (isBranchChange && !incomingSourceKey) {
                showMessage('Sucursal cambiada. Nueva venta iniciada.');
                toast.success('Sucursal cambiada. Nueva venta iniciada.');
            }
        }

        draftLoadInitializedRef.current = true;
        focusSearch();
    }, [activeBranchId, draftKey, fetchPosProducts, incomingSourceKey, quotation_edit_source]);

    useEffect(() => {
        if (!incomingSourceKey && !reservation_invoice_context) closingPosSourceRef.current = false;
        return () => { closingPosSourceRef.current = false; };
    }, [draftKey, incomingSourceKey, reservation_invoice_context]);

    useEffect(() => {
        if (!incomingSourceKey || restoreDraft || (draftReady && readySourceKey === incomingSourceKey)) {
            setSourceGateTimedOut(false);
            return;
        }
        setSourceGateTimedOut(false);
        const timer = window.setTimeout(() => setSourceGateTimedOut(true), 15000);
        return () => window.clearTimeout(timer);
    }, [incomingSourceKey, draftKey, draftReady, readySourceKey, restoreDraft]);

    useEffect(() => {
        if (classicFelRef.current || draftScopeIsChanging || quotation_edit_source || !draftReady || restoreDraft
            || (incomingSourceKey && readySourceKey !== incomingSourceKey)) {
            return;
        }

        if (hasInvalidCartQuantities || pendingV2SubmissionKeyRef.current === idempotencyKey) {
            return;
        }

        const draft = buildDraft();
        latestDraftRef.current = draft;
        const timer = window.setTimeout(() => {
            if (classicFelRef.current || latestDraftRef.current !== draft) return;
            if (isMeaningfulPosDraft(draft)) {
                saveDraft(draftKey, draft);
            } else {
                clearDraft(draftKey);
                latestDraftRef.current = null;
            }
        }, 500);

        return () => window.clearTimeout(timer);
    }, [
        cart,
        businessId,
        data.customer,
        data.note,
        draftBranchId,
        discount,
        reservationGeneralDiscount,
        documentType,
        draftKey,
        draftReady,
        hasInvalidCartQuantities,
        idempotencyKey,
        mainPaymentMethod,
        paymentCondition,
        payments,
        restoreDraft,
        incomingSourceKey,
        readySourceKey,
        selectedCategoryId,
        splitPayment,
        useReservationV2,
        hasV2Draft,
        userId,
        quotation_edit_source,
    ]);

    useEffect(() => {
        return () => {
            const draft = latestDraftRef.current;

            if (!quotation_edit_source && draft && isMeaningfulPosDraft(draft)
                && !classicFelRef.current
                && makeDraftKey('pos', businessId, userId, draft.branch_id) === draftKey) {
                saveDraft(draftKey, draft);
            }
        };
    }, [draftKey, quotation_edit_source]);

    useLayoutEffect(() => {
        cartRef.current = cart;
    }, [cart]);

    useEffect(() => {
        const queued = pendingQuantityAction.current;
        if (!queued) return;
        pendingQuantityAction.current = null;
        if (queued.cart !== cart) return;

        // Continue with the render that owns the committed quantities and totals.
        switch (queued.action) {
            case 'checkout': openCheckout(); break;
            case 'openQuotation': openQuotation(); break;
            case 'saveQuotation': saveQuotation(); break;
            case 'submitSale': submitSale(); break;
            case 'holdSale': void holdSale(); break;
        }
    }, [cart]);

    useEffect(() => {
        const typedErrors = errors as Record<string, string>;
        const activeMessage = message || errorMessage || errors.items || errors.note || typedErrors['customer.doc_number'] || typedErrors.payments;

        if (!activeMessage) {
            return;
        }

        if (messageTimerRef.current) {
            window.clearTimeout(messageTimerRef.current);
        }

        messageTimerRef.current = window.setTimeout(() => {
            setMessage('');
            setErrorMessage('');
        }, 3500);

        return () => {
            if (messageTimerRef.current) {
                window.clearTimeout(messageTimerRef.current);
            }
        };
    }, [message, errorMessage, errors.items, errors.note, errors]);

    useEffect(() => {
        function handleShortcut(event: globalThis.KeyboardEvent) {
            if (classicFelRef.current) return;
            if (event.key === 'F2') {
                event.preventDefault();
                focusSearch();
            }

            if (event.key === 'Escape') {
                event.preventDefault();
                clearSearchAndFeedback();
            }

            if (event.key === 'F9' && cart.length > 0 && !processing && hasOpenCashRegister) {
                event.preventDefault();
                openCheckout();
            }

            if (event.ctrlKey && event.key === 'Backspace') {
                event.preventDefault();
                cancelSale();
            }

            if (event.ctrlKey && event.key.toLowerCase() === 'h') {
                event.preventDefault();
                handleHoldShortcut();
            }
        }

        window.addEventListener('keydown', handleShortcut);

        return () => window.removeEventListener('keydown', handleShortcut);
    }, [cart, processing, data.note, productsById, total, mainPaymentMethod, hasOpenCashRegister,
        reservationPreview, reservationPreviewError, snapshotCommercialUnavailable, requiresCreditInvoiceContractVerification,
        useReservationV2, hasV2Draft, classicFelStorageError]);

    useEffect(() => {
        if (!showCheckoutModal || splitPayment || (useReservationV2 && !reservationPreview)) {
            return;
        }

        setPayments((current) => [useReservationV2 && current[0]?.method === mainPaymentMethod
            ? { ...current[0], amount: total.toFixed(2) }
            : paymentLine(mainPaymentMethod, total.toFixed(2))]);
    }, [mainPaymentMethod, showCheckoutModal, splitPayment, total, useReservationV2, reservationPreview]);

    useEffect(() => {
        if (useReservationV2 && !reservationPreview) return;
        if (!showCheckoutModal || cashPaymentAmount <= 0) {
            setCashReceived('');
        }
    }, [cashPaymentAmount, showCheckoutModal, useReservationV2, reservationPreview]);

    function updatePayment(index: number, field: keyof PaymentLine, value: string) {
        if (reservationFiscalLocked) return;
        renewOperationKeyAfterFailedMutation();
        setPayments((current) =>
            current.map((payment, paymentIndex) =>
                paymentIndex === index
                    ? {
                        ...payment,
                        [field]: value,
                        ...(field === 'method' ? { details: emptyPaymentDetails(), reference: '' } : {}),
                    }
                    : payment,
            ),
        );
    }

    function updatePaymentDetail(index: number, field: keyof PaymentDetails, value: string) {
        if (reservationFiscalLocked) return;
        renewOperationKeyAfterFailedMutation();
        setPayments((current) =>
            current.map((payment, paymentIndex) =>
                paymentIndex === index
                    ? { ...payment, details: { ...payment.details, [field]: value } }
                    : payment,
            ),
        );
    }

    function addPaymentLine() {
        if (reservationFiscalLocked) return;
        renewOperationKeyAfterFailedMutation();
        setPayments((current) => [
            ...current,
            paymentLine(paymentMethods[0].value, Math.max(pendingAmount, 0).toFixed(2)),
        ]);
    }

    function removePaymentLine(index: number) {
        if (reservationFiscalLocked) return;
        renewOperationKeyAfterFailedMutation();
        setPayments((current) => current.filter((_, paymentIndex) => paymentIndex !== index));
    }

    function assignPending() {
        renewOperationKeyAfterFailedMutation();
        setPayments((current) => {
            if (current.length === 0) {
                return [paymentLine(paymentMethods[0].value, total.toFixed(2))];
            }

            const lastIndex = current.length - 1;
            const paidWithoutLast = current.reduce(
                (sum, payment, index) => (index === lastIndex ? sum : sum + Number(payment.amount || 0)),
                0,
            );
            const remaining = Math.max(total - paidWithoutLast, 0);

            return current.map((payment, index) =>
                index === lastIndex ? { ...payment, amount: remaining.toFixed(2) } : payment,
            );
        });
    }

    const productsToShow = search || selectedCategoryId ? productSearchResults : currentRecentProducts;
    const showingRecentProducts =
        !search && !selectedCategoryId && currentRecentProducts.length > 0;
    const selectedCategory = useMemo(
        () => categories.find((category) => category.id === selectedCategoryId) ?? null,
        [categories, selectedCategoryId],
    );
    const visibleCategoryChips = useMemo(() => {
        const limit = 3;
        const initial = categories.slice(0, limit);

        if (selectedCategory && !initial.some((category) => category.id === selectedCategory.id)) {
            return [...initial, selectedCategory];
        }

        return initial;
    }, [categories, selectedCategory]);
    const categorySearchResults = useMemo(() => {
        const value = categorySearch.trim().toLowerCase();

        if (value === '') {
            return categories.slice(0, 20);
        }

        return categories
            .filter((category) => category.name.toLowerCase().includes(value))
            .slice(0, 20);
    }, [categories, categorySearch]);
    const typedErrors = errors as Record<string, string>;
    const customerError = typedErrors['customer.doc_number'];
    const paymentsError = typedErrors.payments;
    const cashRegisterError = typedErrors.cash_register;
    const checkoutBackendErrors = useMemo(() => {
        const labels: Array<[string, string]> = [
            ['customer', 'Cliente e identidad fiscal'],
            ['payments', 'Pagos'],
            ['cash_register', 'Caja'],
            ['document_type', 'Documento'],
            ['idempotency_key', 'Operación'],
            ['reservation_preview_fingerprint', 'Vista previa comercial'],
            ['fiscal', 'Estado fiscal'],
            ['fiscal_intent_status', 'Estado fiscal'],
            ['quantity', 'Cantidades'],
            ['product', 'Productos'],
            ['stock', 'Stock'],
        ];
        const messages = new Set<string>();

        Object.entries(typedErrors).forEach(([key, value]) => {
            if (!value || key === 'reservation_preview_fingerprint' && !checkoutNeedsReview) {
                return;
            }

            const label = key === 'items' || key.startsWith('items.')
                ? (key.includes('quantity') ? 'Cantidades' : 'Productos y stock')
                : labels.find(([prefix]) => key === prefix || key.startsWith(`${prefix}.`))?.[1];

            if (label) {
                messages.add(`${label}: ${value}`);
            }
        });

        return Array.from(messages);
    }, [checkoutNeedsReview, typedErrors]);
    const customerModalErrors = [
        typedErrors['customer.name'],
        typedErrors['customer.doc_number'],
        typedErrors['customer.address'],
        typedErrors['customer.phone'],
        typedErrors['customer.department'],
        typedErrors['customer.municipality'],
    ].filter(Boolean);
    const hasCustomerFieldErrors = customerModalErrors.length > 0;
    const paymentModalErrors = Object.entries(typedErrors)
        .filter(([key]) => key === 'payments' || key.startsWith('payments.'))
        .map(([, value]) => value);
    const documentError = typedErrors.document_type;
    const invoiceIdentityNeedsVerification =
        effectiveDocumentType === 'invoice' &&
        country === 'GT' &&
        !data.customer.consumidor_final &&
        ['NIT', 'CUI'].includes(data.customer.doc_type) &&
        !hasCurrentVerifiedGuatemalaIdentity(data.customer);
    const invoiceNitAutoVerificationPending =
        invoiceIdentityNeedsVerification &&
        data.customer.doc_type === 'NIT' &&
        /^[A-Za-z0-9]+$/.test(normalizedFiscalNit(data.customer.doc_number));
    const invoiceIdentityBlocksCheckout = invoiceIdentityNeedsVerification && !invoiceNitAutoVerificationPending;
    const invoiceIdentityVerificationMessage = (() => {
        if (!invoiceIdentityNeedsVerification) {
            return '';
        }

        if (invoiceNitAutoVerificationPending) {
            return 'Se verificar\u00e1 autom\u00e1ticamente el NIT al confirmar la venta.';
        }

        const documentLabel = data.customer.doc_type === 'CUI' ? 'CUI' : 'NIT';
        const currentIdentity = normalizedFiscalNit(data.customer.doc_number);
        const verifiedIdentity = normalizedFiscalNit(data.customer.tax_lookup_verified_doc_number);

        if (verifiedIdentity && currentIdentity !== verifiedIdentity) {
            return `El ${documentLabel} fue modificado después de la validación. Valídalo nuevamente.`;
        }

        if (data.customer.id && currentIdentity) {
            return `Cliente existente sin validación fiscal. Valida el ${documentLabel} para poder emitir factura FEL.`;
        }

        return `El ${documentLabel} debe validarse antes de emitir factura FEL.`;
    })();
    const isFelProcessing = processing && effectiveDocumentType === 'invoice';
    useEffect(() => {
        if (!isFelProcessing || classicFel) {
            setFelSlowNotice(false);
            return;
        }

        const timer = window.setTimeout(() => setFelSlowNotice(true), 30_000);

        return () => window.clearTimeout(timer);
    }, [isFelProcessing, idempotencyKey, classicFel]);

    const checkoutProcessingReason = 'La operación actual se está procesando. Espera su resultado antes de confirmar otra vez.';
    const checkoutDisabledReasons = useMemo(() => {
        const reasons: string[] = [];

        if (cart.length === 0) {
            reasons.push('Agrega al menos un producto antes de confirmar.');
        }

        if (processing || creditProcessing) {
            reasons.push(checkoutProcessingReason);
        }

        if (requiresCreditInvoiceContractVerification || snapshotCommercialUnavailable) {
            reasons.push(reservationPreviewError ?? 'Espera a que se verifique el importe neto de las reservas antes de confirmar.');
        } else if (checkoutNeedsReview) {
            reasons.push('Revisa el nuevo total antes de confirmar el cobro.');
        }

        if (effectiveCheckoutType !== 'credit' && paymentCondition === 'paid' && !paymentIsBalanced) {
            reasons.push('El total pagado debe coincidir con el total de la venta.');
        }

        if (effectiveCheckoutType !== 'credit' && paymentCondition === 'paid' && cashReceived.trim() !== '' && !cashReceivedIsValid) {
            reasons.push('El efectivo recibido no cubre el monto en efectivo.');
        }

        if (invoiceIdentityBlocksCheckout) {
            reasons.push(invoiceIdentityVerificationMessage);
        }

        if (hasInvalidCartQuantities) {
            reasons.push('Revisa las cantidades de los productos antes de confirmar.');
        }

        if (noAvailableDocumentTypes) {
            reasons.push('No hay ningún tipo de documento habilitado para esta empresa.');
        }

        if (reservationFiscalLocked) {
            reasons.push('Confirma el resultado de la operación original antes de volver a cobrar.');
        } else if (draftVerificationUnavailable) {
            reasons.push('No se pudo verificar el estado del trabajo anterior. No confirmes una nueva venta hasta comprobarlo.');
        } else if (fiscalDraftRecoveryBlocked) {
            reasons.push('La operación anterior requiere verificación fiscal antes de confirmar una nueva venta.');
        }

        return Array.from(new Set(reasons));
    }, [
        cart.length,
        cashReceived,
        cashReceivedIsValid,
        creditProcessing,
        draftVerificationUnavailable,
        effectiveCheckoutType,
        fiscalDraftRecoveryBlocked,
        hasInvalidCartQuantities,
        invoiceIdentityBlocksCheckout,
        invoiceIdentityVerificationMessage,
        noAvailableDocumentTypes,
        paymentCondition,
        paymentIsBalanced,
        processing,
        requiresCreditInvoiceContractVerification,
        snapshotCommercialUnavailable,
        checkoutProcessingReason,
        checkoutNeedsReview,
        reservationFiscalLocked,
        reservationPreviewError,
    ]);
    const checkoutConfirmDisabled = checkoutDisabledReasons.length > 0;
    const checkoutProcessing = processing || creditProcessing;
    const checkoutNonProcessingDisabledReasons = checkoutDisabledReasons
        .filter((reason) => reason !== checkoutProcessingReason);
    const customerFormExpanded = !creditReservationCustomerLocked && (customerEditing || hasCustomerFieldErrors || nitLookupLoading);
    const customerTypeLabel = country === 'GT'
        ? (data.customer.consumidor_final ? 'Consumidor Final' : (data.customer.doc_type || 'NIT'))
        : (data.customer.doc_type || 'Cliente');
    const guatemalaDocumentLabel = data.customer.doc_type === 'CUI' ? 'CUI' : 'NIT';
    const customerDisplayName = data.customer.commercial_name || data.customer.name || customerTypeLabel;
    const customerLocationSummary = [data.customer.department, data.customer.municipality]
        .filter(Boolean)
        .join(', ');
    const customerDetailSummary = [data.customer.address, data.customer.address_reference, data.customer.phone]
        .filter(Boolean)
        .join(' · ');

    useEffect(() => {
        if (!creditReservationCustomerLocked && (hasCustomerFieldErrors || nitLookupLoading)) {
            setCustomerEditing(true);
        }
    }, [creditReservationCustomerLocked, hasCustomerFieldErrors, nitLookupLoading]);

    useEffect(() => {
        if (!creditReservationCustomerLocked) return;

        identityLookupRequestRef.current += 1;
        setCustomerEditing(false);
        setNitLookupLoading(false);
        setCustomerSearchResults([]);
    }, [creditReservationCustomerLocked]);

    function paymentFieldError(index: number, field: keyof PaymentLine) {
        return typedErrors[`payments.${index}.${field}`];
    }

    return (
        <AuthenticatedLayout>
            <Head title={t('nav.sales')} />
            <Toast toasts={toast.toasts} onClose={toast.removeToast} />

            {classicFel ? (
                <section className="mx-auto mt-8 max-w-lg rounded-2xl border border-amber-200 bg-white p-6 shadow-sm">
                    <h2 className="text-lg font-semibold text-slate-950">{classicFel.submitting ? 'Certificando factura FEL' : 'Verificación de factura FEL'}</h2>
                    <p role="status" className="mt-3 text-sm text-slate-700">
                        {classicFelStorageError
                            ? 'No se pudo leer la operación guardada. Recarga el POS para verificarla antes de continuar.'
                            : felStatusMessage}
                    </p>
                    <p className="mt-2 text-sm text-slate-700">No vuelvas a cobrar esta venta mientras se verifica su resultado.</p>
                    {classicFel && (
                        <div className="mt-4 flex flex-wrap gap-2">
                        <button type="button" className="rounded-xl bg-orange-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60"
                            disabled={classicFel.submitting || checkingFelStatus || acceptingProvisionalReceipt}
                            onClick={() => void consultFelStatus(classicFel.key, classicFel.branchId)}>
                            {checkingFelStatus ? 'Consultando estado…' : 'Consultar estado'}
                        </button>
                        <button type="button" disabled={classicFel.submitting || acceptingProvisionalReceipt}
                            onClick={() => void parkClassicFel(classicFel)}
                            className="rounded-xl border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">
                            Apartar y comenzar otra venta
                        </button>
                        </div>
                    )}
                </section>
            ) : <>
            {!processing && !frozenCheckoutPending && !pendingJsonCheckoutRef.current
                && pendingV2SubmissionKeyRef.current === idempotencyKey && latestDraftRef.current?.document_type === 'invoice'
                && latestDraftRef.current.pending_v2_submission && activeDraftRecoveryStatus?.status !== 'finalized' && (
                <div className="mx-auto max-w-[1800px] px-4 pt-3">
                    <button type="button" className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm font-semibold text-amber-900"
                        onClick={() => { if (latestDraftRef.current) void parkPendingV2(latestDraftRef.current); }}>
                        Apartar factura pendiente y comenzar otra venta
                    </button>
                </div>
            )}
            {(parkedFel.length > 0 || classicFelStorageError) && (
                <section className="mx-auto max-w-[1800px] px-4 pt-3 text-sm text-amber-900" aria-label="Pendientes FEL">
                    {classicFelStorageError && <p role="alert">Hay un registro FEL que no se pudo leer. Revisa el almacenamiento antes de facturar esa operación.</p>}
                    {parkedFel.length > 0 && (
                        <button type="button" aria-expanded={parkedFelOpen} onClick={() => setParkedFelOpen(open => !open)}
                            className="rounded-lg bg-amber-50 px-3 py-2 font-semibold hover:bg-amber-100">
                            Pendientes FEL ({parkedFel.length}) · {parkedFelOpen ? 'Ocultar' : 'Ver operaciones'}
                        </button>
                    )}
                    {parkedFelOpen && parkedFel.map(({ storageKey, draft }) => {
                        const status = parkedFelStatuses[storageKey];
                        return (
                            <div key={storageKey} className="flex flex-wrap items-center gap-3 border-b border-slate-200 py-2 text-slate-700">
                                <span className="min-w-0 flex-1 break-words">
                                    {draft.customer.name || 'Consumidor Final'} · {draft.cart.length} líneas · {draft.idempotency_key}
                                    {status && <span className="block text-xs">{status.message ?? (
                                        status.status === 'finalized' ? 'Venta registrada' :
                                        status.status === 'failed' ? 'Puedes corregir la venta' :
                                        status.status === 'fiscal_rejected' && status.safe_to_edit ? 'Factura rechazada' :
                                        'Verificación pendiente. No vuelvas a cobrar.'
                                    )}</span>}
                                </span>
                                {status?.status === 'finalized' && isSignedFelPrintUrl(status.sale_id, status.document_url)
                                    && <a href={status.document_url} target="_blank" rel="noopener noreferrer" className="font-semibold text-orange-700">Ver factura</a>}
                                <button type="button" onClick={() => void consultParkedFel(storageKey, draft)}
                                    className="rounded-lg border border-slate-300 px-3 py-2 font-semibold">Consultar estado</button>
                                <button type="button" onClick={() => resumeParkedFel(storageKey)}
                                    className="rounded-lg border border-slate-300 px-3 py-2 font-semibold">Recuperar operación</button>
                            </div>
                        );
                    })}
                </section>
            )}
            <div className="min-h-[calc(100vh-4rem)] overflow-x-hidden bg-[#f3f4f6]">
                <div className="mx-auto grid w-full max-w-[1800px] min-w-0 items-start gap-3 p-3 sm:p-4 min-[900px]:grid-cols-[minmax(0,1fr)_minmax(300px,360px)] lg:grid-cols-[minmax(0,1fr)_minmax(340px,420px)] xl:grid-cols-[minmax(0,1fr)_minmax(380px,460px)] 2xl:min-h-[calc(100vh-4rem)] 2xl:grid-cols-[minmax(0,1fr)_minmax(480px,560px)] 2xl:gap-5 2xl:p-5">
                    <section className="flex min-w-0 flex-col rounded-2xl border border-slate-200/80 bg-white/95 shadow-[0_8px_30px_rgba(15,23,42,0.06)] 2xl:max-h-[calc(100vh-6.5rem)]">
                        <div className="border-b border-slate-200 p-4">
                            {reservationInvoiceActive && (
                                <div className="mb-4 rounded-xl border border-orange-100 bg-orange-50 px-4 py-3 text-sm font-semibold text-orange-700">
                                    Facturando productos a crédito.
                                </div>
                            )}
                            {(credit_invoice || hasReservationCartLines) && creditInvoiceContractStatus === 'loading' && (
                                <div className="mb-4 rounded-xl border border-sky-100 bg-sky-50 px-4 py-3 text-sm font-semibold text-sky-700">
                                    Cargando el detalle monetario de las reservas…
                                </div>
                            )}
                            {(credit_invoice || hasReservationCartLines) && creditInvoiceContractStatus === 'error' && (
                                <div className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-red-100 bg-red-50 px-4 py-3 text-sm font-semibold text-red-700">
                                    <span>{creditInvoiceContractError || 'No se pudo cargar el detalle monetario de las reservas.'}</span>
                                    <button type="button" onClick={() => setCreditInvoiceContractRefresh((version) => version + 1)}
                                        className="rounded-lg border border-red-200 bg-white px-3 py-1.5 text-red-700 hover:bg-red-100">
                                        Reintentar consulta
                                    </button>
                                </div>
                            )}
                            {(credit_invoice || hasReservationCartLines) && snapshotCommercialUnavailable && creditInvoiceContractsVerified && (
                                <div className="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-800">
                                    <span>{(reservationFiscalLocked && felStatusMessage) || reservationPreviewError || (useReservationV2 && !data.customer.id
                                        ? 'Selecciona al titular de la reserva.'
                                        : 'Calculando el importe neto de la reserva.')}</span>
                                    {reservationFiscalLocked && <button type="button" className="ml-3 underline" disabled={checkingFelStatus}
                                        onClick={() => void consultFelStatus()}>Consultar estado</button>}
                                    {currentReservationPreview?.error && (
                                        <button type="button" className="ml-3 underline" onClick={() => setReservationPreviewRevision((revision) => revision + 1)}>
                                            Reintentar vista previa
                                        </button>
                                    )}
                                </div>
                            )}
                            {quotation_source && (
                                <div className={`mb-4 rounded-xl border px-4 py-3 text-sm font-semibold ${quotation_source.expired ? 'border-amber-200 bg-amber-50 text-amber-800' : 'border-orange-100 bg-orange-50 text-orange-700'}`}>
                                    Carrito cargado desde {quotation_source.number}.
                                    {quotation_source.expired
                                        ? ' Esta cotización ha vencido. Los precios y condiciones cotizados pueden no estar vigentes.'
                                        : ' Los precios y descuentos cotizados se conservarán hasta que los modifiques.'}
                                </div>
                            )}
                            {quotation_edit_source && (
                                <div className="mb-4 rounded-xl border border-orange-200 bg-orange-50 px-4 py-3 text-sm font-semibold text-orange-800">
                                    Editando cotización {quotation_edit_source.number}. Los cambios actualizarán esta misma cotización.
                                </div>
                            )}
                            {frozenCheckoutPending && (
                                <div className="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status">
                                    <p>{checkoutRecoveryMessage || 'Hay una venta pendiente de verificar en esta sucursal.'}</p>
                                    <button type="button" className="mt-2 font-semibold underline" disabled={processing}
                                        onClick={() => void recoverOriginalPosCheckout()}>
                                        Recuperar o reintentar el envío original
                                    </button>
                                </div>
                            )}
                            {recoveredCompletedSale && (
                                <div className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900" role="status">
                                    <span className="font-semibold">La operación anterior ya fue registrada. El carrito no se recuperó para evitar una duplicación.</span>
                                    {(recoveredCompletedSale.document_url ?? recoveredCompletedSale.receipt_url ?? recoveredCompletedSale.sale_url) && (
                                        <a
                                            href={recoveredCompletedSale.document_url ?? recoveredCompletedSale.receipt_url ?? recoveredCompletedSale.sale_url}
                                            target={recoveredCompletedSale.document_url || recoveredCompletedSale.receipt_url ? '_blank' : undefined}
                                            rel={recoveredCompletedSale.document_url || recoveredCompletedSale.receipt_url ? 'noreferrer' : undefined}
                                            className="rounded-lg border border-emerald-300 bg-white px-3 py-1.5 text-sm font-semibold text-emerald-800 hover:bg-emerald-100"
                                        >
                                            {recoveredCompletedSale.document_url ? 'Ver factura certificada'
                                                : recoveredCompletedSale.receipt_url ? 'Abrir recibo' : 'Ver venta registrada'}
                                        </a>
                                    )}
                                </div>
                            )}
                            {(fiscalDraftRecoveryBlocked || draftVerificationUnavailable
                                || (pendingJsonCheckoutRef.current && reservationFiscalLocked && !processing)) && (
                                <div className="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-900" role="alert">
                                    {draftVerificationUnavailable
                                        ? 'No se pudo verificar el estado del trabajo pendiente. Se conserva el carrito, pero no confirmes una nueva venta hasta verificar la operación anterior.'
                                        : felStatusMessage || (pendingJsonCheckoutRef.current && !frozenCheckoutPending
                                            ? 'El borrador histórico requiere revisión. El envío original completo no está disponible.'
                                            : 'Esta operación requiere verificación. El carrito sigue disponible.')}
                                    {pendingJsonCheckoutRef.current && reservationFiscalLocked && (
                                        <button type="button" className="ml-3 underline" disabled={checkingFelStatus}
                                            onClick={() => void consultFelStatus()}>
                                            Consultar estado
                                        </button>
                                    )}
                                </div>
                            )}
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <h1 className="text-2xl font-semibold text-slate-900">
                                        {t('pos.title')}
                                    </h1>
                                    <p className="text-sm text-slate-500">
                                        {t('pos.focus_shortcuts')}
                                    </p>
                                </div>

                                {!isQuotationEditMode && <div className="flex gap-2">
                                    <button
                                        type="button"
                                        onClick={holdSale}
                                        disabled={draftSaving}
                                        className="h-11 rounded-xl border border-slate-200 bg-white px-4 text-sm font-semibold text-slate-700 shadow-sm transition-all duration-200 hover:-translate-y-0.5 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
                                    >
                                        {t('pos.hold_sale')}
                                    </button>
                                    <button
                                        type="button"
                                        onClick={recoverSale}
                                        disabled={draftListLoading}
                                        className="h-11 rounded-xl border border-slate-200 bg-white px-4 text-sm font-semibold text-slate-700 shadow-sm transition-all duration-200 hover:-translate-y-0.5 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
                                    >
                                        {t('pos.recover_sale')}
                                    </button>
                                </div>}
                            </div>

                            <div className="mt-4 rounded-2xl border border-slate-200 bg-slate-50/70 p-3">
                                <div className="mb-3 flex items-center justify-between gap-3">
                                    <h2 className="text-sm font-semibold uppercase tracking-wide text-slate-600">
                                        Cliente
                                    </h2>
                                    {data.customer.id && (
                                        <span className="rounded-full bg-orange-50 px-2.5 py-1 text-xs font-semibold text-orange-700">
                                            Cliente guardado
                                        </span>
                                    )}
                                </div>

                                {creditReservationCustomerLocked && (
                                    <div className="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-900">
                                        Cliente vinculado a una reserva de crédito. Para cambiar el cliente o el NIT, utiliza la transferencia de cliente en Reservas de Crédito y vuelve a abrir la reserva.
                                    </div>
                                )}

                                {!customerFormExpanded ? (
                                    <div className="flex flex-wrap items-center justify-between gap-3">
                                        <div className="min-w-0">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="text-xs font-semibold uppercase tracking-wide text-slate-500">
                                                    Cliente: {customerTypeLabel}
                                                </span>
                                                {!data.customer.consumidor_final && data.customer.doc_number && (
                                                    <span className="rounded-full bg-white px-2 py-0.5 text-xs font-semibold text-slate-600">
                                                        {data.customer.doc_type}: {data.customer.doc_number}
                                                    </span>
                                                )}
                                            </div>
                                            <div className="mt-0.5 truncate text-sm font-semibold text-slate-900" title={customerDisplayName}>
                                                {customerDisplayName}
                                            </div>
                                            {(customerLocationSummary || customerDetailSummary) && (
                                                <div className="mt-0.5 line-clamp-1 text-xs text-slate-500">
                                                    {[customerLocationSummary, customerDetailSummary].filter(Boolean).join(' · ')}
                                                </div>
                                            )}
                                        </div>
                                        {!creditReservationCustomerLocked && (
                                            <button
                                                type="button"
                                                onClick={() => setCustomerEditing(true)}
                                                className="h-9 w-full shrink-0 rounded-xl border border-slate-200 bg-white px-3 text-xs font-semibold text-orange-700 shadow-sm hover:border-orange-200 hover:bg-orange-50 sm:w-auto"
                                            >
                                                Editar cliente
                                            </button>
                                        )}
                                    </div>
                                ) : (
                                    <>
                                {country === 'GT' ? (
                                    <div className="space-y-3">
                                        <div className="flex flex-wrap gap-2">
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    renewOperationKeyAfterFailedMutation();
                                                    identityLookupRequestRef.current += 1;
                                                    setData('customer', emptyCustomer('GT'));
                                                    clearCustomerTypeErrors();
                                                    setNitLookupMessage('');
                                                    setCustomerEditing(true);
                                                }}
                                                className={[
                                                    'rounded-full border px-4 py-2 text-sm font-semibold transition',
                                                    data.customer.consumidor_final
                                                        ? 'border-orange-600 bg-orange-600 text-white shadow-sm'
                                                        : 'border-slate-200 bg-white text-slate-700 hover:bg-orange-50',
                                                ].join(' ')}
                                            >
                                                Consumidor Final
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    renewOperationKeyAfterFailedMutation();
                                                    identityLookupRequestRef.current += 1;
                                                    setData('customer', {
                                                        ...emptyCustomer('GT'),
                                                        consumidor_final: false,
                                                        doc_type: 'NIT',
                                                        doc_number: '',
                                                        name: '',
                                                        name_locked: false,
                                                        tax_lookup_verified_at: null,
                                                    });
                                                    clearCustomerTypeErrors();
                                                    setNitLookupMessage('');
                                                    setCustomerEditing(true);
                                                }}
                                                className={[
                                                    'rounded-full border px-4 py-2 text-sm font-semibold transition',
                                                    !data.customer.consumidor_final && data.customer.doc_type === 'NIT'
                                                        ? 'border-orange-600 bg-orange-600 text-white shadow-sm'
                                                        : 'border-slate-200 bg-white text-slate-700 hover:bg-orange-50',
                                                ].join(' ')}
                                            >
                                                NIT
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    renewOperationKeyAfterFailedMutation();
                                                    identityLookupRequestRef.current += 1;
                                                    setData('customer', {
                                                        ...emptyCustomer('GT'),
                                                        consumidor_final: false,
                                                        doc_type: 'CUI',
                                                        doc_number: '',
                                                        name: '',
                                                        name_locked: false,
                                                        tax_lookup_verified_at: null,
                                                    });
                                                    clearCustomerTypeErrors();
                                                    setNitLookupMessage('');
                                                    setCustomerEditing(true);
                                                }}
                                                className={[
                                                    'rounded-full border px-4 py-2 text-sm font-semibold transition',
                                                    !data.customer.consumidor_final && data.customer.doc_type === 'CUI'
                                                        ? 'border-orange-600 bg-orange-600 text-white shadow-sm'
                                                        : 'border-slate-200 bg-white text-slate-700 hover:bg-orange-50',
                                                ].join(' ')}
                                            >
                                                CUI
                                            </button>
                                        </div>

                                        {data.customer.consumidor_final ? (
                                            <>
                                            <div className="grid gap-3 sm:grid-cols-2 2xl:grid-cols-3">
                                                <div className="relative">
                                                    <input
                                                        value={data.customer.name}
                                                        onChange={(event) => setCustomerField('name', event.target.value)}
                                                        onFocus={() => setCustomerSuggestionsOpen(true)}
                                                        onBlur={() => window.setTimeout(() => setCustomerSuggestionsOpen(false), 150)}
                                                        onKeyDown={handleCustomerKeyDown}
                                                        placeholder="Nombre"
                                                        className="h-10 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                                    />
                                                    {renderCustomerSuggestions()}
                                                </div>
                                                <input
                                                    value={data.customer.address}
                                                    onChange={(event) => setCustomerField('address', event.target.value)}
                                                    placeholder="Dirección"
                                                    className="h-10 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                                />
                                                <input
                                                    value={data.customer.address_reference}
                                                    onChange={(event) => setCustomerField('address_reference', event.target.value)}
                                                    placeholder="Referencia de ubicación"
                                                    className="h-10 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                                />
                                                <input
                                                    value={data.customer.phone}
                                                    onChange={(event) => setCustomerField('phone', event.target.value)}
                                                    placeholder="Teléfono"
                                                    className="h-10 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                                />
                                            </div>
                                            <div className="grid gap-3 md:grid-cols-2">
                                                <GuatemalaLocationSelects
                                                    department={data.customer.department}
                                                    municipality={data.customer.municipality}
                                                    onDepartmentChange={(value) => setCustomerField('department', value)}
                                                    onMunicipalityChange={(value) => setCustomerField('municipality', value)}
                                                    onLocationChange={setCustomerLocation}
                                                    departmentError={typedErrors['customer.department']}
                                                    municipalityError={typedErrors['customer.municipality']}
                                                    compact
                                                />
                                            </div>
                                            </>
                                        ) : (
                                            <>
                                                <div className="grid gap-3 sm:grid-cols-[180px_minmax(0,1fr)] 2xl:grid-cols-[180px_auto_1fr]">
                                                    <div className="relative">
                                                        <label className="block text-xs font-medium text-slate-600">
                                                            {guatemalaDocumentLabel}
                                                        </label>
                                                        <input
                                                            value={data.customer.doc_number}
                                                            onChange={(event) => {
                                                                setCustomerDocument(event.target.value);
                                                            }}
                                                            onFocus={() => setCustomerSuggestionsOpen(true)}
                                                            onBlur={() => window.setTimeout(() => setCustomerSuggestionsOpen(false), 150)}
                                                            onKeyDown={handleCustomerKeyDown}
                                                            placeholder={guatemalaDocumentLabel}
                                                            className="mt-1 h-10 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                                        />
                                                        {renderCustomerSuggestions()}
                                                    </div>
                                                    <div className="flex items-end">
                                                        <button
                                                            type="button"
                                                            onClick={lookupGuatemalaIdentity}
                                                            disabled={nitLookupLoading || !data.customer.doc_number}
                                                            className="h-10 rounded-xl bg-orange-600 px-4 text-sm font-semibold text-white shadow-sm hover:bg-orange-700 disabled:cursor-not-allowed disabled:opacity-60"
                                                        >
                                                            {nitLookupLoading ? 'Consultando...' : <>Consultar {guatemalaDocumentLabel}</>}
                                                        </button>
                                                    </div>
                                                    <div className="sm:col-span-2 2xl:col-span-1">
                                                        <label className="block text-xs font-medium text-slate-600">
                                                            Nombre
                                                        </label>
                                                        <input
                                                            value={data.customer.name}
                                                            readOnly
                                                            placeholder="Nombre obtenido automáticamente"
                                                            className="mt-1 h-10 w-full rounded-xl border-slate-200 bg-slate-100 text-sm text-slate-900 shadow-sm"
                                                        />
                                                    </div>
                                                </div>
                                                {nitLookupMessage && (
                                                    <div className="text-xs font-semibold text-slate-500">
                                                        {nitLookupMessage}
                                                    </div>
                                                )}
                                                <div className="grid gap-3 md:grid-cols-2">
                                                    <input
                                                        value={data.customer.address}
                                                        onChange={(event) => setCustomerField('address', event.target.value)}
                                                        placeholder="Dirección"
                                                        className="h-10 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                                    />
                                                    <input
                                                        value={data.customer.address_reference}
                                                        onChange={(event) => setCustomerField('address_reference', event.target.value)}
                                                        placeholder="Referencia de ubicación"
                                                        className="h-10 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                                    />
                                                    <input
                                                        value={data.customer.phone}
                                                        onChange={(event) => setCustomerField('phone', event.target.value)}
                                                        placeholder="Teléfono"
                                                        className="h-10 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                                    />
                                                </div>
                                                <div className="grid gap-3 md:grid-cols-2">
                                                    <GuatemalaLocationSelects
                                                        department={data.customer.department}
                                                        municipality={data.customer.municipality}
                                                        onDepartmentChange={(value) => setCustomerField('department', value)}
                                                        onMunicipalityChange={(value) => setCustomerField('municipality', value)}
                                                        onLocationChange={setCustomerLocation}
                                                        departmentError={typedErrors['customer.department']}
                                                        municipalityError={typedErrors['customer.municipality']}
                                                        compact
                                                    />
                                                </div>
                                            </>
                                        )}
                                    </div>
                                ) : (
                                    <div className="space-y-3">
                                        <div className="grid gap-3 sm:grid-cols-2 2xl:grid-cols-4">
                                            <div>
                                                <label className="block text-xs font-medium text-slate-600">
                                                    Tipo de documento
                                                </label>
                                                <select
                                                    value={data.customer.doc_type}
                                                    onChange={(event) => {
                                                        renewOperationKeyAfterFailedMutation();
                                                        const docType = event.target.value;
                                                        setData('customer', {
                                                            ...data.customer,
                                                            doc_type: docType,
                                                            doc_number: docType === 'Consumidor Final' ? '' : data.customer.doc_number,
                                                            name: docType === 'Consumidor Final' ? 'Consumidor Final' : data.customer.name,
                                                            tax_condition: docType === 'Consumidor Final' ? 'Consumidor Final' : data.customer.tax_condition,
                                                        });
                                                    }}
                                                    onKeyDown={handleCustomerKeyDown}
                                                    className="mt-1 h-10 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                                >
                                                    {arDocTypes.map((type) => (
                                                        <option key={type} value={type}>
                                                            {type}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                            <div>
                                                <label className="block text-xs font-medium text-slate-600">
                                                    Número
                                                </label>
                                                <input
                                                    value={data.customer.doc_number}
                                                    disabled={data.customer.doc_type === 'Consumidor Final'}
                                                    onChange={(event) => setCustomerDocument(event.target.value)}
                                                    onKeyDown={handleCustomerKeyDown}
                                                    className="mt-1 h-10 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100 disabled:bg-slate-100"
                                                />
                                            </div>
                                            <div className="md:col-span-2">
                                                <label className="block text-xs font-medium text-slate-600">
                                                    Razón social
                                                </label>
                                                <input
                                                    value={data.customer.name}
                                                    onChange={(event) => setCustomerField('name', event.target.value)}
                                                    onKeyDown={handleCustomerKeyDown}
                                                    className="mt-1 h-10 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                                />
                                            </div>
                                        </div>

                                        <div className="grid gap-3 sm:grid-cols-2 2xl:grid-cols-3">
                                            <select
                                                value={data.customer.tax_condition}
                                                onChange={(event) => setCustomerField('tax_condition', event.target.value)}
                                                className="h-10 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                            >
                                                {arTaxConditions.map((condition) => (
                                                    <option key={condition} value={condition}>
                                                        {condition}
                                                    </option>
                                                ))}
                                            </select>
                                            <input
                                                value={data.customer.address}
                                                onChange={(event) => setCustomerField('address', event.target.value)}
                                                placeholder="Dirección"
                                                className="h-10 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                            />
                                            <input
                                                value={data.customer.address_reference}
                                                onChange={(event) => setCustomerField('address_reference', event.target.value)}
                                                placeholder="Referencia de ubicación"
                                                className="h-10 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                            />
                                            <input
                                                value={data.customer.phone}
                                                onChange={(event) => setCustomerField('phone', event.target.value)}
                                                placeholder="Teléfono"
                                                className="h-10 w-full rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                            />
                                        </div>
                                    </div>
                                )}
                                        <div className="mt-3 flex justify-end">
                                            <button
                                                type="button"
                                                onClick={() => setCustomerEditing(false)}
                                                className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-700 shadow-sm hover:border-orange-200 hover:bg-orange-50 hover:text-orange-700"
                                            >
                                                Listo
                                            </button>
                                        </div>
                                    </>
                                )}

                                {customerError && (
                                    <div className="mt-2 text-sm font-medium text-red-600">
                                        {customerError}
                                    </div>
                                )}
                            </div>

                            <input
                                ref={searchInputRef}
                                autoFocus
                                value={search}
                                onChange={(event) => {
                                    setSearch(event.target.value);
                                    setErrorMessage('');
                                }}
                                onKeyDown={handleSearchKeyDown}
                                placeholder={t('pos.search_placeholder')}
                                className="mt-3 h-14 w-full rounded-2xl border border-slate-200 bg-white px-5 text-lg font-medium text-slate-900 shadow-sm outline-none transition focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                            />

                            <div className="relative mt-3 flex max-w-full flex-nowrap gap-2 overflow-x-auto pb-1 sm:flex-wrap sm:overflow-visible sm:pb-0">
                                <button
                                    type="button"
                                    onClick={() => {
                                        setSelectedCategoryId(null);
                                        setShowCategoryPicker(false);
                                        setCategorySearch('');
                                    }}
                                    className={`shrink-0 whitespace-nowrap rounded-full border px-3 py-1.5 text-sm font-semibold transition ${
                                        selectedCategoryId === null
                                            ? 'border-orange-600 bg-orange-600 text-white shadow-md shadow-orange-200'
                                            : 'border-slate-200 bg-white text-slate-600 shadow-sm hover:border-orange-200 hover:bg-orange-50 hover:text-orange-700'
                                    }`}
                                >
                                    {t('categories.all')}
                                </button>
                                {visibleCategoryChips.map((category) => (
                                    <button
                                        key={category.id}
                                        type="button"
                                        onClick={() => {
                                            setSelectedCategoryId(category.id);
                                            setShowCategoryPicker(false);
                                            setCategorySearch('');
                                        }}
                                        className={`shrink-0 whitespace-nowrap rounded-full border px-3 py-1.5 text-sm font-semibold transition ${
                                            selectedCategoryId === category.id
                                                ? 'border-orange-600 bg-orange-600 text-white shadow-md shadow-orange-200'
                                                : 'border-slate-200 bg-white text-slate-600 shadow-sm hover:border-orange-200 hover:bg-orange-50 hover:text-orange-700'
                                        }`}
                                    >
                                        {category.name}
                                    </button>
                                ))}
                                {categories.length > visibleCategoryChips.length && (
                                    <button
                                        type="button"
                                        onClick={() => setShowCategoryPicker((current) => !current)}
                                        className="shrink-0 whitespace-nowrap rounded-full border border-slate-200 bg-white px-3 py-1.5 text-sm font-semibold text-slate-600 shadow-sm transition hover:border-orange-200 hover:bg-orange-50 hover:text-orange-700"
                                    >
                                        Más categorías
                                    </button>
                                )}

                                {showCategoryPicker && (
                                    <div className="absolute left-0 top-full z-20 mt-2 w-full max-w-md rounded-2xl border border-slate-200 bg-white p-3 shadow-xl">
                                        <input
                                            value={categorySearch}
                                            onChange={(event) => setCategorySearch(event.target.value)}
                                            placeholder="Buscar categoría"
                                            className="h-10 w-full rounded-xl border border-slate-200 px-3 text-sm font-medium text-slate-900 outline-none transition focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                            autoFocus
                                        />
                                        <div className="mt-2 max-h-64 overflow-y-auto">
                                            {categorySearchResults.length === 0 ? (
                                                <div className="px-3 py-2 text-sm text-slate-500">No hay categorías.</div>
                                            ) : (
                                                categorySearchResults.map((category) => (
                                                    <button
                                                        key={category.id}
                                                        type="button"
                                                        onClick={() => {
                                                            setSelectedCategoryId(category.id);
                                                            setShowCategoryPicker(false);
                                                            setCategorySearch('');
                                                        }}
                                                        className={`block w-full rounded-xl px-3 py-2 text-left text-sm font-semibold transition ${
                                                            selectedCategoryId === category.id
                                                                ? 'bg-orange-50 text-orange-700'
                                                                : 'text-slate-700 hover:bg-slate-50'
                                                        }`}
                                                    >
                                                        {category.name}
                                                    </button>
                                                ))
                                            )}
                                        </div>
                                    </div>
                                )}
                            </div>
                        </div>

                        <div className="min-h-[320px] p-4 2xl:min-h-0 2xl:flex-1 2xl:overflow-y-auto">
                            {(errorMessage || errors.document_type || errors.items || errors.note || customerError || paymentsError || cashRegisterError) && (
                                <div className="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-700">
                                    <div>{errorMessage || errors.document_type || errors.items || errors.note || customerError || paymentsError || cashRegisterError}</div>
                                </div>
                            )}

                            {message && (
                                <div className="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-700">
                                    {message}
                                </div>
                            )}
                            {pendingPrintUrl && (
                                <a className="mb-4 inline-block text-sm font-medium text-orange-700 underline"
                                    href={pendingPrintUrl} target="_blank" rel="noopener noreferrer">
                                    Abrir documento de la última venta
                                </a>
                            )}

                            <div className="mb-3 flex justify-end">
                                <div className="inline-flex rounded-lg border border-slate-200 bg-white p-1" role="group" aria-label="Vista de productos">
                                    <button
                                        type="button"
                                        onClick={() => changeProductViewMode('grid')}
                                        aria-pressed={productViewMode === 'grid'}
                                        title="Ver productos como tarjetas"
                                        className={`rounded-md px-3 py-1.5 text-xs font-semibold transition ${
                                            productViewMode === 'grid'
                                                ? 'bg-orange-600 text-white shadow-sm'
                                                : 'text-slate-600 hover:bg-orange-50 hover:text-orange-700'
                                        }`}
                                    >
                                        Tarjetas
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => changeProductViewMode('list')}
                                        aria-pressed={productViewMode === 'list'}
                                        title="Ver productos como lista"
                                        className={`rounded-md px-3 py-1.5 text-xs font-semibold transition ${
                                            productViewMode === 'list'
                                                ? 'bg-orange-600 text-white shadow-sm'
                                                : 'text-slate-600 hover:bg-orange-50 hover:text-orange-700'
                                        }`}
                                    >
                                        Lista
                                    </button>
                                </div>
                            </div>

                            {showingRecentProducts && (
                                <h2 className="mb-3 text-sm font-semibold uppercase text-slate-500">
                                    {t('pos.recent_products')}
                                </h2>
                            )}

                            {!search && !selectedCategoryId && currentRecentProducts.length === 0 && (
                                <div className="rounded-xl border border-dashed border-slate-300 p-8 text-center text-slate-500">
                                    {t('pos.no_recent_products')}
                                </div>
                            )}

                            {productSearchLoading && (
                                <div className="rounded-xl border border-orange-100 bg-orange-50 p-4 text-center text-sm font-semibold text-orange-700">
                                    Buscando productos...
                                </div>
                            )}

                            {(search || selectedCategoryId) && productSearchTouched && !productSearchLoading && productsToShow.length === 0 && (
                                <div className="rounded-xl border border-dashed border-slate-300 p-8 text-center text-slate-500">
                                    {t('pos.no_products_found')}
                                </div>
                            )}

                            <div className={productViewMode === 'grid'
                                ? 'grid grid-cols-1 gap-3 sm:grid-cols-2 2xl:grid-cols-3 min-[1700px]:grid-cols-4'
                                : 'divide-y divide-slate-100 overflow-hidden rounded-xl border border-slate-200 bg-white'}>
                                {productsToShow.map((product) => {
                                    const availableStock = validPhysicalQuantity(product.available_stock ?? product.stock);
                                    const reservedStock = validPhysicalQuantity(product.reserved_stock ?? '0');
                                    const outOfStock = compareQuantity(availableStock, '0') !== 1;
                                    const disabledByStock = !allow_negative_stock && outOfStock;
                                    const lowStock =
                                        compareQuantity(availableStock, '0') === 1
                                        && product.min_stock !== null
                                        && compareQuantity(availableStock, product.min_stock) !== 1;
                                    const otherBranchesSummary = otherBranchStockSummary(product);

                                    const stockLabel = disabledByStock
                                        ? t('stock_warning.out_of_stock')
                                        : outOfStock
                                          ? `Disponible ${formatQuantity(availableStock)}`
                                          : lowStock
                                          ? `${t('stock_warning.low_stock')} (${formatQuantity(availableStock)})`
                                          : `Disponible ${formatQuantity(availableStock)}`;
                                    const stockClass = disabledByStock
                                        ? 'font-semibold text-red-600'
                                        : outOfStock
                                          ? 'font-semibold text-amber-600'
                                          : lowStock
                                          ? 'font-semibold text-orange-600'
                                          : 'text-slate-700';

                                    return productViewMode === 'grid' ? (
                                        <button
                                            key={product.id}
                                            type="button"
                                            disabled={disabledByStock || processing}
                                            onClick={() => handleProductResultClick(product)}
                                            className="flex items-stretch gap-3 rounded-2xl border border-slate-200 bg-white p-3 text-left shadow-[0_4px_18px_rgba(15,23,42,0.05)] transition-all duration-200 hover:-translate-y-0.5 hover:border-orange-200 hover:shadow-[0_12px_28px_rgba(15,23,42,0.10)] disabled:cursor-not-allowed disabled:bg-slate-50 disabled:opacity-70"
                                        >
                                            {use_product_images && product.image_url ? (
                                                <img
                                                    src={getProductImageUrl(product.image_url, 200) ?? ''}
                                                    alt={product.name}
                                                    loading="lazy"
                                                    className="h-20 w-20 shrink-0 rounded-xl object-cover 2xl:h-24 2xl:w-24"
                                                />
                                            ) : null}

                                            <div className="flex min-w-0 flex-1 flex-col justify-between">
                                                <div>
                                                    <h3 className="line-clamp-2 text-sm font-semibold leading-5 text-slate-900" title={product.name}>
                                                        {product.name}
                                                    </h3>
                                                    <div className="mt-1 whitespace-nowrap text-right text-sm font-bold text-slate-900">
                                                        {formatCurrency(product.sale_price, country)}
                                                    </div>
                                                </div>

                                                <div className="truncate text-xs text-slate-500" title={product.barcode || product.code || ''}>
                                                    {product.barcode || product.code || t('common.code')}
                                                </div>

                                                <div className="flex items-center justify-between gap-2 text-xs">
                                                    <span className={stockClass}>{stockLabel}</span>
                                                    {compareQuantity(reservedStock, '0') === 1 && <span className="text-slate-500">Reservado {formatQuantity(reservedStock)}</span>}
                                                    {product.location && <span className="truncate text-slate-500">{product.location}</span>}
                                                </div>
                                                {otherBranchesSummary && (
                                                    <>
                                                        <div className="mt-1 truncate text-[11px] font-medium text-orange-900" title="Disponibilidad Sucursales">
                                                            Disponibilidad Sucursales:
                                                        </div>
                                                        <div className="mt-1 truncate text-[11px] font-medium text-orange-600" title={otherBranchesSummary}>
                                                            {otherBranchesSummary}
                                                        </div>
                                                    </>
                                                )}
                                            </div>
                                        </button>
                                    ) : (
                                        <button
                                            key={product.id}
                                            type="button"
                                            disabled={disabledByStock || processing}
                                            onClick={() => handleProductResultClick(product)}
                                            className="flex w-full items-center gap-3 px-3 py-2.5 text-left transition-colors hover:bg-orange-50 focus:outline-none focus-visible:bg-orange-50 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-orange-400 disabled:cursor-not-allowed disabled:bg-slate-50 disabled:opacity-70"
                                        >
                                            {use_product_images && product.image_url ? (
                                                <img
                                                    src={getProductImageUrl(product.image_url, 200) ?? ''}
                                                    alt={product.name}
                                                    loading="lazy"
                                                    className="h-12 w-12 shrink-0 rounded-lg object-cover sm:h-14 sm:w-14"
                                                />
                                            ) : null}

                                            <div className="min-w-0 flex-1">
                                                <div className="flex min-w-0 items-start justify-between gap-3">
                                                    <h3 className="line-clamp-2 text-sm font-semibold leading-5 text-slate-900" title={product.name}>
                                                        {product.name}
                                                    </h3>
                                                    <div className="shrink-0 whitespace-nowrap text-right text-sm font-bold text-slate-900">
                                                        {formatCurrency(product.sale_price, country)}
                                                    </div>
                                                </div>

                                                <div className="mt-0.5 truncate text-xs text-slate-500" title={product.barcode || product.code || ''}>
                                                    {product.barcode || product.code || t('common.code')}
                                                </div>

                                                <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs">
                                                    <span className={stockClass}>{stockLabel}</span>
                                                    {compareQuantity(reservedStock, '0') === 1 && <span className="text-slate-500">Reservado {formatQuantity(reservedStock)}</span>}
                                                    {product.location && <span className="truncate text-slate-500">{product.location}</span>}
                                                </div>
                                                {otherBranchesSummary && (
                                                    <div className="mt-1 truncate text-[11px] font-medium text-orange-700" title={otherBranchesSummary}>
                                                        Otras sucursales: {otherBranchesSummary}
                                                    </div>
                                                )}
                                            </div>
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    </section>

                    <form
                        onSubmit={(event) => event.preventDefault()}
                        className="flex min-w-0 flex-col rounded-2xl border border-slate-200 bg-white shadow-[0_8px_30px_rgba(15,23,42,0.08)] 2xl:max-h-[calc(100vh-6.5rem)]"
                    >
                        <header className="rounded-t-2xl border-b border-slate-800 bg-slate-950 p-4">
                            <div className="flex items-start justify-between gap-3">
                                <div>
                                    <h2 className="text-xl font-semibold text-white">
                                        {t('cart.title')}
                                    </h2>
                                    <p className="text-sm text-slate-400">
                                        {formatQuantity(cartItemsCount)} {t('unit.units')} | {cart.length} {t('unit.products')}
                                    </p>
                                    {pageProps.branches_enabled && pageProps.active_branch && (
                                        <p className="mt-1 text-xs font-semibold text-orange-400">
                                            Sucursal activa: {pageProps.active_branch.name}
                                        </p>
                                    )}
                                </div>
                                <div className="flex flex-wrap justify-end gap-2">
                                    {canApplyDiscount && (useReservationV2 || discountEligibleSubtotal > 0)
                                        && !reservationV2Blocked && !reservationFiscalLocked
                                        && !(reservation_commercial_v2 && requiresCreditInvoiceContractVerification) && (
                                        <button
                                            type="button"
                                            onClick={() => openDiscountModal()}
                                            className="rounded-lg border border-orange-500/40 bg-orange-500/15 px-3 py-2 text-sm font-semibold text-orange-300 hover:bg-orange-500/25"
                                        >
                                        {useReservationV2 ? 'Descuento general adicional' : 'Aplicar descuento'}
                                        </button>
                                    )}
                                    {canEditReservationGeneral && (
                                        <>
                                            <button type="button" onClick={() => openDiscountModal(true)}
                                                className="rounded-lg border border-orange-500/40 px-3 py-2 text-sm font-semibold text-orange-300 hover:bg-orange-500/25">
                                                Descuento general heredado
                                            </button>
                                            {reservationGeneralDiscount && (
                                                <button type="button" onClick={() => {
                                                    renewOperationKeyAfterFailedMutation();
                                                    setReservationGeneralDiscount(null);
                                                }} className="rounded-lg px-3 py-2 text-sm font-semibold text-orange-300 hover:bg-orange-500/25">
                                                    Restaurar descuento general
                                                </button>
                                            )}
                                        </>
                                    )}
                                    <button
                                        type="button"
                                        onClick={requestClearSale}
                                        className="rounded-lg px-3 py-2 text-sm font-semibold text-red-300 hover:bg-red-500/15 hover:text-red-200"
                                    >
                                        Limpiar venta
                                    </button>
                                </div>
                            </div>
                        </header>

                        <div className="min-h-[260px] p-3 2xl:min-h-0 2xl:flex-1 2xl:overflow-y-auto">
                            {cart.length === 0 && (
                                <div className="flex h-full items-center justify-center rounded-xl border border-dashed border-slate-300 p-6 text-center text-slate-500">
                                    {t('cart.empty')}
                                </div>
                            )}

                            <div>
                                {cart.map((item) => {
                                    const compactReservation = item.credit_line_id != null && (reservationV2Blocked
                                        || (reservation_commercial_v2 && (!creditInvoiceContractsVerified || (useReservationV2 && isSnapshotItem(item)))));
                                    const previewLine = definitiveFor(item);
                                    const definitive = previewLine?.definitive;
                                    const original = previewLine?.plan?.original;
                                    const contract = item.credit_line_id == null ? undefined : creditInvoiceContracts[item.credit_line_id];
                                    const priceEdited = item.reservation_commercial?.unit_price !== undefined;
                                    const lineDiscountEdited = item.reservation_commercial?.line_discount !== undefined;
                                    const reservationMoneyLabel = (value: string | null | undefined) =>
                                        value == null ? '—' : formatCurrency(Number(value), country);
                                    const reservationChanges = [
                                        priceEdited ? 'Precio editado' : null,
                                        lineDiscountEdited ? (definitive ? `Desc. línea ${reservationMoneyLabel(definitive.line_discount)}` : 'Desc. línea editado') : null,
                                        definitive?.replacement_general_discount !== undefined
                                            ? 'Desc. heredado modificado'
                                            : reservationGeneralDiscount && !definitive ? 'Desc. heredado por confirmar' : null,
                                        Number(definitive?.additional_general_discount ?? 0) > 0
                                            ? 'Desc. general aplicado'
                                            : discount && !definitive ? 'Desc. general por confirmar' : null,
                                    ].filter(Boolean).join(' · ');
                                    const lineId = cartLineId(item);
                                    const quantityEdit = quantityEdits[lineId];
                                    const quantityMessage = quantityEdit
                                        ? quantityEdit.error
                                        : quantityError(item.quantity, Boolean(item.product.allow_decimal_quantity));
                                    const quantityMessageId = `pos-quantity-error-${encodeURIComponent(lineId)}`;
                                    return <div
                                        key={cartLineId(item)}
                                        className="space-y-2 border-b border-slate-100 py-2 last:border-b-0"
                                    >
                                        <div className="flex min-w-0 items-start justify-between gap-2">
                                            <div className="min-w-0 text-[13px]">
                                                {!compactReservation && (
                                                    <div className="truncate text-[11px] font-normal text-gray-500" title={item.product.barcode || item.product.code || ''}>
                                                        {item.product.barcode || item.product.code || t('common.code')}
                                                    </div>
                                                )}
                                                <div className="line-clamp-2 break-words font-semibold leading-4 text-slate-900" title={item.product.name}>
                                                    {item.product.name}
                                                </div>
                                            </div>
                                            {(compactReservation || item.credit_receipt_number) && (
                                                <span className="shrink-0 rounded-full bg-orange-50 px-2 py-0.5 text-xs font-semibold text-orange-700">
                                                    {compactReservation
                                                        ? `Reserva ${item.credit_receipt_number || `#${item.credit_line_id}`}`
                                                        : item.credit_receipt_number}
                                                </span>
                                            )}
                                        </div>

                                        <div className={compactReservation
                                            ? 'flex flex-wrap items-center justify-between gap-1 sm:grid sm:grid-cols-[auto_minmax(0,1fr)_auto] sm:gap-x-2'
                                            : 'grid grid-cols-1 items-start gap-2 sm:grid-cols-[auto_minmax(0,1fr)_auto]'}>
                                            <div className="flex shrink-0 flex-col">
                                                <div className="flex items-center">
                                                    <button
                                                        type="button"
                                                        disabled={processing}
                                                        onClick={() => changeQuantity(cartLineId(item), -1)}
                                                        className={`h-9 ${compactReservation ? 'w-7 sm:w-9' : 'w-9'} rounded-l-md border border-slate-300 text-base font-semibold text-slate-700 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50`}
                                                    >
                                                        -
                                                    </button>
                                                    <input
                                                        type="text"
                                                        min={item.product.allow_decimal_quantity ? '0.0001' : '1'}
                                                        max={addQuantity(
                                                            validPhysicalQuantity(item.product.available_stock ?? item.product.stock),
                                                            reservedCreditQuantity(item),
                                                        ) ?? undefined}
                                                        step={item.product.allow_decimal_quantity ? '0.0001' : '1'}
                                                        inputMode={item.product.allow_decimal_quantity ? 'decimal' : 'numeric'}
                                                        pattern={item.product.allow_decimal_quantity ? '[0-9]*[.,]?[0-9]*' : '[0-9]*'}
                                                        value={quantityEdit?.text ?? item.quantity}
                                                        onChange={(event) => {
                                                            if (reservationFiscalLocked) return;
                                                            const text = event.currentTarget.value;
                                                            if (item.product.allow_decimal_quantity) {
                                                                pendingQuantityAction.current = null;
                                                                setQuantityEdit(lineId, { text, error: null });
                                                            } else {
                                                                updateQuantity(lineId, text);
                                                            }
                                                        }}
                                                        onBlur={() => { confirmQuantityEdit(lineId); }}
                                                        onKeyDown={(event) => {
                                                            if (event.key === 'Enter' && item.product.allow_decimal_quantity) {
                                                                event.preventDefault();
                                                                confirmQuantityEdit(lineId);
                                                            }
                                                        }}
                                                        onWheel={(event) => event.currentTarget.blur()}
                                                        aria-label={compactReservation ? `Cantidad de ${item.product.name}` : undefined}
                                                        aria-invalid={Boolean(quantityMessage)}
                                                        aria-describedby={quantityMessage ? quantityMessageId : undefined}
                                                        className={`h-9 ${compactReservation ? 'w-12 sm:w-20' : 'w-20'} border-y bg-white text-center text-sm font-semibold text-slate-900 outline-none focus:ring-2 focus:ring-orange-500 ${
                                                            quantityMessage ? 'border-red-300 text-red-700' : 'border-slate-300'
                                                        }`}
                                                    />
                                                    <button
                                                        type="button"
                                                        disabled={processing}
                                                        onClick={() => changeQuantity(cartLineId(item), 1)}
                                                        className={`h-9 ${compactReservation ? 'w-7 sm:w-9' : 'w-9'} rounded-r-md border border-slate-300 text-base font-semibold text-slate-700 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50`}
                                                    >
                                                        +
                                                    </button>
                                                </div>
                                            </div>

                                            {compactReservation ? (
                                                <span title="Precio unitario definitivo" className="whitespace-nowrap text-center text-xs font-semibold text-slate-800 sm:text-left sm:text-sm">
                                                    {reservationMoneyLabel(definitive?.unit_price)}
                                                </span>
                                            ) : <div className="flex min-w-0 flex-col gap-0.5">
                                                {price_types.length > 1 && (item.credit_line_id == null || (creditInvoiceContractsVerified && creditInvoiceContracts[item.credit_line_id]?.snapshot_version !== 1)) && (
                                                    <select
                                                        value={item.price_type_id ?? ''}
                                                        onChange={(event) => changeLinePriceType(cartLineId(item), Number(event.target.value))}
                                                        className="h-8 rounded-lg border-slate-200 bg-white text-xs font-semibold text-slate-700 focus:border-orange-400 focus:ring-2 focus:ring-orange-100"
                                                    >
                                                        {price_types.map((priceType) => (
                                                            <option key={priceType.id} value={priceType.id}>
                                                                {priceType.name}
                                                            </option>
                                                        ))}
                                                    </select>
                                                )}
                                                <div className="flex items-center gap-1.5">
                                                    {item.manual_price && (item.credit_line_id == null || (creditInvoiceContractsVerified && creditInvoiceContracts[item.credit_line_id]?.snapshot_version !== 1)) ? (
                                                        <input
                                                            type="number"
                                                            min="0.01"
                                                            step="0.01"
                                                            value={item.unit_price}
                                                            onChange={(event) => updateManualPrice(cartLineId(item), event.target.value)}
                                                            className="h-8 w-24 rounded-lg border-slate-200 bg-white text-right text-xs font-semibold text-slate-900 focus:border-orange-400 focus:ring-2 focus:ring-orange-100"
                                                        />
                                                    ) : (
                                                        <span className="whitespace-nowrap text-xs font-semibold text-slate-700">
                                                            {useReservationV2
                                                                ? (definitiveFor(item) ? formatCurrency(Number(definitiveFor(item)!.definitive.unit_price), country) : '—')
                                                                : formatCurrency(Number(item.unit_price), country)}
                                                        </span>
                                                    )}
                                                    <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600">
                                                        {priceSourceLabel(item.price_source)}
                                                    </span>
                                                </div>
                                                {item.price_warning && (
                                                    <p className="text-[11px] font-semibold text-amber-600">{item.price_warning}</p>
                                                )}
                                                {item.credit_line_id && (() => {
                                                    const contract = creditInvoiceContracts[item.credit_line_id];
                                                    const preview = creditInvoicePreviews[item.credit_line_id];
                                                    const commercial = creditInvoiceCommercialFor(item);

                                                    return (
                                                        <div className="space-y-1 text-[11px] text-slate-500">
                                                            <p>
                                                                Reserva {item.credit_receipt_number ?? `#${item.credit_line_id}`} · Precio original {formatCurrency(Number(item.original_price), country)}
                                                            </p>
                                                            {!creditInvoiceContractsVerified && creditInvoiceContractStatus !== 'error' && <p className="font-semibold text-sky-700">Cargando desglose de la reserva…</p>}
                                                            {contract?.commercial.monetary_allocation_state === 'historical' && <p>Reserva histórica: se conserva el cálculo comercial anterior.</p>}
                                                            {contract?.commercial.monetary_allocation_state === 'incomplete' && <p className="font-semibold text-amber-700">La reserva no tiene desglose monetario suficiente para vista previa.</p>}
                                                            {!useReservationV2 && preview?.status === 'loading' && <p className="font-semibold text-sky-700">Actualizando vista previa…</p>}
                                                            {!useReservationV2 && preview?.status === 'error' && <p className="font-semibold text-red-700">{preview.error}</p>}
                                                            {!useReservationV2 && commercial && (Number(commercial.line_discount) > 0 || Number(commercial.general_discount) > 0) && (
                                                                <div className="rounded-lg border border-orange-100 bg-orange-50/60 px-2 py-1.5 text-slate-600">
                                                                    <div className="flex justify-between gap-2"><span>Bruto</span><strong>{formatCurrency(Number(commercial.gross), country)}</strong></div>
                                                                    {Number(commercial.line_discount) > 0 && (
                                                                        <div className="flex justify-between gap-2 text-orange-700"><span>Desc. línea</span><strong>-{formatCurrency(Number(commercial.line_discount), country)}</strong></div>
                                                                    )}
                                                                    {Number(commercial.general_discount) > 0 && (
                                                                        <div className="flex justify-between gap-2 text-orange-700"><span>Desc. general reserva</span><strong>-{formatCurrency(Number(commercial.general_discount), country)}</strong></div>
                                                                    )}
                                                                    <div className="flex justify-between gap-2 font-semibold text-slate-900"><span>Neto seleccionado</span><strong>{formatCurrency(Number(commercial.net), country)}</strong></div>
                                                                </div>
                                                            )}
                                                        </div>
                                                    );
                                                })()}
                                                {item.manual_price && manualPriceError(item, manualPricePolicy) && (
                                                    <p className="text-[11px] font-semibold text-red-600">
                                                        {manualPriceError(item, manualPricePolicy)}
                                                    </p>
                                                )}
                                                {canUseManualPrice && !reservationV2Blocked && (canEditReservationTerms(item) || item.credit_line_id == null || (creditInvoiceContractsVerified && !isSnapshotItem(item))) && (
                                                    <button
                                                        type="button"
                                                        onClick={() => openManualPriceModal(cartLineId(item))}
                                                        className="self-start text-[11px] font-semibold text-orange-600 hover:text-orange-700"
                                                    >
                                                        {item.manual_price || item.reservation_commercial?.unit_price !== undefined ? 'Editar precio manual' : 'Cambiar precio'}
                                                    </button>
                                                )}
                                                {item.manual_price && (item.credit_line_id == null || (creditInvoiceContractsVerified && creditInvoiceContracts[item.credit_line_id]?.snapshot_version !== 1)) && (
                                                    <button
                                                        type="button"
                                                        onClick={() => resetLinePrice(cartLineId(item))}
                                                        className="self-start text-[11px] font-semibold text-slate-500 hover:text-slate-700"
                                                    >
                                                        Restablecer
                                                    </button>
                                                )}
                                                {canApplyDiscount && !reservationV2Blocked && (canEditReservationTerms(item) || item.credit_line_id == null || (creditInvoiceContractsVerified && !isSnapshotItem(item))) && (
                                                    <button
                                                        type="button"
                                                        onClick={() => openLineDiscountModal(cartLineId(item))}
                                                        className="self-start text-[11px] font-semibold text-orange-600 hover:text-orange-700"
                                                    >
                                                        {lineDiscountAmount(item) > 0 || item.reservation_commercial?.line_discount ? 'Editar descuento de línea' : 'Descuento de línea'}
                                                    </button>
                                                )}
                                                {!isSnapshotItem(item) && lineDiscountAmount(item) > 0 && (
                                                    <div className="flex flex-wrap gap-x-2 text-[11px] font-semibold text-orange-700">
                                                        <span>Descuento: -{formatCurrency(lineDiscountAmount(item), country)}</span>
                                                        {canApplyDiscount && (item.credit_line_id == null || (creditInvoiceContractsVerified && creditInvoiceContracts[item.credit_line_id]?.snapshot_version !== 1)) && (
                                                            <button type="button" onClick={() => clearLineDiscount(cartLineId(item))} className="text-slate-500 hover:text-slate-700">Quitar</button>
                                                        )}
                                                    </div>
                                                )}
                                            </div>}

                                            <div className={compactReservation
                                                ? 'flex items-center justify-end gap-0.5 sm:gap-2'
                                                : 'flex w-full items-center justify-start gap-2 sm:w-auto sm:shrink-0 sm:justify-end sm:pt-1'}>
                                                <div className="text-right text-sm font-semibold text-slate-900">
                                                    {!compactReservation && !useReservationV2 && lineDiscountAmount(item) > 0 && (
                                                        <div className="text-[11px] font-medium text-slate-500">{formatCurrency(lineSubtotal(item), country)} - {formatCurrency(lineDiscountAmount(item), country)}</div>
                                                    )}
                                                    <div className="whitespace-nowrap" title={compactReservation ? 'Subtotal definitivo' : undefined}>{useReservationV2 || compactReservation
                                                        ? reservationMoneyLabel(definitive?.net)
                                                        : item.credit_line_id != null && !creditInvoiceContractsVerified
                                                        ? (creditInvoiceContractStatus === 'error' ? 'No disponible' : 'Calculando…')
                                                        : item.credit_line_id != null && creditInvoiceContracts[item.credit_line_id]?.snapshot_version === 1
                                                            ? (creditInvoiceCommercialFor(item)
                                                                ? formatCurrency(Number(creditInvoiceCommercialFor(item)!.net), country)
                                                                : 'Calculando…')
                                                            : formatCurrency(lineSubtotal(item) - lineDiscountAmount(item), country)}</div>
                                                </div>

                                                <button
                                                    type="button"
                                                    title="Eliminar producto"
                                                    aria-label="Eliminar producto"
                                                    disabled={processing}
                                                    onClick={() => removeProduct(cartLineId(item))}
                                                    className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-base text-transparent hover:bg-red-50 hover:[&>svg]:text-red-700 disabled:cursor-not-allowed disabled:opacity-50"
                                                >
                                                    <svg
                                                        aria-hidden="true"
                                                        viewBox="0 0 24 24"
                                                        fill="none"
                                                        stroke="currentColor"
                                                        strokeWidth="2"
                                                        strokeLinecap="round"
                                                        strokeLinejoin="round"
                                                        className="h-5 w-5 text-red-500 transition"
                                                    >
                                                        <path d="M3 6h18" />
                                                        <path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2" />
                                                        <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" />
                                                        <path d="M10 11v6" />
                                                        <path d="M14 11v6" />
                                                    </svg>
                                                </button>
                                            </div>
                                        </div>
                                        {compactReservation && (
                                            <>
                                                <p className="text-[11px] leading-4 text-slate-500">{reservationChanges || 'Sin cambios'}</p>
                                                <div className="flex flex-wrap items-start gap-x-3 gap-y-1 text-[11px] font-semibold">
                                                    {canEditReservationTerms(item) && canUseManualPrice && (
                                                        <button type="button" className="text-orange-600 hover:text-orange-700"
                                                            onClick={() => openManualPriceModal(cartLineId(item))}>Cambiar precio</button>
                                                    )}
                                                    {canEditReservationTerms(item) && canApplyDiscount && (
                                                        <button type="button" className="text-orange-600 hover:text-orange-700"
                                                            onClick={() => openLineDiscountModal(cartLineId(item))}>Descuento</button>
                                                    )}
                                                    {canEditReservationTerms(item) && (priceEdited || lineDiscountEdited) && (
                                                        <button type="button" title="Restaurar precio y descuento de línea heredados"
                                                            className="text-slate-600 hover:text-slate-900"
                                                            onClick={() => updateReservationTerms(item, { unit_price: undefined, line_discount: undefined })}>Restaurar</button>
                                                    )}
                                                    <details key={creditInvoiceContractRefresh} className="group min-w-0 text-slate-500 open:basis-full">
                                                        <summary className="cursor-pointer">
                                                            <span className="group-open:hidden">Ver detalle</span>
                                                            <span className="hidden group-open:inline">Ocultar detalle</span>
                                                        </summary>
                                                        <dl className="mt-1 grid gap-x-4 gap-y-1 border-t border-slate-100 pt-2 font-normal sm:grid-cols-2">
                                                            {[
                                                                ['Precio heredado', original?.unit_price ?? contract?.unit_price],
                                                                ['Descuento de línea heredado', original?.line_discount],
                                                                ['Descuento general heredado', original?.general_discount],
                                                                ...(definitive?.replacement_general_discount !== undefined
                                                                    ? [['Descuento general sustituto', definitive.replacement_general_discount]] : []),
                                                                ['Precio definitivo', definitive?.unit_price],
                                                                ['Descuento de línea definitivo', definitive?.line_discount],
                                                                ['Descuento general adicional', definitive?.additional_general_discount],
                                                                ['Importe original consumido', original?.net],
                                                                ['Saldo original pendiente', contract?.commercial.pending?.net],
                                                            ].map(([label, amount]) => (
                                                                <div key={label} className="flex items-baseline justify-between gap-2">
                                                                    <dt>{label}</dt>
                                                                    <dd className="whitespace-nowrap font-medium text-slate-700">{reservationMoneyLabel(amount)}</dd>
                                                                </div>
                                                            ))}
                                                        </dl>
                                                        {canEditReservationTerms(item) && priceEdited && lineDiscountEdited && (
                                                            <div className="mt-2 flex flex-wrap gap-x-3 gap-y-1">
                                                                <button type="button" className="hover:text-slate-900"
                                                                    onClick={() => restoreReservationTerm(item, 'unit_price')}>Restaurar solo precio</button>
                                                                <button type="button" className="hover:text-slate-900"
                                                                    onClick={() => restoreReservationTerm(item, 'line_discount')}>Restaurar solo descuento de línea</button>
                                                            </div>
                                                        )}
                                                    </details>
                                                </div>
                                            </>
                                        )}
                                        {quantityMessage && (
                                            <p id={quantityMessageId} className="w-full break-words text-left text-xs font-semibold text-red-600">
                                                {quantityMessage}
                                            </p>
                                        )}
                                    </div>;
                                })}
                            </div>
                        </div>

                        <footer className="border-t border-slate-200 bg-slate-50/70 p-4">
                            {!hasOpenCashRegister && (
                                <div className="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-800">
                                    <span>No hay caja abierta. Abre caja para registrar ventas.</span>
                                    <Link href={route('cash-register.index')} className="rounded-lg bg-amber-100 px-3 py-1 text-xs font-bold text-amber-900 hover:bg-amber-200">
                                        Abrir caja
                                    </Link>
                                </div>
                            )}
                            <div className="flex items-end justify-between">
                                <span className="text-sm font-semibold uppercase text-slate-500">
                                    {discount ? 'Total final' : t('common.total')}
                                </span>
                                <span className="whitespace-nowrap text-4xl font-bold tracking-normal text-slate-900">
                                    {requiresCreditInvoiceContractVerification || snapshotCommercialUnavailable
                                        ? (creditInvoiceContractStatus === 'error' ? 'No disponible' : 'Calculando…')
                                        : formatCurrency(total, country)}
                                </span>
                            </div>
                            {discount && (
                                <div className="mt-3 space-y-1 rounded-xl border border-orange-100 bg-white px-4 py-3 text-sm">
                                    <div className="flex justify-between gap-3 text-slate-600">
                                        <span>Total antes</span>
                                        <strong className="whitespace-nowrap text-slate-900">
                                            {displayedMoney(subtotalBeforeDiscount)}
                                        </strong>
                                    </div>
                                    <div className="flex justify-between gap-3 text-orange-700">
                                    <span>{useReservationV2 ? 'Descuento adicional' : 'Descuento'}</span>
                                        <strong className="whitespace-nowrap">
                                            {awaitingCartPreview ? '—' : `-${formatCurrency(discountAmount, country)}`}
                                        </strong>
                                    </div>
                                    <div className="flex justify-between gap-3 text-slate-950">
                                        <span>Total final</span>
                                        <strong className="whitespace-nowrap">
                                            {displayedMoney(total)}
                                        </strong>
                                    </div>
                                    <div className="flex items-center justify-between gap-3 pt-1 text-xs text-slate-500">
                                        <span className="truncate">Motivo: {discount.reason}</span>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                if (!reservationFiscalLocked) {
                                                    renewOperationKeyAfterFailedMutation();
                                                    setDiscount(null);
                                                }
                                            }}
                                            className="shrink-0 font-semibold text-red-600 hover:text-red-700"
                                        >
                                            Quitar
                                        </button>
                                    </div>
                                    {activeDiscountError && (
                                        <div className="text-xs font-semibold text-red-600">
                                            {activeDiscountError}
                                        </div>
                                    )}
                                </div>
                            )}

                            {!isQuotationEditMode && <button
                                type="button"
                                onClick={openCheckout}
                                disabled={cart.length === 0 || processing || requiresCreditInvoiceContractVerification || snapshotCommercialUnavailable || (!hasOpenCashRegister && !credit_available && !credit_sales_available) || hasInvalidCartQuantities || noAvailableDocumentTypes}
                                className="mt-4 h-14 w-full rounded-xl bg-gradient-to-r from-orange-600 via-orange-500 to-amber-500 text-lg font-semibold text-white shadow-lg shadow-orange-200 transition-all duration-200 hover:-translate-y-0.5 hover:from-orange-700 hover:via-orange-600 hover:to-amber-600 active:scale-[0.98] disabled:cursor-not-allowed disabled:bg-none disabled:bg-slate-300 disabled:shadow-none"
                            >
                                {isFelProcessing ? 'Certificando FEL...' : (processing ? t('pos.finalizing') : t('pos.finalize_sale'))}
                            </button>}
                            {pageProps.enabled_modules?.includes('pos') && (pageProps.auth?.user?.is_super_admin || pageProps.auth?.permissions?.includes('quotations.create')) && <button type="button" onClick={openQuotation} disabled={cart.length === 0 || processing || hasInvalidCartQuantities} className="mt-2 h-11 w-full rounded-xl border border-orange-300 bg-white text-sm font-semibold text-orange-700 disabled:opacity-50">{isQuotationEditMode ? 'Guardar cambios' : 'Guardar cotización'}</button>}
                        </footer>
                    </form>
                </div>
            </div>

            {manualPriceProductId && (() => {
                const item = cart.find((cartItem) => cartLineId(cartItem) === manualPriceProductId);

                if (!item) {
                    return null;
                }

                const draftItem = {
                    ...item,
                    unit_price: manualPriceDraft?.cartLineId === cartLineId(item) ? manualPriceDraft.unitPrice : item.unit_price,
                    manual_price: true,
                    price_source: 'manual' as const,
                };
                const editReservation = canEditReservationTerms(item);
                const activeManualPriceError = editReservation
                    ? (/^\d+(?:\.\d{1,2})?$/.test(draftItem.unit_price) && Number(draftItem.unit_price) > 0 ? null : 'Ingresa un precio positivo con hasta dos decimales.')
                    : manualPriceError(draftItem, manualPricePolicy);
                const percentageSteps = manualPercentageSteps();
                const showPercentageControls = canUseManualPrice && !editReservation;
                const percentageMaximum = manualPricePolicy.mode === 'price_discount'
                    ? Math.min(99.99, manualPricePolicy.maxDiscountPercent)
                    : 99.99;
                const percentageHint = manualPricePolicy.mode === 'cost_markup'
                    ? 'Descuentos rápidos hasta 25 %. Otros sujetos al precio mínimo permitido'
                    : manualPricePolicy.mode === 'price_discount'
                        ? `Descuento máximo permitido: ${manualPricePolicy.maxDiscountPercent} %`
                        : 'El descuento se validará según el precio permitido';

                return (
                    <div className="fixed inset-0 z-[90] flex items-end justify-center bg-slate-950/50 p-4 backdrop-blur-sm sm:items-center">
                        <section className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-5 shadow-2xl">
                            <div className="flex items-start justify-between gap-4">
                                <div className="min-w-0">
                                    <h2 className="text-lg font-semibold text-slate-950">Precio manual</h2>
                                    <p className="mt-1 truncate text-sm text-slate-500">{item.product.name}</p>
                                </div>
                                <button
                                    type="button"
                                    onClick={closeManualPriceModal}
                                    className="rounded-xl border border-slate-200 px-3 py-1.5 text-sm font-semibold text-slate-600 hover:bg-slate-50"
                                >
                                    Cerrar
                                </button>
                            </div>

                            <div className="mt-5 space-y-4">
                                {showPercentageControls && (
                                    <div>
                                        <div className="mb-1 text-xs font-semibold uppercase text-slate-500">
                                            % descuento
                                        </div>
                                        <p className="mb-2 text-xs text-slate-500">
                                            {percentageHint}
                                        </p>
                                        <div className="flex flex-wrap gap-2">
                                            {percentageSteps.map((percent) => (
                                                <button
                                                    key={percent}
                                                    type="button"
                                                    disabled={processing}
                                                    onClick={() => previewManualPercentage(item, percent)}
                                                    className="rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:border-orange-200 hover:bg-orange-50 disabled:cursor-not-allowed disabled:opacity-50"
                                                >
                                                    -{percent}%
                                                </button>
                                            ))}
                                            <input
                                                type="number"
                                                min="0"
                                                max={percentageMaximum}
                                                step="0.01"
                                                placeholder="Otro %"
                                                disabled={processing}
                                                value={manualPriceDraft?.percentage ?? ''}
                                                onChange={(event) => {
                                                    if (event.target.value === '') {
                                                        setManualPriceDraft((current) => current ? { ...current, percentage: '' } : current);
                                                        return;
                                                    }

                                                    previewManualPercentage(item, Number(event.target.value));
                                                }}
                                                className="h-10 w-28 rounded-xl border-slate-200 bg-white px-3 text-sm font-semibold text-slate-700 focus:border-orange-400 focus:ring-2 focus:ring-orange-100"
                                            />
                                        </div>
                                    </div>
                                )}

                                <label className="block">
                                    <span className="text-sm font-medium text-slate-700">Precio unitario</span>
                                    <input
                                        type="number"
                                        min="0.01"
                                        step="0.01"
                                        value={draftItem.unit_price}
                                        disabled={processing}
                                        onChange={(event) => setManualPriceDraft((current) => ({
                                            cartLineId: cartLineId(item),
                                            percentage: current?.cartLineId === cartLineId(item) ? current.percentage : '',
                                            unitPrice: limitDecimalPlaces(event.target.value),
                                        }))}
                                        className="mt-1 h-12 w-full rounded-xl border-slate-200 text-lg font-semibold text-slate-950 focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                    />
                                </label>

                                <div className="rounded-xl border border-slate-100 bg-slate-50 px-3 py-2 text-sm text-slate-700">
                                    Precio resultante: <span className="font-semibold text-slate-950">{formatCurrency(Number(draftItem.unit_price || 0), country)}</span>
                                </div>

                                {activeManualPriceError && (
                                    <p className="rounded-xl border border-red-100 bg-red-50 px-3 py-2 text-sm font-semibold text-red-700">
                                        {activeManualPriceError}
                                    </p>
                                )}

                                <div className="grid gap-2 sm:grid-cols-[auto_1fr]">
                                    <button
                                        type="button"
                                        onClick={() => {
                                            resetLinePrice(cartLineId(item));
                                            closeManualPriceModal();
                                        }}
                                        className="h-12 rounded-xl border border-slate-200 px-4 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                                    >
                                        Restablecer precio
                                    </button>
                                    <button
                                        type="button"
                                        disabled={Boolean(activeManualPriceError)}
                                        onClick={applyManualPriceDraft}
                                        className="h-12 rounded-xl bg-orange-600 text-sm font-semibold text-white hover:bg-orange-700 disabled:cursor-not-allowed disabled:bg-slate-300"
                                    >
                                        Aplicar
                                    </button>
                                </div>
                            </div>
                        </section>
                    </div>
                );
            })()}

            {(isFelProcessing || openingFelPrint) && (
                <div className="fixed inset-0 z-[100] flex items-center justify-center bg-slate-950/55 p-4 backdrop-blur-sm">
                    <div className="w-full max-w-sm rounded-2xl border border-orange-100 bg-white px-6 py-7 text-center shadow-2xl">
                        <div className="mx-auto h-9 w-9 animate-spin rounded-full border-4 border-orange-100 border-t-orange-600" />
                        <div className="mt-4 text-lg font-semibold text-slate-950">
                            {openingFelPrint ? 'Factura certificada. Abriendo impresión...' : 'Certificando factura FEL...'}
                        </div>
                        {!openingFelPrint && <div className="mt-2 text-sm text-slate-600">No reenvíes la factura mientras se confirma su estado.</div>}
                        {isFelProcessing && felSlowNotice && (
                            <div className="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-left text-sm text-amber-900">
                                <div className="font-semibold">La certificación está tardando más de lo esperado.</div>
                                <p className="mt-1">Puedes consultar el estado sin repetir la operación.</p>
                                {felStatusMessage && <p className="mt-2">{felStatusMessage}</p>}
                                <button type="button" onClick={() => void consultFelStatus()} disabled={checkingFelStatus} className="mt-3 rounded-lg border border-amber-300 bg-white px-3 py-2 text-sm font-semibold text-amber-900 hover:bg-amber-100 disabled:opacity-60">
                                    {checkingFelStatus ? 'Consultando estado...' : 'Consultar estado'}
                                </button>
                            </div>
                        )}
                    </div>
                </div>
            )}

            {showCheckoutModal && (
                <div className="fixed inset-0 z-[80] flex items-center justify-center bg-slate-950/50 p-4 backdrop-blur-sm">
                    <div className="max-h-[90vh] w-full max-w-3xl overflow-y-auto rounded-2xl border border-slate-200 bg-white shadow-2xl">
                        <div className="border-b border-slate-200 p-5">
                            <div className="flex items-start justify-between gap-4">
                                <div>
                                    <h2 className="text-2xl font-semibold text-slate-950">Cobrar venta</h2>
                                    <p className="mt-1 text-sm text-slate-500">Total a cobrar</p>
                                </div>
                                <div className="whitespace-nowrap text-right text-3xl font-bold text-slate-950">
                                    {requiresCreditInvoiceContractVerification || snapshotCommercialUnavailable
                                        ? (creditInvoiceContractStatus === 'error' ? 'No disponible' : 'Calculando…')
                                        : formatCurrency(total, country)}
                                </div>
                            </div>
                        </div>

                        <div className="space-y-5 p-5">
                            {checkoutProcessing && (
                                <div role="status" className="rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 text-sm font-semibold text-blue-800">
                                    La operación actual se está procesando. Confirmar venta permanecerá deshabilitado hasta recibir un resultado.
                                </div>
                            )}

                            {!checkoutProcessing && checkoutBackendErrors.length > 0 && (
                                <div role="alert" className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-semibold text-red-700">
                                    <div>{checkoutConfirmDisabled ? 'Revisa los siguientes mensajes antes de confirmar:' : 'Revisa los siguientes mensajes:'}</div>
                                    <ul className="mt-2 list-inside list-disc space-y-1 font-medium">
                                        {checkoutBackendErrors.map((message) => <li key={message}>{message}</li>)}
                                    </ul>
                                </div>
                            )}

                            {!checkoutProcessing && checkoutNonProcessingDisabledReasons.length > 0 && (
                                <div role="alert" className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-semibold text-red-700">
                                    <div>No se puede confirmar la venta hasta corregir lo siguiente:</div>
                                    <ul className="mt-2 list-inside list-disc space-y-1 font-medium">
                                        {checkoutNonProcessingDisabledReasons.map((message) => <li key={message}>{message}</li>)}
                                    </ul>
                                    {reservationFiscalLocked && (
                                        <>
                                            {felStatusMessage && <p className="mt-2">{felStatusMessage}</p>}
                                            <button type="button" className="mt-2 underline" disabled={checkingFelStatus}
                                                onClick={() => void consultFelStatus()}>Consultar estado</button>
                                        </>
                                    )}
                                    {!reservationFiscalLocked && currentReservationPreview?.error && (
                                        <button type="button" className="mt-2 underline"
                                            onClick={() => setReservationPreviewRevision((revision) => revision + 1)}>
                                            Reintentar vista previa
                                        </button>
                                    )}
                                </div>
                            )}

                            {isFelProcessing && (
                                <div className="rounded-xl border border-orange-100 bg-orange-50 px-4 py-3 text-sm text-orange-800">
                                    <div className="font-semibold">Certificando factura FEL...</div>
                                    <div className="mt-1">No reenvíes la factura mientras se confirma su estado.</div>
                                    {felSlowNotice && (
                                        <div className="mt-3">
                                            <p>La certificación está tardando más de lo esperado.</p>
                                            {felStatusMessage && <p className="mt-1">{felStatusMessage}</p>}
                                            <button type="button" onClick={() => void consultFelStatus()} disabled={checkingFelStatus} className="mt-2 rounded-lg border border-orange-300 bg-white px-3 py-2 text-sm font-semibold text-orange-800 hover:bg-orange-100 disabled:opacity-60">
                                                {checkingFelStatus ? 'Consultando estado...' : 'Consultar estado'}
                                            </button>
                                        </div>
                                    )}
                                </div>
                            )}

                            {customerModalErrors.length > 0 && (
                                <section className="rounded-xl border border-red-100 bg-red-50 px-4 py-3 text-sm text-red-700">
                                    <div className="font-semibold">Datos del cliente</div>
                                    <ul className="mt-1 list-inside list-disc space-y-1">
                                        {customerModalErrors.map((error, index) => (
                                            <li key={`${error}-${index}`}>{error}</li>
                                        ))}
                                    </ul>
                                </section>
                            )}

                            {effectiveCheckoutType !== 'credit' && credit_sales_available && (
                                <section>
                                    <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-slate-600">
                                        Condición de pago
                                    </h3>
                                    <div className="inline-flex rounded-xl border border-slate-200 bg-slate-50 p-1">
                                        <button type="button" onClick={() => {
                                            renewOperationKeyAfterFailedMutation();
                                            setPaymentCondition('paid');
                                        }} className={`rounded-lg px-4 py-2 text-sm font-semibold ${paymentCondition === 'paid' ? 'bg-white text-orange-700 shadow-sm' : 'text-slate-600'}`}>
                                            Contado
                                        </button>
                                        <button type="button" onClick={() => {
                                            renewOperationKeyAfterFailedMutation();
                                            setPaymentCondition('credit');
                                        }} className={`rounded-lg px-4 py-2 text-sm font-semibold ${paymentCondition === 'credit' ? 'bg-white text-orange-700 shadow-sm' : 'text-slate-600'}`}>
                                            Crédito
                                        </button>
                                    </div>
                                    {paymentCondition === 'credit' && (
                                        <div className={`mt-3 grid gap-2 rounded-xl border p-3 text-sm sm:grid-cols-3 ${selectedCreditAccount?.is_blocked ? 'border-red-200 bg-red-50' : 'border-orange-100 bg-orange-50'}`}>
                                            <div><span className="block text-xs font-semibold uppercase text-slate-500">Saldo actual</span><strong>{formatCurrency(selectedCreditAccount?.current_balance ?? 0, country)}</strong></div>
                                            <div><span className="block text-xs font-semibold uppercase text-slate-500">Límite</span><strong>{selectedCreditAccount?.credit_limit === null || selectedCreditAccount?.credit_limit === undefined ? 'Sin límite' : formatCurrency(selectedCreditAccount.credit_limit, country)}</strong></div>
                                            <div><span className="block text-xs font-semibold uppercase text-slate-500">Disponible</span><strong>{selectedCreditAccount?.is_blocked ? 'Crédito bloqueado' : (selectedCreditAccount?.credit_limit === null || selectedCreditAccount?.credit_limit === undefined ? 'Sin límite' : formatCurrency(Math.max(0, Number(selectedCreditAccount.credit_limit) - Number(selectedCreditAccount.current_balance)), country))}</strong></div>
                                        </div>
                                    )}
                                </section>
                            )}

                            {paymentCondition === 'paid' && (
                            <>
                            <section>
                                <div className="mb-3 flex items-center justify-between gap-3">
                                    <h3 className="text-sm font-semibold uppercase tracking-wide text-slate-600">
                                        Forma de pago principal
                                    </h3>
                                    <label className="inline-flex items-center gap-2 text-sm font-semibold text-slate-700">
                                        <input
                                            type="checkbox"
                                            checked={splitPayment}
                                            disabled={reservationFiscalLocked}
                                            onChange={(event) => {
                                                const checked = event.target.checked;
                                                renewOperationKeyAfterFailedMutation();
                                                setSplitPayment(checked);
                                                setPayments([paymentLine(mainPaymentMethod, total.toFixed(2))]);
                                            }}
                                            className="rounded border-slate-300 text-orange-600 focus:ring-orange-500"
                                        />
                                        Dividir pago
                                    </label>
                                </div>

                                <div className="flex flex-wrap gap-2">
                                    {paymentMethods.map((method) => (
                                        <button
                                            key={method.value}
                                            type="button"
                                            disabled={reservationFiscalLocked}
                                            onClick={() => {
                                                renewOperationKeyAfterFailedMutation();
                                                setMainPaymentMethod(method.value);
                                                if (!splitPayment) {
                                                    setPayments([paymentLine(method.value, total.toFixed(2))]);
                                                }
                                            }}
                                            className={`rounded-full border px-4 py-2 text-sm font-semibold transition ${
                                                mainPaymentMethod === method.value
                                                    ? 'border-orange-600 bg-orange-600 text-white shadow-md shadow-orange-200'
                                                    : 'border-slate-200 bg-white text-slate-700 hover:border-orange-200 hover:bg-orange-50 hover:text-orange-700'
                                            }`}
                                        >
                                            {method.label}
                                        </button>
                                    ))}
                                </div>
                            </section>

                            {!splitPayment && payments[0] && (
                                <PaymentDetailsFields
                                    payment={payments[0]}
                                    index={0}
                                    onChange={updatePaymentDetail}
                                    errors={typedErrors}
                                />
                            )}

                            {splitPayment && (
                                <section className="space-y-3">
                                    <div className="overflow-x-auto rounded-xl border border-slate-200">
                                        <table className="min-w-full text-sm">
                                            <thead className="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                                                <tr>
                                                    <th className="px-3 py-2">Método</th>
                                                    <th className="px-3 py-2">Monto</th>
                                                    <th className="px-3 py-2 text-right">Eliminar</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {payments.map((payment, index) => (
                                                    <tr key={index} className="border-t border-slate-100 align-top">
                                                        <td className="px-3 py-2">
                                                            <select
                                                                value={payment.method}
                                                                onChange={(event) => updatePayment(index, 'method', event.target.value)}
                                                                className={[
                                                                    'h-10 w-full rounded-xl bg-white text-sm text-slate-900 focus:border-orange-400 focus:ring-4 focus:ring-orange-100',
                                                                    paymentFieldError(index, 'method') ? 'border-red-300' : 'border-slate-200',
                                                                ].join(' ')}
                                                            >
                                                                {paymentMethods.map((method) => (
                                                                    <option key={method.value} value={method.value}>
                                                                        {method.label}
                                                                    </option>
                                                                ))}
                                                            </select>
                                                            <PaymentDetailsFields
                                                                payment={payment}
                                                                index={index}
                                                                onChange={updatePaymentDetail}
                                                                errors={typedErrors}
                                                                compact
                                                            />
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            <input
                                                                type="number"
                                                                min="0"
                                                                step="0.01"
                                                                value={payment.amount}
                                                                onChange={(event) => updatePayment(index, 'amount', event.target.value)}
                                                                className={[
                                                                    'h-10 w-32 rounded-xl bg-white text-right text-sm font-semibold text-slate-900 focus:border-orange-400 focus:ring-4 focus:ring-orange-100',
                                                                    paymentFieldError(index, 'amount') ? 'border-red-300' : 'border-slate-200',
                                                                ].join(' ')}
                                                            />
                                                            {paymentFieldError(index, 'amount') && (
                                                                <div className="mt-1 text-xs font-semibold text-red-600">
                                                                    {paymentFieldError(index, 'amount')}
                                                                </div>
                                                            )}
                                                        </td>
                                                        <td className="px-3 py-2 text-right">
                                                            <button
                                                                type="button"
                                                                onClick={() => removePaymentLine(index)}
                                                                className="rounded-lg px-3 py-2 text-sm font-semibold text-red-300 hover:bg-red-500/15 hover:text-red-200"
                                                            >
                                                                Eliminar
                                                            </button>
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>

                                    <div className="flex flex-wrap gap-2">
                                        <button
                                            type="button"
                                            onClick={addPaymentLine}
                                            className="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                                        >
                                            Agregar forma de pago
                                        </button>
                                        <button
                                            type="button"
                                            onClick={assignPending}
                                            className="rounded-xl border border-orange-200 bg-orange-50 px-4 py-2 text-sm font-semibold text-orange-700 hover:bg-orange-100"
                                        >
                                            Asignar pendiente
                                        </button>
                                    </div>
                                </section>
                            )}

                            {cashPaymentAmount > 0 && (
                                <section className="grid gap-3 rounded-2xl border border-emerald-100 bg-emerald-50/70 p-4 sm:grid-cols-3">
                                    <div>
                                        <div className="text-xs font-semibold uppercase text-emerald-700">Monto en efectivo</div>
                                        <div className="mt-1 text-lg font-bold text-emerald-950">{displayedMoney(cashPaymentAmount)}</div>
                                    </div>
                                    <label className="block">
                                        <span className="text-xs font-semibold uppercase text-emerald-700">Efectivo recibido (opcional)</span>
                                        <input
                                            type="number"
                                            min="0"
                                            step="0.01"
                                            value={cashReceived}
                                            disabled={reservationFiscalLocked}
                                            onChange={(event) => setCashReceived(event.target.value)}
                                            className={`mt-1 h-11 w-full rounded-xl bg-white text-right text-sm font-semibold text-slate-900 focus:border-orange-400 focus:ring-4 focus:ring-orange-100 ${
                                                cashReceived.trim() !== '' && !cashReceivedIsValid ? 'border-red-300' : 'border-emerald-200'
                                            }`}
                                        />
                                    </label>
                                    <div>
                                        <div className="text-xs font-semibold uppercase text-emerald-700">Cambio</div>
                                        <div className="mt-1 text-lg font-bold text-emerald-950">{formatCurrency(Math.max(0, cashChange), country)}</div>
                                        {cashReceived.trim() !== '' && !cashReceivedIsValid && (
                                            <div className="mt-1 text-xs font-semibold text-red-600">Efectivo insuficiente.</div>
                                        )}
                                    </div>
                                </section>
                            )}
                            </>
                            )}

                            <section>
                                <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-slate-600">
                                    Documento
                                </h3>
                                {documentOptions.length > 1 && (
                                    <div className="grid gap-3 sm:grid-cols-3">
                                        {availableCheckoutTypes.includes('receipt') && (
                                        <button
                                            type="button"
                                            onClick={() => {
                                                renewOperationKeyAfterFailedMutation();
                                                setDocumentType('receipt');
                                            }}
                                            className={`rounded-2xl border px-4 py-3 text-left transition ${
                                                documentType === 'receipt'
                                                    ? 'border-orange-600 bg-orange-50 text-orange-700 shadow-sm'
                                                    : 'border-slate-200 bg-white text-slate-700 hover:border-orange-200 hover:bg-orange-50'
                                            }`}
                                        >
                                            <div className="font-semibold">Comprobante</div>
                                            <div className="mt-1 text-xs text-slate-500">Genera impresión al finalizar.</div>
                                        </button>
                                        )}
                                        {availableCheckoutTypes.includes('invoice') && (
                                        <button
                                            type="button"
                                            onClick={() => {
                                                renewOperationKeyAfterFailedMutation();
                                                setDocumentType('invoice');
                                            }}
                                            className={`rounded-2xl border px-4 py-3 text-left transition ${
                                                documentType === 'invoice'
                                                    ? 'border-orange-600 bg-orange-50 text-orange-700 shadow-sm'
                                                    : 'border-slate-200 bg-white text-slate-700 hover:border-orange-200 hover:bg-orange-50'
                                            }`}
                                        >
                                            <div className="font-semibold">Factura</div>
                                            <div className="mt-1 text-xs text-slate-500">Certifica FEL con Digifact.</div>
                                        </button>
                                        )}
                                        {canGenerateCreditReservation && (
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    renewOperationKeyAfterFailedMutation();
                                                    setDocumentType('credit');
                                                }}
                                                className={`rounded-2xl border px-4 py-3 text-left transition ${
                                                    documentType === 'credit'
                                                        ? 'border-orange-600 bg-orange-50 text-orange-700 shadow-sm'
                                                        : 'border-slate-200 bg-white text-slate-700 hover:border-orange-200 hover:bg-orange-50'
                                                }`}
                                            >
                                                <div className="font-semibold">Reserva de crédito</div>
                                                <div className="mt-1 text-xs text-slate-500">Reserva productos sin facturar.</div>
                                            </button>
                                        )}
                                    </div>
                                )}
                                {singleDocumentType && (
                                    <div className="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700">
                                        Documento: {singleDocumentType === 'invoice' ? 'Factura FEL' : (singleDocumentType === 'credit' ? 'Reserva de crédito' : 'Comprobante')}
                                    </div>
                                )}
                                {noAvailableDocumentTypes && (
                                    <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-semibold text-red-700">
                                        No hay ningún tipo de documento habilitado para esta empresa.
                                    </div>
                                )}
                                {documentError && (
                                    <div className="mt-2 text-sm font-semibold text-red-600">
                                        {documentError}
                                    </div>
                                )}
                                {invoiceIdentityNeedsVerification && (
                                    <div className="mt-2 rounded-xl border border-amber-100 bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-700">
                                        {invoiceIdentityVerificationMessage}
                                    </div>
                                )}
                            </section>

                            <section className="grid gap-3 rounded-2xl border border-slate-200 bg-slate-50 p-4 md:grid-cols-4">
                                {(discount || lineDiscountTotal > 0) && (
                                    <>
                                        <Summary label="Total antes" value={displayedMoney(subtotalBeforeDiscount)} />
                                        {lineDiscountTotal > 0 && <Summary label="Descuento líneas" value={`-${formatCurrency(lineDiscountTotal, country)}`} />}
                                        {discount && <Summary label={useReservationV2 ? "Desc. general adicional" : "Descuento general"} value={awaitingCartPreview ? "—" : `-${formatCurrency(discountAmount, country)}`} />}
                                    </>
                                )}
                                {!useReservationV2 && creditInvoiceTotals && (
                                    <>
                                        <Summary label="Bruto reservas" value={formatCurrency(creditInvoiceTotals.gross, country)} />
                                        <Summary label="Desc. líneas reserva" value={`-${formatCurrency(creditInvoiceTotals.lineDiscount, country)}`} />
                                        <Summary label="Desc. general reserva" value={`-${formatCurrency(creditInvoiceTotals.generalDiscount, country)}`} />
                                        <Summary label="Neto reservas" value={formatCurrency(creditInvoiceTotals.net, country)} />
                                    </>
                                )}
                                {useReservationV2 && inheritedGeneralDiscount > 0 && (
                                    <Summary label="Desc. general heredado" value={`-${formatCurrency(inheritedGeneralDiscount, country)}`} />
                                )}
                                {useReservationV2 && reservationPreview?.totals.replacement_general_discount !== undefined && (
                                    <Summary label="Desc. general sustituto" value={formatCurrency(-Number(reservationPreview.totals.replacement_general_discount), country)} />
                                )}
                                <Summary label="Total venta" value={requiresCreditInvoiceContractVerification || snapshotCommercialUnavailable
                                    ? (creditInvoiceContractStatus === 'error' ? 'No disponible' : 'Calculando…')
                                    : formatCurrency(total, country)} />
                                <Summary label={paymentCondition === 'credit' ? 'Saldo a crédito' : 'Total pagado'} value={displayedMoney(paymentCondition === 'credit' ? total : paidTotal)} />
                                <Summary
                                    label={paymentCondition === 'credit' ? 'Condición' : (pendingAmount < 0 ? 'Excedente' : 'Pendiente')}
                                    value={paymentCondition === 'credit' ? 'Crédito' : displayedMoney(Math.abs(pendingAmount))}
                                    danger={paymentCondition === 'paid' && pendingAmount !== 0}
                                />
                            </section>

                            {paymentCondition === 'paid' && splitPayment && !paymentIsBalanced && (
                                <div className="rounded-xl border border-amber-100 bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-700">
                                    El total pagado debe coincidir con el total de la venta.
                                </div>
                            )}

                            {paymentsError && (
                                <div className="rounded-xl border border-red-100 bg-red-50 px-4 py-3 text-sm font-semibold text-red-700">
                                    {paymentsError}
                                </div>
                            )}

                            {paymentModalErrors.length > 0 && !paymentsError && (
                                <div className="rounded-xl border border-red-100 bg-red-50 px-4 py-3 text-sm font-semibold text-red-700">
                                    {paymentModalErrors[0]}
                                </div>
                            )}
                        </div>

                        {checkoutNeedsReview && reservationPreview && (
                            <div className="px-5 pb-3 text-right">
                                <button type="button" disabled={processing} className="text-sm font-semibold text-orange-700 underline"
                                    onClick={() => {
                                        if (lastSubmittedReservationFingerprint.current
                                            && lastSubmittedReservationFingerprint.current !== reservationPreview.fingerprint) {
                                            renewOperationKeyAfterFailedMutation();
                                        }
                                        setCheckoutFingerprint(reservationPreview.fingerprint);
                                    }}>
                                    Aceptar total actualizado de {formatCurrency(total, country)}
                                </button>
                            </div>
                        )}
                        <div className="flex justify-end gap-3 border-t border-slate-200 bg-slate-50 p-5">
                            <button
                                type="button"
                                onClick={() => setShowCheckoutModal(false)}
                                disabled={processing}
                                className="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                            >
                                Cancelar
                            </button>
                            <button
                                type="button"
                                onClick={submitSale}
                                disabled={checkoutConfirmDisabled}
                                className="rounded-xl bg-gradient-to-r from-orange-600 via-orange-500 to-amber-500 px-5 py-2 text-sm font-semibold text-white shadow-lg shadow-orange-200 hover:from-orange-700 hover:via-orange-600 hover:to-amber-600 disabled:cursor-not-allowed disabled:bg-none disabled:bg-slate-300 disabled:shadow-none"
                            >
                                {isFelProcessing ? 'Certificando FEL...' : ((processing || creditProcessing) ? 'Confirmando...' : (effectiveCheckoutType === 'credit' ? 'Confirmar crédito' : 'Confirmar venta'))}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {showQuotationModal && <div className="fixed inset-0 z-[80] flex items-center justify-center bg-slate-950/50 p-4"><div className="w-full max-w-lg rounded-2xl bg-white p-5 shadow-2xl"><h2 className="text-xl font-semibold">{quotation_edit_source ? `Editar ${quotation_edit_source.number}` : 'Guardar cotización'}</h2><p className="mt-1 text-sm text-slate-600">{customerDisplayName} · {formatCurrency(total, country)}</p>{quotationError && <p className="mt-3 rounded-lg border border-red-200 bg-red-50 p-3 text-sm font-medium text-red-700">{quotationError}</p>}<label className="mt-4 block text-sm font-medium">Válida hasta<input type="date" min={new Date().toISOString().slice(0, 10)} value={quotationValidUntil} onChange={e => setQuotationValidUntil(e.target.value)} className="mt-1 block w-full rounded-xl border-slate-200" /></label><label className="mt-3 block text-sm font-medium">Observaciones<textarea value={quotationNote} onChange={e => setQuotationNote(e.target.value)} rows={3} className="mt-1 block w-full rounded-xl border-slate-200" /></label><div className="mt-5 flex justify-end gap-2"><button onClick={() => { setShowQuotationModal(false); setQuotationError(''); }} className="rounded-xl px-4 py-2">Cancelar</button><button disabled={!quotationValidUntil || quotationSaving} onClick={saveQuotation} className="rounded-xl bg-orange-600 px-4 py-2 font-semibold text-white">{quotationSaving ? 'Guardando...' : (quotation_edit_source ? 'Guardar cambios' : 'Guardar cotización')}</button></div></div></div>}

            {incomingSourceKey && !restoreDraft && (!draftReady || readySourceKey !== incomingSourceKey) && (
                <div className="fixed inset-0 z-[89] flex items-center justify-center bg-slate-950/50 p-4 backdrop-blur-sm">
                    <div className="rounded-2xl bg-white px-6 py-5 text-sm font-semibold text-slate-800 shadow-2xl" role={sourceGateTimedOut ? 'alert' : 'status'}>
                        {sourceGateTimedOut ? (
                            <div className="max-w-md space-y-3 text-left">
                                <p>No se ha podido terminar la comprobación del trabajo pendiente.</p>
                                <p className="text-xs font-normal text-slate-600">
                                    Por seguridad, no se ha descartado ni confirmado ninguna venta. Vuelve y revisa el borrador antes de intentarlo otra vez.
                                </p>
                                <button
                                    type="button"
                                    onClick={() => window.history.back()}
                                    className="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold hover:bg-slate-50"
                                >
                                    Volver sin modificar
                                </button>
                            </div>
                        ) : (
                            'Verificando el trabajo pendiente antes de abrir la operación seleccionada…'
                        )}
                    </div>
                </div>
            )}

            {restoreDraft && incomingSourceKey && (
                <div className="fixed inset-0 z-[90] flex items-center justify-center bg-slate-950/50 p-4 backdrop-blur-sm">
                    <section className="w-full max-w-md rounded-2xl border border-amber-100 bg-white p-6 shadow-2xl">
                        <h2 className="text-lg font-semibold text-slate-950">Hay una venta pendiente en el POS</h2>
                        <p className="mt-2 text-sm text-slate-600">
                            Para {credit_invoice ? 'facturar esta reserva' : 'convertir esta cotización'},
                            ¿quieres guardar el trabajo anterior para recuperarlo después o descartarlo?
                            En ambos casos se cargará la operación que seleccionaste.
                        </p>
                        {unsafePreviousSale && !recheckingPreviousSale && (
                            <p className="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                                Este borrador todavía no tiene una comprobación concluyente contra el servidor.
                                Eso no significa que exista una factura. El descarte requiere confirmar que no hay una venta en curso.
                            </p>
                        )}
                        {previousSaleVerificationMessage && (
                            <p role="status" className="mt-3 text-xs text-slate-600">{previousSaleVerificationMessage}</p>
                        )}
                        {unsafePreviousSale && hasVerifiableDraftOperation(restoreDraft) && (
                            <button
                                type="button"
                                disabled={savingPreviousSale || recheckingPreviousSale}
                                onClick={() => void recheckPreviousSaleForDiscard()}
                                className="mt-3 rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-800 hover:bg-slate-50 disabled:opacity-50"
                            >
                                {recheckingPreviousSale ? 'Verificando...' : 'Volver a comprobar estado'}
                            </button>
                        )}
                        {!hasVerifiableDraftOperation(restoreDraft) && (
                            <p className="mt-3 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700">
                                El borrador anterior no tiene una identificación de operación válida y necesita revisión antes de continuar.
                            </p>
                        )}
                        <div className="mt-5 flex flex-wrap justify-end gap-2">
                            <button
                                type="button"
                                disabled={savingPreviousSale}
                                onClick={() => window.history.back()}
                                className="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                Volver sin modificar
                            </button>
                            <button
                                type="button"
                                disabled={savingPreviousSale || recheckingPreviousSale || unsafePreviousSale}
                                onClick={discardPreviousSaleAndContinue}
                                className="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                Descartar y continuar
                            </button>
                            <button
                                type="button"
                                disabled={savingPreviousSale || !hasVerifiableDraftOperation(restoreDraft)}
                                onClick={() => void savePreviousSaleAndContinue()}
                                className="rounded-xl bg-orange-600 px-4 py-2 text-sm font-semibold text-white hover:bg-orange-700 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                {savingPreviousSale ? 'Guardando…' : 'Guardar y continuar'}
                            </button>
                        </div>
                    </section>
                </div>
            )}

            {restoreDraft && !incomingSourceKey && (
                <div className="fixed inset-0 z-[90] flex items-center justify-center bg-slate-950/50 p-4 backdrop-blur-sm">
                    <section className="w-full max-w-md rounded-2xl border border-amber-100 bg-white p-6 shadow-2xl">
                        <h2 className="text-lg font-semibold text-slate-950">
                            Trabajo pendiente encontrado
                        </h2>
                        <p className="mt-2 text-sm text-slate-600">
                            Se encontró una venta en proceso guardada automáticamente.
                        </p>
                        {previousSaleVerificationMessage && (
                            <p role="status" className="mt-3 text-xs text-slate-600">{previousSaleVerificationMessage}</p>
                        )}
                        {restoreDraft.pending_v2_submission && !restoreDraft.pending_json_checkout && restoreDraft.document_type === 'invoice'
                            && unsafePreviousSale && !recheckingPreviousSale && (
                            <button type="button" className="mt-3 text-sm font-semibold text-orange-700"
                                onClick={() => void parkPendingV2(restoreDraft)}>Apartar factura y comenzar otra venta</button>
                        )}
                        {unsafePreviousSale && (
                            <p className="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
                                No se ha confirmado que sea seguro descartar. Tener un borrador no significa que exista una factura.
                            </p>
                        )}
                        {unsafePreviousSale && hasVerifiableDraftOperation(restoreDraft) && (
                            <button
                                type="button"
                                disabled={recheckingPreviousSale}
                                onClick={() => void recheckPreviousSaleForDiscard()}
                                className="mt-3 rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-800 disabled:opacity-50"
                            >
                                {recheckingPreviousSale ? 'Comprobando...' : 'Volver a comprobar estado'}
                            </button>
                        )}
                        {!hasVerifiableDraftOperation(restoreDraft) && (
                            <button
                                type="button"
                                onClick={() => window.history.back()}
                                className="mt-3 rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-800"
                            >
                                Volver sin modificar
                            </button>
                        )}
                        <div className="mt-5 flex justify-end gap-2">
                            <button
                                type="button"
                                disabled={unsafePreviousSale || recheckingPreviousSale}
                                onClick={() => {
                                    if (unsafePreviousSale || recheckingPreviousSale) return;
                                    clearDraft(draftKey);
                                    if (preservedUnverifiableDraftKeyRef.current === draftKey) {
                                        preservedUnverifiableDraftKeyRef.current = null;
                                    }
                                    latestDraftRef.current = null;
                                    setRestoreDraft(null);
                                    setDraftReady(true);
                                    focusSearch();
                                }}
                                className="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                            >
                                Descartar
                            </button>
                            <button
                                type="button"
                                disabled={recheckingPreviousSale}
                                onClick={async () => {
                                    if (recheckingPreviousSale) return;
                                    if (!hasVerifiableDraftOperation(restoreDraft)) {
                                        const message = 'No se puede continuar este borrador sin verificar su identificación de operación.';
                                        showError(message);
                                        toast.error(message);
                                        return;
                                    }

                                    const restored = await restorePosDraft(restoreDraft);
                                    if (!restored) {
                                        return;
                                    }

                                    setRestoreDraft(null);
                                    setDraftReady(true);
                                    focusSearch();
                                }}
                                className="rounded-xl bg-orange-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-orange-700"
                            >
                                Continuar
                            </button>
                        </div>
                    </section>
                </div>
            )}

            {savedDraftsOpen && (
                <div className="fixed inset-0 z-[90] flex items-center justify-center bg-slate-950/50 p-4 backdrop-blur-sm">
                    <section className="w-full max-w-3xl rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl">
                        <div className="flex items-center justify-between gap-3">
                            <h2 className="text-lg font-semibold text-slate-950">Borradores de venta</h2>
                            <button
                                type="button"
                                onClick={() => setSavedDraftsOpen(false)}
                                className="rounded-xl px-3 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-100"
                            >
                                Cerrar
                            </button>
                        </div>

                        <div className="mt-4 space-y-3">
                            {draftListLoading && (
                                <div className="rounded-xl border border-slate-200 p-4 text-sm text-slate-500">
                                    Cargando borradores...
                                </div>
                            )}
                            {!draftListLoading && savedDrafts.length === 0 && (
                                <div className="rounded-xl border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">
                                    No hay borradores guardados.
                                </div>
                            )}
                            {!draftListLoading && savedDrafts.map((draft) => (
                                <div key={draft.id} className="grid gap-3 rounded-xl border border-slate-200 p-4 md:grid-cols-[1fr_auto]">
                                    <div>
                                        <div className="text-sm font-semibold text-slate-900">{draft.title ?? 'Borrador de venta'}</div>
                                        <div className="mt-1 text-xs text-slate-500">
                                            {draft.customer?.name ?? draft.payload.customer?.name ?? 'Consumidor final'} · {draft.item_count} productos · Total estimado {formatCurrency(Number(draft.total ?? 0), country)} · Sucursal: {draft.branch?.name ?? pageProps.active_branch?.name ?? '-'} · Usuario: {draft.user?.name ?? '-'} · Guardado: {formatOperationDraftUpdatedAt(draft.updated_at)}
                                        </div>
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <button
                                            type="button"
                                            onClick={() => void restoreSavedSaleDraft(draft)}
                                            className="rounded-xl bg-orange-600 px-3 py-2 text-sm font-semibold text-white hover:bg-orange-700"
                                        >
                                            Continuar borrador
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => void discardSavedSaleDraft(draft)}
                                            className="rounded-xl px-3 py-2 text-sm font-semibold text-red-600 hover:bg-red-50"
                                        >
                                            Descartar
                                        </button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </section>
                </div>
            )}

            {duplicateProductChoices.length > 1 && (
                <div className="fixed inset-0 z-[95] flex items-center justify-center bg-slate-950/50 p-4 backdrop-blur-sm">
                    <section className="w-full max-w-2xl rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl">
                        <div className="flex items-start justify-between gap-4">
                            <div>
                                <h2 className="text-lg font-semibold text-slate-950">
                                    Hay varios productos con este código
                                </h2>
                                <p className="mt-1 text-sm text-slate-600">
                                    Selecciona cuál deseas vender{duplicateProductSearchTerm ? ` para "${duplicateProductSearchTerm}"` : ''}.
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => {
                                    setDuplicateProductChoices([]);
                                    setDuplicateProductSearchTerm('');
                                    setDuplicateProductSelectionMode('normal');
                                    focusSearch();
                                }}
                                className="rounded-lg border border-slate-200 px-3 py-1 text-sm font-semibold text-slate-600 hover:bg-slate-50"
                            >
                                Cerrar
                            </button>
                        </div>

                        <div className="mt-5 max-h-[60vh] space-y-3 overflow-y-auto">
                            {duplicateProductChoices.map((product) => {
                                const availableStock = validPhysicalQuantity(product.available_stock ?? product.stock);

                                return (
                                    <button
                                        key={product.id}
                                        type="button"
                                        onClick={() => selectDuplicateProduct(product)}
                                        className="flex w-full items-center gap-3 rounded-xl border border-slate-200 bg-white p-3 text-left shadow-sm transition hover:border-orange-200 hover:bg-orange-50/50"
                                    >
                                        {use_product_images && product.image_url ? (
                                            <img
                                                src={getProductImageUrl(product.image_url, 120) ?? ''}
                                                alt={product.name}
                                                loading="lazy"
                                                className="h-14 w-14 shrink-0 rounded-lg object-cover"
                                            />
                                        ) : (
                                            <div className="flex h-14 w-14 shrink-0 items-center justify-center rounded-lg bg-slate-100 text-xs font-semibold text-slate-500">
                                                {product.name.split(' ').filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase()}
                                            </div>
                                        )}
                                        <div className="min-w-0 flex-1">
                                            <div className="truncate text-sm font-semibold text-slate-950">{product.name}</div>
                                            <div className="mt-1 grid gap-1 text-xs text-slate-600 sm:grid-cols-3">
                                                <span>Código: <strong>{product.code ?? '-'}</strong></span>
                                                <span>Barras: <strong>{product.barcode ?? '-'}</strong></span>
                                                <span>Disponible: <strong>{formatQuantity(availableStock)}</strong></span>
                                            </div>
                                        </div>
                                        <div className="whitespace-nowrap text-sm font-bold text-slate-950">
                                            {formatCurrency(product.sale_price, country)}
                                        </div>
                                    </button>
                                );
                            })}
                        </div>
                    </section>
                </div>
            )}

            {lineDiscountForm && selectedDiscountLine && (
                <div className="fixed inset-0 z-[90] flex items-center justify-center bg-slate-950/50 p-4 backdrop-blur-sm">
                    <section key={lineDiscountForm.lineId} className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl">
                        <h2 className="text-lg font-semibold text-slate-950">Descuento de línea</h2>
                        <p className="mt-1 break-words text-sm font-semibold text-slate-900">
                            {selectedDiscountLine.product.name}
                            {selectedDiscountLine.credit_line_id != null && ` · Reserva ${selectedDiscountLine.credit_receipt_number ?? selectedDiscountLine.credit_line_id}`}
                        </p>
                        <p className="mt-1 text-sm text-slate-600">Se descuenta del subtotal de este producto sin cambiar su precio unitario.</p>
                        <div className="mt-5 space-y-4">
                            {canEditReservationTerms(selectedDiscountLine) && (
                                <label className="block text-sm font-semibold text-slate-700">
                                    Tipo de descuento
                                    <select value={lineDiscountForm.type}
                                        onChange={(event) => setLineDiscountForm({ ...lineDiscountForm, type: event.target.value as SaleDiscount['type'] })}
                                        className="mt-1 w-full rounded-xl border-slate-300 text-sm">
                                        <option value="fixed">Monto fijo</option>
                                        <option value="percent">Porcentaje</option>
                                    </select>
                                    <span className="mt-1 block text-xs font-normal text-slate-500">Usa cero para quitar el descuento de la venta.</span>
                                </label>
                            )}
                            <label className="block">
                                <span className="text-sm font-semibold text-slate-700">{lineDiscountForm.type === 'percent' ? 'Porcentaje' : 'Monto fijo'}</span>
                                <input type="number" min={canEditReservationTerms(selectedDiscountLine) ? '0' : '0.01'} step="0.01" value={lineDiscountForm.amount} onChange={(event) => setLineDiscountForm({ ...lineDiscountForm, amount: limitDecimalPlaces(event.target.value, 2) })} className="mt-1 h-11 w-full rounded-xl border-slate-300 text-right text-sm font-semibold text-slate-900 focus:border-orange-400 focus:ring-4 focus:ring-orange-100" />
                            </label>
                            <label className="block">
                                <span className="text-sm font-semibold text-slate-700">Motivo</span>
                                <textarea value={lineDiscountForm.reason} onChange={(event) => setLineDiscountForm({ ...lineDiscountForm, reason: event.target.value })} rows={3} className="mt-1 w-full rounded-xl border-slate-300 text-sm text-slate-900 focus:border-orange-400 focus:ring-4 focus:ring-orange-100" />
                            </label>
                            {lineDiscountFormError && <div className="rounded-xl border border-red-100 bg-red-50 px-4 py-3 text-sm font-semibold text-red-700">{lineDiscountFormError}</div>}
                        </div>
                        <div className="mt-5 flex justify-end gap-2">
                            <button type="button" onClick={() => setLineDiscountForm(null)} className="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Cancelar</button>
                            <button type="button" onClick={applyLineDiscount} className="rounded-xl bg-orange-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-orange-700">Aplicar descuento</button>
                        </div>
                    </section>
                </div>
            )}

            {showDiscountModal && (
                <div className="fixed inset-0 z-[90] flex items-center justify-center bg-slate-950/50 p-4 backdrop-blur-sm">
                    <section className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl">
                        <h2 className="text-lg font-semibold text-slate-950">
                            {editingInheritedGeneral ? 'Sustituir descuento general heredado' : 'Aplicar descuento'}
                        </h2>
                        <div className="mt-5 space-y-4">
                            <label className="block">
                                <span className="text-sm font-semibold text-slate-700">Tipo</span>
                                <select
                                    value={discountForm.type}
                                    onChange={(event) => setDiscountForm((current) => ({
                                        ...current,
                                        type: event.target.value as SaleDiscount['type'],
                                    }))}
                                    className="mt-1 h-11 w-full rounded-xl border-slate-300 text-sm font-semibold text-slate-900 focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                >
                                    <option value="fixed">Monto fijo</option>
                                    <option value="percent">Porcentaje</option>
                                </select>
                            </label>

                            <label className="block">
                                <span className="text-sm font-semibold text-slate-700">Valor</span>
                                <input
                                    type="number"
                                    min={editingInheritedGeneral ? '0' : '0.01'}
                                    step="0.01"
                                    value={discountForm.value}
                                    onChange={(event) => setDiscountForm((current) => ({
                                        ...current,
                                        value: limitDecimalPlaces(event.target.value, 2),
                                    }))}
                                    className="mt-1 h-11 w-full rounded-xl border-slate-300 text-right text-sm font-semibold text-slate-900 focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                />
                            </label>

                            <label className="block">
                                <span className="text-sm font-semibold text-slate-700">Motivo</span>
                                <textarea
                                    value={discountForm.reason}
                                    onChange={(event) => setDiscountForm((current) => ({
                                        ...current,
                                        reason: event.target.value,
                                    }))}
                                    rows={3}
                                    className="mt-1 w-full rounded-xl border-slate-300 text-sm text-slate-900 focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                />
                            </label>

                            {editingInheritedGeneral ? (
                                <p className="text-sm text-slate-600">Aplica a las líneas de reserva seleccionadas. Ingresa cero para quitar el descuento heredado.</p>
                            ) : <div className="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm">
                                <div className="flex justify-between gap-3 text-slate-600">
                                    <span>Base para descuento adicional</span>
                                    <strong className="whitespace-nowrap text-slate-900">
                                        {useReservationV2
                                            ? displayedMoney(roundMoney(total + discountAmount))
                                            : formatCurrency(discountEligibleSubtotal, country)}
                                    </strong>
                                </div>
                                {!useReservationV2 && <div className="mt-1 flex justify-between gap-3 text-orange-700">
                                    <span>Descuento</span>
                                    <strong className="whitespace-nowrap">
                                        -{formatCurrency(calculateDiscountAmount(discountForm, discountEligibleSubtotal), country)}
                                    </strong>
                                </div>}
                            </div>}

                            {discountFormError && (
                                <div className="rounded-xl border border-red-100 bg-red-50 px-4 py-3 text-sm font-semibold text-red-700">
                                    {discountFormError}
                                </div>
                            )}
                        </div>
                        <div className="mt-5 flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setShowDiscountModal(false)}
                                className="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                            >
                                Cancelar
                            </button>
                            <button
                                type="button"
                                onClick={applyDiscount}
                                className="rounded-xl bg-orange-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-orange-700"
                            >
                                Aplicar descuento
                            </button>
                        </div>
                    </section>
                </div>
            )}

            {canViewAssistantCosts && <BlunkAssistant alerts={assistantPricingAlerts} />}

            {showClearSaleModal && (
                <div className="fixed inset-0 z-[90] flex items-center justify-center bg-slate-950/50 p-4 backdrop-blur-sm">
                    <section className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl">
                        <h2 className="text-lg font-semibold text-slate-950">
                            Limpiar venta
                        </h2>
                        <p className="mt-2 text-sm text-slate-600">
                            ¿Seguro que deseas limpiar esta venta?
                        </p>
                        <div className="mt-5 flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setShowClearSaleModal(false)}
                                className="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                            >
                                Cancelar
                            </button>
                            <button
                                type="button"
                                onClick={() => void confirmClearSale()}
                                className="rounded-xl bg-orange-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-orange-700"
                            >
                                Limpiar venta
                            </button>
                        </div>
                    </section>
                </div>
            )}

            </>}
            {provisionalIntent && (
                <div className="fixed inset-0 z-[95] flex items-center justify-center bg-slate-950/50 p-4 backdrop-blur-sm">
                    <section role="dialog" aria-modal="true" aria-labelledby="provisional-receipt-title" className="w-full max-w-lg rounded-2xl border border-amber-200 bg-white p-6 shadow-2xl">
                        <p className="text-xs font-bold uppercase tracking-wide text-amber-700">Certificación FEL en verificación</p>
                        <h2 id="provisional-receipt-title" className="mt-2 text-xl font-bold text-slate-950">La factura podría haberse certificado</h2>
                        <p className="mt-3 text-sm leading-6 text-slate-600">Digifact no devolvió una confirmación concluyente. No reenvíes esta factura: Blunk conservará la intención y su reserva de stock mientras se concilia.</p>
                        <p className="mt-3 rounded-xl bg-amber-50 p-3 text-sm font-semibold text-amber-900">La constancia provisional no es factura ni documento tributario.</p>
                        <div className="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                            <button type="button" onClick={() => setProvisionalIntent(null)} disabled={acceptingProvisionalReceipt} className="rounded-xl border border-slate-300 bg-white px-4 py-3 text-sm font-semibold text-slate-700 hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-orange-500 focus:ring-offset-2 disabled:opacity-60">Cancelar</button>
                            <button type="button" onClick={acceptProvisionalReceipt} disabled={acceptingProvisionalReceipt} className="rounded-xl bg-orange-600 px-4 py-3 text-sm font-semibold text-white hover:bg-orange-700 focus:outline-none focus:ring-2 focus:ring-orange-500 focus:ring-offset-2 disabled:opacity-60">{acceptingProvisionalReceipt ? 'Generando constancia...' : 'Guardar venta e imprimir comprobante temporal'}</button>
                        </div>
                    </section>
                </div>
            )}
        </AuthenticatedLayout>
    );
}

function Summary({ label, value, danger = false }: { label: string; value: string; danger?: boolean }) {
    return (
        <div>
            <div className="text-xs font-semibold uppercase tracking-wide text-slate-500">{label}</div>
            <div className={`mt-1 text-lg font-bold ${danger ? 'text-amber-700' : 'text-slate-950'}`}>
                {value}
            </div>
        </div>
    );
}

function PaymentDetailsFields({
    payment,
    index,
    onChange,
    errors,
    compact = false,
}: {
    payment: PaymentLine;
    index: number;
    onChange: (index: number, field: keyof PaymentDetails, value: string) => void;
    errors: Record<string, string>;
    compact?: boolean;
}) {
    const fields = paymentDetailFields(payment.method);

    if (fields.length === 0) {
        return null;
    }

    return (
        <div className={compact ? 'mt-2 grid gap-2 sm:grid-cols-2' : 'grid gap-3 rounded-2xl border border-slate-200 bg-slate-50 p-4 sm:grid-cols-2'}>
            {fields.map((field) => {
                const error = errors[`payments.${index}.details.${field.key}`];

                return (
                    <label key={field.key} className="block">
                        <span className="text-xs font-semibold text-slate-600">{field.label}</span>
                        <input
                            value={payment.details[field.key]}
                            onChange={(event) => onChange(index, field.key, event.target.value)}
                            placeholder={field.placeholder}
                            className={[
                                'mt-1 h-9 w-full rounded-xl bg-white text-sm text-slate-900 focus:border-orange-400 focus:ring-4 focus:ring-orange-100',
                                error ? 'border-red-300' : 'border-slate-200',
                            ].join(' ')}
                        />
                        {error && <span className="mt-1 block text-xs font-semibold text-red-600">{error}</span>}
                    </label>
                );
            })}
        </div>
    );
}

function paymentDetailFields(method: string): { key: keyof PaymentDetails; label: string; placeholder?: string }[] {
    const fields: Record<string, { key: keyof PaymentDetails; label: string; placeholder?: string }[]> = {
        card: [
            { key: 'authorization', label: 'Autorización / voucher', placeholder: 'Voucher 99881 / Auth ABC123 / POS 445566' },
        ],
        transfer: [
            { key: 'bank', label: 'Banco' },
            { key: 'transfer_reference', label: 'Referencia / número de operación' },
        ],
        deposit: [
            { key: 'bank', label: 'Banco' },
            { key: 'transfer_reference', label: 'Referencia de depósito' },
        ],
        check: [
            { key: 'bank', label: 'Banco' },
            { key: 'check_number', label: 'Número de cheque' },
        ],
        mercadopago: [
            { key: 'mercadopago_reference', label: 'Referencia / operación' },
        ],
    };

    return fields[method] ?? [];
}
