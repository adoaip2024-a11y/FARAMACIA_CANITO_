<x-layouts.app title="Compras">
    <div class="dashboard-page catalog-page"><x-admin-header active="compras" /><main id="main-content" class="catalog-main">
        <header class="catalog-heading"><div><p class="catalog-eyebrow">ABASTECIMIENTO</p><h1>Compras</h1><p>Registra documentos y confirma una sola recepción completa por compra.</p></div><div class="catalog-heading-actions"><a class="catalog-button-secondary" href="{{ route('compras.proveedores.index') }}">Proveedores</a><a class="catalog-button" href="{{ route('compras.create') }}">Nueva compra</a></div></header>
        @include('inventario.avisos')
        <form method="GET" class="catalog-panel"><div class="catalog-form-grid">
            <div class="catalog-field"><label for="buscar">Documento o proveedor</label><input id="buscar" name="buscar" type="search" maxlength="255" value="{{ $filtros['buscar'] ?? '' }}"></div>
            <div class="catalog-field"><label for="id_proveedor">Proveedor</label><select id="id_proveedor" name="id_proveedor"><option value="">Todos</option>@foreach($proveedores as $proveedor)<option value="{{ $proveedor->getKey() }}" @selected((string)($filtros['id_proveedor'] ?? '')===(string)$proveedor->getKey())>{{ $proveedor->nombre }}</option>@endforeach</select></div>
            <div class="catalog-field"><label for="estado">Estado</label><select id="estado" name="estado"><option value="">Todos</option>@foreach(['BORRADOR','CONFIRMADA','CANCELADA'] as $estado)<option @selected(($filtros['estado'] ?? '')===$estado)>{{ $estado }}</option>@endforeach</select></div>
            <div class="catalog-field"><label for="desde">Desde</label><input id="desde" name="desde" type="date" value="{{ $filtros['desde'] ?? '' }}"></div><div class="catalog-field"><label for="hasta">Hasta</label><input id="hasta" name="hasta" type="date" value="{{ $filtros['hasta'] ?? '' }}"></div>
        </div><div class="catalog-form-footer"><a href="{{ route('compras.index') }}">Limpiar filtros</a><button class="catalog-button" type="submit">Buscar compras</button></div></form>
        <section class="catalog-results"><div class="catalog-results-heading"><h2>Historial de compras</h2><span>{{ $compras->total() }} compras</span></div><div class="catalog-table-scroll"><table class="catalog-table"><thead><tr><th>Documento</th><th>Fecha</th><th>Proveedor</th><th>Detalles</th><th>Total Bs</th><th>Estado</th><th>Consulta</th></tr></thead><tbody>
            @forelse($compras as $compra)<tr><td><strong>{{ $compra->nro_documento }}</strong><span class="catalog-secondary">Compra #{{ $compra->getKey() }}</span></td><td>{{ $compra->fecha->format('d/m/Y') }}</td><td>{{ $compra->proveedor->nombre }}</td><td>{{ $compra->detalles_count }}</td><td>{{ \App\Support\Importe::mostrar($compra->monto_total) }}</td><td>{{ $compra->estado }}</td><td><a class="catalog-link" href="{{ route('compras.show',$compra) }}">Ver compra</a></td></tr>
            @empty<tr><td colspan="7">No se encontraron compras. Puedes registrar el primer documento.</td></tr>@endforelse
        </tbody></table></div><div class="catalog-pagination">{{ $compras->links() }}</div></section>
    </main></div>
</x-layouts.app>
