<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Auth\Presentation\Controllers\AuthController;
use App\Modules\Usuarios\Presentation\Controllers\UserController;
use App\Modules\Clientes\Presentation\Controllers\ClienteController;
use App\Modules\Proveedores\Presentation\Controllers\ProveedorController;
use App\Modules\Roles\Presentation\Controllers\PermissionController;
use App\Modules\Roles\Presentation\Controllers\RoleController;
use App\Modules\Marcas\Presentation\Controllers\MarcaController;
use App\Modules\CategoriasProducto\Presentation\Controllers\CategoriaProductoController;
use App\Modules\UnidadesMedida\Presentation\Controllers\UnidadMedidaController;
use App\Modules\Productos\Presentation\Controllers\ProductoController;
use App\Modules\Servicios\Presentation\Controllers\ServicioController;
use App\Modules\Ubicaciones\Presentation\Controllers\UbicacionController;
use App\Modules\ConfiguracionEmpresa\Presentation\Controllers\ConfiguracionEmpresaController;
use App\Modules\ConfiguracionFacturacion\Presentation\Controllers\ConfiguracionFacturacionController;
use App\Modules\Facturacion\Presentation\Controllers\MapeoCatalogoFacturacionController;
use App\Modules\Facturacion\Presentation\Controllers\DocumentoElectronicoController;
use App\Modules\ResolucionesFacturacion\Presentation\Controllers\ResolucionFacturacionController;
use App\Modules\DestinoRecaudo\Presentation\Controllers\DestinoRecaudoController;
use App\Modules\Perfil\Presentation\Controllers\PerfilController;
use App\Modules\Bodegas\Presentation\Controllers\BodegaController;
use App\Modules\Inventarios\Presentation\Controllers\ImportInventarioController;
use App\Modules\Inventarios\Presentation\Controllers\InventarioController;
use App\Modules\MovimientosInventario\Presentation\Controllers\MovimientoInventarioController;
use App\Modules\Compras\Presentation\Controllers\CompraController;
use App\Modules\Caja\Presentation\Controllers\CajaController;
use App\Modules\CategoriasGasto\Presentation\Controllers\CategoriaGastoController;
use App\Modules\Gastos\Presentation\Controllers\GastoController;
use App\Modules\PagosCompra\Presentation\Controllers\PagoCompraController;
use App\Modules\Cartera\Presentation\Controllers\CarteraController;
use App\Modules\Cartera\Presentation\Controllers\SobrantesFaltantesController;
use App\Modules\Ventas\Presentation\Controllers\VentaController;
use App\Modules\Estaciones\Presentation\Controllers\EstacionController;
use App\Modules\Bombas\Presentation\Controllers\BombaController;
use App\Modules\Mangueras\Presentation\Controllers\MangueraController;
use App\Modules\TurnosIslero\Presentation\Controllers\TurnoIsleroController;
use App\Modules\PreciosCombustible\Presentation\Controllers\PrecioCombustibleController;
use App\Modules\Dashboard\Presentation\Controllers\DashboardController;
use App\Modules\Dashboard\Presentation\Controllers\DashboardConfigController;
use App\Modules\IndicadoresFinancieros\Presentation\Controllers\IndicadorFinancieroController;
use App\Modules\Empleados\Presentation\Controllers\EmployeeController;
use App\Modules\Empleados\Presentation\Controllers\EmployeePaymentAccountController;
use App\Modules\Nomina\Presentation\Controllers\PayrollCycleController;
use App\Modules\Nomina\Presentation\Controllers\EmployeePayrollCycleController;
use App\Modules\Nomina\Presentation\Controllers\PayrollPeriodController;
use App\Modules\Nomina\Presentation\Controllers\PayrollSettlementController;
use App\Modules\Nomina\Presentation\Controllers\PayrollTransmissionController;
use App\Modules\Nomina\Presentation\Controllers\PayrollEarningController;
use App\Modules\Nomina\Presentation\Controllers\PayrollDeductionController;
use App\Modules\Nomina\Presentation\Controllers\PayrollParameterController;
//Route::get('/historico', [CajaController::class, 'historico']);

Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/login-qr', [AuthController::class, 'loginWithQr'])->middleware('throttle:15,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });
});

