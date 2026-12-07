@php
    $lista = static fn (array $nombres): string => count($nombres) < 2 ? implode('', $nombres) : implode(', ', array_slice($nombres, 0, -1)).' y '.end($nombres);
@endphp
<x-layouts.app title="Métodos de pago">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="ventas" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('ventas.index') }}">Ventas</a><span aria-hidden="true">/</span><span>Métodos de pago</span></nav>
            <header class="catalog-heading">
                <div><p class="catalog-eyebrow">ATENCIÓN Y COBRO</p><h1>Métodos de pago</h1><p>Los métodos activos se ofrecen al confirmar una venta. Cada venta se cobra con uno o se divide entre dos.</p></div>
            </header>
            @include('inventario.avisos')
            <section class="catalog-panel" aria-labelledby="estado-ventas-heading">
                <h2 id="estado-ventas-heading">Estado para vender</h2>
                @if($listo)
                    <p class="catalog-success" role="status">Listo para vender con {{ $lista($activos) }}.</p>
                @elseif($duplicados !== [])
                    <div class="catalog-alert" role="alert"><p>Hay más de un registro para <strong>{{ $lista($duplicados) }}</strong> y las ventas quedan bloqueadas. Elimina el registro que no tiene pagos.</p></div>
                @elseif($metodos->isEmpty())
                    <div class="catalog-alert" role="alert"><p>No hay métodos de pago. Agrega al menos uno, por ejemplo Efectivo, para empezar a vender.</p></div>
                @else
                    <div class="catalog-alert" role="alert"><p>Todos los métodos están desactivados: no se puede cobrar ninguna venta. Activa al menos uno.</p></div>
                @endif
            </section>
            <form method="POST" action="{{ route('ventas.metodos-pago.store') }}" class="catalog-panel" aria-labelledby="agregar-heading">@csrf
                <h2 id="agregar-heading">Agregar método de pago</h2>
                <div class="catalog-form-grid">
                    <div class="catalog-field"><label for="nombre">Nombre del método *</label><input id="nombre" name="nombre" maxlength="255" required list="sugerencias-metodo" value="{{ is_string(old('nombre')) ? old('nombre') : '' }}" placeholder="Por ejemplo, Tarjeta" aria-describedby="nombre-ayuda">
                        <datalist id="sugerencias-metodo">@foreach(['Efectivo', 'QR', 'Tarjeta', 'Transferencia'] as $sugerencia)<option value="{{ $sugerencia }}"></option>@endforeach</datalist>
                        <p id="nombre-ayuda" class="catalog-form-help">Se agrega activo y aparece en Nueva venta. El nombre no se puede cambiar después, porque identifica los pagos registrados.</p></div>
                </div>
                <div class="catalog-form-footer"><span></span><button class="catalog-button" type="submit">Agregar método</button></div>
            </form>
            <section class="catalog-results" aria-labelledby="metodos-heading">
                <div class="catalog-results-heading"><h2 id="metodos-heading">Métodos registrados</h2><span>{{ $metodos->count() }}</span></div>
                <div class="catalog-table-scroll" role="region" aria-label="Tabla de métodos de pago" tabindex="0">
                    <table class="catalog-table"><thead><tr><th scope="col">Método</th><th scope="col">Uso en ventas</th><th scope="col">Estado</th><th scope="col">Pagos registrados</th><th scope="col">Acciones</th></tr></thead><tbody>
                        @forelse($metodos as $metodo)
                            @php
                                $etiqueta = $etiquetas[(string) $metodo->getKey()];
                                $activo = $metodo->estado === \App\Models\TipoPago::ACTIVE_STATUS;
                                $duplicado = in_array($codigos[(string) $metodo->getKey()], $codigosDuplicados, true);
                            @endphp
                            <tr>
                                <td><strong>{{ $etiqueta }}</strong></td>
                                <td>@if($duplicado)Duplicado: bloquea las ventas.@elseif($activo)Se ofrece en Nueva venta.@else No se ofrece mientras esté inactivo.@endif</td>
                                <td><span @class(['catalog-status', 'is-active' => $activo, 'is-inactive' => ! $activo])>{{ $activo ? 'Activo' : 'Inactivo' }}</span></td>
                                <td>{{ $metodo->pagos_count }}</td>
                                <td>
                                    <form method="POST" action="{{ route('ventas.metodos-pago.update', $metodo) }}">@csrf @method('PATCH')<input type="hidden" name="estado" value="{{ $activo ? 'INACTIVO' : 'ACTIVO' }}"><button class="catalog-button-secondary" type="submit" aria-label="{{ $activo ? 'Desactivar' : 'Activar' }} {{ $etiqueta }}">{{ $activo ? 'Desactivar' : 'Activar' }}</button></form>
                                    @if($metodo->pagos_count === 0)
                                        <details><summary class="catalog-secondary">Eliminar</summary><p class="catalog-secondary">La eliminación es permanente.</p><form method="POST" action="{{ route('ventas.metodos-pago.destroy', $metodo) }}">@csrf @method('DELETE')<button class="catalog-button-secondary" type="submit" aria-label="Confirmar eliminación de {{ $etiqueta }}">Confirmar eliminación</button></form></details>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5">No hay métodos de pago registrados.</td></tr>
                        @endforelse
                    </tbody></table>
                </div>
                <div class="catalog-pagination"><p>Un método con pagos registrados no se elimina: se conserva para el historial de ventas. Puedes desactivarlo.</p></div>
            </section>
        </main>
    </div>
</x-layouts.app>
