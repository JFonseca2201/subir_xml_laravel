<?php

use App\Http\Controllers\Api\Finance\AccountController;
use App\Http\Controllers\Api\Aporte\AporteController;
use App\Http\Controllers\Api\Employee\AttendanceVacationController;
use App\Http\Controllers\Api\Employee\EmployeeExpenseController;
use App\Http\Controllers\Api\Finance\CajaDiaria\DailyCashCountController;
//use App\Http\Controllers\Api\Employee\EmployeePaymentController;
use App\Http\Controllers\Api\Finance\FinanceRecordController;
use App\Http\Controllers\Api\Finance\FinanzasController;
use App\Http\Controllers\Api\Finance\InternalTransferController;
use App\Http\Controllers\Api\Partner\PartnerContributionController;
use App\Http\Controllers\Api\Partner\PartnerController;
//use App\Http\Controllers\Api\Finance\TransferController;
use App\Http\Controllers\Api\WorkOrder\WorkOrderController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Client\ClientController;
use App\Http\Controllers\Config\ProductCategorieController;
use App\Http\Controllers\Config\SucursaleController;
use App\Http\Controllers\Config\SupplierController;
use App\Http\Controllers\Config\UnitConversionController;
use App\Http\Controllers\Config\UnitController;
use App\Http\Controllers\Config\WarehouseController;
use App\Http\Controllers\Employee\EmployeeController;
use App\Http\Controllers\Invoice\InvoiceXmlImportController;
use App\Http\Controllers\KardexController;
use App\Http\Controllers\Product\ProductController;
use App\Http\Controllers\Roles\RoleController;
use App\Http\Controllers\Sales\SaleController;
use App\Http\Controllers\Sales\ProductReturnController;
use App\Http\Controllers\Sales\QuoteController;
use App\Http\Controllers\User\UserController;
use App\Http\Controllers\Vehicle\VehicleController;
use App\Http\Controllers\Api\Geographic\GeographicController;
use App\Http\Controllers\Api\MaintenanceReminderController;
use App\Http\Controllers\ExcelImportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Api\Sale\RepuestosReposicionController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\IncomeProductController;
use App\Http\Controllers\Invoice\InvoiceFileController;
use App\Http\Controllers\ParallelTransactionController;
use App\Http\Controllers\Purchases\PurchaseManualController;
use App\Http\Controllers\Purchases\SupplierReconciliationController;
use App\Http\Controllers\Workshop\WorkshopConsumptionController;
use App\Http\Controllers\Sales\CreditNoteController;
use App\Http\Controllers\SparePartRequestController;
use App\Http\Controllers\VehicleEquivalenceController;
use App\Http\Controllers\Supplier\PedidoDistribuidorController;
use App\Http\Controllers\Supplier\DistributorCatalogController;
use App\Http\Controllers\Supplier\DistributorCatalogPdfController;
use App\Http\Controllers\UnitTypeController;
use Illuminate\Support\Facades\Route;

Route::group(
    [
        /* 'middleware' => 'api', */
        'prefix' => 'auth',
        /* 'middleware' => ['auth:api', 'permission:publish articles'], */
    ],
    function ($router) {
        Route::post('/register', [AuthController::class, 'register'])
            ->middleware('auth:api')
            ->name('register');
        Route::post('/login', [AuthController::class, 'login'])->name('login');
        Route::post('/logout', [AuthController::class, 'logout'])
            ->middleware('auth:api')
            ->name('logout');
        Route::post('/refresh', [AuthController::class, 'refresh'])
            ->middleware('auth:api')
            ->name('refresh');
        Route::post('/me', [AuthController::class, 'me'])
            ->middleware('auth:api')
            ->name('me');
    },
);

// Ruta pública para datos de apariencia (login, logo, fondo)
Route::get('public/sucursal', [SucursaleController::class, 'publicInfo']);

