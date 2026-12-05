<x-layouts.app title="Categorías">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="catalogo" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('catalogo.productos.index') }}">Catálogo</a><span aria-hidden="true">/</span><span>Categorías</span></nav>
            <header class="catalog-heading">
                <div><p class="catalog-eyebrow">ADMINISTRACIÓN DEL CATÁLOGO</p><h1>Categorías</h1><p>Organiza los productos y administra la disponibilidad de sus categorías.</p></div>
                <div class="catalog-heading-actions"><a class="catalog-button-secondary" href="{{ route('catalogo.productos.index') }}">Productos</a><a class="catalog-button" href="{{ route('catalogo.categorias.admin.create') }}">Nueva categoría</a></div>
            </header>
            @include('inventario.avisos')
            <form method="GET" action="{{ route('catalogo.categorias.admin.index') }}" class="catalog-panel" role="search">
                <div class="catalog-form-grid">
                    <div class="catalog-field"><label for="buscar">Nombre o descripción</label><input type="search" id="buscar" name="buscar" maxlength="255" value="{{ $filtros['buscar'] ?? '' }}" placeholder="Buscar categoría"></div>
                    <div class="catalog-field"><label for="estado">Estado</label><select id="estado" name="estado"><option value="">Todos los estados</option><option value="ACTIVO" @selected(($filtros['estado'] ?? '') === 'ACTIVO')>Activo</option><option value="INACTIVO" @selected(($filtros['estado'] ?? '') === 'INACTIVO')>Inactivo</option></select></div>
                    <div class="catalog-field"><label for="por_pagina">Resultados por página</label><select id="por_pagina" name="por_pagina">@foreach([25, 50, 100] as $cantidad)<option value="{{ $cantidad }}" @selected((int)($filtros['por_pagina'] ?? 25) === $cantidad)>{{ $cantidad }}</option>@endforeach</select></div>
                </div>
                <div class="catalog-form-footer"><a class="catalog-button-secondary" href="{{ route('catalogo.categorias.admin.index') }}">Limpiar filtros</a><button class="catalog-button" type="submit">Buscar</button></div>
            </form>
            <section class="catalog-results" aria-labelledby="categories-heading">
                <div class="catalog-results-heading"><h2 id="categories-heading">Categorías registradas</h2><span>{{ $categorias->firstItem() ?? 0 }}–{{ $categorias->lastItem() ?? 0 }} de {{ $categorias->total() }}</span></div>
                <div class="catalog-table-scroll" role="region" aria-label="Tabla de categorías" tabindex="0">
                    <table class="catalog-table"><thead><tr><th scope="col">Nombre</th><th scope="col">Descripción</th><th scope="col">Productos</th><th scope="col">Estado</th><th scope="col">Acciones</th></tr></thead><tbody>
                        @forelse($categorias as $categoria)
                            <tr>
                                <td><strong>{{ $categoria->nombre }}</strong></td><td>{{ \Illuminate\Support\Str::limit($categoria->descripcion ?? 'Sin descripción', 180) }}</td>
                                <td><a class="catalog-link" href="{{ route('catalogo.productos.index', ['id_categoria' => $categoria->getKey()]) }}">{{ $categoria->productos_count }} productos</a></td>
                                <td><span @class(['catalog-status', 'is-active' => $categoria->estado === 'ACTIVO', 'is-inactive' => $categoria->estado === 'INACTIVO'])>{{ $categoria->estado === 'ACTIVO' ? 'Activo' : 'Inactivo' }}</span></td>
                                <td><a class="catalog-link" href="{{ route('catalogo.categorias.admin.edit', $categoria) }}">Editar / cambiar estado</a>
                                    @if($categoria->productos_count > 0)
                                        <span class="catalog-secondary">No se elimina: tiene productos asociados.</span>
                                    @else
                                        <details><summary class="catalog-secondary">Eliminar categoría sin productos</summary><p class="catalog-secondary">La eliminación es permanente. También puedes conservarla como inactiva.</p><form method="POST" action="{{ route('catalogo.categorias.admin.destroy', $categoria) }}">@csrf @method('DELETE')<button class="catalog-button-secondary" type="submit" aria-label="Confirmar eliminación de {{ $categoria->nombre }} sin productos">Confirmar eliminación</button></form></details>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5">No hay categorías con estos criterios. Puedes registrar una nueva categoría.</td></tr>
                        @endforelse
                    </tbody></table>
                </div>
                <div class="catalog-pagination"><p>Página {{ $categorias->currentPage() }} de {{ $categorias->lastPage() }}</p>{{ $categorias->onEachSide(1)->links() }}</div>
            </section>
        </main>
    </div>
</x-layouts.app>
