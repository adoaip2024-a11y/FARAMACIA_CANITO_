<x-layouts.app title="Proveedores">
    <div class="dashboard-page catalog-page"><x-admin-header active="compras" /><main id="main-content" class="catalog-main">
        <header class="catalog-heading"><div><p class="catalog-eyebrow">COMPRAS</p><h1>Proveedores</h1><p>Datos de contacto y documentos asociados a cada proveedor.</p></div><div class="catalog-heading-actions"><a class="catalog-button-secondary" href="{{ route('compras.index') }}">Compras</a><a class="catalog-button" href="{{ route('compras.proveedores.create') }}">Nuevo proveedor</a></div></header>
        @include('inventario.avisos')
        <form method="GET" class="catalog-panel"><div class="catalog-field"><label for="buscar">Nombre, razón social o NIT</label><input id="buscar" name="buscar" type="search" maxlength="255" value="{{ $buscar }}"></div><div class="catalog-form-footer"><a href="{{ route('compras.proveedores.index') }}">Limpiar</a><button class="catalog-button" type="submit">Buscar proveedor</button></div></form>
        <section class="catalog-results"><div class="catalog-results-heading"><h2>Proveedores registrados</h2><span>{{ $proveedores->total() }} proveedores</span></div><div class="catalog-table-scroll"><table class="catalog-table"><thead><tr><th>Proveedor</th><th>NIT</th><th>Contacto</th><th>Compras</th><th>Acciones</th></tr></thead><tbody>
            @forelse($proveedores as $proveedor)<tr><td><strong>{{ $proveedor->nombre }}</strong><span class="catalog-secondary">{{ $proveedor->razon_social }}</span></td><td>{{ $proveedor->nit ?? 'No indicado' }}</td><td>{{ $proveedor->telefono ?? '—' }}<span class="catalog-secondary">{{ $proveedor->correo }}</span></td><td>{{ $proveedor->compras_count }}</td><td><a class="catalog-link" href="{{ route('compras.proveedores.show',$proveedor) }}">Consultar</a> · <a href="{{ route('compras.proveedores.edit',$proveedor) }}">Editar</a></td></tr>
            @empty<tr><td colspan="5">No hay proveedores con estos criterios.</td></tr>@endforelse
        </tbody></table></div><div class="catalog-pagination">{{ $proveedores->links() }}</div></section>
    </main></div>
</x-layouts.app>
