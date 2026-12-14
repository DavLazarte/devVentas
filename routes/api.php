<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\SocioController;
use App\Http\Controllers\Api\ArticuloController;
use App\Http\Controllers\Api\VentaController;
use App\Http\Controllers\Api\PedidoController;
use App\Http\Controllers\Api\ClienteController;
use App\Http\Controllers\Api\CajaController;
use App\Http\Controllers\Api\SuperadminController;
use App\Http\Controllers\Api\PlanCreditoController;
use App\Http\Controllers\Api\CreditoController;
use App\Http\Controllers\Api\PagoCuotaController;
use App\Http\Controllers\Api\OpenFoodFactsController;
use App\Http\Controllers\Api\LocalConfigController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Auth público (sin token)
Route::post('/login', [AuthController::class, 'login']);
Route::post('/register', [AuthController::class, 'register']);
Route::post('/registrar-negocio', [AuthController::class, 'registrarNegocio']);
Route::get('/auth/google', [\App\Http\Controllers\Api\GoogleAuthController::class, 'redirect']);
Route::get('/auth/google/callback', [\App\Http\Controllers\Api\GoogleAuthController::class, 'callback']);
Route::get('/images/perfiles/{filename}', [SocioController::class, 'serveImage']);

// ── Panel de Empleado (Staff Link — sin auth, acceso por token) ──
Route::prefix('staff')->group(function () {
    Route::get('/{token}', [\App\Http\Controllers\Api\StaffController::class, 'show']);
    Route::patch('/{token}/turnos/{id}/llamar',    [\App\Http\Controllers\Api\StaffController::class, 'llamar']);
    Route::patch('/{token}/turnos/{id}/completar', [\App\Http\Controllers\Api\StaffController::class, 'completar']);
    Route::patch('/{token}/turnos/{id}/cancelar',  [\App\Http\Controllers\Api\StaffController::class, 'cancelar']);
});

// ── Portal Preventista / Repartidor (sin auth, acceso por token_staff) ──
Route::prefix('reparto')->group(function () {
    Route::get('/{token}', [\App\Http\Controllers\Api\RepartoStaffController::class, 'show']);
    Route::post('/{token}/pedidos', [\App\Http\Controllers\Api\RepartoStaffController::class, 'storePedido']);
    Route::patch('/{token}/pedidos/{id}/entregar', [\App\Http\Controllers\Api\RepartoStaffController::class, 'entregarPedido']);
});

// ──────────────────────────────────────────────
// Marketplace Público (Tienda Dux)
// ──────────────────────────────────────────────
Route::prefix('tienda')->group(function () {
    Route::get('/feed', [\App\Http\Controllers\Api\MarketplaceController::class, 'feed']);
    Route::get('/categorias', [\App\Http\Controllers\Api\MarketplaceController::class, 'categorias']);
    Route::get('/anuncios', [\App\Http\Controllers\Api\MarketplaceController::class, 'anuncios']);
    Route::get('/locales', [\App\Http\Controllers\Api\MarketplaceController::class, 'locales']);
    Route::get('/locales/destacados', [\App\Http\Controllers\Api\MarketplaceController::class, 'destacados']);
    Route::get('/locales/recomendados', [\App\Http\Controllers\Api\MarketplaceController::class, 'recomendados']);
    Route::get('/locales/nuevos', [\App\Http\Controllers\Api\MarketplaceController::class, 'nuevos']);
    Route::get('/locales/nuevos-todos', [\App\Http\Controllers\Api\MarketplaceController::class, 'nuevosTodos']);
    Route::get('/locales/{slug}', [\App\Http\Controllers\Api\MarketplaceController::class, 'showLocal']);
    Route::post('/locales/{id}/track-click', [\App\Http\Controllers\Api\MarketplaceController::class, 'trackClick']);
    Route::get('/locales/{slug}/productos', [\App\Http\Controllers\Api\MarketplaceController::class, 'productosLocal']);
    Route::get('/locales/{slug}/servicios', [\App\Http\Controllers\Api\MarketplaceController::class, 'serviciosLocal']);
    Route::get('/productos/tendencias', [\App\Http\Controllers\Api\MarketplaceController::class, 'tendencias']);
    Route::get('/productos/{id}', [\App\Http\Controllers\Api\MarketplaceController::class, 'showProducto']);
    Route::post('/pedido', [\App\Http\Controllers\Api\MarketplaceController::class, 'createPedido']);
    Route::post('/pedidos/track', [\App\Http\Controllers\Api\MarketplaceController::class, 'trackPedidos']);
    Route::get('/cerca', [\App\Http\Controllers\Api\MarketplaceController::class, 'cercaTuyo']);

    // Turnos Públicos
    Route::get('/servicios/{id}/disponibilidad', [\App\Http\Controllers\Api\TurnoController::class, 'disponibilidad']);
    Route::post('/turnos', [\App\Http\Controllers\Api\TurnoController::class, 'store']);
    Route::get('/turnos/status/{token}', [\App\Http\Controllers\Api\TurnoController::class, 'status']);
    Route::patch('/turnos/status/{token}/cancelar', [\App\Http\Controllers\Api\TurnoController::class, 'cancelarPublico']);
});