Route::middleware(['auth:sanctum'])->prefix('usuarios')->group(function () {
    Route::get('/roles', [RoleController::class, 'index']);
    Route::get('/', [UserController::class, 'index']);
    Route::get('/{id}/qr', [UserController::class, 'qr']);
    Route::post('/{id}/qr/regenerar', [UserController::class, 'regenerateQr']);
    Route::get('/{id}', [UserController::class, 'show']);
    Route::post('/', [UserController::class, 'store']);
    Route::put('/{id}', [UserController::class, 'update']);
    Route::patch('/{id}/status', [UserController::class, 'changeStatus']);
    Route::get('/roles', [RoleController::class, 'index']);
});

Route::middleware(['auth:sanctum'])->prefix('clientes')->group(function () {

    Route::get('/', [ClienteController::class, 'index']);
    Route::post('/', [ClienteController::class, 'store']);
    Route::get('/{id}/estado-cuenta', [ClienteController::class, 'estadoCuenta']);
    Route::patch('/{id}/credito', [ClienteController::class, 'configurarCredito']);
    Route::get('/{id}', [ClienteController::class, 'show']);
    Route::put('/{id}', [ClienteController::class, 'update']);
    Route::patch('/{id}/status', [ClienteController::class, 'changeStatus']);
});

Route::middleware(['auth:sanctum'])->group(function () {
    Route::prefix('roles')->group(function () {
        Route::get('/', [RoleController::class, 'index']);
        Route::get('/{id}', [RoleController::class, 'show']);
        Route::put('/{id}/permissions', [RoleController::class, 'updatePermissions']);
    });

    Route::prefix('permisos')->group(function () {
        Route::get('/', [PermissionController::class, 'index']);
        Route::get('/grouped', [PermissionController::class, 'grouped']);
    });

    Route::get('/auth/me/permissions', [PermissionController::class, 'authUserPermissions']);
});

Route::middleware(['auth:sanctum'])->prefix('proveedores')->group(function () {
    Route::get('/', [ProveedorController::class, 'index']);
    Route::post('/', [ProveedorController::class, 'store']);
    Route::get('/{id}', [ProveedorController::class, 'show']);
    Route::put('/{id}', [ProveedorController::class, 'update']);
    Route::patch('/{id}/status', [ProveedorController::class, 'changeStatus']);
});

Route::middleware(['auth:sanctum'])->prefix('marcas')->group(function () {
    Route::get('/', [MarcaController::class, 'index']);
    Route::get('/{id}', [MarcaController::class, 'show']);
    Route::post('/', [MarcaController::class, 'store']);
    Route::put('/{id}', [MarcaController::class, 'update']);
    Route::patch('/{id}/status', [MarcaController::class, 'changeStatus']);
    Route::delete('/{id}', [MarcaController::class, 'destroy']);
});

Route::middleware(['auth:sanctum'])->prefix('categorias-producto')->group(function () {
    Route::get('/', [CategoriaProductoController::class, 'index']);
    Route::get('/{id}', [CategoriaProductoController::class, 'show']);
    Route::post('/', [CategoriaProductoController::class, 'store']);
    Route::put('/{id}', [CategoriaProductoController::class, 'update']);
    Route::patch('/{id}/status', [CategoriaProductoController::class, 'changeStatus']);
    Route::delete('/{id}', [CategoriaProductoController::class, 'destroy']);
});

Route::middleware(['auth:sanctum'])->prefix('unidades-medida')->group(function () {
    Route::get('/', [UnidadMedidaController::class, 'index']);
    Route::get('/{id}', [UnidadMedidaController::class, 'show']);
    Route::post('/', [UnidadMedidaController::class, 'store']);
    Route::put('/{id}', [UnidadMedidaController::class, 'update']);
    Route::patch('/{id}/status', [UnidadMedidaController::class, 'changeStatus']);
    Route::delete('/{id}', [UnidadMedidaController::class, 'destroy']);
});

Route::middleware(['auth:sanctum'])->prefix('productos')->group(function () {
    Route::get('/', [ProductoController::class, 'index']);
    Route::get('/{id}', [ProductoController::class, 'show']);
    Route::post('/', [ProductoController::class, 'store']);
    Route::put('/{id}', [ProductoController::class, 'update']);
     Route::post('/{id}/codigo-barras', [ProductoController::class, 'asociarCodigoBarras']);
    Route::patch('/{id}/status', [ProductoController::class, 'changeStatus']);
    Route::delete('/{id}', [ProductoController::class, 'destroy']);
});

