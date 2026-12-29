export interface User {
    id: number;
    business_id: number;
    name: string;
    email: string;
    email_verified_at?: string;
    role: string;
    is_super_admin?: boolean;
    is_active?: boolean;
}

export interface Business {
    id: number;
    name: string;
    country?: string | null;
    currency?: string | null;
    is_active?: boolean;
}

export interface CurrencyFormat {
    code: string;
    symbol: string;
    position: string;
}

export interface TenantSettings {
    id: number;
    business_id: number;
    use_product_images: boolean;
    max_users: number;
    receipt_format?: 'ticket' | 'document' | null;
    enable_credit_sales?: boolean;
    enable_credit_reservations?: boolean;
    reserve_stock_on_credit_reservations?: boolean;
    show_other_branches_stock_in_pos?: boolean;
}

export interface TenantFeatures {
    manual_billing_control_enabled: boolean;
    enable_credit_sales: boolean;
    enable_credit_reservations: boolean;
    reserve_stock_on_credit_reservations: boolean;
    fel_enabled: boolean;
    routes_enabled: boolean;
    reports_enabled: boolean;
    inventory_enabled: boolean;
    branches_enabled: boolean;
    purchases_enabled: boolean;
    cash_register_enabled: boolean;
    pos_enabled: boolean;
}

export type PageProps<
    T extends Record<string, unknown> = Record<string, unknown>,
> = T & {
    auth: {
        user: User;
    };
    business: Business | null;
    current_business_id: number | null;
    current_business: Business | null;
    available_businesses: Pick<Business, 'id' | 'name'>[] | null;
    tenant_settings: TenantSettings | null;
    features: TenantFeatures;
    currency_format: CurrencyFormat;
    use_product_images: boolean;
};
