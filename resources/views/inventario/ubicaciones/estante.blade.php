<x-layouts.app :title="'Estante '.$estante->codigo">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="inventario" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('inventario.index') }}">Inventario</a><span aria-hidden="true">/</span><a href="{{ route('inventario.ubicaciones.index') }}">Ubicaciones</a><span aria-hidden="true">/</span><span>Estante {{ $estante->codigo }}</span></nav>
            <header class="catalog-heading">
                <div><p class="catalog-eyebrow">ESTANTE</p><h1>Estante {{ $estante->codigo }}</h1><p>{{ $estante->ubicacion }}</p></div>
                <div class="catalog-heading-actions"><a class="catalog-button-secondary" href="{{ route('inventario.ubicaciones.estantes.edit', $estante) }}">Editar estante</a><a class="catalog-button" href="{{ route('inventario.ubicaciones.filas.create', $estante) }}">Agregar fila</a></div>
            </header>
            @include('inventario.avisos')
            <section class="catalog-panel"><dl class="catalog-info-grid">
                <div><dt>Ubicación</dt><dd>{{ $estante->ubicacion }}</dd></div>
                <div><dt>Descripción</dt><dd>{{ $estante->descripcion ?? 'Sin descripción' }}</dd></div>
                <div><dt>Filas</dt><dd>{{ $estante->filas_count }}</dd></div>
                <div><dt>Posiciones</dt><dd>{{ $estante->posiciones_count }}</dd></div>
            </dl></section>
            @forelse($estante->filas as $fila)
                <section class="catalog-results" id="fila-{{ $fila->getKey() }}" aria-labelledby="fila-{{ $fila->getKey() }}-heading">
                    <div class="catalog-results-heading">
                        <div><h2 id="fila-{{ $fila->getKey() }}-heading">Fila {{ $fila->codigo }}</h2><span class="catalog-secondary">{{ $fila->descripcion ? $fila->descripcion.' · ' : '' }}{{ $fila->posiciones_count }} {{ (int) $fila->posiciones_count === 1 ? 'posición' : 'posiciones' }}</span></div>
                        <div class="catalog-heading-actions">
                            @if((int) $fila->posiciones_count === 0)
                                <details><summary class="catalog-secondary">Eliminar fila sin posiciones</summary><form method="POST" action="{{ route('inventario.ubicaciones.filas.destroy', ['estante' => $estante, 'fila' => $fila]) }}">@csrf @method('DELETE')<button class="catalog-button-secondary" type="submit" aria-label="Confirmar eliminación de la fila {{ $fila->codigo }}">Confirmar eliminación</button></form></details>
                            @endif
                            <a class="catalog-button-secondary" href="{{ route('inventario.ubicaciones.filas.edit', ['estante' => $estante, 'fila' => $fila]) }}">Editar fila</a>
                            <a class="catalog-button" href="{{ route('inventario.ubicaciones.posiciones.create', ['estante' => $estante, 'fila' => $fila]) }}">Agregar posición</a>
                        </div>
                    </div>
                    @if($fila->posiciones->isEmpty())
                        <p class="catalog-empty">Esta fila aún no tiene posiciones.</p>
                    @else
                        <div class="catalog-table-scroll" role="region" aria-label="Posiciones de la fila {{ $fila->codigo }}" tabindex="0">
                            <table class="catalog-table"><thead><tr><th scope="col">Posición</th><th scope="col">Descripción</th><th scope="col">Lotes en existencia</th><th scope="col">Acciones</th></tr></thead><tbody>
                                @foreach($fila->posiciones as $posicion)
                                    <tr>
                                        <td><strong>{{ $posicion->codigo }}</strong></td><td>{{ $posicion->descripcion ?? 'Sin descripción' }}</td>
                                        <td>@forelse($posicion->lotes as $lote)<a class="catalog-location-lot" href="{{ route('inventario.lotes.show', ['producto' => $lote->id_producto, 'lote' => $lote]) }}"><strong>{{ $lote->producto?->nombre }}</strong> {{ $lote->producto?->concentracion }} · Lote {{ $lote->codigo_lote }}{{ $lote->fecha_vencimiento ? ' · vence '.$lote->fecha_vencimiento->format('d/m/Y') : '' }}</a>@empty<span class="catalog-secondary">{{ (int) $posicion->lotes_count > 0 ? 'Solo lotes agotados' : 'Vacía' }}</span>@endforelse</td>
                                        <td><a class="catalog-link" href="{{ route('inventario.ubicaciones.posiciones.edit', ['estante' => $estante, 'fila' => $fila, 'posicion' => $posicion]) }}">Editar</a>
                                            @if((int) $posicion->lotes_count > 0)
                                                <span class="catalog-secondary">No se elimina: tiene lotes registrados.</span>
                                            @else
                                                <details><summary class="catalog-secondary">Eliminar posición sin lotes</summary><form method="POST" action="{{ route('inventario.ubicaciones.posiciones.destroy', ['estante' => $estante, 'fila' => $fila, 'posicion' => $posicion]) }}">@csrf @method('DELETE')<button class="catalog-button-secondary" type="submit" aria-label="Confirmar eliminación de la posición {{ $posicion->codigo }}">Confirmar eliminación</button></form></details>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody></table>
                        </div>
                    @endif
                </section>
            @empty
                <p class="catalog-empty">Este estante aún no tiene filas. Agrega la primera fila para poder registrar sus posiciones.</p>
            @endforelse
            @if((int) $estante->filas_count === 0)
                <section class="catalog-panel"><details><summary class="catalog-secondary">Eliminar estante sin filas</summary><p class="catalog-secondary">La eliminación es permanente.</p><form method="POST" action="{{ route('inventario.ubicaciones.estantes.destroy', $estante) }}">@csrf @method('DELETE')<button class="catalog-button-secondary" type="submit" aria-label="Confirmar eliminación del estante {{ $estante->codigo }}">Confirmar eliminación</button></form></details></section>
            @endif
        </main>
    </div>
</x-layouts.app>
