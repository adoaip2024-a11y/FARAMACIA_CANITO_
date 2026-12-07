@php
    $etiquetas = \App\Services\TipoPagoAdministracionService::ETIQUETAS;
    $nombres = static fn (array $codigos): string => implode(' y ', array_map(static fn (string $codigo): string => $etiquetas[$codigo], $codigos));
@endphp
<x-layouts.app title="Métodos de pago">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="ventas" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('ventas.index') }}">Ventas</a><span aria-hidden="true">/</span><span>Métodos de pago</span></nav>
            <header class="catalog-heading">
                <div><p class="catalog-eyebrow">ATENCIÓN Y COBRO</p><h1>Métodos de pago</h1><p>Las ventas se cobran en Efectivo, QR o mixto. Aquí decides cuáles se ofrecen al confirmar una venta.</p></div>
            </header>
            @include('inventario.avisos')
            <section class="catalog-panel" aria-labelledby="estado-ventas-heading">
                <h2 id="estado-ventas-heading">Estado para vender</h2>
                @if($listo)
                    <p class="catalog-success" role="status">@if(count($activos) === 2)Listo para vender: Efectivo y QR están activos.@else Listo para vender: las ventas se cobran solo con {{ $nombres($activos) }}.@endif</p>
                @endif
                @if($faltantes !== [])
                    <div class="catalog-alert" role="alert"><p>Falta configurar <strong>{{ $nombres($faltantes) }}</strong>. Las ventas no se pueden confirmar hasta {{ count($faltantes) === 1 ? 'crearlo' : 'crearlos' }}.</p>
                        <div class="catalog-heading-actions">@foreach($faltantes as $codigo)<form method="POST" action="{{ route('ventas.metodos-pago.store') }}">@csrf<input type="hidden" name="medio" value="{{ $codigo }}"><button class="catalog-button" type="submit">Crear {{ $etiquetas[$codigo] }}</button></form>@endforeach</div>
                    </div>
                @endif
                @if($duplicados !== [])
                    <div class="catalog-alert" role="alert"><p>Hay más de un registro para <strong>{{ $nombres($duplicados) }}</strong> y las ventas quedan bloqueadas. Elimina el registro que no tiene pagos.</p></div>
                @endif
                @if($faltantes === [] && $duplicados === [] && $activos === [])
                    <div class="catalog-alert" role="alert"><p>Efectivo y QR están desactivados: no se puede cobrar ninguna venta. Activa al menos uno.</p></div>
                @endif
            </section>
            <section class="catalog-results" aria-labelledby="metodos-heading">
                <div class="catalog-results-heading"><h2 id="metodos-heading">Métodos registrados</h2><span>{{ $metodos->count() }}</span></div>
                <div class="catalog-table-scroll" role="region" aria-label="Tabla de métodos de pago" tabindex="0">
                    <table class="catalog-table"><thead><tr><th scope="col">Método</th><th scope="col">Uso en ventas</th><th scope="col">Estado</th><th scope="col">Pagos registrados</th><th scope="col">Acciones</th></tr></thead><tbody>
                        @forelse($metodos as $metodo)
                            @php
                                $codigo = $codigos[(string) $metodo->getKey()] ?? null;
                                $activo = $metodo->estado === \App\Models\TipoPago::ACTIVE_STATUS;
                                $eliminable = $metodo->pagos_count === 0 && ($codigo === null || in_array($codigo, $duplicados, true));
                            @endphp
                            <tr>
                                <td><strong>{{ $metodo->nombre }}</strong></td>
                                <td>@if($codigo === null)No se usa: la venta solo acepta Efectivo y QR.@elseif(in_array($codigo, $duplicados, true))Duplicado: bloquea las ventas.@elseif($activo)Se ofrece en Nueva venta.@else No se ofrece mientras esté inactivo.@endif</td>
                                <td><span @class(['catalog-status', 'is-active' => $activo, 'is-inactive' => ! $activo])>{{ $activo ? 'Activo' : 'Inactivo' }}</span></td>
                                <td>{{ $metodo->pagos_count }}</td>
                                <td>
                                    <form method="POST" action="{{ route('ventas.metodos-pago.update', $metodo) }}">@csrf @method('PATCH')<input type="hidden" name="estado" value="{{ $activo ? 'INACTIVO' : 'ACTIVO' }}"><button class="catalog-button-secondary" type="submit" aria-label="{{ $activo ? 'Desactivar' : 'Activar' }} {{ $metodo->nombre }}">{{ $activo ? 'Desactivar' : 'Activar' }}</button></form>
                                    @if($eliminable)
                                        <details><summary class="catalog-secondary">Eliminar</summary><p class="catalog-secondary">La eliminación es permanente.</p><form method="POST" action="{{ route('ventas.metodos-pago.destroy', $metodo) }}">@csrf @method('DELETE')<button class="catalog-button-secondary" type="submit" aria-label="Confirmar eliminación de {{ $metodo->nombre }}">Confirmar eliminación</button></form></details>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5">No hay métodos de pago registrados. Crea Efectivo y QR para empezar a vender.</td></tr>
                        @endforelse
                    </tbody></table>
                </div>
                <div class="catalog-pagination"><p>Un método con pagos registrados no se elimina: se conserva para el historial de ventas. Puedes desactivarlo.</p></div>
            </section>
        </main>
    </div>
</x-layouts.app>
