<?php

namespace App\Support;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

class Permissions
{
    public const SUPPLIER_PAYABLES = [
        'supplier_payables.view' => 'Consultar cuentas por pagar',
        'supplier_payables.pay' => 'Registrar abonos a proveedores',
        'supplier_payables.cancel' => 'Anular abonos a proveedores',
        'supplier_payables.advance' => 'Autorizar anticipos a proveedores',
        'supplier_payables.adjust' => 'Ajustar saldos de proveedores',
        'supplier_payables.reverse' => 'Revertir ajustes de proveedores',
        'supplier_payables.reports' => 'Consultar reportes de cuentas por pagar',
        'supplier_payables.export' => 'Exportar cuentas por pagar',
        'supplier_payables.configure' => 'Configurar cuentas por pagar',
    ];

    public const POS_VIEW = 'pos.view';
    public const POS_SELL = 'pos.sell';
    public const POS_APPLY_DISCOUNT = 'pos.apply_discount';
    public const POS_MANUAL_PRICE = 'pos.manual_price';
    public const FUEL_VIEW = 'fuel.view';
    public const FUEL_RECORD_MANUAL = 'fuel.record_manual';
    public const FUEL_RECORD_AUTO = 'fuel.record_automatic';
    public const FUEL_MANAGE_PUMPS = 'fuel.manage_pumps';
    public const FUEL_MANAGE_TERMINALS = 'fuel.manage_terminals';

    private const EXPLICIT_ASSIGNMENT_PERMISSIONS = [self::FUEL_MANAGE_PUMPS, self::FUEL_MANAGE_TERMINALS, self::SALES_CANCEL_FEL_CONTINGENCY];

    public const SALES_VIEW = 'sales.view';
    public const SALES_CANCEL = 'sales.cancel';
    public const SALES_CANCEL_FEL_CONTINGENCY = 'sales.cancel_fel_contingency';
    public const SALES_PRINT = 'sales.print';
    public const SALES_DISCOUNT_APPLY = 'sales.discount.apply';
    public const QUOTATIONS_VIEW = 'quotations.view';
    public const QUOTATIONS_CREATE = 'quotations.create';
    public const QUOTATIONS_CONVERT = 'quotations.convert';
    public const QUOTATIONS_CANCEL = 'quotations.cancel';
    public const QUOTATIONS_PRINT = 'quotations.print';

    public const PURCHASES_VIEW = 'purchases.view';
    public const PURCHASES_CREATE = 'purchases.create';
    public const PURCHASES_CANCEL = 'purchases.cancel';
    public const PURCHASES_EXPORT = 'purchases.export';

    public const PRODUCTS_VIEW = 'products.view';
    public const PRODUCTS_CREATE = 'products.create';
    public const PRODUCTS_UPDATE = 'products.update';
    public const PRODUCTS_DELETE = 'products.delete';
    public const BRANDS_VIEW = 'brands.view';
    public const BRANDS_CREATE = 'brands.create';
    public const BRANDS_EDIT = 'brands.edit';
    public const BRANDS_DELETE = 'brands.delete';
    public const PRODUCT_LOCATIONS_VIEW = 'product_locations.view';
    public const PRODUCT_LOCATIONS_CREATE = 'product_locations.create';
    public const PRODUCT_LOCATIONS_EDIT = 'product_locations.edit';
    public const PRODUCT_LOCATIONS_DELETE = 'product_locations.delete';

    public const INVENTORY_VIEW = 'inventory.view';
    public const INVENTORY_ADJUST = 'inventory.adjust';
    public const INVENTORY_TRANSFER = 'inventory.transfer';

    public const CASH_REGISTER_VIEW = 'cash_register.view';
    public const CASH_REGISTER_OPEN = 'cash_register.open';
    public const CASH_REGISTER_CLOSE = 'cash_register.close';
    public const CASH_REGISTER_EXPENSES = 'cash_register.expenses';
    public const CASH_REGISTER_EXPENSES_CANCEL = 'cash_register.expenses.cancel';

    public const REPORTS_SALES_VIEW = 'reports.sales.view';
    public const REPORTS_SALES_SUMMARY_VIEW = 'reports.sales.summary.view';
    public const REPORTS_STOCK_VIEW = 'reports.stock.view';
    public const REPORTS_LOW_STOCK_VIEW = 'reports.low_stock.view';
    public const REPORTS_TOP_PRODUCTS_VIEW = 'reports.top_products.view';
    public const REPORTS_INVENTORY_VIEW = 'reports.inventory.view';
    public const REPORTS_INVENTORY_ADJUSTMENTS_VIEW = 'reports.inventory_adjustments.view';
    public const REPORTS_PRODUCTS_WITHOUT_SALES_VIEW = 'reports.products_without_sales.view';
    public const REPORTS_DAILY_VIEW = 'reports.daily.view';
    public const REPORTS_EXPENSES_VIEW = 'reports.expenses.view';
    public const REPORTS_CONFIRMATIONS_VIEW = 'reports.confirmations.view';
    public const REPORTS_PROFIT_VIEW = 'reports.profit.view';
    public const REPORTS_PRODUCTS_WITHOUT_COST_VIEW = 'reports.products_without_cost.view';
    public const REPORTS_ANOMALOUS_PRICES_VIEW = 'reports.anomalous_prices.view';
    public const REPORTS_WAREHOUSE_MONEY_VIEW = 'reports.warehouse_money.view';
    public const REPORTS_SALES_BY_SELLER_VIEW = 'reports.sales_by_seller.view';
    public const REPORTS_SALES_BY_DATE_VIEW = 'reports.sales_by_date.view';
    public const REPORTS_SALES_BY_CUSTOMER_VIEW = 'reports.sales_by_customer.view';
    public const REPORTS_SALES_DETAILED_VIEW = 'reports.sales_detailed.view';
    public const REPORTS_PRODUCTS_SOLD_DETAILED_VIEW = 'reports.products_sold_detailed.view';
    public const REPORTS_PRODUCTS_SOLD_SUMMARY_VIEW = 'reports.products_sold_summary.view';
    public const REPORTS_ACCOUNTS_RECEIVABLE_VIEW = 'reports.accounts_receivable.view';
    public const REPORTS_CREDIT_PAYMENTS_VIEW = 'reports.credit_payments.view';
    public const REPORTS_EXPORT = 'reports.export';
    public const REPORTS_PURCHASE_COST_HISTORY_VIEW = 'reports.purchase_cost_history.view';