Route::middleware(['auth:sanctum'])->prefix('servicios')->group(function () {
    Route::get('/', [ServicioController::class, 'index']);
    Route::get('/{id}', [ServicioController::class, 'show']);
    Route::post('/', [ServicioController::class, 'store']);
    Route::put('/{id}', [ServicioController::class, 'update']);
    Route::patch('/{id}/status', [ServicioController::class, 'changeStatus']);
    Route::delete('/{id}', [ServicioController::class, 'destroy']);
});

Route::middleware(['auth:sanctum'])->prefix('ubicaciones')->group(function () {
    Route::get('/paises', [UbicacionController::class, 'paises']);
    Route::get('/paises/{paisId}/departamentos', [UbicacionController::class, 'departamentosPorPais']);
    Route::get('/departamentos/{departamentoId}/ciudades', [UbicacionController::class, 'ciudadesPorDepartamento']);
});

Route::middleware(['auth:sanctum'])->prefix('configuracion-empresa')->group(function () { 
    Route::put('/', [ConfiguracionEmpresaController::class, 'update']);
});

Route::get('/configuracion-empresa/apk-download-url', [ConfiguracionEmpresaController::class, 'publicApkDownloadUrl']);
Route::get('/configuracion-empresa', [ConfiguracionEmpresaController::class, 'show']);

Route::middleware(['auth:sanctum'])->prefix('configuracion-facturacion')->group(function () {
    Route::get('/', [ConfiguracionFacturacionController::class, 'show']);
    Route::put('/', [ConfiguracionFacturacionController::class, 'update']);
});

Route::middleware(['auth:sanctum'])->prefix('mapeos-catalogos')->group(function () {
    Route::get('/', [MapeoCatalogoFacturacionController::class, 'index']);
    Route::post('/', [MapeoCatalogoFacturacionController::class, 'store']);
    Route::get('/{id}', [MapeoCatalogoFacturacionController::class, 'show']);
    Route::put('/{id}', [MapeoCatalogoFacturacionController::class, 'update']);
    Route::delete('/{id}', [MapeoCatalogoFacturacionController::class, 'destroy']);
});

Route::middleware(['auth:sanctum'])->prefix('resoluciones-facturacion')->group(function () {
    Route::get('/', [ResolucionFacturacionController::class, 'index']);
    Route::post('/', [ResolucionFacturacionController::class, 'store']);
    Route::get('/{id}', [ResolucionFacturacionController::class, 'show']);
    Route::put('/{id}', [ResolucionFacturacionController::class, 'update']);
    Route::delete('/{id}', [ResolucionFacturacionController::class, 'destroy']);
});

Route::middleware(['auth:sanctum'])->prefix('documentos-electronicos')->group(function () {
    Route::get('/', [DocumentoElectronicoController::class, 'index']);
    Route::post('/reintentar-rechazados', [DocumentoElectronicoController::class, 'reintentarMasivoRechazados']);
    Route::post('/{id}/reintentar-factura', [DocumentoElectronicoController::class, 'reintentarFactura']);
    Route::post('/preparar-ds', [DocumentoElectronicoController::class, 'prepararDS']);
    Route::post('/reintentar-ds-rechazados', [DocumentoElectronicoController::class, 'reintentarMasivoDS']);
    Route::post('/{id}/transmitir-ds', [DocumentoElectronicoController::class, 'transmitirDS']);
    Route::post('/{id}/reintentar-ds', [DocumentoElectronicoController::class, 'reintentarDS']);
    Route::post('/preparar-nc', [DocumentoElectronicoController::class, 'prepararNC']);
    Route::post('/{id}/transmitir-nc', [DocumentoElectronicoController::class, 'transmitirNC']);
    Route::post('/{id}/reintentar-nc', [DocumentoElectronicoController::class, 'reintentarNC']);
    Route::post('/preparar-nd', [DocumentoElectronicoController::class, 'prepararND']);
    Route::post('/{id}/transmitir-nd', [DocumentoElectronicoController::class, 'transmitirND']);
    Route::post('/{id}/reintentar-nd', [DocumentoElectronicoController::class, 'reintentarND']);
    Route::get('/{id}', [DocumentoElectronicoController::class, 'show']);
});

