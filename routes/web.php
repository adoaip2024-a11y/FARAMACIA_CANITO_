<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\CatalogoAuxiliarController;
use App\Http\Controllers\CatalogoFarmaceuticoController;
use App\Http\Controllers\CategoriaController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\CompraController;
use App\Http\Controllers\CuentaController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EstanteController;
use App\Http\Controllers\FilaController;
use App\Http\Controllers\InventarioController;
use App\Http\Controllers\PersonalController;
use App\Http\Controllers\PosicionController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\ProveedorController;
use App\Http\Controllers\TipoPagoController;
use App\Http\Controllers\UnidadComercialController;
use App\Http\Controllers\VentaController;
use App\Support\CatalogoFarmaceutico;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', fn (Request $request) => to_route(
    $request->user() ? 'dashboard' : 'login',
))->name('home');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::get('/dashboard', DashboardController::class)
        ->middleware(['active.account', 'administrator'])
        ->name('dashboard');

    Route::prefix('cuenta')->name('cuenta.')->middleware('active.account')->controller(CuentaController::class)->group(function (): void {
        Route::get('/contrasena', 'editarContrasena')->name('contrasena.edit');
        Route::patch('/contrasena', 'actualizarContrasena')->name('contrasena.update');
    });

    Route::prefix('personal')->name('personal.')->middleware(['active.account', 'administrator'])
        ->controller(PersonalController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('/nuevo', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::post('/cargos', 'registrarCargo')->name('cargos.store');
            Route::get('/{empleado}', 'show')->whereNumber('empleado')->name('show');
            Route::get('/{empleado}/editar', 'edit')->whereNumber('empleado')->name('edit');
            Route::patch('/{empleado}', 'update')->whereNumber('empleado')->name('update');
            Route::post('/{empleado}/cuenta', 'crearCuenta')->whereNumber('empleado')->name('cuenta.store');
            Route::patch('/{empleado}/cuenta', 'cambiarCuenta')->whereNumber('empleado')->name('cuenta.update');
            Route::patch('/{empleado}/cuenta/contrasena', 'restablecerContrasena')->whereNumber('empleado')->name('cuenta.contrasena');
        });

    Route::prefix('ventas')->name('ventas.')->middleware(['active.account', 'administrator'])->group(function (): void {
        Route::get('/', [VentaController::class, 'index'])->name('index');
        Route::get('/nueva', [VentaController::class, 'create'])->name('create');
        Route::get('/presentaciones', [VentaController::class, 'presentaciones'])->name('presentaciones');
        Route::get('/clientes', [VentaController::class, 'clientes'])->name('clientes');
        Route::post('/', [VentaController::class, 'store'])->name('store');
        Route::get('/{venta}', [VentaController::class, 'show'])->whereNumber('venta')->name('show');
        Route::get('/{venta}/comprobante', [VentaController::class, 'comprobante'])->whereNumber('venta')->name('comprobante');
    });

    Route::prefix('ventas/clientes/administrar')->name('ventas.clientes.admin.')->middleware(['active.account', 'administrator'])
        ->controller(ClienteController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('/nuevo', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('/{cliente}', 'show')->whereNumber('cliente')->name('show');
            Route::get('/{cliente}/editar', 'edit')->whereNumber('cliente')->name('edit');
            Route::patch('/{cliente}', 'update')->whereNumber('cliente')->name('update');
            Route::delete('/{cliente}', 'destroy')->whereNumber('cliente')->name('destroy');
        });

    Route::prefix('ventas/metodos-pago')->name('ventas.metodos-pago.')->middleware(['active.account', 'administrator'])
        ->controller(TipoPagoController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::patch('/{metodo}', 'update')->whereNumber('metodo')->name('update');
            Route::delete('/{metodo}', 'destroy')->whereNumber('metodo')->name('destroy');
        });

    Route::prefix('compras')->name('compras.')->middleware(['active.account', 'administrator'])->group(function (): void {
        Route::get('/', [CompraController::class, 'index'])->name('index');
        Route::get('/nueva', [CompraController::class, 'create'])->name('create');
        Route::post('/', [CompraController::class, 'store'])->name('store');
        Route::get('/presentaciones', [CompraController::class, 'presentaciones'])->name('presentaciones');
        Route::get('/proveedores', [ProveedorController::class, 'index'])->name('proveedores.index');
        Route::get('/proveedores/nuevo', [ProveedorController::class, 'create'])->name('proveedores.create');
        Route::post('/proveedores', [ProveedorController::class, 'store'])->name('proveedores.store');
        Route::get('/proveedores/{proveedor}', [ProveedorController::class, 'show'])->whereNumber('proveedor')->name('proveedores.show');
        Route::get('/proveedores/{proveedor}/editar', [ProveedorController::class, 'edit'])->whereNumber('proveedor')->name('proveedores.edit');
        Route::patch('/proveedores/{proveedor}', [ProveedorController::class, 'update'])->whereNumber('proveedor')->name('proveedores.update');
        Route::get('/{compra}', [CompraController::class, 'show'])->whereNumber('compra')->name('show');
        Route::get('/{compra}/editar', [CompraController::class, 'edit'])->whereNumber('compra')->name('edit');
        Route::patch('/{compra}', [CompraController::class, 'update'])->whereNumber('compra')->name('update');
        Route::delete('/{compra}', [CompraController::class, 'destroy'])->whereNumber('compra')->name('destroy');
        Route::get('/{compra}/recepcion', [CompraController::class, 'recibir'])->whereNumber('compra')->name('recepcion');
        Route::post('/{compra}/recepcion', [CompraController::class, 'confirmar'])->whereNumber('compra')->name('recepcion.store');
    });

    Route::prefix('inventario')->name('inventario.')->middleware(['active.account', 'administrator'])->group(function (): void {
        Route::get('/', [InventarioController::class, 'index'])->name('index');
        Route::get('/movimientos', [InventarioController::class, 'movimientos'])->name('movimientos.index');
        Route::get('/movimientos/{movimiento}', [InventarioController::class, 'movimiento'])->whereNumber('movimiento')->name('movimientos.show');
        Route::get('/productos/{producto}', [InventarioController::class, 'producto'])->whereNumber('producto')->name('productos.show');
        Route::get('/productos/{producto}/lotes/nuevo', [InventarioController::class, 'create'])->whereNumber('producto')->name('lotes.create');
        Route::post('/productos/{producto}/lotes', [InventarioController::class, 'store'])->whereNumber('producto')->name('lotes.store');
        Route::get('/productos/{producto}/lotes/{lote}', [InventarioController::class, 'lote'])->whereNumber(['producto', 'lote'])->name('lotes.show');
        Route::post('/productos/{producto}/lotes/{lote}/bloqueo', [InventarioController::class, 'bloquear'])->whereNumber(['producto', 'lote'])->name('lotes.bloquear');
        Route::post('/productos/{producto}/lotes/{lote}/desbloqueo', [InventarioController::class, 'desbloquear'])->whereNumber(['producto', 'lote'])->name('lotes.desbloquear');
        Route::post('/productos/{producto}/matriz', [InventarioController::class, 'matriz'])->whereNumber('producto')->name('matriz.store');
        Route::post('/productos/{producto}/ajustes', [InventarioController::class, 'ajuste'])->whereNumber('producto')->name('ajustes.store');
        Route::post('/productos/{producto}/salidas-fifo', [InventarioController::class, 'salida'])->whereNumber('producto')->name('salidas.store');
        Route::post('/productos/{producto}/aperturas', [InventarioController::class, 'apertura'])->whereNumber('producto')->name('aperturas.store');
    });

    Route::prefix('inventario/ubicaciones')->name('inventario.ubicaciones.')->middleware(['active.account', 'administrator'])->group(function (): void {
        Route::get('/', [EstanteController::class, 'index'])->name('index');
        Route::get('/estantes/nuevo', [EstanteController::class, 'create'])->name('estantes.create');
        Route::post('/estantes', [EstanteController::class, 'store'])->name('estantes.store');
        Route::get('/estantes/{estante}', [EstanteController::class, 'show'])->whereNumber('estante')->name('estantes.show');
        Route::get('/estantes/{estante}/editar', [EstanteController::class, 'edit'])->whereNumber('estante')->name('estantes.edit');
        Route::patch('/estantes/{estante}', [EstanteController::class, 'update'])->whereNumber('estante')->name('estantes.update');
        Route::delete('/estantes/{estante}', [EstanteController::class, 'destroy'])->whereNumber('estante')->name('estantes.destroy');
        Route::get('/estantes/{estante}/filas/nueva', [FilaController::class, 'create'])->whereNumber('estante')->name('filas.create');
        Route::post('/estantes/{estante}/filas', [FilaController::class, 'store'])->whereNumber('estante')->name('filas.store');
        Route::get('/estantes/{estante}/filas/{fila}/editar', [FilaController::class, 'edit'])->whereNumber(['estante', 'fila'])->name('filas.edit');
        Route::patch('/estantes/{estante}/filas/{fila}', [FilaController::class, 'update'])->whereNumber(['estante', 'fila'])->name('filas.update');
        Route::delete('/estantes/{estante}/filas/{fila}', [FilaController::class, 'destroy'])->whereNumber(['estante', 'fila'])->name('filas.destroy');
        Route::get('/estantes/{estante}/filas/{fila}/posiciones/nueva', [PosicionController::class, 'create'])->whereNumber(['estante', 'fila'])->name('posiciones.create');
        Route::post('/estantes/{estante}/filas/{fila}/posiciones', [PosicionController::class, 'store'])->whereNumber(['estante', 'fila'])->name('posiciones.store');
        Route::get('/estantes/{estante}/filas/{fila}/posiciones/{posicion}/editar', [PosicionController::class, 'edit'])->whereNumber(['estante', 'fila', 'posicion'])->name('posiciones.edit');
        Route::patch('/estantes/{estante}/filas/{fila}/posiciones/{posicion}', [PosicionController::class, 'update'])->whereNumber(['estante', 'fila', 'posicion'])->name('posiciones.update');
        Route::delete('/estantes/{estante}/filas/{fila}/posiciones/{posicion}', [PosicionController::class, 'destroy'])->whereNumber(['estante', 'fila', 'posicion'])->name('posiciones.destroy');
    });

    Route::prefix('catalogo/categorias/administrar')->name('catalogo.categorias.admin.')
        ->middleware(['active.account', 'administrator'])
        ->controller(CategoriaController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('/nueva', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('/{categoria}/editar', 'edit')->whereNumber('categoria')->name('edit');
            Route::patch('/{categoria}', 'update')->whereNumber('categoria')->name('update');
            Route::delete('/{categoria}', 'destroy')->whereNumber('categoria')->name('destroy');
        });

    Route::prefix('catalogo/{catalogo}/administrar')->name('catalogo.auxiliares.admin.')
        ->where(['catalogo' => implode('|', array_column(CatalogoFarmaceutico::cases(), 'value'))])
        ->middleware(['active.account', 'administrator'])
        ->controller(CatalogoFarmaceuticoController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('/nueva', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('/{registro}/editar', 'edit')->whereNumber('registro')->name('edit');
            Route::patch('/{registro}', 'update')->whereNumber('registro')->name('update');
        });

    Route::prefix('catalogo')->name('catalogo.')
        ->middleware(['active.account', 'administrator'])
        ->controller(CatalogoAuxiliarController::class)
        ->group(function (): void {
            Route::get('/categorias', 'categorias')->name('categorias.index');
            Route::get('/formas-farmaceuticas', 'formasFarmaceuticas')->name('formas-farmaceuticas.index');
            Route::get('/unidades-medida', 'medidas')->name('unidades-medida.index');
            Route::get('/productos/{producto}/catalogos', 'delProducto')
                ->whereNumber('producto')->name('productos.catalogos');
            Route::get('/productos', [ProductoController::class, 'index'])->name('productos.index');
            Route::get('/productos/nuevo', [ProductoController::class, 'create'])->name('productos.create');
            Route::post('/productos', [ProductoController::class, 'store'])->name('productos.store');
            Route::get('/productos/{producto}/editar', [ProductoController::class, 'edit'])
                ->whereNumber('producto')->name('productos.edit');
            Route::patch('/productos/{producto}', [ProductoController::class, 'update'])
                ->whereNumber('producto')->name('productos.update');
            Route::get('/productos/{producto}', [ProductoController::class, 'show'])
                ->whereNumber('producto')->name('productos.show');
            Route::get('/productos/{producto}/presentaciones/nueva', [UnidadComercialController::class, 'create'])
                ->whereNumber('producto')->name('unidades.create');
            Route::post('/productos/{producto}/presentaciones', [UnidadComercialController::class, 'store'])
                ->whereNumber('producto')->name('unidades.store');
            Route::get('/productos/{producto}/presentaciones/{unidad}/editar', [UnidadComercialController::class, 'edit'])
                ->whereNumber(['producto', 'unidad'])->name('unidades.edit');
            Route::patch('/productos/{producto}/presentaciones/{unidad}', [UnidadComercialController::class, 'update'])
                ->whereNumber(['producto', 'unidad'])->name('unidades.update');
        });
});
