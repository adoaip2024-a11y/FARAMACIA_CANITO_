<x-layouts.app title="Movimientos de inventario">
    <div class="dashboard-page catalog-page"><x-admin-header active="inventario" /><main id="main-content" class="catalog-main">
        <header class="catalog-heading"><div><p class="catalog-eyebrow">HISTORIAL DOCUMENTADO</p><h1>Movimientos de inventario</h1><p>Entradas, salidas y aperturas conservan su documento y las presentaciones de cada lote.</p></div><a class="catalog-button-secondary" href="{{ route('inventario.index') }}">Volver al inventario</a></header>
        @include('inventario.avisos')
        <form method="GET" action="{{ route('inventario.movimientos.index') }}" class="catalog-panel"><div class="catalog-form-grid">
            @foreach(['id_producto','id_lote'] as $campo)@if(!empty($filtros[$campo]))<input type="hidden" name="{{ $campo }}" value="{{ $filtros[$campo] }}">@endif @endforeach
            <div class="catalog-field"><label for="tipo">Tipo</label><select id="tipo" name="tipo"><option value="">Todos</option>@foreach(['COMPRA','VENTA','INGRESO','EGRESO','APERTURA'] as $tipo)<option @selected(($filtros['tipo'] ?? '')===$tipo)>{{ $tipo }}</option>@endforeach</select></div>
            <div class="catalog-field"><label for="desde">Desde, fecha local</label><input id="desde" name="desde" type="date" value="{{ $filtros['desde'] ?? '' }}"></div>
            <div class="catalog-field"><label for="hasta">Hasta, fecha local</label><input id="hasta" name="hasta" type="date" value="{{ $filtros['hasta'] ?? '' }}"></div>
        </div><div class="catalog-form-footer"><a href="{{ route('inventario.movimientos.index') }}">Limpiar filtros</a><button class="catalog-button" type="submit">Filtrar movimientos</button></div></form>
        <section class="catalog-results"><div class="catalog-results-heading"><h2>Historial</h2><span>{{ $movimientos->total() }} movimientos</span></div><div class="catalog-table-scroll"><table class="catalog-table"><thead><tr><th>Referencia</th><th>Fecha UTC</th><th>Tipo</th><th>Usuario</th><th>Documento</th><th>Detalle</th></tr></thead><tbody>
            @forelse($movimientos as $movimiento)<tr><td>#{{ $movimiento->id_movimiento_presentacion }}</td><td>{{ $movimiento->fecha }}</td><td>{{ $movimiento->tipo }}</td><td>{{ $movimiento->usuario_login }}</td><td>{{ $movimiento->id_ingreso !== null ? 'Ingreso #'.$movimiento->id_ingreso : ($movimiento->id_egreso !== null ? 'Egreso #'.$movimiento->id_egreso : ($movimiento->id_compra !== null ? 'Compra #'.$movimiento->id_compra : ($movimiento->id_venta !== null ? 'Venta #'.$movimiento->id_venta : 'Apertura'))) }}</td><td><a href="{{ route('inventario.movimientos.show',$movimiento->id_movimiento_presentacion) }}">Ver trazabilidad</a></td></tr>
            @empty<tr><td colspan="6">No hay movimientos con estos filtros.</td></tr>@endforelse
        </tbody></table></div><div class="catalog-pagination">{{ $movimientos->links() }}</div></section>
    </main></div>
</x-layouts.app>