Route::middleware(['auth:sanctum'])->prefix('perfil')->group(function () {
    Route::put('/', [PerfilController::class, 'update']);
    Route::get('/qr', [PerfilController::class, 'qr']);
    Route::post('/qr/regenerar', [PerfilController::class, 'regenerateQr']);
});

Route::middleware(['auth:sanctum'])->prefix('bodegas')->group(function () {
    Route::get('/', [BodegaController::class, 'index']);
    Route::get('/{id}', [BodegaController::class, 'show']);
    Route::post('/', [BodegaController::class, 'store']);
    Route::put('/{id}', [BodegaController::class, 'update']);
    Route::patch('/{id}/status', [BodegaController::class, 'changeStatus']);
    Route::delete('/{id}', [BodegaController::class, 'destroy']);
});


Route::middleware(['auth:sanctum'])->prefix('inventarios')->group(function () {
    Route::get('/', [InventarioController::class, 'index']);
    Route::get('/resumen', [InventarioController::class, 'resumen']);
    Route::get('/mi-bodega', [InventarioController::class, 'miBodega']);
    Route::get('/bodega/{bodegaId}', [InventarioController::class, 'porBodega']);
    Route::post('/importar', [ImportInventarioController::class, 'importar']);
});

Route::middleware(['auth:sanctum'])->prefix('movimientos-inventario')->group(function () {
    Route::get('/', [MovimientoInventarioController::class, 'index']);
    Route::get('/lotes', [MovimientoInventarioController::class,'lotes']);
    Route::get('/lotes/{codigoLote}', [MovimientoInventarioController::class,'productosLote']);
    Route::post('/', [MovimientoInventarioController::class, 'store']);
    Route::post('/masivo', [MovimientoInventarioController::class, 'storeMasivo']);
});

Route::middleware(['auth:sanctum'])->prefix('compras')->group(function () {
    Route::get('/', [CompraController::class, 'index']);
    Route::post('/pagos-general',  [CompraController::class, 'registrarPagoProveedor'] );
    Route::post('/saldos-iniciales', [CompraController::class, 'registrarSaldoInicial']);
    Route::post('/anticipos-directos', [CompraController::class, 'registrarAnticipoDirecto']);
    Route::get('/proveedores/{proveedorId}/anticipos', [CompraController::class, 'anticiposProveedor']);
    Route::get('/proveedores/{proveedorId}/saldos-iniciales', [CompraController::class, 'saldosInicialesProveedor']);
    Route::get('/proveedores/{proveedorId}/deuda',  [CompraController::class, 'deudaProveedor']);
    Route::get('/{id}', [CompraController::class, 'show']);
    Route::post('/', [CompraController::class, 'store']);
    Route::put('/{id}', [CompraController::class, 'update']);
    Route::post('/{id}/confirmar', [CompraController::class, 'confirmar']);
    Route::post('/{id}/aplicar-anticipo', [CompraController::class, 'aplicarAnticipo']);

    Route::get('/{id}/pagos', [CompraController::class, 'pagos']);
    Route::post('/{id}/pagos', [CompraController::class, 'registrarPago']);

     Route::get('/{id}/pdf', [CompraController::class, 'pdf']); 
});

Route::middleware(['auth:sanctum'])->prefix('caja')->group(function () {
    Route::get('/actual', [CajaController::class, 'actual']);
    Route::post('/abrir', [CajaController::class, 'abrir']);
    Route::post('/cerrar', [CajaController::class, 'cerrar']);
    Route::get('/movimientos', [CajaController::class, 'movimientos']);
    Route::get('/resumen', [CajaController::class, 'resumen']);
    Route::get('/historico', [CajaController::class, 'historico']);
    Route::get('/sugerencias-apertura',[CajaController::class, 'sugerenciasApertura']);
    Route::post('/ingresos', [CajaController::class,'ingresoManual']);
    Route::post('/retiros', [CajaController::class,'retiroManual']);
    Route::post('/transferencias', [CajaController::class,'transferencia']);
});

