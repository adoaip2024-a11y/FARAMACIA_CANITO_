<x-layouts.app title="Ubicaciones">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="inventario" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('inventario.index') }}">Inventario</a><span aria-hidden="true">/</span><span>Ubicaciones</span></nav>
            <header class="catalog-heading">
                <div><p class="catalog-eyebrow">UBICACIONES FÍSICAS</p><h1>Ubicaciones</h1><p>Organiza los estantes, sus filas y las posiciones donde se guarda cada lote.</p></div>
                <a class="catalog-button" href="{{ route('inventario.ubicaciones.estantes.create') }}">Nuevo estante</a>
            </header>
            @include('inventario.avisos')
            <div class="catalog-notice"><strong>Estante → Fila → Posición</strong><p>Cada lote se registra en una posición. Crea primero el estante, luego sus filas y después las posiciones de cada fila. Las recepciones de compras y el inventario inicial solo ofrecen las posiciones registradas aquí.</p></div>
            <form method="GET" action="{{ route('inventario.ubicaciones.index') }}" class="catalog-panel" role="search">
                <div class="catalog-form-grid">
                    <div class="catalog-field"><label for="buscar">Código, ubicación o descripción</label><input type="search" id="buscar" name="buscar" maxlength="255" value="{{ $filtros['buscar'] ?? '' }}" placeholder="Buscar estante"></div>
                    <div class="catalog-field"><label for="por_pagina">Resultados por página</label><select id="por_pagina" name="por_pagina">@foreach([25, 50, 100] as $cantidad)<option value="{{ $cantidad }}" @selected((int)($filtros['por_pagina'] ?? 25) === $cantidad)>{{ $cantidad }}</option>@endforeach</select></div>
                </div>
                <div class="catalog-form-footer"><a class="catalog-button-secondary" href="{{ route('inventario.ubicaciones.index') }}">Limpiar filtros</a><button class="catalog-button" type="submit">Buscar</button></div>
            </form>
            <section class="catalog-results" aria-labelledby="estantes-heading">
                <div class="catalog-results-heading"><h2 id="estantes-heading">Estantes registrados</h2><span>{{ $estantes->firstItem() ?? 0 }}–{{ $estantes->lastItem() ?? 0 }} de {{ $estantes->total() }}</span></div>
                <div class="catalog-table-scroll" role="region" aria-label="Tabla de estantes" tabindex="0">
                    <table class="catalog-table"><thead><tr><th scope="col">Código</th><th scope="col">Ubicación</th><th scope="col">Descripción</th><th scope="col">Filas</th><th scope="col">Posiciones</th><th scope="col">Acciones</th></tr></thead><tbody>
                        @forelse($estantes as $estante)
                            <tr>
                                <td><strong>{{ $estante->codigo }}</strong></td><td>{{ $estante->ubicacion }}</td><td>{{ \Illuminate\Support\Str::limit($estante->descripcion ?? 'Sin descripción', 180) }}</td>
                                <td>{{ $estante->filas_count }}</td><td>{{ $estante->posiciones_count }}</td>
                                <td><a class="catalog-link" href="{{ route('inventario.ubicaciones.estantes.show', $estante) }}">Ver filas y posiciones</a>
                                    <a class="catalog-link" href="{{ route('inventario.ubicaciones.estantes.edit', $estante) }}">Editar</a>
                                    @if((int) $estante->filas_count > 0)
                                        <span class="catalog-secondary">No se elimina: tiene filas registradas.</span>
                                    @else
                                        <details><summary class="catalog-secondary">Eliminar estante sin filas</summary><p class="catalog-secondary">La eliminación es permanente.</p><form method="POST" action="{{ route('inventario.ubicaciones.estantes.destroy', $estante) }}">@csrf @method('DELETE')<button class="catalog-button-secondary" type="submit" aria-label="Confirmar eliminación del estante {{ $estante->codigo }}">Confirmar eliminación</button></form></details>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6">No hay estantes con estos criterios. Registra un estante para empezar a crear ubicaciones.</td></tr>
                        @endforelse
                    </tbody></table>
                </div>
                <div class="catalog-pagination"><p>Página {{ $estantes->currentPage() }} de {{ $estantes->lastPage() }}</p>{{ $estantes->onEachSide(1)->links() }}</div>
            </section>
        </main>
    </div>
</x-layouts.app>
