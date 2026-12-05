<x-layouts.app title="Catálogo de productos">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="catalogo" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('dashboard') }}">Panel</a><span aria-hidden="true">/</span><span>Catálogo</span></nav>
            <header class="catalog-heading">
                <div>
                    <p class="catalog-eyebrow">CATÁLOGO DE LA FARMACIA</p>
                    <h1>Productos</h1>
                    <p>Encuentra medicamentos y consulta sus presentaciones comerciales.</p>
                </div>
                <div class="catalog-heading-actions"><div class="catalog-total"><strong>{{ $productos->total() }}</strong><span>{{ $productos->total() === 1 ? 'producto encontrado' : 'productos encontrados' }}</span></div>@if(\Illuminate\Support\Facades\Route::has('catalogo.categorias.admin.index'))<a class="catalog-button-secondary" href="{{ route('catalogo.categorias.admin.index') }}">Categorías</a>@endif<a class="catalog-button" href="{{ route('catalogo.productos.create') }}">Nuevo producto</a></div>
            </header>

            @if($errors->any())
                <div class="catalog-alert" role="alert"><strong>Revisa los filtros.</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
            @endif

            <section class="catalog-filter-card" aria-labelledby="filters-heading">
                <h2 id="filters-heading" class="sr-only">Buscar y filtrar productos</h2>
                <form method="GET" action="{{ route('catalogo.productos.index') }}" role="search">
                    <div class="catalog-filter-grid">
                        <div class="catalog-field catalog-field-wide">
                            <label for="buscar">Buscar producto</label>
                            <div class="catalog-input-icon"><x-icon name="search" class="size-5" /><input type="search" id="buscar" name="buscar" maxlength="255" value="{{ $filtros['buscar'] ?? '' }}" placeholder="Nombre, concentración o código de barras" autocomplete="off"></div>
                        </div>
                        <div class="catalog-field catalog-field-wide">
                            <label for="cod_barra">Código de barras exacto</label>
                            <div class="catalog-input-icon"><x-icon name="barcode" class="size-5" /><input type="text" id="cod_barra" name="cod_barra" maxlength="255" value="{{ $filtros['cod_barra'] ?? '' }}" placeholder="Escanea o escribe el código" autocomplete="off"></div>
                        </div>
                        <div class="catalog-field catalog-field-double">
                            <label for="id_categoria">Categoría</label>
                            <select id="id_categoria" name="id_categoria">
                                <option value="">Todas las categorías</option>
                                @foreach($categorias as $categoria)
                                    <option value="{{ $categoria->getKey() }}" @selected((string) ($filtros['id_categoria'] ?? '') === (string) $categoria->getKey())>{{ $categoria->nombre }}{{ $categoria->estado === 'INACTIVO' ? ' (inactiva)' : '' }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="catalog-field catalog-field-double">
                            <label for="id_forma_farmaceutica">Forma farmacéutica</label>
                            <select id="id_forma_farmaceutica" name="id_forma_farmaceutica">
                                <option value="">Todas las formas</option>
                                @foreach($formas as $forma)
                                    <option value="{{ $forma->getKey() }}" @selected((string) ($filtros['id_forma_farmaceutica'] ?? '') === (string) $forma->getKey())>{{ $forma->nombre }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="catalog-field">
                            <label for="estado">Estado</label>
                            <select id="estado" name="estado">
                                <option value="">Todos los estados</option>
                                <option value="ACTIVO" @selected(($filtros['estado'] ?? null) === 'ACTIVO')>Activo</option>
                                <option value="INACTIVO" @selected(($filtros['estado'] ?? null) === 'INACTIVO')>Inactivo</option>
                            </select>
                        </div>
                        <div class="catalog-field">
                            <label for="por_pagina">Por página</label>
                            <select id="por_pagina" name="por_pagina">
                                @foreach(array_unique([10, 25, 50, 100, $porPagina]) as $cantidad)
                                    <option value="{{ $cantidad }}" @selected($porPagina === $cantidad)>{{ $cantidad }} productos</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="catalog-filter-actions">
                        <p>Busca en el catálogo y en los códigos de sus presentaciones.</p>
                        <div><a class="catalog-button-secondary" href="{{ route('catalogo.productos.index') }}">Limpiar filtros</a><button class="catalog-button" type="submit"><x-icon name="search" class="size-4" />Buscar</button></div>
                    </div>
                </form>
            </section>

            <section class="catalog-results" aria-labelledby="products-heading">
                <div class="catalog-results-heading"><h2 id="products-heading">Listado de productos</h2><span>{{ $productos->firstItem() ?? 0 }}–{{ $productos->lastItem() ?? 0 }} de {{ $productos->total() }}</span></div>
                @if($productos->isEmpty())
                    <div class="catalog-empty"><span><x-icon name="search" class="size-8" /></span><h3>No encontramos productos</h3><p>Prueba con otro nombre, código de barras o combinación de filtros.</p><a class="catalog-button-secondary" href="{{ route('catalogo.productos.index') }}">Ver todo el catálogo</a></div>
                @else
                    <div class="catalog-table-scroll" role="region" aria-label="Tabla de productos" tabindex="0">
                        <table class="catalog-table"><thead><tr><th scope="col">Producto</th><th scope="col">Concentración</th><th scope="col">Forma farmacéutica</th><th scope="col">Categoría</th><th scope="col">Unidad base</th><th scope="col">Presentaciones</th><th scope="col">Estado</th><th scope="col"><span class="sr-only">Consultar</span></th></tr></thead>
                            <tbody>
                                @foreach($productos as $producto)
                                    <tr>
                                        <td><a class="catalog-product-name" href="{{ route('catalogo.productos.show', $producto) }}">{{ $producto->nombre }}</a><span class="catalog-secondary">{{ $producto->contenido }}</span></td>
                                        <td>{{ $producto->concentracion }}</td>
                                        <td>{{ $producto->formaFarmaceutica?->nombre ?? 'Sin forma' }}</td>
                                        <td>{{ $producto->categoria?->nombre ?? 'Sin categoría' }}@if($producto->categoria?->estado === 'INACTIVO')<span class="catalog-secondary">Categoría inactiva</span>@endif</td>
                                        <td><span class="catalog-base">{{ $producto->unidadBase?->nombre ?? 'Sin configurar' }}</span></td>
                                        <td><div class="catalog-pills">@foreach($producto->unidadesComerciales->take(3) as $unidad)<span class="catalog-pill">{{ $unidad->nombre }}</span>@endforeach</div>@if($producto->unidadesComerciales->count() > 3)<span class="catalog-secondary">+{{ $producto->unidadesComerciales->count() - 3 }} presentaciones</span>@endif</td>
                                        <td><span @class(['catalog-status', 'is-active' => $producto->estado === 'ACTIVO', 'is-inactive' => $producto->estado === 'INACTIVO'])>{{ $producto->estado === 'ACTIVO' ? 'Activo' : 'Inactivo' }}</span></td>
                                        <td><a class="catalog-detail-link" href="{{ route('catalogo.productos.show', $producto) }}">Ver ficha <x-icon name="arrow-right" class="size-4" /></a></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                <div class="catalog-pagination"><p>Página {{ $productos->currentPage() }} de {{ $productos->lastPage() }}</p>{{ $productos->onEachSide(1)->links() }}</div>
            </section>
        </main>
    </div>
</x-layouts.app>