Route::middleware(['auth:sanctum'])->prefix('categorias-gasto')->group(function () {
    Route::get('/', [CategoriaGastoController::class, 'index']);
    Route::get('/{id}', [CategoriaGastoController::class, 'show']);
    Route::post('/', [CategoriaGastoController::class, 'store']);
    Route::put('/{id}', [CategoriaGastoController::class, 'update']);
    Route::patch('/{id}/status', [CategoriaGastoController::class, 'changeStatus']);
});

Route::middleware(['auth:sanctum'])->prefix('gastos')->group(function () {
    Route::get('/', [GastoController::class, 'index']);
    Route::get('/{id}', [GastoController::class, 'show']);
    Route::post('/', [GastoController::class, 'store']);
    Route::post('/{id}/anular', [GastoController::class, 'anular']);
});

Route::middleware(['auth:sanctum'])->prefix('pagos-compra')->group(function () {
    Route::get('/', [PagoCompraController::class, 'index']);
    Route::get('/{id}', [PagoCompraController::class, 'show']);
    Route::get('/{id}/pdf', [PagoCompraController::class, 'pdf']);
});

Route::middleware(['auth:sanctum'])->prefix('cartera')->group(function () {
    Route::get('/resumen', [CarteraController::class, 'resumen']);
    Route::get('/movimientos', [CarteraController::class, 'movimientos']);
    Route::post('/abonos', [CarteraController::class, 'registrarAbono']);
    Route::post('/abonos/{id}/anular', [CarteraController::class, 'anularAbono']);
    Route::put('/abonos/{id}', [CarteraController::class, 'updateAbono']);
    Route::post('/saldos-iniciales',[CarteraController::class, 'registrarSaldoInicial']);
    Route::get('/prestamos', [CarteraController::class, 'prestamos']);
    Route::post('/prestamos', [CarteraController::class, 'registrarPrestamo']);
    Route::post('/prestamos/{id}/anular', [CarteraController::class, 'anularPrestamo']);

    // Cartera de Empleados (Sobrantes y Faltantes - independiente de cartera clientes)
    Route::prefix('empleados')->group(function () {
        Route::get('/resumen', [SobrantesFaltantesController::class, 'resumen']);
        Route::get('/{userId}/historico', [SobrantesFaltantesController::class, 'historico']);
        Route::post('/movimientos', [SobrantesFaltantesController::class, 'storeMovimiento']);
    });
});

Route::middleware(['auth:sanctum'])->prefix('ventas')->group(function () {
    Route::get('/', [VentaController::class, 'index']);
    Route::post('/', [VentaController::class, 'store']);

    Route::post('/combustible', [VentaController::class, 'storeCombustible']);

    Route::get('/{id}', [VentaController::class, 'show']);
    Route::put('/{id}', [VentaController::class, 'update']);
    Route::post('/{id}/anular', [VentaController::class, 'anular']);
    Route::get('/{id}/pdf', [VentaController::class, 'pdf']);
});

Route::middleware(['auth:sanctum'])->prefix('estaciones')->group(function () {
    Route::get('/', [EstacionController::class, 'index']);
    Route::get('/{id}', [EstacionController::class, 'show']);
    Route::post('/', [EstacionController::class, 'store']);
    Route::put('/{id}', [EstacionController::class, 'update']);
    Route::patch('/{id}/status', [EstacionController::class, 'changeStatus']);
});

Route::middleware(['auth:sanctum'])->prefix('bombas')->group(function () {
    Route::get('/', [BombaController::class, 'index']);
    Route::get('/{id}', [BombaController::class, 'show']);
    Route::post('/', [BombaController::class, 'store']);
    Route::put('/{id}', [BombaController::class, 'update']);
    Route::patch('/{id}/status', [BombaController::class, 'changeStatus']);
});

Route::middleware(['auth:sanctum'])->prefix('mangueras')->group(function () {
    Route::get('/', [MangueraController::class, 'index']);
    Route::get('/lecturas',[MangueraController::class, 'lecturas']);
    Route::get('/{id}', [MangueraController::class, 'show']);
    Route::post('/', [MangueraController::class, 'store']);
    Route::put('/{id}', [MangueraController::class, 'update']);
    Route::patch('/{id}/status', [MangueraController::class, 'changeStatus']);
});