// ── Notificaciones Web Push (públicas para suscripción de guía y POS) ──
Route::prefix('push')->group(function () {
    Route::get('/public-key',  [\App\Http\Controllers\Api\PushSubscriptionController::class, 'publicKey']);
    Route::post('/subscribe',  [\App\Http\Controllers\Api\PushSubscriptionController::class, 'subscribe']);
    Route::post('/unsubscribe',[\App\Http\Controllers\Api\PushSubscriptionController::class, 'unsubscribe']);
});

// ── Presupuesto / Orden de Trabajo PDF público por token ──
Route::get('/presupuestos/{token}/pdf', [\App\Http\Controllers\Api\FichaClienteController::class, 'presupuestoPdf']);

// Planes públicos (para mostrar en pricing page)
Route::get('/planes', function () {
    return response()->json(\App\Models\Plan::where('estado', true)->orderBy('orden')->get());
});

// Rutas protegidas (requieren token Sanctum)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', [AuthController::class, 'user']);
    Route::put('/user/password', [AuthController::class, 'changePassword']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/push/test', [\App\Http\Controllers\Api\PushSubscriptionController::class, 'sendTest']);
    Route::get('/notificaciones/resumen', [\App\Http\Controllers\Api\PushSubscriptionController::class, 'resumenAlertas']);
    Route::post('/superadmin/locales/{id}/notificar-nuevo', [\App\Http\Controllers\Api\PushSubscriptionController::class, 'notifyNewLocal']);

    // ──────────────────────────────────────────────
    // Agente IA (endpoints para n8n Code Tool)
    // ──────────────────────────────────────────────
    Route::prefix('agente')->group(function () {
        Route::get('/farmacias-turno', [\App\Http\Controllers\Api\AgenteController::class, 'farmaciasTurno']);
        Route::get('/buscar-locales', [\App\Http\Controllers\Api\AgenteController::class, 'buscarLocales']);
        Route::get('/buscar-productos', [\App\Http\Controllers\Api\AgenteController::class, 'buscarProductos']);
        Route::get('/anuncios', [\App\Http\Controllers\Api\AgenteController::class, 'anuncios']);
        Route::get('/categorias', [\App\Http\Controllers\Api\AgenteController::class, 'categorias']);
        Route::get('/local/{slug}', [\App\Http\Controllers\Api\AgenteController::class, 'showLocal']);
    });

    // ──────────────────────────────────────────────
    // Súper Administración Global
    // ──────────────────────────────────────────────
    Route::prefix('superadmin')->group(function () {
        Route::get('/locales', [SuperadminController::class, 'getLocales']);
        Route::post('/locales', [SuperadminController::class, 'storeTenant']);
        Route::post('/locales/public', [SuperadminController::class, 'storePublicLocal']);
        Route::put('/locales/{id}/transfer', [SuperadminController::class, 'transferLocal']);
        Route::delete('/locales/{id}', [SuperadminController::class, 'deleteLocal']);

        Route::post('/locales/{id}/anuncios', [SuperadminController::class, 'storeAnuncio']);
        Route::get('/anuncios', [SuperadminController::class, 'getAnuncios']);
        Route::post('/anuncios', [SuperadminController::class, 'storeGlobalAnuncio']);
        Route::put('/anuncios/{id}', [SuperadminController::class, 'updateAnuncio']);
        Route::post('/anuncios/{id}', [SuperadminController::class, 'updateAnuncio']);
        Route::delete('/anuncios/{id}', [SuperadminController::class, 'deleteAnuncio']);
        
        Route::get('/dashboard', [SuperadminController::class, 'dashboard']);
        Route::put('/locales/{id}', [SuperadminController::class, 'updateLocal']);
        Route::post('/locales/{id}', [SuperadminController::class, 'updateLocal']);
        Route::get('/usuarios', [SuperadminController::class, 'getUsuarios']);
        Route::put('/usuarios/{id}', [SuperadminController::class, 'updateUsuario']);
        Route::get('/categorias', [SuperadminController::class, 'getCategorias']);
        Route::post('/categorias', [SuperadminController::class, 'storeCategoria']);
        Route::put('/categorias/{id}', [SuperadminController::class, 'updateCategoria']);
        Route::delete('/categorias/{id}', [SuperadminController::class, 'deleteCategoria']);
        
        Route::post('/categorias/{id}/subcategorias', [SuperadminController::class, 'storeSubcategoria']);
        Route::delete('/subcategorias/{id}', [SuperadminController::class, 'deleteSubcategoria']);
        
        Route::get('/planes', [SuperadminController::class, 'getPlanes']);
        Route::post('/planes', [SuperadminController::class, 'storePlan']);
        Route::put('/planes/{id}', [SuperadminController::class, 'updatePlan']);
        Route::delete('/planes/{id}', [SuperadminController::class, 'deletePlan']);
    });

    // Local Config (Store Owner)
    Route::prefix('local')->group(function () {
        Route::post('/crear', [LocalConfigController::class, 'crearLocal']);
        Route::get('/perfil', [LocalConfigController::class, 'getPerfil']);
        Route::put('/perfil', [LocalConfigController::class, 'updatePerfil']);
        Route::post('/perfil/logo', [LocalConfigController::class, 'uploadLogo']);
        Route::post('/perfil/portada', [LocalConfigController::class, 'uploadPortada']);
        Route::post('/anuncios', [LocalConfigController::class, 'guardarAnuncio']);
        Route::delete('/anuncios/{id}', [LocalConfigController::class, 'eliminarAnuncio']);
    });

    // ──────────────────────────────────────────────
    // POS Vendedor (requiere plan con POS)
    // ──────────────────────────────────────────────

    // Artículos / Stock — accesible para todos (pero limitado por max_productos)
    Route::get('/products/barcode/{barcode}', [OpenFoodFactsController::class, 'findByBarcode']);
    Route::get('/articulos', [ArticuloController::class, 'index']);
    Route::get('/articulos/{id}', [ArticuloController::class, 'show']);
    Route::post('/articulos', [ArticuloController::class, 'store']);
    Route::put('/articulos/{id}', [ArticuloController::class, 'update']);
    Route::delete('/articulos/{id}', [ArticuloController::class, 'destroy']);
    Route::patch('articulos/{id}/stock', [ArticuloController::class, 'updateStock']);
    Route::patch('articulos/{id}/variantes/{variantId}/stock', [ArticuloController::class, 'updateVariantStock']);
    Route::put('articulos/{id}/grupos-opciones', [\App\Http\Controllers\Api\GrupoOpcionController::class, 'syncArticuloGrupos']);

    // Grupos de Opciones / Sabores / Modificadores (Heladerías, Gastronomía)
    Route::get('/grupos-opciones', [\App\Http\Controllers\Api\GrupoOpcionController::class, 'index']);
    Route::post('/grupos-opciones', [\App\Http\Controllers\Api\GrupoOpcionController::class, 'store']);
    Route::put('/grupos-opciones/{id}', [\App\Http\Controllers\Api\GrupoOpcionController::class, 'update']);
    Route::delete('/grupos-opciones/{id}', [\App\Http\Controllers\Api\GrupoOpcionController::class, 'destroy']);
    Route::patch('/opciones-grupo/{id}/disponible', [\App\Http\Controllers\Api\GrupoOpcionController::class, 'toggleOpcionDisponible']);

    // Categorías
    Route::get('/categorias', [\App\Http\Controllers\Api\CategoriaController::class, 'index']);
    Route::post('/categorias', [\App\Http\Controllers\Api\CategoriaController::class, 'store']);

    // Atributos y Variantes
    Route::get('/atributos', [\App\Http\Controllers\Api\AtributoController::class, 'index']);
    Route::post('/atributos', [\App\Http\Controllers\Api\AtributoController::class, 'store']);
    Route::post('/atributos/{id}/valores', [\App\Http\Controllers\Api\AtributoController::class, 'storeValor']);

    // Resumen operativo del Dashboard POS (accesible para comercios, servicios y mixtos)
    Route::get('/dashboard/resumen', [VentaController::class, 'dashboardResumen']);

    // Ventas (requiere POS)
    Route::middleware('plan.feature:pos')->group(function () {
        Route::get('/ventas/dashboard', [VentaController::class, 'dashboard']);
        Route::get('/ventas', [VentaController::class, 'index']);
        Route::post('/ventas', [VentaController::class, 'store']);
        Route::delete('/ventas/{id}', [VentaController::class, 'destroy']);
    });

    // Pedidos — accesible para todos los planes (recibir pedidos es free)
    Route::get('/pedidos/counts', [PedidoController::class, 'counts']);
    Route::get('/pedidos/hoja-ruta', [PedidoController::class, 'hojaRuta']);
    Route::get('/pedidos', [PedidoController::class, 'index']);
    Route::post('/pedidos', [PedidoController::class, 'store']);
    Route::patch('/pedidos/{id}', [PedidoController::class, 'update']);
    Route::put('/pedidos/{id}/items', [PedidoController::class, 'updateItems']);
    Route::patch('/pedidos/{id}/estado', [PedidoController::class, 'updateEstado']);
    Route::post('/pedidos/{id}/entregar', [PedidoController::class, 'entregar']);
    Route::delete('/pedidos/{id}', [PedidoController::class, 'destroy']);

    // Turnos Admin (Avanzar cola y cancelar)
    Route::get('/turnos/estado-local', [\App\Http\Controllers\Api\TurnoController::class, 'getEstadoLocal']);
    Route::post('/turnos/estado-local', [\App\Http\Controllers\Api\TurnoController::class, 'toggleEstadoLocal']);
    Route::get('/turnos/cola', [\App\Http\Controllers\Api\TurnoController::class, 'adminQueue']);
    Route::post('/turnos/admin', [\App\Http\Controllers\Api\TurnoController::class, 'storeAdmin']);
    Route::patch('/turnos/{id}/llamar', [\App\Http\Controllers\Api\TurnoController::class, 'llamar']);
    Route::patch('/turnos/{id}/confirmar', [\App\Http\Controllers\Api\TurnoController::class, 'confirmar']);
    Route::patch('/turnos/{id}/completar', [\App\Http\Controllers\Api\TurnoController::class, 'completar']);
    Route::patch('/turnos/{id}/cancelar', [\App\Http\Controllers\Api\TurnoController::class, 'cancelar']);
    Route::get('/turnos/bloqueos', [\App\Http\Controllers\Api\TurnoController::class, 'getBloqueos']);
    Route::post('/turnos/bloqueos', [\App\Http\Controllers\Api\TurnoController::class, 'crearBloqueo']);
    Route::delete('/turnos/bloqueos/{id}', [\App\Http\Controllers\Api\TurnoController::class, 'eliminarBloqueo']);

    // Clientes POS (requiere plan con clientes)
    Route::middleware('plan.feature:clientes')->group(function () {
        Route::get('/clientes-pos', [ClienteController::class, 'index']);
        Route::post('/clientes-pos', [ClienteController::class, 'store']);
        Route::put('/clientes-pos/{id}', [ClienteController::class, 'update']);
        Route::delete('/clientes-pos/{id}', [ClienteController::class, 'destroy']);
        Route::post('/clientes-pos/{id}/transacciones', [ClienteController::class, 'createTransaction']);
        Route::post('/clientes-pos/{id}/pago', [ClienteController::class, 'registrarPago']);
        Route::post('/clientes-pos/{id}/saldo-favor', [ClienteController::class, 'cargarSaldoFavor']);
        Route::post('/clientes-pos/{id}/consumir-saldo-favor', [ClienteController::class, 'consumirSaldoFavor']);
        Route::post('/clientes-pos/{id}/pagar-comision', [ClienteController::class, 'pagarComision']);
        Route::get('/clientes-pos/{id}/cortes', [ClienteController::class, 'getCortesEmpleado']);
        Route::post('/clientes-pos/{id}/regenerar-token-staff', [ClienteController::class, 'regenerarTokenStaff']);

        // Fichas e Historial Unificado (Consultorios, Talleres, Veterinarias, Estética)
        Route::get('/clientes-pos/{id}/fichas', [\App\Http\Controllers\Api\FichaClienteController::class, 'index']);
        Route::post('/clientes-pos/{id}/fichas', [\App\Http\Controllers\Api\FichaClienteController::class, 'store']);
        Route::put('/fichas/{id}', [\App\Http\Controllers\Api\FichaClienteController::class, 'update']);
        Route::delete('/fichas/{id}', [\App\Http\Controllers\Api\FichaClienteController::class, 'destroy']);
        Route::post('/fichas/{id}/registros', [\App\Http\Controllers\Api\FichaClienteController::class, 'storeRegistro']);
        Route::patch('/historial-registros/{id}', [\App\Http\Controllers\Api\FichaClienteController::class, 'updateRegistro']);
        Route::delete('/historial-registros/{id}', [\App\Http\Controllers\Api\FichaClienteController::class, 'destroyRegistro']);
    });

    // Caja (requiere plan con caja)
    Route::middleware('plan.feature:caja')->group(function () {
        Route::get('/caja/cierres', [CajaController::class, 'cierres']);
        Route::get('/caja/estado', [CajaController::class, 'estado']);
        Route::post('/caja/abrir', [CajaController::class, 'abrir']);
        Route::post('/caja/cerrar', [CajaController::class, 'cerrar']);
        Route::get('/caja', [CajaController::class, 'index']);
        Route::post('/caja', [CajaController::class, 'store']);
        Route::put('/caja/movimientos/{id}', [CajaController::class, 'updateMovimiento']);
        Route::delete('/caja/movimientos/{id}', [CajaController::class, 'destroyMovimiento']);
        Route::post('/caja/caja-0/ajuste', [CajaController::class, 'ajusteCaja0']); Route::post('/caja/alivio', [CajaController::class, 'alivio']);
    });

    // ──────────────────────────────────────────────
    // Financiera (requiere plan con créditos)
    // ──────────────────────────────────────────────
    Route::middleware('plan.feature:creditos')->group(function () {
        Route::apiResource('planes-credito', PlanCreditoController::class);
        
        Route::get('/creditos/dashboard', [CreditoController::class, 'dashboard']);
        Route::get('/creditos', [CreditoController::class, 'index']);
        Route::post('/creditos', [CreditoController::class, 'store']);
        Route::get('/creditos/{id}', [CreditoController::class, 'show']);
        Route::put('/creditos/{id}', [CreditoController::class, 'update']);
        Route::delete('/creditos/{id}', [CreditoController::class, 'destroy']);
        Route::patch('/creditos/{id}/cancelar', [CreditoController::class, 'cancelar']);
        Route::patch('/creditos/{id}/refinanciar', [CreditoController::class, 'marcarComoRefinanciado']);
        
        Route::get('/cobradores-usuarios', [CreditoController::class, 'getCobradores']);
        Route::post('/creditos/{id}/pagos', [PagoCuotaController::class, 'store']);
    });

    // ──────────────────────────────────────────────
    // Socios / Gym (legacy)
    // ──────────────────────────────────────────────
    Route::get('/socios', [SocioController::class, 'index']);
    Route::post('/socios', [SocioController::class, 'store']);
    Route::get('/socios/{id}', [SocioController::class, 'show']);
    Route::put('/socios/{id}', [SocioController::class, 'update']);
    Route::delete('/socios/{id}', [SocioController::class, 'destroy']);
    Route::post('/socios/{id}/create-user', [SocioController::class, 'createUser']);
    Route::get('/perfil', [SocioController::class, 'getProfile']);
    Route::post('/perfil', [SocioController::class, 'updateProfile']);

    // Servicios (Planes, Clases) y Empleados vinculados
    Route::get('/servicios/empleados', [\App\Http\Controllers\Api\ServicioController::class, 'getEmpleados']);
    Route::post('/servicios/empleados', [\App\Http\Controllers\Api\ServicioController::class, 'storeEmpleado']);
    Route::get('/servicios/recursos', [\App\Http\Controllers\Api\ServicioController::class, 'getRecursos']);
    Route::apiResource('servicios', \App\Http\Controllers\Api\ServicioController::class);

    // Clases (Horarios/Templates)
    Route::get('/clases/instructor-stats', [\App\Http\Controllers\Api\ClaseGymController::class, 'getInstructorStats']);
    Route::apiResource('clases', \App\Http\Controllers\Api\ClaseGymController::class);

    // Reservas y Disponibilidad
    Route::get('/clases-disponibles', [\App\Http\Controllers\Api\ReservaGymController::class, 'getAvailableClasses']);
    Route::get('/asistencias', [\App\Http\Controllers\Api\AsistenciaGymController::class, 'index']);
    Route::post('/asistencias', [\App\Http\Controllers\Api\AsistenciaGymController::class, 'store']);
    Route::apiResource('reservas', \App\Http\Controllers\Api\ReservaGymController::class);

    // Membresías
    Route::apiResource('membresias', \App\Http\Controllers\Api\MembresiaController::class);
    Route::apiResource('pagos-gym', \App\Http\Controllers\Api\PagoGymController::class);

    // Dashboard Gym
    Route::get('/dashboard/stats', [\App\Http\Controllers\Api\DashboardController::class, 'getStats']);

    // Salidas Gym
    Route::apiResource('salidas-gym', \App\Http\Controllers\Api\SalidaGymController::class);
});