    public const CUSTOMERS_VIEW = 'customers.view';
    public const CUSTOMERS_CREATE = 'customers.create';
    public const CUSTOMERS_UPDATE = 'customers.update';
    public const CUSTOMERS_MANAGE = 'customers.manage';

    public const FEL_DOCUMENTS_VIEW = 'fel.documents.view';
    public const FEL_CERTIFY = 'fel.certify';
    public const FEL_CANCEL = 'fel.cancel';
    public const FEL_TECHNICAL_VIEW = 'fel.technical.view';

    public const PRICE_LISTS_VIEW = 'price_lists.view';
    public const PRICE_LISTS_MANAGE = 'price_lists.manage';

    public const ROUTES_VIEW = 'routes.view';
    public const ROUTES_MANAGE = 'routes.manage';
    public const ROUTES_ASSIGN_CUSTOMERS = 'routes.assign_customers';
    public const ROUTES_WORK = 'routes.work';
    public const ROUTES_PRE_SALES_VIEW = 'routes.pre_sales.view';
    public const ROUTES_PRE_SALES_CREATE = 'routes.pre_sales.create';
    public const ROUTES_PRE_SALES_EDIT = 'routes.pre_sales.edit';
    public const ROUTES_PRE_SALES_CANCEL = 'routes.pre_sales.cancel';
    public const ROUTES_PRE_SALES_ADMIN_VIEW = 'routes.pre_sales.admin_view';
    public const ROUTES_PRE_SALES_PICK = 'routes.pre_sales.pick';
    public const ROUTES_PRE_SALES_INVOICE = 'routes.pre_sales.invoice';
    public const ROUTES_REPORTS_SAP_VIEW = 'routes.reports.sap.view';
    public const ROUTES_COLLECTIONS_OVERRIDE = 'routes.collections.override';
    public const ROUTES_POST_CONVERSION_COLLECTIONS_COLLECT = 'routes.post_conversion_collections.collect';
    public const ROUTES_POST_CONVERSION_COLLECTIONS_REVERSE = 'routes.post_conversion_collections.reverse';
    public const ROUTES_EXTERNAL_DELIVERY_RECONCILE = 'routes.external_delivery.reconcile';
    public const ROUTES_EXTERNAL_DELIVERY_COLLECTION_OVERRIDE = 'routes.external_delivery.collection.override';
    public const ROUTES_EXTERNAL_DELIVERY_RECONCILE_CORRECT = 'routes.external_delivery.reconcile.correct';
    public const ROUTES_DELIVERY_RUNS_VIEW = 'routes.delivery_runs.view';
    public const ROUTES_DELIVERY_RUNS_EXECUTE = 'routes.delivery_runs.execute';
    public const ROUTES_DELIVERY_RUNS_MANAGE = 'routes.delivery_runs.manage';
    public const ROUTES_DELIVERY_RUNS_CORRECT = 'routes.delivery_runs.correct';
    public const ROUTES_DELIVERY_COLLECTIONS_OVERRIDE = 'routes.delivery_collections.override';
    public const ROUTES_DELIVERY_COLLECTIONS_REVERSE = 'routes.delivery_collections.reverse';
    public const ROUTES_PENDING_COLLECTIONS_VIEW = 'routes.pending_collections.view';
    public const ROUTES_PENDING_COLLECTIONS_MANAGE = 'routes.pending_collections.manage';
    public const ROUTES_PENDING_COLLECTIONS_COLLECT = 'routes.pending_collections.collect';
    public const ROUTES_CASH_SETTLEMENTS_VIEW = 'routes.cash_settlements.view';
    public const ROUTES_CASH_SETTLEMENTS_CREATE = 'routes.cash_settlements.create';
    public const ROUTES_CASH_SETTLEMENTS_CONFIRM = 'routes.cash_settlements.confirm';
    public const ROUTES_CASH_SETTLEMENTS_REVIEW = 'routes.cash_settlements.review';
    public const ROUTES_CASH_SETTLEMENTS_CONFIRM_VARIANCE = 'routes.cash_settlements.confirm_variance';
    public const ROUTES_CASH_SETTLEMENTS_REVERSE = 'routes.cash_settlements.reverse';
    public const ROUTES_CASH_VARIANCES_VIEW = 'routes.cash_variances.view';
    public const ROUTES_CASH_VARIANCES_MANAGE = 'routes.cash_variances.manage';
    public const ROUTES_CASH_VARIANCES_RESOLVE = 'routes.cash_variances.resolve';
    public const ROUTES_WORK_DAYS_CLOSE = 'routes.work_days.close';

    public const CREDITS_VIEW = 'credits.view';
    public const CREDITS_CREATE = 'credits.create';
    public const CREDITS_INVOICE = 'credits.invoice';
    public const CREDITS_TRANSFER_CUSTOMER = 'credits.transfer_customer';
    public const CREDITS_CANCEL_LINES = 'credits.cancel_lines';
    public const CREDITS_PRINT = 'credits.print';
    public const CREDITS_MANAGE = 'credits.manage';
    public const CREDITS_ACCOUNTS_VIEW = 'credits.accounts.view';
    public const CREDITS_ACCOUNTS_MANAGE = 'credits.accounts.manage';
    public const CREDITS_SALES_CREATE = 'credits.sales.create';
    public const CREDITS_PAYMENTS_VIEW = 'credits.payments.view';
    public const CREDITS_PAYMENTS_CREATE = 'credits.payments.create';
    public const CREDITS_PAYMENTS_CANCEL = 'credits.payments.cancel';
    public const CREDITS_STATEMENT_VIEW = 'credits.statement.view';
    public const CREDITS_LIMITS_MANAGE = 'credits.limits.manage';
    public const CREDITS_BALANCE_ADJUST = 'credits.balance.adjust';
    public const MANUAL_BILLING_VIEW = 'manual_billing.view';
    public const MANUAL_BILLING_CONFIRM = 'manual_billing.confirm';
    public const MANUAL_BILLING_SKIP = 'manual_billing.skip';
    public const MANUAL_BILLING_ADJUST = 'manual_billing.adjust';
    public const MANUAL_BILLING_OPEN = 'manual_billing.open';
    public const CREDITS_BALANCE_ADJUST_REVERSE = 'credits.balance.adjust.reverse';

    public const USERS_VIEW = 'users.view';
    public const USERS_CREATE = 'users.create';
    public const USERS_UPDATE = 'users.update';
    public const USERS_RESET_PASSWORD = 'users.reset_password';
    public const USERS_ASSIGN_ROLES = 'users.assign_roles';
    public const USERS_DELETE = 'users.delete';

