@php
    $parametros = ['catalogo' => $catalogo->value];
    $esMedida = $catalogo === \App\Support\CatalogoFarmaceutico::Medida;
@endphp
<x-layouts.app :title="$catalogo->titulo()">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="catalogo" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación">
                <a href="{{ route('catalogo.productos.index') }}">Catálogo</a>
                <span aria-hidden="true">/</span>
                <span>{{ $catalogo->titulo() }}</span>
            </nav>
            <header class="catalog-heading">
                <h1>{{ $catalogo->titulo() }}</h1>
                <a class="catalog-button" href="{{ route('catalogo.auxiliares.admin.create', $parametros) }}">Nueva {{ $catalogo->nombre() }}</a>
            </header>
            <x-catalogo-nav :active="$catalogo->value" />
            @include('inventario.avisos')

            <form method="GET" action="{{ route('catalogo.auxiliares.admin.index', $parametros) }}" class="catalog-panel" role="search">
                <div class="catalog-form-grid">
                    <div class="catalog-field">
                        <label for="buscar">{{ $esMedida ? 'Nombre o sigla' : 'Nombre o descripción' }}</label>
                        <input type="search" id="buscar" name="buscar" maxlength="255" value="{{ $filtros['buscar'] ?? '' }}">
                    </div>
                    <div class="catalog-field">
                        <label for="por_pagina">Resultados por página</label>
                        <select id="por_pagina" name="por_pagina">
                            @foreach([25, 50, 100] as $cantidad)
                                <option value="{{ $cantidad }}" @selected((int) ($filtros['por_pagina'] ?? 25) === $cantidad)>{{ $cantidad }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="catalog-form-footer">
                    <a class="catalog-button-secondary" href="{{ route('catalogo.auxiliares.admin.index', $parametros) }}">Limpiar búsqueda</a>
                    <button class="catalog-button" type="submit">Buscar</button>
                </div>
            </form>

            <section class="catalog-results" aria-labelledby="catalogo-registros">
                <div class="catalog-results-heading">
                    <h2 id="catalogo-registros">Registros</h2>
                    <span>{{ $registros->firstItem() ?? 0 }}–{{ $registros->lastItem() ?? 0 }} de {{ $registros->total() }}</span>
                </div>
                <div class="catalog-table-scroll" role="region" aria-label="{{ $catalogo->titulo() }}" tabindex="0">
                    <table class="catalog-table" style="min-width: 0">
                        <thead>
                            <tr>
                                <th scope="col">Nombre</th>
                                <th scope="col">{{ $esMedida ? 'Sigla' : 'Descripción' }}</th>
                                <th scope="col">Productos</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($registros as $registro)
                                <tr>
                                    <td>
                                        <strong>{{ $registro->nombre }}</strong>
                                        <span class="catalog-secondary"><a class="catalog-link" href="{{ route('catalogo.auxiliares.admin.edit', $parametros + ['registro' => $registro->getKey()]) }}" aria-label="Editar {{ $registro->nombre }}">Editar</a></span>
                                    </td>
                                    <td>{{ $esMedida ? $registro->sigla : \Illuminate\Support\Str::limit($registro->descripcion ?? 'Sin descripción', 180) }}</td>
                                    <td>{{ $registro->productos_count }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3">No hay registros con estos criterios.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="catalog-pagination">
                    <p>Página {{ $registros->currentPage() }} de {{ $registros->lastPage() }}</p>
                    {{ $registros->onEachSide(1)->links() }}
                </div>
            </section>
        </main>
    </div>
</x-layouts.app>
