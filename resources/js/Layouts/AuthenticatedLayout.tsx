import Dropdown from '@/Components/Dropdown';
import MaintenanceAnnouncementBanner, { MaintenanceAnnouncement } from '@/Components/MaintenanceAnnouncementBanner';
import ResponsiveNavLink from '@/Components/ResponsiveNavLink';
import { t } from '@/lib/i18n';
import { Link, router, usePage } from '@inertiajs/react';
import { PropsWithChildren, ReactNode, useEffect, useRef, useState } from 'react';

type NavItem = {
    label: string;
    href: string;
    active: boolean;
    group?: string;
};

type ReportGroup = {
    id: string;
    label: string;
    items: NavItem[];
};

type DropdownKey = 'management' | 'reports' | 'settings';

type BranchOption = {
    id: number;
    name: string;
    code: string | null;
};

type NavigationBrand = {
    business_name: string | null;
    branch_name: string | null;
    logo_url: string | null;
    subtitle: string;
};

type TenantFeatures = {
    enable_credit_sales?: boolean;
    credit_collections_available?: boolean;
    supplier_payables_enabled?: boolean;
    supplier_payables_readable?: boolean;
    manual_billing_control_enabled?: boolean;
    manual_billing_readable?: boolean;
    payment_confirmations_readable?: boolean;
    payment_confirmations_report_enabled?: boolean;
    manual_billing_inventory_readable?: boolean;
    enable_credit_reservations?: boolean;
    reserve_stock_on_credit_reservations?: boolean;
    fel_enabled?: boolean;
    routes_enabled?: boolean;
    reports_enabled?: boolean;
    inventory_enabled?: boolean;
    branches_enabled?: boolean;
    purchases_enabled?: boolean;
    cash_register_enabled?: boolean;
    pos_enabled?: boolean;
};