    public const BRANCHES_VIEW = 'branches.view';
    public const BRANCHES_MANAGE = 'branches.manage';
    public const BRANCHES_SWITCH = 'branches.switch';
    public const INVENTORY_TRANSFERS_VIEW = 'inventory.transfers.view';
    public const INVENTORY_TRANSFERS_CREATE = 'inventory.transfers.create';
    public const INVENTORY_TRANSFERS_CANCEL = 'inventory.transfers.cancel';
    public const INVENTORY_TRANSFERS_EXPORT = 'inventory.transfers.export';

    public const TENANT_SETTINGS_VIEW = 'tenant.settings.view';
    public const TENANT_SETTINGS_MANAGE = 'tenant.settings.manage';

    public const SUPER_ADMIN_ACCESS = 'super_admin.access';
    public const SUPER_ADMIN_TENANTS_MANAGE = 'super_admin.tenants.manage';
    public const SUPER_ADMIN_ROLES_MANAGE = 'super_admin.roles.manage';
    public const SUPER_ADMIN_PERMISSIONS_MANAGE = 'super_admin.permissions.manage';

    private const SCOPE_SUPER_ADMIN = 'super_admin';

    public static function catalog(): array
    {
        return [
            self::POS_VIEW => ['name' => 'Ver POS', 'group' => 'POS'],
            self::POS_SELL => ['name' => 'Vender en POS', 'group' => 'POS'],
            self::POS_APPLY_DISCOUNT => ['name' => 'Aplicar descuentos POS', 'group' => 'POS'],
            self::POS_MANUAL_PRICE => ['name' => 'Aplicar precio manual', 'group' => 'POS'],
            self::FUEL_VIEW => ['name' => 'Ver consumos de Blunk Fuel', 'group' => 'Fuel'],
            self::FUEL_RECORD_MANUAL => ['name' => 'Registrar consumos manuales', 'group' => 'Fuel'],
            self::FUEL_RECORD_AUTO => ['name' => 'Registrar consumos automáticos', 'group' => 'Fuel'],
            self::FUEL_MANAGE_PUMPS => ['name' => 'Administrar surtidores y mangueras', 'group' => 'Fuel'],
            self::FUEL_MANAGE_TERMINALS => ['name' => 'Administrar terminales de Blunk Fuel', 'group' => 'Fuel'],
            self::SALES_VIEW => ['name' => 'Ver ventas', 'group' => 'Ventas'],
            self::SALES_CANCEL => ['name' => 'Anular ventas', 'group' => 'Ventas'],
            self::SALES_CANCEL_FEL_CONTINGENCY => ['name' => 'Anular internamente ventas FEL en contingencia', 'group' => 'Ventas'],
            self::SALES_PRINT => ['name' => 'Imprimir ventas', 'group' => 'Ventas'],
            self::SALES_DISCOUNT_APPLY => ['name' => 'Aplicar descuento general', 'group' => 'Ventas'],
            self::QUOTATIONS_VIEW => ['name' => 'Ver cotizaciones', 'group' => 'Cotizaciones'],
            self::QUOTATIONS_CREATE => ['name' => 'Crear cotizaciones', 'group' => 'Cotizaciones'],
            self::QUOTATIONS_CONVERT => ['name' => 'Convertir cotizaciones', 'group' => 'Cotizaciones'],
            self::QUOTATIONS_CANCEL => ['name' => 'Anular cotizaciones', 'group' => 'Cotizaciones'],
            self::QUOTATIONS_PRINT => ['name' => 'Imprimir cotizaciones', 'group' => 'Cotizaciones'],
            self::PURCHASES_VIEW => ['name' => 'Ver compras', 'group' => 'Compras'],
            self::PURCHASES_CREATE => ['name' => 'Crear compras', 'group' => 'Compras'],
            self::PURCHASES_CANCEL => ['name' => 'Anular compras', 'group' => 'Compras'],
            self::PURCHASES_EXPORT => ['name' => 'Exportar compras', 'group' => 'Compras'],
            self::PRODUCTS_VIEW => ['name' => 'Ver productos', 'group' => 'Inventario'],
            self::PRODUCTS_CREATE => ['name' => 'Crear productos', 'group' => 'Inventario'],
            self::PRODUCTS_UPDATE => ['name' => 'Editar productos', 'group' => 'Inventario'],
            self::PRODUCTS_DELETE => ['name' => 'Eliminar productos', 'group' => 'Inventario'],
            self::BRANDS_VIEW => ['name' => 'Ver marcas', 'group' => 'Inventario'],
            self::BRANDS_CREATE => ['name' => 'Crear marcas', 'group' => 'Inventario'],
            self::BRANDS_EDIT => ['name' => 'Editar marcas', 'group' => 'Inventario'],
            self::BRANDS_DELETE => ['name' => 'Eliminar marcas', 'group' => 'Inventario'],
            self::PRODUCT_LOCATIONS_VIEW => ['name' => 'Ver ubicaciones de productos', 'group' => 'Inventario'],
            self::PRODUCT_LOCATIONS_CREATE => ['name' => 'Crear ubicaciones de productos', 'group' => 'Inventario'],
            self::PRODUCT_LOCATIONS_EDIT => ['name' => 'Editar ubicaciones de productos', 'group' => 'Inventario'],
            self::PRODUCT_LOCATIONS_DELETE => ['name' => 'Eliminar ubicaciones de productos', 'group' => 'Inventario'],
            self::INVENTORY_VIEW => ['name' => 'Ver inventario', 'group' => 'Inventario'],
            self::INVENTORY_ADJUST => ['name' => 'Ajustar inventario', 'group' => 'Inventario'],
            self::INVENTORY_TRANSFER => ['name' => 'Trasladar inventario', 'group' => 'Inventario'],
            self::CASH_REGISTER_VIEW => ['name' => 'Ver caja', 'group' => 'Caja'],
            self::CASH_REGISTER_OPEN => ['name' => 'Abrir caja', 'group' => 'Caja'],
            self::CASH_REGISTER_CLOSE => ['name' => 'Cerrar caja', 'group' => 'Caja'],
            self::CASH_REGISTER_EXPENSES => ['name' => 'Registrar gastos de caja', 'group' => 'Caja'],
            self::CASH_REGISTER_EXPENSES_CANCEL => ['name' => 'Anular gastos de caja', 'group' => 'Caja'],
            self::REPORTS_SALES_VIEW => ['name' => 'Ver reporte de ventas', 'group' => 'Reportes'],
            self::REPORTS_SALES_SUMMARY_VIEW => ['name' => 'Ver resumen y totales de ventas', 'group' => 'Reportes'],
            self::REPORTS_STOCK_VIEW => ['name' => 'Ver reporte de stock', 'group' => 'Reportes'],
            self::REPORTS_LOW_STOCK_VIEW => ['name' => 'Ver reporte de stock bajo', 'group' => 'Reportes'],
            self::REPORTS_TOP_PRODUCTS_VIEW => ['name' => 'Ver productos más vendidos', 'group' => 'Reportes'],
            self::REPORTS_INVENTORY_VIEW => ['name' => 'Ver reporte de inventario', 'group' => 'Reportes'],
            self::REPORTS_INVENTORY_ADJUSTMENTS_VIEW => ['name' => 'Ver reporte de ajustes de inventario', 'group' => 'Reportes'],
            self::REPORTS_PRODUCTS_WITHOUT_SALES_VIEW => ['name' => 'Ver productos sin ventas', 'group' => 'Reportes', 'description' => 'Permite identificar productos con existencias y sin ventas en el período seleccionado.'],
            self::REPORTS_DAILY_VIEW => ['name' => 'Ver reporte diario', 'group' => 'Reportes'],
            self::REPORTS_EXPENSES_VIEW => ['name' => 'Ver reporte de gastos', 'group' => 'Reportes'],
            self::REPORTS_CONFIRMATIONS_VIEW => ['name' => 'Ver reporte de confirmaciones', 'group' => 'Reportes'],
            self::REPORTS_PROFIT_VIEW => [
                'name' => 'Ver márgenes y rentabilidad',
                'group' => 'Reportes',
                'description' => 'Permite ver costos, márgenes, utilidad estimada y rentabilidad.',
            ],
            self::REPORTS_PRODUCTS_WITHOUT_COST_VIEW => ['name' => 'Ver productos sin costo', 'group' => 'Reportes', 'description' => 'Permite revisar productos sin costo configurado.'],
            self::REPORTS_ANOMALOUS_PRICES_VIEW => ['name' => 'Ver precios anómalos', 'group' => 'Reportes', 'description' => 'Permite revisar precios de venta anómalos respecto del costo.'],
            self::REPORTS_WAREHOUSE_MONEY_VIEW => ['name' => 'Ver dinero en bodega', 'group' => 'Reportes'],
            self::REPORTS_SALES_BY_SELLER_VIEW => ['name' => 'Ver ventas por vendedor', 'group' => 'Reportes'],
            self::REPORTS_SALES_BY_DATE_VIEW => ['name' => 'Ver ventas por fecha', 'group' => 'Reportes'],
            self::REPORTS_SALES_BY_CUSTOMER_VIEW => ['name' => 'Ver ventas por cliente', 'group' => 'Reportes'],
            self::REPORTS_SALES_DETAILED_VIEW => ['name' => 'Ver ventas detalladas', 'group' => 'Reportes'],
            self::REPORTS_PRODUCTS_SOLD_DETAILED_VIEW => ['name' => 'Ver productos vendidos detallado', 'group' => 'Reportes'],
            self::REPORTS_PRODUCTS_SOLD_SUMMARY_VIEW => ['name' => 'Ver productos vendidos resumido', 'group' => 'Reportes'],
            self::REPORTS_ACCOUNTS_RECEIVABLE_VIEW => ['name' => 'Ver reporte de cuentas por cobrar', 'group' => 'Reportes'],
            self::REPORTS_CREDIT_PAYMENTS_VIEW => ['name' => 'Ver reporte de abonos', 'group' => 'Reportes'],
            self::REPORTS_EXPORT => ['name' => 'Exportar reportes', 'group' => 'Reportes'],
            self::REPORTS_PURCHASE_COST_HISTORY_VIEW => ['name' => 'Ver historial de precios de compra', 'group' => 'Reportes'],
            self::CUSTOMERS_VIEW => ['name' => 'Ver clientes', 'group' => 'Clientes'],
            self::CUSTOMERS_CREATE => ['name' => 'Crear clientes', 'group' => 'Clientes'],
            self::CUSTOMERS_UPDATE => ['name' => 'Editar clientes', 'group' => 'Clientes'],
            self::CUSTOMERS_MANAGE => ['name' => 'Gestionar clientes', 'group' => 'Clientes'],
            self::FEL_DOCUMENTS_VIEW => ['name' => 'Ver documentos FEL', 'group' => 'FEL'],
            self::FEL_CERTIFY => ['name' => 'Certificar FEL', 'group' => 'FEL'],
            self::FEL_CANCEL => ['name' => 'Anular FEL', 'group' => 'FEL'],
            self::FEL_TECHNICAL_VIEW => ['name' => 'Ver respuesta técnica FEL', 'group' => 'FEL'],
            self::PRICE_LISTS_VIEW => ['name' => 'Ver listas de precios', 'group' => 'Precios'],
            self::PRICE_LISTS_MANAGE => ['name' => 'Gestionar listas de precios', 'group' => 'Precios'],
            self::ROUTES_VIEW => ['name' => 'Ver rutas', 'group' => 'Rutas'],
            self::ROUTES_MANAGE => ['name' => 'Gestionar zonas de ruta', 'group' => 'Rutas'],
            self::ROUTES_ASSIGN_CUSTOMERS => ['name' => 'Asignar clientes a rutas', 'group' => 'Rutas'],
            self::ROUTES_WORK => ['name' => 'Trabajar rutas', 'group' => 'Rutas'],
            self::ROUTES_PRE_SALES_VIEW => ['name' => 'Ver preventas de ruta', 'group' => 'Rutas'],
            self::ROUTES_PRE_SALES_CREATE => ['name' => 'Crear preventas de ruta', 'group' => 'Rutas'],
            self::ROUTES_PRE_SALES_EDIT => ['name' => 'Editar preventas de ruta', 'group' => 'Rutas'],
            self::ROUTES_PRE_SALES_CANCEL => ['name' => 'Cancelar preventas de ruta', 'group' => 'Rutas'],
            self::ROUTES_PRE_SALES_ADMIN_VIEW => ['name' => 'Ver preventas como administrador', 'group' => 'Rutas'],
            self::ROUTES_PRE_SALES_PICK => ['name' => 'Preparar preventas de ruta', 'group' => 'Rutas'],
            self::ROUTES_PRE_SALES_INVOICE => ['name' => 'Facturar preventas de ruta', 'group' => 'Rutas'],
            self::ROUTES_REPORTS_SAP_VIEW => ['name' => 'Consultar y exportar el Reporte SAP', 'group' => 'Rutas'],
            self::ROUTES_COLLECTIONS_OVERRIDE => ['name' => 'Registrar cobros de ruta por override', 'group' => 'Rutas'],
            self::ROUTES_POST_CONVERSION_COLLECTIONS_COLLECT => ['name' => 'Registrar cobros post-conversión de ruta', 'group' => 'Rutas'],
            self::ROUTES_POST_CONVERSION_COLLECTIONS_REVERSE => ['name' => 'Revertir cobros post-conversión de ruta', 'group' => 'Rutas'],
            self::ROUTES_EXTERNAL_DELIVERY_RECONCILE => ['name' => 'Conciliar entrega externa', 'group' => 'Rutas'],
            self::ROUTES_EXTERNAL_DELIVERY_COLLECTION_OVERRIDE => ['name' => 'Registrar cobro externo por override', 'group' => 'Rutas'],
            self::ROUTES_EXTERNAL_DELIVERY_RECONCILE_CORRECT => ['name' => 'Corregir conciliación externa', 'group' => 'Rutas'],
            self::ROUTES_DELIVERY_RUNS_VIEW => ['name' => 'Ver jornadas de entrega', 'group' => 'Rutas'],
            self::ROUTES_DELIVERY_RUNS_EXECUTE => ['name' => 'Ejecutar jornadas de entrega', 'group' => 'Rutas'],
            self::ROUTES_DELIVERY_RUNS_MANAGE => ['name' => 'Gestionar jornadas de entrega', 'group' => 'Rutas'],
            self::ROUTES_DELIVERY_RUNS_CORRECT => ['name' => 'Corregir jornadas de entrega', 'group' => 'Rutas'],
            self::ROUTES_DELIVERY_COLLECTIONS_OVERRIDE => ['name' => 'Registrar cobros de entrega por override', 'group' => 'Rutas'],
            self::ROUTES_DELIVERY_COLLECTIONS_REVERSE => ['name' => 'Reversar cobros de entrega registrados por error', 'group' => 'Rutas'],
            self::ROUTES_PENDING_COLLECTIONS_VIEW => ['name' => 'Ver pendientes de cobro de rutas', 'group' => 'Rutas'],
            self::ROUTES_PENDING_COLLECTIONS_MANAGE => ['name' => 'Gestionar pendientes de cobro de rutas', 'group' => 'Rutas'],
            self::ROUTES_PENDING_COLLECTIONS_COLLECT => ['name' => 'Registrar cobros posteriores de rutas', 'group' => 'Rutas'],
            self::ROUTES_CASH_SETTLEMENTS_VIEW => ['name' => 'Ver liquidaciones de efectivo de rutas', 'group' => 'Rutas'],
            self::ROUTES_CASH_SETTLEMENTS_CREATE => ['name' => 'Crear liquidaciones de efectivo de rutas', 'group' => 'Rutas'],
            self::ROUTES_CASH_SETTLEMENTS_CONFIRM => ['name' => 'Confirmar liquidaciones de efectivo de rutas', 'group' => 'Rutas'],
            self::ROUTES_CASH_SETTLEMENTS_REVIEW => ['name' => 'Revisar historial de liquidaciones de rutas', 'group' => 'Rutas'],
            self::ROUTES_CASH_SETTLEMENTS_CONFIRM_VARIANCE => ['name' => 'Confirmar diferencias de liquidación', 'group' => 'Rutas'],
            self::ROUTES_CASH_SETTLEMENTS_REVERSE => ['name' => 'Revertir liquidaciones de efectivo de rutas', 'group' => 'Rutas'],
            self::ROUTES_CASH_VARIANCES_VIEW => ['name' => 'Ver diferencias de liquidación', 'group' => 'Rutas'],
            self::ROUTES_CASH_VARIANCES_MANAGE => ['name' => 'Gestionar diferencias de liquidación', 'group' => 'Rutas'],
            self::ROUTES_CASH_VARIANCES_RESOLVE => ['name' => 'Resolver diferencias de liquidación', 'group' => 'Rutas'],
            self::ROUTES_WORK_DAYS_CLOSE => ['name' => 'Cerrar jornadas de ruta', 'group' => 'Rutas'],
            self::CREDITS_VIEW => ['name' => 'Ver créditos', 'group' => 'Créditos'],
            self::CREDITS_CREATE => ['name' => 'Crear créditos', 'group' => 'Créditos'],
            self::CREDITS_INVOICE => ['name' => 'Facturar créditos', 'group' => 'Créditos'],
            self::CREDITS_TRANSFER_CUSTOMER => ['name' => 'Transferir deuda de créditos', 'group' => 'Créditos'],
            self::CREDITS_CANCEL_LINES => ['name' => 'Cancelar líneas de crédito', 'group' => 'Créditos'],
            self::CREDITS_PRINT => ['name' => 'Imprimir créditos', 'group' => 'Créditos'],
            self::CREDITS_MANAGE => ['name' => 'Gestionar créditos', 'group' => 'Créditos'],
            self::CREDITS_ACCOUNTS_VIEW => ['name' => 'Ver cuentas por cobrar', 'group' => 'Créditos'],
            self::CREDITS_ACCOUNTS_MANAGE => ['name' => 'Gestionar cuentas por cobrar', 'group' => 'Créditos'],
            self::CREDITS_SALES_CREATE => ['name' => 'Crear ventas al crédito', 'group' => 'Créditos'],
            self::CREDITS_PAYMENTS_VIEW => ['name' => 'Ver abonos', 'group' => 'Créditos'],
            self::CREDITS_PAYMENTS_CREATE => ['name' => 'Registrar abonos', 'group' => 'Créditos'],
            self::CREDITS_PAYMENTS_CANCEL => ['name' => 'Anular abonos', 'group' => 'Créditos'],
            self::CREDITS_STATEMENT_VIEW => ['name' => 'Ver estados de cuenta', 'group' => 'Créditos'],
            self::CREDITS_LIMITS_MANAGE => ['name' => 'Gestionar límites de crédito', 'group' => 'Créditos'],
            self::CREDITS_BALANCE_ADJUST => ['name' => 'Ajustar saldo de crédito', 'group' => 'Créditos'],
            self::MANUAL_BILLING_VIEW => ['name' => 'Ver control manual de facturación', 'group' => 'Facturación'],
            self::MANUAL_BILLING_CONFIRM => ['name' => 'Confirmar facturación manual', 'group' => 'Facturación'],
            self::MANUAL_BILLING_SKIP => ['name' => 'Clasificar no facturada', 'group' => 'Facturación'],
            self::MANUAL_BILLING_ADJUST => ['name' => 'Ajustar inventario de control', 'group' => 'Facturación'],
            self::MANUAL_BILLING_OPEN => ['name' => 'Registrar apertura del inventario de control', 'group' => 'Facturación'],
            ...array_map(
                fn (string $name) => ['name' => $name, 'group' => 'Control de pagos'],
                \App\Services\PaymentConfirmationService::PERMISSIONS,
            ),
            ...array_map(
                fn (string $name) => ['name' => $name, 'group' => 'Cuentas por pagar'],
                self::SUPPLIER_PAYABLES,
            ),
            'payment_confirmations.configure' => [
                'name' => \App\Services\PaymentConfirmationService::PERMISSIONS['payment_confirmations.configure'],
                'group' => 'Control de pagos', 'scope' => self::SCOPE_SUPER_ADMIN,
            ],
            'supplier_payables.configure' => [
                'name' => self::SUPPLIER_PAYABLES['supplier_payables.configure'],
                'group' => 'Cuentas por pagar', 'scope' => self::SCOPE_SUPER_ADMIN,
            ],
            self::CREDITS_BALANCE_ADJUST_REVERSE => ['name' => 'Revertir ajustes de crédito', 'group' => 'Créditos'],
            self::USERS_VIEW => ['name' => 'Ver usuarios', 'group' => 'Usuarios'],
            self::USERS_CREATE => ['name' => 'Crear usuarios', 'group' => 'Usuarios'],
            self::USERS_UPDATE => ['name' => 'Editar usuarios', 'group' => 'Usuarios'],
            self::USERS_RESET_PASSWORD => ['name' => 'Restablecer contraseñas de usuarios', 'group' => 'Usuarios'],
            self::USERS_ASSIGN_ROLES => ['name' => 'Asignar roles', 'group' => 'Usuarios'],
            self::USERS_DELETE => ['name' => 'Eliminar usuarios', 'group' => 'Usuarios'],
            self::BRANCHES_VIEW => ['name' => 'Ver sucursales', 'group' => 'Sucursales'],
            self::BRANCHES_MANAGE => ['name' => 'Gestionar sucursales', 'group' => 'Sucursales'],
            self::BRANCHES_SWITCH => ['name' => 'Cambiar sucursal activa', 'group' => 'Sucursales'],
            self::INVENTORY_TRANSFERS_VIEW => ['name' => 'Ver traslados', 'group' => 'Sucursales'],
            self::INVENTORY_TRANSFERS_CREATE => ['name' => 'Crear traslados', 'group' => 'Sucursales'],
            self::INVENTORY_TRANSFERS_CANCEL => ['name' => 'Anular traslados', 'group' => 'Sucursales'],
            self::INVENTORY_TRANSFERS_EXPORT => ['name' => 'Exportar traslados', 'group' => 'Sucursales'],
            self::TENANT_SETTINGS_VIEW => ['name' => 'Ver configuración tenant', 'group' => 'Configuración'],
            self::TENANT_SETTINGS_MANAGE => ['name' => 'Gestionar configuración tenant', 'group' => 'Configuración'],
            self::SUPER_ADMIN_ACCESS => ['name' => 'Acceso Super Admin', 'group' => 'Super Admin', 'scope' => self::SCOPE_SUPER_ADMIN],
            self::SUPER_ADMIN_TENANTS_MANAGE => ['name' => 'Gestionar tenants', 'group' => 'Super Admin', 'scope' => self::SCOPE_SUPER_ADMIN],
            self::SUPER_ADMIN_ROLES_MANAGE => ['name' => 'Gestionar roles', 'group' => 'Super Admin', 'scope' => self::SCOPE_SUPER_ADMIN],
            self::SUPER_ADMIN_PERMISSIONS_MANAGE => ['name' => 'Gestionar permisos', 'group' => 'Super Admin', 'scope' => self::SCOPE_SUPER_ADMIN],
        ];
    }