Route::group(
    [
        'middleware' => ['auth:api'],
    ],
    function () {
        // ============= RUTAS DE ROLES ================
        Route::resource('role', RoleController::class);

        // ============= RUTAS DE USUARIOS Y PERFIL ==============
        Route::put('users/{id}/profile', [UserController::class, 'updateProfile']);
        Route::put('users/{id}/password', [UserController::class, 'updatePassword']);
        Route::resource('users', UserController::class);

        // ============= RUTAS DE SUCURSALES ==============
        Route::get('configuracion-facturacion', [SucursaleController::class, 'configuracionFacturacion']);
        Route::get('sucursales/{id}', [SucursaleController::class, 'show']);
        Route::match(['put', 'post'], 'sucursales/{id}', [SucursaleController::class, 'update']);

        // ============= RUTAS DE ALMACENES ==============
        Route::resource('warehouses', WarehouseController::class);

        // ============= RUTAS DE UNIDADES ==============
        Route::resource('units', UnitController::class);

        // ============= RUTAS DE CONVERSIONES DE UNIDADES ==============
        Route::resource('unit-conversions', UnitConversionController::class);

        // ============= RUTAS DE CATEGORÍAS ==============
        Route::post('categories/{id}', [ProductCategorieController::class, 'update']);
        Route::resource('categories', ProductCategorieController::class);

        // ============= RUTAS DE FACTURAS / COMPRAS ==============
        Route::get('invoices/next-internal-number', [InvoiceXmlImportController::class, 'nextInternalNumber']);
        Route::post('invoices/check-duplicate', [InvoiceXmlImportController::class, 'checkDuplicate']);
        Route::post('invoices/import-xml', [InvoiceXmlImportController::class, 'store']);
        Route::post('purchases/manual', [PurchaseManualController::class, 'store']);
        Route::post('invoices/index', [InvoiceXmlImportController::class, 'index']);
        Route::get('invoices/config', [InvoiceXmlImportController::class, 'config']);
        Route::get('/invoices/{id}/pdf', [InvoiceXmlImportController::class, 'pdf']);
        Route::get('/invoices/{id}', [InvoiceXmlImportController::class, 'show']);
        Route::put('/invoices/{id}', [InvoiceXmlImportController::class, 'update']);
        Route::delete('/invoices/{id}', [InvoiceXmlImportController::class, 'destroy']);
        Route::put('/invoice-items/{id}', [InvoiceXmlImportController::class, 'updateType']);

        // ============= RUTAS DE CONSUMOS E INSUMOS DE TALLER ==============
        Route::get('workshop-consumptions', [WorkshopConsumptionController::class, 'index']);
        Route::get('workshop-supplies', [WorkshopConsumptionController::class, 'supplies']);
        Route::post('workshop-consumptions', [WorkshopConsumptionController::class, 'store']);

        // ============= RUTAS DE CONCILIACIÓN Y SALDOS A FAVOR DE PROVEEDORES ==============
        Route::get('supplier-reconciliation/pending-invoices/{supplierId}', [SupplierReconciliationController::class, 'getPendingInvoices']);
        Route::get('supplier-reconciliation/credit-balances/{supplierId}', [SupplierReconciliationController::class, 'getAvailableCredits']);
        Route::post('supplier-reconciliation/reconcile-payment', [SupplierReconciliationController::class, 'reconcilePayment']);
        Route::get('supplier-credit-balances', [SupplierReconciliationController::class, 'indexCredits']);
        Route::post('supplier-credit-balances/{id}/refund', [SupplierReconciliationController::class, 'refundCredit']);

        // ============= RUTAS DE PARTNERS ==============
        Route::post('partners/index', [PartnerController::class, 'index']);
        Route::resource('partners', PartnerController::class);

        // ============= RUTAS DE PROVEEDORES ============
        Route::resource('suppliers', SupplierController::class);
        Route::get('suppliers/last-id', [SupplierController::class, 'getLastId']);

        // ============= RUTAS DE PRODUCTOS ==============
        Route::get('products/search', [ProductController::class, 'search']);
        Route::get('products/config', [ProductController::class, 'config']);
        Route::get('products/brands', [ProductController::class, 'brands']);
        Route::get('products/import-template', [ProductController::class, 'downloadImportTemplate']);
        Route::post('products/xml-catalog/parse', [ProductController::class, 'parseXmlCatalog']);
        Route::post('products/xml-catalog/store', [ProductController::class, 'storeXmlCatalog']);
        Route::post('products/process', [InvoiceXmlImportController::class, 'processInvoice']);
        Route::resource('products', ProductController::class);

        // ============= RUTAS DE CLIENTES ==============
        Route::get('clients/search', [ClientController::class, 'search']);
        Route::resource('clients', ClientController::class);

        // ============= RUTAS GEOGRÁFICAS ==============
        Route::get('geographic/regions', [GeographicController::class, 'getRegions']);
        Route::get('geographic/provinces/{regionId}', [GeographicController::class, 'getProvinces']);
        Route::get('geographic/cities/{provinceId}', [GeographicController::class, 'getCities']);

        // ============= RUTAS DE VEHÍCULOS ==============
        Route::get('vehicles/default', [VehicleController::class, 'getDefaultVehicle']);
        Route::get('vehicles/search', [VehicleController::class, 'search']);
        Route::resource('vehicles', VehicleController::class);
        Route::get('vehicle-types', [VehicleController::class, 'getVehicleTypes']);
        Route::get('vehicle-brands', [VehicleController::class, 'getVehicleBrands']);

        // ============= RUTAS DE CUENTAS ================
        Route::resource('accounts', AccountController::class);

        // ============= RUTAS DE CONTRIBUCIONES ==========
        Route::resource('contributions', PartnerContributionController::class);

        // ============= RUTAS DE EMPLEADOS ==============
        Route::resource('employees', EmployeeController::class);
        Route::post('employees/{id}/restore', [EmployeeController::class, 'restore']);
        Route::delete('employees/{id}/force-delete', [EmployeeController::class, 'forceDelete']);

        // ============= RUTAS DE CONTROL DE ASISTENCIAS, NOVEDADES Y VACACIONES ==============
        Route::get('attendance-vacations/summary', [AttendanceVacationController::class, 'summary']);
        Route::get('attendance-vacations/daily-availability', [AttendanceVacationController::class, 'dailyAvailability']);
        Route::get('attendance-vacations/novelties', [AttendanceVacationController::class, 'indexNovelties']);
        Route::post('attendance-vacations/novelties', [AttendanceVacationController::class, 'storeNovelty']);
        Route::match(['put', 'post'], 'attendance-vacations/novelties/{id}', [AttendanceVacationController::class, 'updateNovelty'])->whereNumber('id');
        Route::post('attendance-vacations/novelties/{id}/convert-overdue', [AttendanceVacationController::class, 'convertOverdueNovelty'])->whereNumber('id');
        Route::delete('attendance-vacations/novelties/{id}', [AttendanceVacationController::class, 'destroyNovelty'])->whereNumber('id');
        Route::get('attendance-vacations/novelties/{id}/voucher', [AttendanceVacationController::class, 'viewNoveltyVoucher'])->whereNumber('id');
        Route::post('attendance-vacations/novelties/{id}/voucher', [AttendanceVacationController::class, 'updateNoveltyVoucher'])->whereNumber('id');
        Route::get('attendance-vacations/attendances', [AttendanceVacationController::class, 'indexAttendances']);
        Route::post('attendance-vacations/attendances', [AttendanceVacationController::class, 'storeAttendance']);
        Route::delete('attendance-vacations/attendances/{id}', [AttendanceVacationController::class, 'destroyAttendance'])->whereNumber('id');
        Route::get('attendance-vacations/movements', [AttendanceVacationController::class, 'indexMovements']);
        Route::get('attendance-vacations/employees/{employeeId}/kardex', [AttendanceVacationController::class, 'employeeKardex'])->whereNumber('employeeId');
        Route::post('attendance-vacations/vacations/movements', [AttendanceVacationController::class, 'storeVacationMovement']);
        Route::get('attendance-vacations/schedules', [AttendanceVacationController::class, 'getSchedules']);
        Route::put('attendance-vacations/schedules', [AttendanceVacationController::class, 'updateSchedules']);

        // ============= RUTAS DE GASTOS DE EMPLEADOS ==========
        Route::get('employee-expenses', [EmployeeExpenseController::class, 'index']);
        Route::get('employee-expenses/check-month', [EmployeeExpenseController::class, 'checkMonthPayment']);
        Route::post('employee-expenses', [EmployeeExpenseController::class, 'store']);
        Route::put('employee-expenses/{id}', [EmployeeExpenseController::class, 'update']);
        Route::delete('employee-expenses/{id}', [EmployeeExpenseController::class, 'destroy']);
        Route::get('employee-earnings/{id}', [EmployeeExpenseController::class, 'getEmployeeEarnings']);
        Route::get('employee-pending-advances/{id}', [EmployeeExpenseController::class, 'getEmployeePendingAdvances']);
        Route::get('employee-expenses/{type}/{id}/pdf', [EmployeeExpenseController::class, 'generateSinglePDF']);
        Route::get('employee-expenses/{type}/{id}/receipt', [EmployeeExpenseController::class, 'printReceipt']);
        Route::get('employee-expenses/{type}/{id}/print', [EmployeeExpenseController::class, 'printReceipt']);

        // ============= RUTAS DE ADELANTOS ==========
        Route::post('employee-expenses/advance', [EmployeeExpenseController::class, 'storeAdvance']);
        Route::put('employee-expenses/{id}/advance', [EmployeeExpenseController::class, 'updateAdvance']);
        Route::delete('employee-expenses/{id}/advance', [EmployeeExpenseController::class, 'destroyAdvance']);

        // ============= RUTAS DE TRANSFERENCIAS ==========
        //Route::resource('transfers', TransferController::class);
        Route::resource('transfers', InternalTransferController::class);

        // ============= RUTAS DE FINANCE RECORDS ==========
        Route::get('finance-records', [FinanceRecordController::class, 'index']);
        Route::post('finance-records', [FinanceRecordController::class, 'store']);
        Route::get('finance-records/{financeRecord}', [FinanceRecordController::class, 'show']);
        Route::put('finance-records/{financeRecord}', [FinanceRecordController::class, 'update']);
        Route::delete('finance-records/{financeRecord}', [FinanceRecordController::class, 'destroy']);
        Route::delete('payment-distributions/{paymentDistribution}', [FinanceRecordController::class, 'destroyPaymentDistribution']);
        Route::get('finance-records/daily-summary', [FinanceRecordController::class, 'dailySummary']);
        Route::get('finance-records/monthly-stats', [FinanceRecordController::class, 'monthlyStats']);
        Route::get('finance-records/grouped-by-work-order', [FinanceRecordController::class, 'groupedByWorkOrder']);

        // ============= RUTAS DE APORTES DE CAPITAL ==========
        Route::get('aportes', [AporteController::class, 'index']);
        Route::post('aportes', [AporteController::class, 'store']);
        Route::put('aportes/{id}', [AporteController::class, 'update']);
        Route::delete('aportes/{id}', [AporteController::class, 'destroy']);

        // ============= RUTAS DE DASHBOARD FINANCIERO ==========
        Route::get('dashboard-financiero', [FinanzasController::class, 'getDashboardData']);
        Route::get('financial-movements', [FinanzasController::class, 'getMovements']);
        Route::get('financial-movements/{id}', [FinanzasController::class, 'getMovementDetail'])->whereNumber('id');
        Route::match(['get', 'post'], 'financial-movements/pdf', [FinanzasController::class, 'generatePDF']);
        Route::get('financial-movements/{id}/pdf', [FinanzasController::class, 'generateSinglePDF'])->whereNumber('id');
        Route::put('financial-movements/{id}', [FinanzasController::class, 'updateMovement'])->whereNumber('id');
        Route::post('financial-movements/{id}', [FinanzasController::class, 'updateMovement'])->whereNumber('id');
        Route::delete('financial-movements/{id}', [FinanzasController::class, 'deleteMovement'])->whereNumber('id');

        // ============= RUTAS DE SALES ==========
        Route::get('sales/repuestos/historial', [SaleController::class, 'getRepuestosHistorial']);
        Route::get('repuestos-reposicion/pending', [RepuestosReposicionController::class, 'getPending']);
        Route::put('repuestos-reposicion/{id}/adquirido', [RepuestosReposicionController::class, 'markAsAcquired']);
        Route::get('sales/next-number', [SaleController::class, 'getNextNumber']);
        Route::delete('sales/details/{id}', [SaleController::class, 'destroyDetail']);
        Route::resource('sales', SaleController::class);
        Route::post('sales/dispatch', [SaleController::class, 'dispatchSale']);
        Route::post('sales/{id}/register-payment', [SaleController::class, 'registerPayment']);
        Route::post('sales/{id}/enviar-cotizacion', [SaleController::class, 'enviarCotizacionPorCorreo']);
        Route::post('sales/{id}/convert-quote', [SaleController::class, 'convertQuote']);

        // ============= RUTAS DE COTIZACIONES (INDIVIDUALES) ==========
        Route::get('quotes/next-number', [QuoteController::class, 'getNextNumber']);
        Route::put('quotes/{id}/status', [QuoteController::class, 'updateStatus']);
        Route::resource('quotes', QuoteController::class);
        Route::post('quotes/{id}/convert', [QuoteController::class, 'convert']);
        Route::post('quotes/{id}/convert-work-order', [QuoteController::class, 'convertToWorkOrder']);
        Route::post('quotes/{id}/enviar-cotizacion', [QuoteController::class, 'enviarCotizacionPorCorreo']);
        Route::get('quotes/{id}/pdf', [QuoteController::class, 'generateSinglePDF']);

        // ============= RUTAS SRI FACTURACIÓN ELECTRÓNICA ==========
        Route::get('sri/check-status', [SaleController::class, 'checkSriStatus']);
        Route::post('sales/{id}/sri/reenviar', [SaleController::class, 'reenviarSri']);
        Route::get('sales/{id}/sri/estado', [SaleController::class, 'estadoSri']);
        Route::get('sales/{id}/xml', [SaleController::class, 'descargarXml']);
        Route::get('sales/{id}/ride', [SaleController::class, 'descargarRide']);
        Route::post('sales/{id}/sri/enviar-email', [SaleController::class, 'enviarEmail']);

        // ============= RUTAS DE NOTAS DE CRÉDITO (SRI COMPROBANTE 04) ==========
        Route::get('credit-notes', [CreditNoteController::class, 'index']);
        Route::post('credit-notes', [CreditNoteController::class, 'store']);
        Route::get('credit-notes/{id}', [CreditNoteController::class, 'show']);
        Route::post('credit-notes/{id}/resend', [CreditNoteController::class, 'resendSri']);
        Route::get('credit-notes/{id}/xml', [CreditNoteController::class, 'descargarXml']);
        Route::get('credit-notes/{id}/ride', [CreditNoteController::class, 'descargarRide']);

        // ============= RUTAS DE DEVOLUCIONES ==========
        Route::get('returns', [ProductReturnController::class, 'index']);
        Route::post('returns', [ProductReturnController::class, 'store']);
        Route::get('returns/{id}', [ProductReturnController::class, 'show']);
        Route::delete('returns/{id}', [ProductReturnController::class, 'destroy']);

        // ============= RUTAS DE ÓRDENES DE TRABAJO ==========
        Route::get('work-orders/next-number', [WorkOrderController::class, 'getNextNumber']);
        Route::get('work-orders/ready-to-invoice', [WorkOrderController::class, 'getReadyToInvoice']);
        Route::put('work-orders/{id}/status', [WorkOrderController::class, 'updateStatus']);
        Route::get('work-orders/{id}/pdf', [WorkOrderController::class, 'generatePDF']);
        Route::resource('work-orders', WorkOrderController::class);
        Route::get('work-orders/{id}/advances', [\App\Http\Controllers\Api\WorkOrder\WorkOrderAdvanceController::class, 'index']);
        Route::post('work-orders/{id}/advances', [\App\Http\Controllers\Api\WorkOrder\WorkOrderAdvanceController::class, 'store']);
        Route::delete('work-orders/{id}/advances/{advanceId}', [\App\Http\Controllers\Api\WorkOrder\WorkOrderAdvanceController::class, 'destroy']);
        Route::get('work-orders/{id}/advances/{advanceId}/receipt', [\App\Http\Controllers\Api\WorkOrder\WorkOrderAdvanceController::class, 'printReceipt']);

        // ============= RUTAS DE CAJA DIARIA ================ 
        Route::get('daily-cash-counts/status', [DailyCashCountController::class, 'getStatusByDate']);
        Route::get('daily-cash-counts/history', [DailyCashCountController::class, 'history']);
        Route::post('daily-cash-counts/save', [DailyCashCountController::class, 'store']);
        Route::post('daily-cash-counts/seal', [DailyCashCountController::class, 'seal']);

        // Excel Import Routes para Clientes y Vehículos
        Route::post('import/clients', [ExcelImportController::class, 'importClients']);
        Route::post('import/vehicles', [ExcelImportController::class, 'importVehicles']);

        Route::post('sales/pdf', [SaleController::class, 'generatePDF']);
        Route::get('sales/{id}/pdf', [SaleController::class, 'generateSinglePDF']);
        Route::post('sales/{id}/print', [SaleController::class, 'printDirect']);

        // ============= RUTAS DE PEDIDOS A DISTRIBUIDOR ========== 
        Route::get('pedidos-distribuidor/next-number', [PedidoDistribuidorController::class, 'getNextNumber']);
        Route::get('pedidos-distribuidor/productos/{distribuidor_id}', [PedidoDistribuidorController::class, 'getProductsBySupplier']);
        Route::post('pedidos-distribuidor', [PedidoDistribuidorController::class, 'store']);
        Route::get('pedidos-distribuidor', [PedidoDistribuidorController::class, 'index']);
        Route::get('pedidos-distribuidor/{id}', [PedidoDistribuidorController::class, 'show']);
        Route::get('pedidos-distribuidor/{id}/pdf', [PedidoDistribuidorController::class, 'generatePDF']);
        Route::post('pedidos-distribuidor/{id}/print', [PedidoDistribuidorController::class, 'printDirect']);
        Route::put('pedidos-distribuidor/{id}', [PedidoDistribuidorController::class, 'update']);
        Route::delete('pedidos-distribuidor/{id}', [PedidoDistribuidorController::class, 'destroy']);
        Route::put('pedidos-distribuidor/{id}/status', [PedidoDistribuidorController::class, 'updateStatus']);

        // ============= RUTAS DE CATÁLOGO / LISTAS DE PRECIOS DE DISTRIBUIDORES ==========
        Route::get('distributor-catalog/categories', [DistributorCatalogController::class, 'categories']);
        Route::get('distributor-catalog/suppliers', [DistributorCatalogController::class, 'suppliers']);
        Route::post('distributor-catalog/import', [DistributorCatalogController::class, 'import']);
        Route::delete('distributor-catalog/clear/{supplier_id}', [DistributorCatalogController::class, 'clear']);
        Route::delete('distributor-catalog/{id}', [DistributorCatalogController::class, 'destroy']);
        Route::get('distributor-catalog', [DistributorCatalogController::class, 'index']);

        // ============= RUTAS DE CATÁLOGO PDF (ESCENARIO 1: BÚSQUEDA DE TEXTO) ==========
        Route::get('distributor-catalog-pdf/search', [DistributorCatalogPdfController::class, 'search']);
        Route::post('distributor-catalog-pdf/upload', [DistributorCatalogPdfController::class, 'upload']);
        Route::get('distributor-catalog-pdf/list', [DistributorCatalogPdfController::class, 'index']);
        Route::get('distributor-catalog-pdf/{id}/status', [DistributorCatalogPdfController::class, 'getStatus']);
        //Route::get('distributor-catalog-pdf/{id}/file', [DistributorCatalogPdfController::class, 'viewFile']);
        Route::delete('distributor-catalog-pdf/{id}', [DistributorCatalogPdfController::class, 'destroy']);

        // ============= RUTAS DE KARDEX INTEGRAL ==========
        Route::get('kardex/productos', [KardexController::class, 'indexByProduct']);
        Route::get('kardex/clientes-vehiculos/pdf', [KardexController::class, 'generateClientVehicleReportPDF']);
        Route::get('kardex/clientes-vehiculos', [KardexController::class, 'indexByClientAndVehicle']);
        Route::get('kardex/clientes/selector', [KardexController::class, 'clientsSelector']);
        Route::get('kardex/vehiculos/selector', [KardexController::class, 'vehiclesSelector']);
        Route::get('kardex/pdf', [KardexController::class, 'generateGeneralKardexPDF']);
        Route::get('kardex', [KardexController::class, 'index']);

        // ============= RUTAS DE DASHBOARD GENERAL ==========
        Route::get('dashboard/search', [DashboardController::class, 'search']);
        Route::get('dashboard/monthly-sales-breakdown', [DashboardController::class, 'monthlySalesBreakdown']);
        Route::get('dashboard/low-stock-products', [DashboardController::class, 'lowStockProducts']);
        Route::get('dashboard', [DashboardController::class, 'index']);

        // ============= RUTAS DE GESTIÓN Y BÚSQUEDA DE REPUESTOS POR VEHÍCULO =============
        Route::get('spare-part-requests/categories', [SparePartRequestController::class, 'categories']);
        Route::apiResource('spare-part-requests', SparePartRequestController::class);

        // ============= RUTAS DE DICCIONARIO DE EQUIVALENCIAS Y ADAPTACIONES =============
        Route::get('vehicle-equivalences/suggestions', [VehicleEquivalenceController::class, 'suggestions']);
        Route::get('vehicle-equivalences/template', [VehicleEquivalenceController::class, 'template']);
        Route::post('vehicle-equivalences/import', [VehicleEquivalenceController::class, 'import']);
        Route::apiResource('vehicle-equivalences', VehicleEquivalenceController::class);


        Route::get('parallel-transactions/pdf', [ParallelTransactionController::class, 'generatePDF']);
        Route::apiResource('parallel-transactions', ParallelTransactionController::class);

        Route::get('parallel-categories', [CategoryController::class, 'index']);
        Route::post('parallel-categories', [CategoryController::class, 'store']);

        Route::get('parallel-unit-types', [UnitTypeController::class, 'index']);
        Route::post('parallel-unit-types', [UnitTypeController::class, 'store']);

        Route::get('parallel-income-products', [IncomeProductController::class, 'index']);
        Route::post('parallel-income-products', [IncomeProductController::class, 'store']);

        // ============= RUTAS DE MANTENIMIENTO PREVENTIVO Y RECORDATORIOS ==========
        Route::get('maintenance-reminders/calendar', [MaintenanceReminderController::class, 'getCalendarEvents']);
        Route::get('maintenance-reminders/upcoming', [MaintenanceReminderController::class, 'getUpcomingEvents']);
        Route::get('maintenance-reminders/drawer-summary', [MaintenanceReminderController::class, 'getDrawerSummary']);
        Route::post('maintenance-reminders/{id}/notify', [MaintenanceReminderController::class, 'notify']);
        Route::post('maintenance-reminders/{id}/mark-notified', [MaintenanceReminderController::class, 'markNotified']);
        Route::patch('maintenance-reminders/{id}/status', [MaintenanceReminderController::class, 'updateStatus']);

        // ============= RUTAS DE RESPALDO DOCUMENTAL Y ADJUNTOS (COMPROBANTES) ==========
        Route::get('attachments', [AttachmentController::class, 'index']);
        Route::post('attachments/upload', [AttachmentController::class, 'upload']);
        Route::get('attachments/{id}/view', [AttachmentController::class, 'view']);
        Route::get('attachments/{id}/download', [AttachmentController::class, 'download']);
        Route::delete('attachments/{id}', [AttachmentController::class, 'destroy']);

        // ============= RUTAS DE GENERACIÓN DE PDFS Y RECIBOS ==========    
        Route::post('orders/{order}/generate-invoice', [InvoiceFileController::class, 'storeAndGenerate']);

        Route::post('products/import-excel', [ProductController::class, 'import_excel']);

        // ============= REPORTES Y DESCARGAS DE PRODUCTOS ==========
        Route::get('products-excel', [ProductController::class, 'download_excel']);
        Route::get('products-pdf', [ProductController::class, 'download_pdf']);
        Route::get('distributor-catalog-pdf/{id}/file', [DistributorCatalogPdfController::class, 'viewFile']);
    }
);