Route::middleware(['auth:sanctum'])->prefix('turnos-islero')->group(function () {
    Route::get('/', [TurnoIsleroController::class, 'index']);
    Route::get('/actual', [TurnoIsleroController::class, 'actual']);
    Route::get('/mangueras-disponibles', [TurnoIsleroController::class, 'manguerasDisponibles']);
    Route::get('/pendientes-cierre', [ TurnoIsleroController::class, 'pendientesCierre']);
    Route::get('/{id}/resumen-cierre', [TurnoIsleroController::class, 'resumenCierre']);
    Route::get('/{id}/revision-cierre', [ TurnoIsleroController::class, 'revisionCierre' ]);
    Route::get('/{id}/operaciones', [TurnoIsleroController::class, 'resumenOperaciones']);
    Route::get('/{id}/operaciones/{tipo}', [TurnoIsleroController::class, 'listarOperacionesPorTipo']);
    Route::get('/{id}/descargues', [TurnoIsleroController::class, 'descargues']);
    Route::post('/{id}/descargues', [TurnoIsleroController::class, 'registrarDescargue']);
    Route::put('/{id}/descargues/{descargueId}', [TurnoIsleroController::class, 'actualizarDescargue']);
    Route::get('/{id}', [TurnoIsleroController::class, 'show']);
    Route::post('/abrir', [TurnoIsleroController::class, 'abrir']);
    Route::post('/{id}/solicitar-cierre', [TurnoIsleroController::class, 'solicitarCierre']);
    Route::post('/{id}/cerrar', [TurnoIsleroController::class, 'cerrar']);
});

Route::middleware(['auth:sanctum'])->prefix('precios-combustible')->group(function () {
    Route::get('/', [PrecioCombustibleController::class, 'index']);
    Route::get('/{id}', [PrecioCombustibleController::class, 'show']);
    Route::post('/', [PrecioCombustibleController::class, 'store']);
    Route::patch('/{id}/status', [PrecioCombustibleController::class, 'changeStatus']);
});

Route::middleware(['auth:sanctum'])->prefix('destinos-recaudo')->group(function () {
    Route::get('/', [DestinoRecaudoController::class,'index']);
    Route::get('{id}', [DestinoRecaudoController::class,'show']);
    Route::post('/', [DestinoRecaudoController::class,'store']);
    Route::put('{id}', [DestinoRecaudoController::class,'update']);
    Route::patch('{id}/status', [DestinoRecaudoController::class,'changeStatus']);
    Route::delete('{id}', [DestinoRecaudoController::class,'destroy']);
});


Route::middleware(['auth:sanctum'])->prefix('dashboard')->group(function () {
    Route::get('/dashboard',[DashboardController::class, 'index']);
    Route::put('/preferencias', [DashboardController::class, 'savePreferences']);
    Route::get('/roles',[DashboardConfigController::class, 'roles']);
    Route::get('/configuracion/{roleId}', [DashboardConfigController::class, 'configuracion']);
    Route::put('/configuracion/{roleId}', [DashboardConfigController::class, 'guardar']);

});

Route::middleware(['auth:sanctum'])->prefix('indicadores-financieros')->group(function () {
    Route::get('/', [IndicadorFinancieroController::class, 'index']);
});

Route::middleware(['auth:sanctum'])->prefix('empleados')->group(function () {
    Route::get('/', [EmployeeController::class, 'index']);
    Route::post('/', [EmployeeController::class, 'store']);
    Route::get('/{id}', [EmployeeController::class, 'show']);
    Route::put('/{id}', [EmployeeController::class, 'update']);
    Route::patch('/{id}/status', [EmployeeController::class, 'changeStatus']);

    // Cuentas / Medios de Pago del empleado
    Route::get('/{employeeId}/cuentas-pago', [EmployeePaymentAccountController::class, 'index']);
    Route::post('/{employeeId}/cuentas-pago', [EmployeePaymentAccountController::class, 'store']);
    Route::put('/cuentas-pago/{id}', [EmployeePaymentAccountController::class, 'update']);
    Route::patch('/cuentas-pago/{id}/status', [EmployeePaymentAccountController::class, 'changeStatus']);

    // Asignaciones históricas de ciclos de nómina al empleado
    Route::get('/{employeeId}/ciclos-nomina', [EmployeePayrollCycleController::class, 'index']);
    Route::post('/{employeeId}/ciclos-nomina', [EmployeePayrollCycleController::class, 'store']);
    Route::get('/ciclos-nomina-asignaciones/{id}', [EmployeePayrollCycleController::class, 'show']);
    Route::put('/ciclos-nomina-asignaciones/{id}', [EmployeePayrollCycleController::class, 'update']);
    Route::patch('/ciclos-nomina-asignaciones/{id}/status', [EmployeePayrollCycleController::class, 'changeStatus']);
});