    public static function supplierPayablesOperationalKeys(): array
    {
        $catalog = self::catalog();

        return array_values(array_filter(
            array_keys(self::SUPPLIER_PAYABLES),
            fn (string $key) => self::isTenantOperational($key, $catalog),
        ));
    }

    public static function defaultRolePermissions(): array
    {
        $catalog = self::catalog();
        $defaultPermissions = array_diff(array_keys($catalog), self::EXPLICIT_ASSIGNMENT_PERMISSIONS);
        $ownerPermissions = array_values(array_filter(
            $defaultPermissions,
            fn (string $permission) => self::isTenantOperational($permission, $catalog),
        ));
        $tenantPermissions = array_values(array_filter(
            $ownerPermissions,
            fn (string $permission) => ! str_starts_with($permission, 'payment_confirmations.')
                && ! str_starts_with($permission, 'supplier_payables.')
        ));

        return [
            'super_admin' => array_values(array_diff($defaultPermissions, array_keys(self::SUPPLIER_PAYABLES), [self::USERS_RESET_PASSWORD])),
            'owner' => $ownerPermissions,
            'admin' => array_values(array_diff($tenantPermissions, [
                self::USERS_RESET_PASSWORD,
                self::MANUAL_BILLING_OPEN,
                self::TENANT_SETTINGS_MANAGE,
                self::BRANCHES_MANAGE,
                self::ROUTES_REPORTS_SAP_VIEW,
            ])),
            'cashier' => [
                self::POS_VIEW,
                self::POS_SELL,
                self::QUOTATIONS_VIEW,
                self::QUOTATIONS_CREATE,
                self::QUOTATIONS_PRINT,
                self::SALES_VIEW,
                self::SALES_PRINT,
                self::CUSTOMERS_VIEW,
                self::CUSTOMERS_CREATE,
                self::CREDITS_CREATE,
                self::CREDITS_PRINT,
                self::CREDITS_SALES_CREATE,
                self::CREDITS_PAYMENTS_CREATE,
                self::CREDITS_STATEMENT_VIEW,
                self::CREDITS_VIEW,
            ],
            'pre_seller' => [
                self::CUSTOMERS_VIEW,
                self::PRODUCTS_VIEW,
                self::ROUTES_VIEW,
                self::ROUTES_WORK,
                self::ROUTES_PRE_SALES_VIEW,
                self::ROUTES_PRE_SALES_CREATE,
                self::ROUTES_PRE_SALES_EDIT,
                self::ROUTES_WORK_DAYS_CLOSE,
                self::ROUTES_POST_CONVERSION_COLLECTIONS_COLLECT,
            ],
            'delivery_agent' => [
                self::ROUTES_DELIVERY_RUNS_VIEW,
                self::ROUTES_DELIVERY_RUNS_EXECUTE,
            ],
            'stock_manager' => [
                self::PRODUCTS_VIEW,
                self::PRODUCTS_CREATE,
                self::PRODUCTS_UPDATE,
                self::BRANDS_VIEW,
                self::BRANDS_CREATE,
                self::BRANDS_EDIT,
                self::PRODUCT_LOCATIONS_VIEW,
                self::PRODUCT_LOCATIONS_CREATE,
                self::PRODUCT_LOCATIONS_EDIT,
                self::INVENTORY_VIEW,
                self::INVENTORY_ADJUST,
                self::INVENTORY_TRANSFER,
                self::INVENTORY_TRANSFERS_VIEW,
                self::INVENTORY_TRANSFERS_CREATE,
                self::INVENTORY_TRANSFERS_CANCEL,
                self::INVENTORY_TRANSFERS_EXPORT,
                self::REPORTS_LOW_STOCK_VIEW,
            ],
            'purchases' => [
                self::PURCHASES_VIEW,
                self::PURCHASES_CREATE,
                self::PURCHASES_EXPORT,
                self::PRODUCTS_VIEW,
                self::INVENTORY_VIEW,
            ],
            'reports' => [
                self::REPORTS_SALES_VIEW,
                self::REPORTS_SALES_SUMMARY_VIEW,
                self::REPORTS_STOCK_VIEW,
                self::REPORTS_LOW_STOCK_VIEW,
                self::REPORTS_TOP_PRODUCTS_VIEW,
                self::REPORTS_INVENTORY_VIEW,
                self::REPORTS_INVENTORY_ADJUSTMENTS_VIEW,
                self::REPORTS_PRODUCTS_WITHOUT_SALES_VIEW,
                self::REPORTS_DAILY_VIEW,
                self::REPORTS_EXPENSES_VIEW,
                self::REPORTS_CONFIRMATIONS_VIEW,
                self::REPORTS_PROFIT_VIEW,
                self::REPORTS_PRODUCTS_WITHOUT_COST_VIEW,
                self::REPORTS_ANOMALOUS_PRICES_VIEW,
                self::REPORTS_WAREHOUSE_MONEY_VIEW,
                self::REPORTS_SALES_BY_SELLER_VIEW,
                self::REPORTS_SALES_BY_DATE_VIEW,
                self::REPORTS_SALES_BY_CUSTOMER_VIEW,
                self::REPORTS_SALES_DETAILED_VIEW,
                self::REPORTS_PRODUCTS_SOLD_DETAILED_VIEW,
                self::REPORTS_PRODUCTS_SOLD_SUMMARY_VIEW,
                self::REPORTS_EXPORT,
                self::REPORTS_PURCHASE_COST_HISTORY_VIEW,
                self::CREDITS_VIEW,
                self::CREDITS_ACCOUNTS_VIEW,
                self::CREDITS_PAYMENTS_VIEW,
                self::CREDITS_STATEMENT_VIEW,
                self::REPORTS_ACCOUNTS_RECEIVABLE_VIEW,
                self::REPORTS_CREDIT_PAYMENTS_VIEW,
                self::ROUTES_PRE_SALES_ADMIN_VIEW,
                self::ROUTES_PRE_SALES_VIEW,
            ],
        ];
    }

