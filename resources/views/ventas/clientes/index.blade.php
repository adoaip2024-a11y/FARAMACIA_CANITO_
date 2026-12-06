<x-layouts.app title="Clientes">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="ventas" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('ventas.index') }}">Ventas</a><span aria-hidden="true">/</span><span>Clientes</span></nav>
            <header class="catalog-heading">
                <div><p class="catalog-eyebrow">ATENCIÓN Y COBRO</p><h1>Clientes</h1><p>Registra a los clientes para identificarlos en sus comprobantes de venta.</p></div>
                <a class="catalog-button" href="{{ route('ventas.clientes.admin.create') }}">Nuevo cliente</a>
            </header>
            @include('inventario.avisos')
            <form method="GET" action="{{ route('ventas.clientes.admin.index') }}" class="catalog-panel" role="search">
                <div class="catalog-form-grid">
                    <div class="catalog-field"><label for="buscar">Nombre, apellido, CI o teléfono</label><input type="search" id="buscar" name="buscar" maxlength="255" value="{{ $filtros['buscar'] ?? '' }}" placeholder="Buscar cliente"></div>
                    <div class="catalog-field"><label for="por_pagina">Resultados por página</label><select id="por_pagina" name="por_pagina">@foreach([25, 50, 100] as $cantidad)<option value="{{ $cantidad }}" @selected((int)($filtros['por_pagina'] ?? 25) === $cantidad)>{{ $cantidad }}</option>@endforeach</select></div>
                </div>
                <div class="catalog-form-footer"><a class="catalog-button-secondary" href="{{ route('ventas.clientes.admin.index') }}">Limpiar filtros</a><button class="catalog-button" type="submit">Buscar</button></div>
            </form>
            <section class="catalog-results" aria-labelledby="clientes-heading">
                <div class="catalog-results-heading"><h2 id="clientes-heading">Clientes registrados</h2><span>{{ $clientes->firstItem() ?? 0 }}–{{ $clientes->lastItem() ?? 0 }} de {{ $clientes->total() }}</span></div>
                <div class="catalog-table-scroll" role="region" aria-label="Tabla de clientes" tabindex="0">
                    <table class="catalog-table"><thead><tr><th scope="col">Cliente</th><th scope="col">CI</th><th scope="col">Teléfono</th><th scope="col">Ventas</th><th scope="col">Acciones</th></tr></thead><tbody>
                        @forelse($clientes as $cliente)
                            <tr>
                                <td><strong>{{ $cliente->nombre }} {{ $cliente->apellido }}</strong>@if($cliente->esReservado())<span class="catalog-secondary">Reservado para ventas sin cliente registrado.</span>@elseif($cliente->direccion)<span class="catalog-secondary">{{ $cliente->direccion }}</span>@endif</td>
                                <td>{{ $cliente->ci ?? 'No indicado' }}</td><td>{{ $cliente->telefono ?? '—' }}</td><td>{{ $cliente->ventas_count }}</td>
                                <td><a class="catalog-link" href="{{ route('ventas.clientes.admin.show', $cliente) }}">Consultar</a>
                                    @unless($cliente->esReservado()) · <a class="catalog-link" href="{{ route('ventas.clientes.admin.edit', $cliente) }}">Editar</a>@endunless
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5">No hay clientes con estos criterios. Puedes registrar un cliente nuevo.</td></tr>
                        @endforelse
                    </tbody></table>
                </div>
                <div class="catalog-pagination"><p>Página {{ $clientes->currentPage() }} de {{ $clientes->lastPage() }}</p>{{ $clientes->onEachSide(1)->links() }}</div>
            </section>
        </main>
    </div>
</x-layouts.app>
