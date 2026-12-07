@php
    $hoy = $resumen['hoy'];
    $ventas = $resumen['ventas'];
    $compras = $resumen['compras'];
    $stockBajo = $resumen['stockBajo'];
    $vencimientos = $resumen['vencimientos'];
    $tramos = $vencimientos['tramos'];
    $limite = \App\Services\PanelResumenService::LIMITE_LISTA;
    $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    $meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    $fechaLarga = $dias[$hoy->dayOfWeek].' '.$hoy->day.' de '.$meses[$hoy->month - 1].' de '.$hoy->year;
    $plural = static fn (int $n, string $uno, string $varios): string => $n.' '.($n === 1 ? $uno : $varios);
    $nivelClase = ['vencidos' => 'is-critical', 'hasta30' => 'is-serious', 'hasta60' => 'is-warning', 'hasta90' => 'is-notice'];
    $plazo = static fn (int $d): string => match (true) {
        $d < 0 => 'Vencido hace '.(-$d === 1 ? '1 día' : (-$d).' días'),
        $d === 0 => 'Vence hoy',
        default => 'Vence en '.($d === 1 ? '1 día' : $d.' días'),
    };
    $unidadBase = static fn ($producto): string => $producto?->unidadBase?->nombre ?? 'unidades base';
@endphp
<x-layouts.app title="Panel de administración">
    <div class="dashboard-page catalog-page">
        <x-admin-header />

        <main id="main-content" class="catalog-main panel-main">
            <header class="catalog-heading">
                <div>
                    <p class="catalog-eyebrow">PANEL DE ADMINISTRACIÓN</p>
                    <h1>Bienvenido, {{ $user->empleado->nombre }}</h1>
                    <p>Resumen del {{ $fechaLarga }} en FARMACIA CANITO.</p>
                </div>
                <div class="catalog-heading-actions">
                    <a class="catalog-button-secondary" href="{{ route('compras.create') }}">Nueva compra</a>
                    <a class="catalog-button" href="{{ route('ventas.create') }}">Nueva venta</a>
                </div>
            </header>

            <section class="panel-kpis" aria-label="Indicadores de hoy">
                <a class="panel-kpi is-hero" href="{{ route('ventas.index', ['estado' => 'CONFIRMADA', 'desde' => $hoy->toDateString(), 'hasta' => $hoy->toDateString()]) }}">
                    <span class="panel-kpi-label">Ventas de hoy</span>
                    <strong class="panel-kpi-value"><span class="panel-kpi-unit">Bs</span>{{ \App\Support\Importe::mostrar($ventas['total']) }}</strong>
                    <span class="panel-kpi-caption">{{ $plural($ventas['cantidad'], 'venta confirmada', 'ventas confirmadas') }}</span>
                </a>
                <a class="panel-kpi" href="{{ route('compras.index', ['estado' => 'BORRADOR']) }}">
                    <span class="panel-kpi-label">Compras por recibir</span>
                    <strong class="panel-kpi-value">{{ $compras['total'] }}</strong>
                    @if ($compras['total'] > 0)
                        <span class="panel-status is-notice">Pendientes</span>
                    @else
                        <span class="panel-status is-good">Todo recibido</span>
                    @endif
                </a>
                <a class="panel-kpi" href="#stock-bajo">
                    <span class="panel-kpi-label">Productos con stock bajo</span>
                    <strong class="panel-kpi-value">{{ $stockBajo['total'] }}</strong>
                    @if ($stockBajo['total'] > 0)
                        <span class="panel-status is-serious">Reponer</span>
                    @else
                        <span class="panel-status is-good">Stock suficiente</span>
                    @endif
                </a>
                <a class="panel-kpi" href="{{ route('inventario.index', ['vencimiento' => 'vencidos']) }}">
                    <span class="panel-kpi-label">Lotes vencidos</span>
                    <strong class="panel-kpi-value">{{ $tramos['vencidos'] }}</strong>
                    @if ($tramos['vencidos'] > 0)
                        <span class="panel-status is-critical">Retirar de la venta</span>
                    @else
                        <span class="panel-status is-good">Ninguno</span>
                    @endif
                </a>
                <a class="panel-kpi" href="{{ route('inventario.index', ['vencimiento' => 'proximos']) }}">
                    <span class="panel-kpi-label">Vencen en 30 días</span>
                    <strong class="panel-kpi-value">{{ $tramos['hasta30'] }}</strong>
                    @if ($tramos['hasta30'] > 0)
                        <span class="panel-status is-serious">Revisar</span>
                    @else
                        <span class="panel-status is-good">Ninguno</span>
                    @endif
                </a>
            </section>

            <div class="panel-grid">
                <div class="panel-column">
                    <section class="catalog-results" aria-labelledby="vencimientos-heading">
                        <div class="catalog-results-heading">
                            <h2 id="vencimientos-heading">Vencimientos en los próximos 90 días</h2>
                            <span>{{ $plural($vencimientos['total'], 'lote con existencias', 'lotes con existencias') }}</span>
                        </div>
                        <dl class="panel-tramos">
                            <div class="is-critical"><dt>Vencidos</dt><dd>{{ $tramos['vencidos'] }}</dd></div>
                            <div class="is-serious"><dt>0 a 30 días</dt><dd>{{ $tramos['hasta30'] }}</dd></div>
                            <div class="is-warning"><dt>31 a 60 días</dt><dd>{{ $tramos['hasta60'] }}</dd></div>
                            <div class="is-notice"><dt>61 a 90 días</dt><dd>{{ $tramos['hasta90'] }}</dd></div>
                        </dl>
                        @if ($vencimientos['lista'] === [])
                            <p class="panel-empty">No hay lotes con existencias que venzan en los próximos 90 días.</p>
                        @else
                            <div class="catalog-table-scroll">
                                <table class="catalog-table panel-table">
                                    <thead><tr><th>Producto</th><th>Lote</th><th>Vencimiento</th><th>Disponible</th><th>Ubicación</th></tr></thead>
                                    <tbody>
                                        @foreach ($vencimientos['lista'] as $fila)
                                            @php($lote = $fila['lote'])
                                            <tr>
                                                <td><a class="catalog-product-name" href="{{ route('inventario.lotes.show', ['producto' => $lote->id_producto, 'lote' => $lote]) }}">{{ $lote->producto->nombre }}</a><span class="catalog-secondary">{{ $lote->producto->concentracion }}</span></td>
                                                <td>{{ $lote->codigo_lote }}<span class="catalog-secondary">{{ $lote->estado }}</span></td>
                                                <td><span class="panel-status {{ $nivelClase[$fila['nivel']] }}">{{ $plazo($fila['dias']) }}</span><span class="catalog-secondary">{{ $lote->fecha_vencimiento->format('d/m/Y') }}</span></td>
                                                <td class="panel-number">{{ $lote->cantidad_disponible }}<span class="catalog-secondary">{{ $unidadBase($lote->producto) }}</span></td>
                                                <td>{{ $lote->ubicacion() }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @if ($vencimientos['total'] > $limite)
                                <p class="panel-more">Se muestran los {{ $limite }} lotes que vencen primero. <a class="catalog-detail-link" href="{{ route('inventario.index') }}">Ver inventario</a></p>
                            @endif
                        @endif
                    </section>

                    <section id="stock-bajo" class="catalog-results" aria-labelledby="stock-heading">
                        <div class="catalog-results-heading">
                            <h2 id="stock-heading">Stock bajo el mínimo</h2>
                            <span>{{ $plural($stockBajo['total'], 'producto', 'productos') }}</span>
                        </div>
                        @if ($stockBajo['lista'] === [])
                            <p class="panel-empty">Todos los productos activos alcanzan su stock mínimo.</p>
                        @else
                            <div class="catalog-table-scroll">
                                <table class="catalog-table panel-table">
                                    <thead><tr><th>Producto</th><th>Disponible</th><th>Mínimo</th><th>Faltan</th><th>Consulta</th></tr></thead>
                                    <tbody>
                                        @foreach ($stockBajo['lista'] as $fila)
                                            <tr>
                                                <td><strong>{{ $fila['producto']->nombre }}</strong><span class="catalog-secondary">{{ $fila['producto']->concentracion }}</span></td>
                                                <td class="panel-number">{{ $fila['disponible'] }}<span class="catalog-secondary">{{ $unidadBase($fila['producto']) }}</span></td>
                                                <td class="panel-number">{{ $fila['minimo'] }}</td>
                                                <td class="panel-number"><strong>{{ $fila['faltan'] }}</strong></td>
                                                <td><a class="catalog-detail-link" href="{{ route('inventario.productos.show', $fila['producto']) }}">Ver inventario</a></td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @if ($stockBajo['total'] > $limite)
                                <p class="panel-more">Se muestran los {{ $limite }} productos con menos existencias.</p>
                            @endif
                        @endif
                        <p class="panel-note">Cuenta solo lotes activos y vigentes, en unidades base.</p>
                    </section>
                </div>

                <aside class="panel-column" aria-label="Pendientes y cuenta">
                    <section class="catalog-results" aria-labelledby="compras-heading">
                        <div class="catalog-results-heading">
                            <h2 id="compras-heading">Compras por recibir</h2>
                            <span>{{ $plural($compras['total'], 'borrador', 'borradores') }}</span>
                        </div>
                        @if ($compras['lista']->isEmpty())
                            <p class="panel-empty">No hay compras pendientes de recepción.</p>
                        @else
                            <ul class="panel-list">
                                @foreach ($compras['lista'] as $compra)
                                    <li>
                                        <div>
                                            <a class="catalog-product-name" href="{{ route('compras.show', $compra) }}">{{ $compra->nro_documento }}</a>
                                            <span class="catalog-secondary">{{ $compra->proveedor->nombre }} · {{ $compra->fecha->format('d/m/Y') }}</span>
                                        </div>
                                        <span class="panel-amount">Bs {{ \App\Support\Importe::mostrar($compra->monto_total) }}</span>
                                    </li>
                                @endforeach
                            </ul>
                            @if ($compras['total'] > $compras['lista']->count())
                                <p class="panel-more"><a class="catalog-detail-link" href="{{ route('compras.index', ['estado' => 'BORRADOR']) }}">Ver los {{ $compras['total'] }} borradores</a></p>
                            @endif
                        @endif
                    </section>

                    <section class="catalog-results" aria-labelledby="cobros-heading">
                        <div class="catalog-results-heading">
                            <h2 id="cobros-heading">Cobrado hoy</h2>
                            <span>Por método de pago</span>
                        </div>
                        @if ($ventas['cobros'] === [])
                            <p class="panel-empty">Todavía no hay cobros registrados hoy.</p>
                        @else
                            <ul class="panel-list">
                                @foreach ($ventas['cobros'] as $cobro)
                                    <li>
                                        <div><strong>{{ $cobro['metodo'] }}</strong><span class="catalog-secondary">{{ $plural($cobro['pagos'], 'pago', 'pagos') }}</span></div>
                                        <span class="panel-amount">Bs {{ \App\Support\Importe::mostrar($cobro['monto']) }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </section>

                    <section class="account-card panel-account" aria-labelledby="account-heading">
                        <div class="account-card-heading">
                            <div class="account-avatar" aria-hidden="true">{{ mb_substr($user->empleado->nombre, 0, 1) }}{{ mb_substr($user->empleado->paterno, 0, 1) }}</div>
                            <div class="min-w-0">
                                <h2 id="account-heading">Tu cuenta</h2>
                                <p>{{ $user->empleado->fullName() }}</p>
                            </div>
                            <span class="active-badge"><span aria-hidden="true"></span>Cuenta activa</span>
                        </div>

                        <dl class="account-details">
                            <div>
                                <dt><x-icon name="user" class="size-5" />Usuario</dt>
                                <dd>{{ $user->login }}</dd>
                            </div>
                            <div>
                                <dt><x-icon name="shield" class="size-5" />Rol de acceso</dt>
                                <dd>{{ $user->rol->nombre }}</dd>
                            </div>
                            @if(\Illuminate\Support\Facades\Route::has('cuenta.contrasena.edit'))
                                <div>
                                    <dt><x-icon name="lock" class="size-5" />Contraseña</dt>
                                    <dd><a class="catalog-detail-link" href="{{ route('cuenta.contrasena.edit') }}">Cambiar contraseña</a></dd>
                                </div>
                            @endif
                        </dl>
                        <p class="dashboard-secure-caption"><x-icon name="lock" class="size-4" />Sesión protegida</p>
                    </section>
                </aside>
            </div>
        </main>
    </div>
</x-layouts.app>