    public static function roleLabels(): array
    {
        return [
            'super_admin' => 'Super Admin',
            'owner' => 'Owner',
            'admin' => 'Admin',
            'cashier' => 'Cajero',
            'pre_seller' => 'Preventista',
            'delivery_agent' => 'Entregador',
            'stock_manager' => 'Inventario',
            'purchases' => 'Compras',
            'reports' => 'Reportes',
        ];
    }

    public static function syncDefaults(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        $permissionIds = [];
        $summaryPermissionWasCreated = false;
        $inventoryAdjustmentsPermissionWasCreated = false;
        $creditBalanceAdjustmentPermissionWasCreated = false;
        foreach (self::catalog() as $key => $meta) {
            $permissionPayload = [
                'name' => $meta['name'],
                'group' => $meta['group'] ?? null,
                'description' => $meta['description'] ?? null,
            ];

            if (Schema::hasColumn('permissions', 'is_system')) {
                $permissionPayload['is_system'] = true;
            }

            $permission = Permission::query()->updateOrCreate(
                ['key' => $key],
                $permissionPayload,
            );
            $permissionIds[$key] = $permission->id;

            if ($key === self::REPORTS_SALES_SUMMARY_VIEW && $permission->wasRecentlyCreated) {
                $summaryPermissionWasCreated = true;
            }

            if ($key === self::REPORTS_INVENTORY_ADJUSTMENTS_VIEW && $permission->wasRecentlyCreated) {
                $inventoryAdjustmentsPermissionWasCreated = true;
            }

            if ($key === self::CREDITS_BALANCE_ADJUST && $permission->wasRecentlyCreated) {
                $creditBalanceAdjustmentPermissionWasCreated = true;
            }
        }

        foreach (self::defaultRolePermissions() as $key => $permissions) {
            $rolePayload = [
                'name' => self::roleLabels()[$key] ?? ucfirst(str_replace('_', ' ', $key)),
                'is_system' => true,
            ];

            if (Schema::hasColumn('roles', 'is_active')) {
                $rolePayload['is_active'] = true;
            }

            $role = Role::query()->firstOrCreate(
                ['business_id' => null, 'key' => $key],
                $rolePayload,
            );

            if ($key === 'owner') {
                if ($role->is_system) {
                    $defaultIds = array_map(fn (string $permission) => $permissionIds[$permission], $permissions);
                    $explicitIds = array_map(fn (string $permission) => $permissionIds[$permission], self::EXPLICIT_ASSIGNMENT_PERMISSIONS);
                    // Reconcile owner defaults without touching explicitly assigned exceptional permissions.
                    $role->permissions()->wherePivotNotIn('permission_id', [...$defaultIds, ...$explicitIds])->detach();
                    $role->permissions()->syncWithoutDetaching($defaultIds);
                }

                continue;
            }

            if ($role->wasRecentlyCreated) {
                $role->permissions()->sync(array_values(array_filter(
                    array_map(fn (string $permission) => $permissionIds[$permission] ?? null, $permissions)
                )));
            } elseif ($summaryPermissionWasCreated && in_array($key, ['admin', 'reports'], true)) {
                // Backfill only the newly introduced permission for existing system roles.
                $role->permissions()->syncWithoutDetaching([
                    $permissionIds[self::REPORTS_SALES_SUMMARY_VIEW],
                ]);
            }

            if ($inventoryAdjustmentsPermissionWasCreated && ! $role->wasRecentlyCreated && in_array($key, ['admin', 'reports'], true)) {
                $role->permissions()->syncWithoutDetaching([
                    $permissionIds[self::REPORTS_INVENTORY_ADJUSTMENTS_VIEW],
                ]);
            }

            if ($creditBalanceAdjustmentPermissionWasCreated && ! $role->wasRecentlyCreated && $key === 'admin') {
                $role->permissions()->syncWithoutDetaching([
                    $permissionIds[self::CREDITS_BALANCE_ADJUST],
                ]);
            }
        }

        self::backfillUserRoles();
    }