Route::middleware(['auth:sanctum'])->prefix('ciclos-nomina')->group(function () {
    Route::get('/', [PayrollCycleController::class, 'index']);
    Route::post('/', [PayrollCycleController::class, 'store']);
    Route::get('/{id}', [PayrollCycleController::class, 'show']);
    Route::put('/{id}', [PayrollCycleController::class, 'update']);
    Route::patch('/{id}/status', [PayrollCycleController::class, 'changeStatus']);

    // Períodos de nómina del ciclo
    Route::get('/{cycleId}/periodos', [PayrollPeriodController::class, 'getByCycle']);
    Route::post('/{cycleId}/periodos', [PayrollPeriodController::class, 'store']);
});

Route::middleware(['auth:sanctum'])->prefix('periodos-nomina')->group(function () {
    Route::get('/', [PayrollPeriodController::class, 'index']);
    Route::get('/{id}', [PayrollPeriodController::class, 'show']);
    Route::put('/{id}', [PayrollPeriodController::class, 'update']);
    Route::patch('/{id}/status', [PayrollPeriodController::class, 'changeStatus']);

    // Liquidaciones de nómina del período
    Route::get('/{periodId}/liquidaciones', [PayrollSettlementController::class, 'getByPeriod']);
    Route::post('/{periodId}/liquidaciones', [PayrollSettlementController::class, 'store']);
});

Route::middleware(['auth:sanctum'])->prefix('liquidaciones-nomina')->group(function () {
    Route::get('/', [PayrollSettlementController::class, 'index']);
    Route::get('/{id}', [PayrollSettlementController::class, 'show']);
    Route::put('/{id}', [PayrollSettlementController::class, 'update']);
    Route::patch('/{id}/status', [PayrollSettlementController::class, 'changeStatus']);
    Route::post('/{id}/transmitir', [PayrollTransmissionController::class, 'transmitir']);
    Route::post('/{id}/reemplazar', [PayrollTransmissionController::class, 'reemplazar']);
    Route::post('/{id}/eliminar', [PayrollTransmissionController::class, 'eliminar']);

    // Devengados de la liquidación
    Route::get('/{settlementId}/devengados', [PayrollEarningController::class, 'index']);
    Route::post('/{settlementId}/devengados', [PayrollEarningController::class, 'store']);
    Route::get('/{settlementId}/devengados/{id}', [PayrollEarningController::class, 'show']);
    Route::put('/{settlementId}/devengados/{id}', [PayrollEarningController::class, 'update']);
    Route::delete('/{settlementId}/devengados/{id}', [PayrollEarningController::class, 'destroy']);

    // Deducciones de la liquidación
    Route::get('/{settlementId}/deducciones', [PayrollDeductionController::class, 'index']);
    Route::post('/{settlementId}/deducciones', [PayrollDeductionController::class, 'store']);
    Route::get('/{settlementId}/deducciones/{id}', [PayrollDeductionController::class, 'show']);
    Route::put('/{settlementId}/deducciones/{id}', [PayrollDeductionController::class, 'update']);
    Route::delete('/{settlementId}/deducciones/{id}', [PayrollDeductionController::class, 'destroy']);
});

Route::middleware(['auth:sanctum'])->prefix('parametros-nomina')->group(function () {
    Route::get('/', [PayrollParameterController::class, 'index']);
    Route::post('/', [PayrollParameterController::class, 'store']);
    Route::get('/{id}', [PayrollParameterController::class, 'show']);
    Route::put('/{id}', [PayrollParameterController::class, 'update']);
});