export default function Authenticated({
    header,
    children,
}: PropsWithChildren<{ header?: ReactNode }>) {
    const page = usePage();
    const user = page.props.auth.user;
    const permissions = ((page.props.auth as { permissions?: string[] })?.permissions ?? []);
    const enabledModules = (page.props.enabled_modules as string[] | undefined) ?? [];
    const features = (page.props.features as TenantFeatures | undefined) ?? {};
    const currentBusinessId = page.props.current_business_id as number | null;
    const availableBusinesses = page.props.available_businesses as { id: number; name: string }[] | null;
    const branchesEnabled = Boolean(page.props.branches_enabled);
    const branchCanSwitch = Boolean(page.props.branch_can_switch);
    const activeBranch = page.props.active_branch as BranchOption | null;
    const branches = (page.props.branches as BranchOption[] | undefined) ?? [];
    const navigationBrand = (page.props.navigation_brand as NavigationBrand | null) ?? {
        business_name: null,
        branch_name: activeBranch?.name ?? null,
        logo_url: null,
        subtitle: 'Blunk v2.0',
    };
    const maintenanceAnnouncement = (page.props.maintenance_announcement as MaintenanceAnnouncement | null) ?? null;
    const [showingNavigationDropdown, setShowingNavigationDropdown] = useState(false);
    const [openDropdown, setOpenDropdown] = useState<DropdownKey | null>(null);
    const [mobileGroups, setMobileGroups] = useState<Record<string, boolean>>({ management: false, reports: false, settings: false });
    // Disabled while session expiry recovery is handled by valid Inertia redirects.
    const sessionExpired = false;
    const sessionExpiredInPos = false;
    const navRef = useRef<HTMLDivElement>(null);
    const can = (permission: string) => currentBusinessId != null && permissions.includes(permission);
    const canViewCredits = can('credits.view');
    const hasModule = (module: string) => enabledModules.includes(module);
    const hasBranchContext = !branchesEnabled || activeBranch != null;
    const creditSalesEnabled = hasBranchContext && hasModule('credits') && features.enable_credit_sales === true;
    const creditReservationsEnabled = hasBranchContext && hasModule('credits') && features.enable_credit_reservations === true;
    const settingsVisible = false;
    const settingsActive = false;

    const managementItems: NavItem[] = [
        hasModule('pos') && can('quotations.view') ? { label: 'Cotizaciones', href: route('quotations.index'), active: route().current('quotations.*') } : null,
        hasModule('inventory') && can('products.view') ? { label: t('nav.products'), href: route('products.index'), active: route().current('products.*') } : null,
        hasModule('customers') && can('customers.view') ? { label: 'Clientes', href: route('customers.index'), active: route().current('customers.*') } : null,
        can('users.view') ? { label: 'Usuarios', href: route('users.index'), active: route().current('users.*') } : null,
        hasModule('inventory') && can('price_lists.view') ? { label: 'Listas de precios', href: route('price-lists.index'), active: route().current('price-lists.*') } : null,
        hasModule('purchases') && can('purchases.view') ? { label: 'Compras', href: route('purchases.index'), active: route().current('purchases.*') } : null,
        hasModule('inventory') && can('inventory.view') ? { label: t('nav.stock'), href: route('stock.index'), active: route().current('stock.*') } : null,
        branchesEnabled && activeBranch && can('inventory.transfers.view') ? { label: 'Traslados', href: route('inventory.transfers.index'), active: route().current('inventory.transfers.*') } : null,
        hasModule('cash_register') && can('cash_register.view') ? { label: 'Caja', href: route('cash-register.index'), active: route().current('cash-register.*') } : null,
        can('fuel.manage_terminals') ? { label: 'Terminales Fuel', href: route('fuel.terminals.index'), active: route().current('fuel.terminals.*') } : null,
        can('fuel.manage_pumps') ? { label: 'Surtidores Fuel', href: route('fuel.pumps.index'), active: route().current('fuel.pumps.*') } : null,
        hasModule('routes') && can('routes.work') ? { label: 'Mis rutas', href: route('routes.mobile.zones'), active: route().current('routes.mobile.*') } : null,
        hasModule('routes') && can('routes.manage') ? { label: 'Rutas', href: route('routes.zones.index'), active: route().current('routes.zones.*') } : null,
        hasModule('routes') && can('routes.pre_sales.admin_view') ? { label: 'Operación de rutas', href: route('routes.global-operations.index'), active: route().current('routes.global-operations.*') } : null,
        hasModule('routes') && can('routes.pre_sales.admin_view') ? { label: 'Preventas', href: route('routes.pre-sales.index'), active: route().current('routes.pre-sales.*') } : null,
        hasModule('routes') && can('routes.pre_sales.admin_view') ? { label: 'Preparaciones', href: route('routes.preparation-batches.index'), active: route().current('routes.preparation-batches.*') } : null,
        hasModule('routes') && can('routes.pre_sales.admin_view') ? { label: 'Lotes de ventas de ruta', href: route('routes.delivery-batches.index'), active: route().current('routes.delivery-batches.*') } : null,
        hasModule('routes') && can('routes.pre_sales.admin_view') ? { label: 'Jornadas cerradas', href: route('routes.work-days.closed'), active: route().current('routes.work-days.*') } : null,
        features.payment_confirmations_readable && can('payment_confirmations.view') ? { label: 'Confirmaciones', href: route('payment-confirmations.index'), active: route().current('payment-confirmations.*') } : null,
        creditSalesEnabled && can('credits.accounts.view') ? { group: 'Créditos de Clientes', label: 'Cuentas por cobrar', href: route('credits.accounts.index'), active: route().current('credits.accounts.*') } : null,
        creditSalesEnabled && (can('credits.payments.view') || can('credits.payments.create')) ? { group: 'Créditos de Clientes', label: 'Abonos de clientes', href: route('credits.payments.index'), active: route().current('credits.payments.*') } : null,
        hasBranchContext && !creditSalesEnabled && features.credit_collections_available && can('credits.payments.create') ? { group: 'Créditos de Clientes', label: 'Cobros pendientes', href: route('credits.payments.index'), active: route().current('credits.payments.*') } : null,
        creditReservationsEnabled && canViewCredits ? { group: 'Créditos de Clientes', label: 'Reservas de crédito', href: route('credits.index'), active: route().current('credits.index') || route().current('credits.customers.*') || route().current('credits.receipts.*') } : null,
        features.supplier_payables_readable && can('supplier_payables.view') ? { group: 'Créditos a Proveedores', label: 'Cuentas por pagar', href: route('supplier-payables.index'), active: route().current('supplier-payables.index') || route().current('supplier-payables.statement') || route().current('supplier-payables.charges.*') } : null,
        features.supplier_payables_readable && can('supplier_payables.view') ? { group: 'Créditos a Proveedores', label: 'Abonos a proveedores', href: route('supplier-payables.payments.index'), active: route().current('supplier-payables.payments.*') } : null,
        features.manual_billing_readable && can('manual_billing.view') ? { group: 'Control de facturación', label: 'Control manual de facturación', href: route('manual-billing.index'), active: route().current('manual-billing.index') } : null,
        features.manual_billing_inventory_readable && can('manual_billing.view') ? { group: 'Control de facturación', label: 'Inventario de control', href: route('manual-billing.inventory'), active: route().current('manual-billing.inventory') } : null,
    ].filter(Boolean) as NavItem[];

    const reportGroups: ReportGroup[] = [
        {
            id: 'finance',
            label: 'Caja y finanzas',
            items: [
                hasModule('reports') && can('reports.daily.view') ? { label: 'Diario', href: route('reports.daily'), active: route().current('reports.daily') } : null,
                features.payment_confirmations_report_enabled && can('reports.confirmations.view') ? { label: 'Reporte de confirmaciones', href: route('reports.confirmations'), active: route().current('reports.confirmations') } : null,
                hasModule('reports') && can('reports.expenses.view') ? { label: 'Gastos', href: route('reports.expenses'), active: route().current('reports.expenses') } : null,
                hasModule('reports') && can('reports.profit.view') ? { label: 'Utilidades', href: route('reports.profit'), active: route().current('reports.profit') } : null,
                features.supplier_payables_enabled && can('supplier_payables.reports') ? { label: 'Antigüedad de cuentas por pagar', href: route('supplier-payables.reports.aging'), active: route().current('supplier-payables.reports.*') } : null,
            ],
        },
        {
            id: 'sales',
            label: 'Ventas',
            items: [
                hasModule('reports') && can('reports.sales.view') ? { label: 'Ventas', href: route('reports.sales'), active: route().current('reports.sales') } : null,
                hasModule('reports') && can('reports.sales_detailed.view') ? { label: 'Ventas detalladas', href: route('reports.sales-detailed'), active: route().current('reports.sales-detailed') } : null,
                hasModule('reports') && can('reports.sales_by_date.view') ? { label: 'Ventas por fecha', href: route('reports.sales-by-date'), active: route().current('reports.sales-by-date') } : null,
                hasModule('reports') && can('reports.sales_by_seller.view') ? { label: 'Ventas por vendedor', href: route('reports.sales-by-seller'), active: route().current('reports.sales-by-seller') } : null,
                hasModule('reports') && can('reports.sales.view') && can('reports.sales.summary.view') ? { label: 'Análisis de ventas global', href: route('reports.sales-global'), active: route().current('reports.sales-global') } : null,
            ],
        },
        {
            id: 'customers',
            label: 'Clientes',
            items: [
                hasModule('reports') && can('reports.sales_by_customer.view') ? { label: 'Ventas por cliente', href: route('reports.sales-by-customer'), active: route().current('reports.sales-by-customer') } : null,
                hasModule('reports') && can('reports.sales_by_customer.view') ? { label: 'Clientes nuevos', href: route('reports.customers-new'), active: route().current('reports.customers-new') } : null,
                hasModule('reports') && can('reports.sales_by_customer.view') ? { label: 'Clientes salidas', href: route('reports.customers-departures'), active: route().current('reports.customers-departures') } : null,
                hasModule('reports') && can('reports.sales_by_customer.view') ? { label: 'Constancia', href: route('reports.customer-consistency'), active: route().current('reports.customer-consistency') } : null,
                hasModule('reports') && can('reports.sales_by_customer.view') ? { label: 'Pareto (80-20)', href: route('reports.pareto'), active: route().current('reports.pareto') } : null,
            ],
        },
        {
            id: 'products',
            label: 'Productos',
            items: [
                hasModule('reports') && can('reports.top_products.view') ? { label: 'Productos más vendidos', href: route('reports.top-products'), active: route().current('reports.top-products') } : null,
                hasModule('reports') && can('reports.products_sold_summary.view') ? { label: 'Análisis de ventas por producto', href: route('reports.products-sold-summary'), active: route().current('reports.products-sold-summary') } : null,
                hasModule('reports') && can('reports.products_sold_detailed.view') ? { label: 'Productos vendidos detallado', href: route('reports.products-sold-detailed'), active: route().current('reports.products-sold-detailed') } : null,
                hasModule('reports') && can('reports.products_without_sales.view') ? { label: 'Productos sin ventas', href: route('reports.products-without-sales'), active: route().current('reports.products-without-sales') } : null,
                hasModule('reports') && can('reports.products_without_cost.view') ? { label: 'Productos sin costo', href: route('reports.products-without-cost'), active: route().current('reports.products-without-cost') } : null,
                hasModule('reports') && can('reports.anomalous_prices.view') ? { label: 'Precios anómalos', href: route('reports.anomalous-prices'), active: route().current('reports.anomalous-prices') } : null,
            ],
        },
        {
            id: 'inventory',
            label: 'Inventario',
            items: [
                hasModule('reports') && can('reports.inventory.view') ? { label: 'Inventario', href: route('reports.inventory'), active: route().current('reports.inventory') } : null,
                hasModule('reports') && can('reports.low_stock.view') ? { label: 'Stock bajo', href: route('reports.low-stock'), active: route().current('reports.low-stock') } : null,
                hasModule('reports') && can('reports.inventory_adjustments.view') ? { label: 'Ajustes de inventario', href: route('reports.inventory-adjustments'), active: route().current('reports.inventory-adjustments*') } : null,
                hasModule('reports') && can('reports.warehouse_money.view') ? { label: 'Dinero en bodega', href: route('reports.warehouse-money'), active: route().current('reports.warehouse-money') } : null,
            ],
        },
        {
            id: 'routes',
            label: 'Rutas',
            items: [
                hasModule('routes') && can('routes.reports.sap.view') ? { label: 'Reporte SAP de rutas', href: route('routes.reports.sap'), active: route().current('routes.reports.sap*') } : null,
            ],
        },
    ].map(({ id, label, items }) => ({ id, label, items: items.filter((item): item is NavItem => item !== null) }))
        .filter((group) => group.items.length > 0);
    const reportItems = reportGroups.flatMap((group) => group.items);

    const managementActive = managementItems.some((item) => item.active);
    const reportsActive = reportItems.some((item) => item.active);

    const settingsItems: NavItem[] = [];

    useEffect(() => {
        const handleClickOutside = (event: MouseEvent) => {
            if (navRef.current && !navRef.current.contains(event.target as Node)) {
                setOpenDropdown(null);
            }
        };

        document.addEventListener('mousedown', handleClickOutside);

        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    useEffect(() => {
        const close = (event: KeyboardEvent) => event.key === 'Escape' && setShowingNavigationDropdown(false);
        document.addEventListener('keydown', close);
        const previousOverflow = document.body.style.overflow;
        if (showingNavigationDropdown) {
            document.body.style.overflow = 'hidden';
        }

        return () => {
            document.removeEventListener('keydown', close);
            document.body.style.overflow = previousOverflow;
        };
    }, [showingNavigationDropdown]);

    useEffect(() => {
        setShowingNavigationDropdown(false);
        setOpenDropdown(null);
    }, [page.url]);

    return (
        <div className="min-h-screen bg-[#f3f4f6] text-slate-900">
            <nav className="sticky top-0 z-50 border-b border-slate-800 bg-slate-950/95 shadow-lg shadow-slate-950/10 backdrop-blur-xl">
                <div className="w-full px-4 sm:px-6 lg:px-8">
                    <div className="flex h-16 justify-between">
                        <div className="flex min-w-0">
                            <div className="flex shrink-0 items-center">
                                <Link href={route('dashboard')} className="flex min-w-0 items-center gap-3">
                                    {navigationBrand.logo_url && (
                                        <span className="flex h-10 shrink-0 items-center overflow-hidden rounded-xl bg-white/95 px-2 shadow-lg shadow-slate-950/20 ring-1 ring-white/10">
                                            <img
                                                src={navigationBrand.logo_url}
                                                alt={navigationBrand.business_name ?? 'Logo'}
                                                className="h-8 w-auto max-w-40 object-contain"
                                            />
                                        </span>
                                    )}
                                    <span className="hidden min-w-0 sm:block">
                                        {navigationBrand.business_name && (
                                            <span
                                                className="block max-w-64 truncate text-sm font-bold leading-tight tracking-tight text-white xl:max-w-80"
                                                title={[
                                                    navigationBrand.business_name,
                                                    navigationBrand.branch_name,
                                                ].filter(Boolean).join(' - ')}
                                            >
                                                {navigationBrand.business_name}
                                                {navigationBrand.branch_name
                                                    ? ` - ${navigationBrand.branch_name}`
                                                    : ''}
                                            </span>
                                        )}
                                        <span className="mt-0.5 block text-[11px] font-semibold uppercase tracking-[0.12em] text-orange-400">
                                            {navigationBrand.subtitle}
                                        </span>
                                    </span>
                                </Link>
                            </div>

                            <div
                                ref={navRef}
                                className="hidden min-w-0 flex-1 flex-wrap items-center gap-2 lg:-my-px lg:ms-6 xl:flex"
                            >
                                <HomeNavLink active={route().current('dashboard')} />
                                {hasModule('pos') && can('pos.view') && (
                                    <TopNavLink
                                        item={{
                                            label: 'POS',
                                            href: route('sales.create'),
                                            active: route().current('sales.create'),
                                        }}
                                    />
                                )}
                                {managementItems.length > 0 && (
                                    <TopNavDropdown
                                        id="management"
                                        label="Gestión"
                                        active={Boolean(managementActive)}
                                        items={managementItems}
                                        openDropdown={openDropdown}
                                        setOpenDropdown={setOpenDropdown}
                                    />
                                )}
                                {reportItems.length > 0 && (
                                    <TopNavDropdown
                                        id="reports"
                                        label="Reportes"
                                        active={Boolean(reportsActive)}
                                        items={reportItems}
                                        reportGroups={reportGroups}
                                        openDropdown={openDropdown}
                                        setOpenDropdown={setOpenDropdown}
                                    />
                                )}
                                {settingsVisible && (
                                    <TopNavDropdown
                                        id="settings"
                                        label="Configuración"
                                        active={Boolean(settingsActive)}
                                        items={settingsItems}
                                        openDropdown={openDropdown}
                                        setOpenDropdown={setOpenDropdown}
                                    />
                                )}
                            </div>
                        </div>

                        <div className="hidden min-w-0 gap-2 lg:ms-4 xl:flex lg:items-center 2xl:gap-3 2xl:ms-6">
                            {user?.id === 1 && availableBusinesses && (
                                <label className="flex items-center gap-2 text-xs font-semibold text-slate-400">
                                    Negocio actual
                                    <select
                                        value={currentBusinessId ?? ''}
                                        onChange={(event) =>
                                            router.post(
                                                route('tenant.switch'),
                                                { business_id: Number(event.target.value) },
                                                { preserveScroll: true },
                                            )
                                        }
                                        className="h-10 max-w-36 rounded-xl border-slate-700 bg-slate-900 text-sm font-semibold text-slate-100 shadow-sm focus:border-orange-500 focus:ring-4 focus:ring-orange-500/20 xl:max-w-44 2xl:max-w-56"
                                    >
                                        <option value="" disabled>
                                            Cambiar negocio
                                        </option>
                                        {availableBusinesses.map((business) => (
                                            <option key={business.id} value={business.id}>
                                                {business.name}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                            )}
                            {branchesEnabled && branches.length > 0 && (
                                <label className="flex items-center gap-2 text-xs font-semibold text-slate-400">
                                    Sucursal activa
                                    <select
                                        value={activeBranch?.id ?? ''}
                                        disabled={!branchCanSwitch}
                                        onChange={(event) =>
                                            router.post(
                                                route('branches.active'),
                                                { branch_id: Number(event.target.value) },
                                                { preserveScroll: true, preserveState: false },
                                            )
                                        }
                                        className="h-10 max-w-36 rounded-xl border-slate-700 bg-slate-900 text-sm font-semibold text-slate-100 shadow-sm focus:border-orange-500 focus:ring-4 focus:ring-orange-500/20 disabled:cursor-not-allowed disabled:bg-slate-900 disabled:text-slate-500 xl:max-w-40 2xl:max-w-48"
                                    >
                                        {branches.map((branch) => (
                                            <option key={branch.id} value={branch.id}>
                                                {branch.name}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                            )}
                            <Dropdown>
                                <Dropdown.Trigger>
                                    <button
                                        type="button"
                                        className="inline-flex items-center gap-2 rounded-2xl bg-slate-900 px-3 py-2 text-sm font-medium leading-4 text-slate-200 transition-all duration-200 hover:bg-slate-800 hover:text-white focus:outline-none focus:ring-4 focus:ring-orange-500/20"
                                    >
                                        <span className="flex h-7 w-7 items-center justify-center rounded-full bg-gradient-to-br from-orange-500 to-amber-500 text-xs font-bold text-white">
                                            {user?.name?.slice(0, 1).toUpperCase()}
                                        </span>
                                        {user?.name}
                                        <svg className="-me-0.5 ms-2 h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                            <path fillRule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clipRule="evenodd" />
                                        </svg>
                                    </button>
                                </Dropdown.Trigger>

                                <Dropdown.Content>
                                    <Dropdown.Link href={route('profile.edit')}>
                                        {t('auth.profile')}
                                    </Dropdown.Link>
                                    <Dropdown.Link href={route('logout')} method="post" as="button">
                                        {t('auth.logout')}
                                    </Dropdown.Link>
                                </Dropdown.Content>
                            </Dropdown>
                        </div>

                        <div className="-me-2 flex items-center xl:hidden">
                            <button
                                type="button"
                                onClick={() => setShowingNavigationDropdown((current) => !current)}
                                className="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg p-2 text-slate-300 transition hover:bg-slate-800 hover:text-white focus:bg-slate-800 focus:text-white focus:outline-none"
                                aria-controls="tenant-mobile-navigation"
                                aria-expanded={showingNavigationDropdown}
                                aria-label={showingNavigationDropdown ? 'Cerrar menú' : 'Abrir menú'}
                            >
                                <svg className="h-6 w-6" stroke="currentColor" fill="none" viewBox="0 0 24 24">
                                    <path
                                        className={!showingNavigationDropdown ? 'inline-flex' : 'hidden'}
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                        strokeWidth="2"
                                        d="M4 6h16M4 12h16M4 18h16"
                                    />
                                    <path
                                        className={showingNavigationDropdown ? 'inline-flex' : 'hidden'}
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                        strokeWidth="2"
                                        d="M6 18L18 6M6 6l12 12"
                                    />
                                </svg>
                            </button>
                        </div>
                    </div>
                </div>
            </nav>

            {showingNavigationDropdown && (
                    <div className="fixed inset-0 z-[60] overflow-hidden bg-slate-950/60 xl:hidden" onMouseDown={() => setShowingNavigationDropdown(false)}>
                    <div id="tenant-mobile-navigation" role="dialog" aria-modal="true" aria-label="Menú principal" className="h-[100dvh] max-h-screen w-[min(22rem,88vw)] overflow-y-auto overscroll-contain bg-slate-950 pb-4" onMouseDown={(event) => event.stopPropagation()}>
                    <div className="flex items-center justify-between px-4 py-3 text-white"><strong>Menú</strong><button type="button" onClick={() => setShowingNavigationDropdown(false)} className="min-h-11 min-w-11 rounded-lg" aria-label="Cerrar menú">×</button></div>
                    <div className="space-y-1 pb-3 pt-2">
                        <MobileMenuLink item={{ label: 'Inicio', href: route('dashboard'), active: route().current('dashboard') }} close={() => setShowingNavigationDropdown(false)} />
                        {hasModule('pos') && can('pos.view') && <MobileMenuLink item={{ label: 'POS', href: route('sales.create'), active: route().current('sales.create') }} close={() => setShowingNavigationDropdown(false)} />}
                        <MobileMenuGroup label="Gestión" items={managementItems} open={mobileGroups.management} setOpen={() => setMobileGroups((groups) => ({ ...groups, management: !groups.management }))} close={() => setShowingNavigationDropdown(false)} />
                        <MobileMenuGroup label="Reportes" items={reportItems} reportGroups={reportGroups} open={mobileGroups.reports} setOpen={() => setMobileGroups((groups) => ({ ...groups, reports: !groups.reports }))} close={() => setShowingNavigationDropdown(false)} />
                        {settingsVisible && <MobileMenuGroup label="Configuración" items={settingsItems} open={mobileGroups.settings} setOpen={() => setMobileGroups((groups) => ({ ...groups, settings: !groups.settings }))} close={() => setShowingNavigationDropdown(false)} />}
                    </div>
                    <div className="border-t border-slate-800 pb-1 pt-4">
                        <div className="px-4">
                            <div className="text-base font-medium text-white">{user?.name}</div>
                            <div className="text-sm font-medium text-slate-400">{user?.email}</div>
                        </div>

                        {user?.id === 1 && availableBusinesses && (
                            <div className="mt-3 px-4">
                                <label className="block text-xs font-semibold text-slate-500">
                                    Negocio actual
                                </label>
                                <select
                                    value={currentBusinessId ?? ''}
                                    onChange={(event) => {
                                        setShowingNavigationDropdown(false);
                                        router.post(
                                            route('tenant.switch'),
                                            { business_id: Number(event.target.value) },
                                            { preserveScroll: true },
                                        );
                                    }}
                                    className="mt-1 h-10 w-full rounded-xl border-slate-200 bg-white text-sm font-semibold text-slate-700 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                >
                                    <option value="" disabled>
                                        Cambiar negocio
                                    </option>
                                    {availableBusinesses.map((business) => (
                                        <option key={business.id} value={business.id}>
                                            {business.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        )}

                        {branchesEnabled && branches.length > 0 && (
                            <div className="mt-3 px-4">
                                <label className="block text-xs font-semibold text-slate-500">
                                    Sucursal activa
                                </label>
                                <select
                                    value={activeBranch?.id ?? ''}
                                    disabled={!branchCanSwitch}
                                    onChange={(event) => {
                                        setShowingNavigationDropdown(false);
                                        router.post(
                                            route('branches.active'),
                                            { branch_id: Number(event.target.value) },
                                            { preserveScroll: true, preserveState: false },
                                        );
                                    }}
                                    className="mt-1 h-10 w-full rounded-xl border-slate-200 bg-white text-sm font-semibold text-slate-700 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100 disabled:cursor-not-allowed disabled:bg-slate-50 disabled:text-slate-500"
                                >
                                    {branches.map((branch) => (
                                        <option key={branch.id} value={branch.id}>
                                            {branch.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        )}

                        <div className="mt-3 space-y-1">
                            <ResponsiveNavLink href={route('profile.edit')} onClick={() => setShowingNavigationDropdown(false)}>
                                {t('auth.profile')}
                            </ResponsiveNavLink>
                            <ResponsiveNavLink method="post" href={route('logout')} as="button" onClick={() => setShowingNavigationDropdown(false)}>
                                {t('auth.logout')}
                            </ResponsiveNavLink>
                        </div>
                    </div>
                    </div>
                    </div>
                )}
            <MaintenanceAnnouncementBanner announcement={maintenanceAnnouncement} />

            {header && (
                <header className="border-b border-slate-200/70 bg-white/70 backdrop-blur-xl">
                    <div className="mx-auto max-w-[1800px] px-5 py-5 sm:px-6">
                        {header}
                    </div>
                </header>
            )}

            <main className="min-h-[calc(100vh-4rem)] bg-[#f3f4f6]">{children}</main>

            {sessionExpired && (
                <div className="fixed inset-0 z-[100] flex items-center justify-center bg-slate-950/60 px-4">
                    <div className="w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl">
                        <h2 className="text-lg font-semibold text-slate-950">Sesión expirada</h2>
                        <p className="mt-2 text-sm text-slate-600">
                            Por seguridad, tu sesión expiró. Inicia sesión nuevamente para continuar.
                        </p>
                        {sessionExpiredInPos && (
                            <p className="mt-3 rounded-xl bg-orange-50 px-3 py-2 text-sm font-medium text-orange-700">
                                Tu venta quedó guardada como borrador.
                            </p>
                        )}
                        <div className="mt-5 flex justify-end">
                            <button
                                type="button"
                                onClick={() => {
                                    window.location.href = route('login');
                                }}
                                className="rounded-xl bg-orange-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-orange-700"
                            >
                                Iniciar sesión
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}

function TopNavLink({ item }: { item: NavItem }) {
    return (
        <Link
            href={item.href}
            className={[
                'inline-flex items-center rounded-xl px-4 py-2 text-sm leading-5 transition-all duration-200 focus:outline-none',
                'shrink-0',
                item.active
                    ? 'bg-orange-500/15 font-semibold text-orange-300 shadow-sm ring-1 ring-orange-500/20'
                    : 'font-medium text-slate-300 hover:bg-slate-800 hover:text-white',
            ].join(' ')}
        >
            {item.label}
        </Link>
    );
}

function HomeNavLink({ active }: { active: boolean }) {
    return (
        <Link
            href={route('dashboard')}
            aria-label="Inicio"
            title="Inicio"
            className={[
                'inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl transition-all duration-200 focus:outline-none',
                active
                    ? 'bg-orange-500/15 text-orange-300 shadow-sm ring-1 ring-orange-500/20'
                    : 'text-slate-300 hover:bg-slate-800 hover:text-white',
            ].join(' ')}
        >
            <svg
                className="h-5 w-5"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                strokeWidth="2"
                strokeLinecap="round"
                strokeLinejoin="round"
                aria-hidden="true"
            >
                <path d="m3 11 9-8 9 8" />
                <path d="M5 10v10h14V10" />
                <path d="M9 20v-6h6v6" />
            </svg>
        </Link>
    );
}

function MobileMenuLink({ item, close }: { item: NavItem; close: () => void }) {
    return <Link href={item.href} onClick={close} aria-current={item.active ? 'page' : undefined} className={`mx-3 flex min-h-11 items-center rounded-lg px-3 text-sm ${item.active ? 'bg-orange-500/15 font-semibold text-orange-300' : 'text-slate-200 hover:bg-slate-800'}`}>{item.label}</Link>;
}

function MobileMenuGroup({ label, items, open, setOpen, close, reportGroups }: { label: string; items: NavItem[]; open: boolean; setOpen: () => void; close: () => void; reportGroups?: ReportGroup[] }) {
    if (items.length === 0) return null;
    if (reportGroups) {
        const panelId = 'mobile-reports';

        return (
            <section className="border-t border-slate-800 py-1">
                <button
                    type="button"
                    aria-expanded={open}
                    aria-controls={panelId}
                    onClick={setOpen}
                    className={`flex min-h-11 w-full items-center justify-between px-6 text-left text-xs font-semibold uppercase tracking-wide focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-orange-400 ${items.some((item) => item.active) ? 'text-orange-300' : 'text-slate-400'}`}
                >
                    {label}<span aria-hidden="true">{open ? '−' : '+'}</span>
                </button>
                <div id={panelId} hidden={!open} className="pb-1 pl-4 pr-3">
                    {open && <ReportAccordion groups={reportGroups} panelId={panelId} mobile close={close} />}
                </div>
            </section>
        );
    }

    return <section className="border-t border-slate-800 py-1"><button type="button" aria-expanded={open} onClick={setOpen} className="flex min-h-11 w-full items-center justify-between px-6 text-left text-xs font-semibold uppercase tracking-wide text-slate-400">{label}<span>{open ? '−' : '+'}</span></button>{open && items.map((item, index) => <div key={item.href}>
        {item.group && item.group !== items[index - 1]?.group && <p className="mx-6 mt-2 text-xs font-semibold text-slate-400">{item.group}</p>}
        <MobileMenuLink item={item} close={close} />
    </div>)}</section>;
}

function ReportAccordion({ groups, panelId, close, mobile = false }: { groups: ReportGroup[]; panelId: string; close: () => void; mobile?: boolean }) {
    const [expanded, setExpanded] = useState<string | null>(() =>
        groups.find((group) => group.items.some((item) => item.active))?.id
        ?? (groups.length === 1 ? groups[0].id : null),
    );
    const focusStyle = 'focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-orange-500';

    return (
        <div className={mobile ? 'divide-y divide-slate-800' : 'divide-y divide-slate-100'}>
            {groups.map(({ id, label, items }) => {
                const isOpen = expanded === id;
                const isActive = items.some((item) => item.active);
                const groupId = `${panelId}-${id}`;
                const headingColor = mobile
                    ? (isActive ? 'bg-orange-500/10 text-orange-300' : 'text-slate-200 hover:bg-slate-800')
                    : (isActive ? 'bg-orange-50 text-orange-700' : 'text-slate-800 hover:bg-slate-50');

                return (
                    <div key={id}>
                        <button
                            type="button"
                            aria-expanded={isOpen}
                            aria-controls={groupId}
                            onClick={() => setExpanded((current) => current === id ? null : id)}
                            className={`flex w-full items-center gap-2 rounded-lg px-3 text-left text-sm font-semibold transition-colors duration-150 ${mobile ? 'min-h-11' : 'min-h-9'} ${headingColor} ${focusStyle}`}
                        >
                            <span className="min-w-0 flex-1 break-words">{label}</span>
                            <span className={`shrink-0 rounded-full px-1.5 text-xs font-medium tabular-nums ${mobile ? 'bg-slate-800 text-slate-300' : 'bg-slate-100 text-slate-600'}`}>
                                {items.length}
                            </span>
                            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" strokeWidth="1.5" aria-hidden="true" className={`h-4 w-4 shrink-0 transition-transform duration-150 ${isOpen ? 'rotate-180' : ''}`}>
                                <path d="m5 7.5 5 5 5-5" strokeLinecap="round" strokeLinejoin="round" />
                            </svg>
                        </button>
                        <ul id={groupId} hidden={!isOpen} className="pb-1 pl-4">
                            {isOpen && items.map((item) => {
                                const linkColor = mobile
                                    ? (item.active ? 'bg-orange-500/15 font-semibold text-orange-300' : 'text-slate-200 hover:bg-slate-800')
                                    : (item.active ? 'bg-orange-50 font-semibold text-orange-700' : 'text-slate-700 hover:bg-orange-50 hover:text-orange-700');

                                return (
                                    <li key={item.href}>
                                        <Link
                                            href={item.href}
                                            aria-current={item.active ? 'page' : undefined}
                                            onClick={close}
                                            className={`flex items-center rounded-lg px-3 py-1.5 text-sm transition-colors duration-150 ${mobile ? 'min-h-11' : 'min-h-8'} ${linkColor} ${focusStyle}`}
                                        >
                                            <span className="min-w-0 break-words">{item.label}</span>
                                        </Link>
                                    </li>
                                );
                            })}
                        </ul>
                    </div>
                );
            })}
        </div>
    );
}

function TopNavDropdown({
    id,
    label,
    active,
    items,
    reportGroups,
    openDropdown,
    setOpenDropdown,
}: {
    id: DropdownKey;
    label: string;
    active: boolean;
    items: NavItem[];
    reportGroups?: ReportGroup[];
    openDropdown: DropdownKey | null;
    setOpenDropdown: (value: DropdownKey | null) => void;
}) {
    const isOpen = openDropdown === id;
    const isReports = reportGroups !== undefined;
    const panelId = isReports ? 'desktop-reports' : undefined;
    const dropdownRef = useRef<HTMLDivElement>(null);
    const triggerRef = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        if (!isReports || !isOpen) return;

        const closeOnOutsideClick = (event: PointerEvent) => {
            if (event.target instanceof Node && !dropdownRef.current?.contains(event.target)) {
                setOpenDropdown(null);
            }
        };
        const closeOnEscape = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                setOpenDropdown(null);
                triggerRef.current?.focus();
            }
        };

        document.addEventListener('pointerdown', closeOnOutsideClick);
        document.addEventListener('keydown', closeOnEscape);
        return () => {
            document.removeEventListener('pointerdown', closeOnOutsideClick);
            document.removeEventListener('keydown', closeOnEscape);
        };
    }, [isReports, isOpen, setOpenDropdown]);

    return (
        <div ref={dropdownRef} className="relative shrink-0">
            <button
                ref={triggerRef}
                type="button"
                onClick={() => setOpenDropdown(isOpen ? null : id)}
                className={[
                    'inline-flex items-center gap-1.5 rounded-xl px-4 py-2 text-sm leading-5 transition-all duration-200 focus:outline-none',
                    isReports ? 'focus-visible:ring-2 focus-visible:ring-orange-400' : '',
                    active || isOpen
                        ? 'bg-orange-500/15 font-semibold text-orange-300 shadow-sm ring-1 ring-orange-500/20'
                        : 'font-medium text-slate-300 hover:bg-slate-800 hover:text-white',
                ].join(' ')}
                aria-expanded={isOpen}
                aria-controls={panelId}
            >
                {label}
                <svg
                    className={[
                        'h-4 w-4 transition-transform duration-200',
                        isOpen ? 'rotate-180' : '',
                    ].join(' ')}
                    xmlns="http://www.w3.org/2000/svg"
                    viewBox="0 0 20 20"
                    fill="currentColor"
                    aria-hidden="true"
                >
                    <path
                        fillRule="evenodd"
                        d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                        clipRule="evenodd"
                    />
                </svg>
            </button>

            {reportGroups && panelId ? (
                <div id={panelId} hidden={!isOpen} className="absolute left-0 z-50 mt-2 max-h-[min(72vh,calc(100dvh_-_6rem))] w-80 max-w-[calc(100vw_-_2rem)] overflow-y-auto overscroll-contain rounded-xl border border-slate-200 bg-white p-2 shadow-lg">
                    {isOpen && <ReportAccordion groups={reportGroups} panelId={panelId} close={() => setOpenDropdown(null)} />}
                </div>
            ) : isOpen && (
                <div className="absolute left-0 z-50 mt-2 max-h-[72vh] min-w-56 overflow-y-auto rounded-xl border border-slate-200 bg-white py-2 shadow-lg">
                    {items.map((item, index) => (
                        <div key={item.href}>
                        {item.group && item.group !== items[index - 1]?.group && <p className="mt-1 border-t border-slate-100 px-4 pt-2 text-xs font-semibold text-slate-500">{item.group}</p>}
                        <Link
                            href={item.href}
                            aria-current={item.active ? 'page' : undefined}
                            onClick={() => setOpenDropdown(null)}
                            className={[
                                'block px-4 py-2 text-sm transition-colors duration-150 hover:bg-orange-50 hover:text-orange-700',
                                item.active ? 'font-semibold text-orange-700' : 'text-slate-700',
                            ].join(' ')}
                        >
                            {item.label}
                        </Link>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