    public static function backfillUserRoles(): void
    {
        if (! Schema::hasTable('model_has_roles')) {
            return;
        }

        $roles = Role::query()->whereNull('business_id')->pluck('id', 'key');

        User::query()
            ->select(['id', 'role', 'is_super_admin'])
            ->doesntHave('roles')
            ->chunkById(200, function ($users) use ($roles) {
                foreach ($users as $user) {
                    $key = $user->is_super_admin ? 'super_admin' : ($user->role ?: 'cashier');
                    $roleId = $roles[$key] ?? null;

                    if (! $roleId) {
                        continue;
                    }

                    $user->roles()->syncWithoutDetaching([$roleId]);
                }
            });
    }

    public static function assignRole(User $user, string $roleKey): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('model_has_roles')) {
            return;
        }

        $role = Role::query()
            ->where('key', $roleKey)
            ->where(function ($query) use ($user) {
                $query->whereNull('business_id');

                if ($user->business_id) {
                    $query->orWhere('business_id', $user->business_id);
                }
            })
            ->when(Schema::hasColumn('roles', 'is_active'), fn ($query) => $query->where('is_active', true))
            ->orderByRaw('CASE WHEN business_id IS NULL THEN 1 ELSE 0 END')
            ->first();

        if (! $role) {
            return;
        }

        $user->roles()->sync([$role->id]);
        $user->forceFill(['role' => $roleKey])->save();
    }

    public static function assignDirectPermissions(User $user, array $permissionKeys): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('model_has_permissions')) {
            return;
        }

        $ids = Permission::query()
            ->whereIn('key', $permissionKeys)
            ->pluck('id')
            ->all();

        $user->directPermissions()->sync($ids);
    }

    public static function forUser(?User $user): array
    {
        if (! $user) {
            return [];
        }

        // Exceptional permissions require an explicit assignment, including for platform admins.
        $implicitPermissions = $user->is_super_admin
            ? array_values(array_diff(array_keys(self::catalog()), self::EXPLICIT_ASSIGNMENT_PERMISSIONS, [self::USERS_RESET_PASSWORD]))
            : [];

        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return $implicitPermissions;
        }

        $roles = $user->roles()
            ->with('permissions:key')
            ->when(Schema::hasColumn('roles', 'is_active'), fn ($query) => $query->where('is_active', true))
            ->get();
        $rolePermissions = $roles->flatMap(fn (Role $role) => $role->permissions->pluck('key'));

        $directPermissions = $user->directPermissions()
            ->pluck('key');

        $permissions = $rolePermissions->merge($directPermissions);
        $isSystemOwner = $roles->contains(fn (Role $role) => $role->is_system && $role->business_id === null && $role->key === 'owner');
        if ($isSystemOwner) {
            $catalog = self::catalog();
            $permissions = $permissions->merge(array_diff(array_keys($catalog), self::EXPLICIT_ASSIGNMENT_PERMISSIONS))
                ->filter(fn (string $permission) => self::isTenantOperational($permission, $catalog));
        }

        if ($user->is_super_admin) {
            return [...$implicitPermissions, ...$permissions->intersect(self::EXPLICIT_ASSIGNMENT_PERMISSIONS)->unique()->values()->all()];
        }

        return $permissions
            ->reject(fn (string $key) => $key === self::USERS_RESET_PASSWORD && ! $isSystemOwner)
            ->unique()->values()->all();
    }

    // Reserve new global-only permissions with scope: super_admin, regardless of their key prefix.
    private static function isTenantOperational(string $permission, array $catalog): bool
    {
        return ! str_starts_with($permission, 'super_admin.')
            && ($catalog[$permission]['scope'] ?? null) !== self::SCOPE_SUPER_ADMIN;
    }

    public static function userHas(?User $user, string $permission): bool
    {
        return in_array($permission, self::forUser($user), true);
    }

    public static function canApplyDiscounts(?User $user): bool
    {
        return self::userHas($user, self::SALES_DISCOUNT_APPLY);
    }

    public static function canUseManualPrice(?User $user): bool
    {
        return self::userHas($user, self::POS_MANUAL_PRICE);
    }

    public static function canViewFelDocuments(?User $user): bool
    {
        return self::userHas($user, self::FEL_DOCUMENTS_VIEW);
    }

    public static function canManagePriceLists(?User $user): bool
    {
        return self::userHas($user, self::PRICE_LISTS_MANAGE);
    }

    public static function canAssignRoles(?User $user): bool
    {
        return self::userHas($user, self::USERS_ASSIGN_ROLES);
    }

    public static function assignableTenantRoles(): array
    {
        if (! Schema::hasTable('roles')) {
            return [];
        }

        $businessId = function_exists('currentBusinessId') ? currentBusinessId() : null;

        return Role::query()
            ->where('key', '!=', 'super_admin')
            ->where(function ($query) use ($businessId) {
                $query->whereNull('business_id');

                if ($businessId) {
                    $query->orWhere('business_id', $businessId);
                }
            })
            ->when(Schema::hasColumn('roles', 'is_active'), fn ($query) => $query->where('is_active', true))
            ->orderByRaw('CASE WHEN business_id IS NULL THEN 0 ELSE 1 END')
            ->orderBy('name')
            ->pluck('key')
            ->unique()
            ->values()
            ->all();
    }

    public static function globalAndTenantRoles(?int $businessId)
    {
        if (! Schema::hasTable('roles')) {
            return collect();
        }

        return Role::query()
            ->with('business:id,name')
            ->where(function ($query) use ($businessId) {
                $query->whereNull('business_id');

                if ($businessId) {
                    $query->orWhere('business_id', $businessId);
                }
            })
            ->when(Schema::hasColumn('roles', 'is_active'), fn ($query) => $query->where('is_active', true))
            ->orderByRaw('CASE WHEN business_id IS NULL THEN 0 ELSE 1 END')
            ->orderBy('name')
            ->get();
    }
}
