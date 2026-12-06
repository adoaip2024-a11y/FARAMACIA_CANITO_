<x-layouts.app title="Inventario">
    <div class="dashboard-page catalog-page"><x-admin-header active="inventario" />
        <main id="main-content" class="catalog-main">
            <header class="catalog-heading"><div><p class="catalog-eyebrow">CONTROL FÍSICO POR LOTE</p><h1>Inventario</h1><p>Consulta piezas y envases completos, sus presentaciones y vencimientos.</p></div><div class="catalog-heading-actions">@if(\Illuminate\Support\Facades\Route::has('inventario.ubicaciones.index'))<a class="catalog-button-secondary" href="{{ route('inventario.ubicaciones.index') }}">Ubicaciones</a>@endif<a class="catalog-button-secondary" href="{{ route('inventario.movimientos.index') }}">Historial de movimientos</a></div></header>
            @include('inventario.avisos')
            <form method="GET" action="{{ route('inventario.index') }}" class="catalog-panel catalog-filters">
                <div class="catalog-form-grid">
                    <div class="catalog-field"><label for="buscar">Producto o código de barras</label><input id="buscar" name="buscar" type="search" maxlength="255" value="{{ $filtros['buscar'] ?? '' }}" placeholder="Nombre, concentración o código"></div>
                    <div class="catalog-field"><label for="buscar_lote">Código de lote</label><input id="buscar_lote" name="buscar_lote" type="search" maxlength="255" value="{{ $filtros['buscar_lote'] ?? '' }}"></div>
                    <div class="catalog-field"><label for="id_categoria">Categoría</label><select id="id_categoria" name="id_categoria"><option value="">Todas</option>@foreach($categorias as $categoria)<option value="{{ $categoria->getKey() }}" @selected((string)($filtros['id_categoria'] ?? '') === (string)$categoria->getKey())>{{ $categoria->nombre }}</option>@endforeach</select></div>
                    <div class="catalog-field"><label for="vencimiento">Vencimiento</label><select id="vencimiento" name="vencimiento"><option value="">Todos</option>@foreach(['vigentes'=>'Vigentes','proximos'=>'Próximos 30 días','vencidos'=>'Vencidos','sin_fecha'=>'Sin fecha'] as $valor=>$texto)<option value="{{ $valor }}" @selected(($filtros['vencimiento'] ?? '')===$valor)>{{ $texto }}</option>@endforeach</select></div>
                    <div class="catalog-field"><label for="estado_lote">Estado del lote</label><select id="estado_lote" name="estado_lote"><option value="">Todos</option>@foreach(['PENDIENTE','ACTIVO','BLOQUEADO','CANCELADO'] as $estado)<option @selected(($filtros['estado_lote'] ?? '')===$estado)>{{ $estado }}</option>@endforeach</select></div>
                    <div class="catalog-field"><label for="solo_con_stock">Existencias</label><select id="solo_con_stock" name="solo_con_stock"><option value="1" @selected(($filtros['solo_con_stock'] ?? '1')==='1')>Productos con existencias</option><option value="0" @selected(($filtros['solo_con_stock'] ?? '1')==='0')>Todos los productos</option></select></div>
                </div>
                <div class="catalog-form-footer"><a class="catalog-back" href="{{ route('inventario.index') }}">Limpiar filtros</a><button class="catalog-button" type="submit">Buscar inventario</button></div>
            </form>
            <section class="catalog-results"><div class="catalog-results-heading"><h2>Existencias por producto</h2><span>{{ $productos->total() }} productos</span></div><div class="catalog-table-scroll" tabindex="0" role="region" aria-label="Inventario por producto">
                <table class="catalog-table"><thead><tr><th>Producto</th><th>Unidad base</th><th>Existencia física en base</th><th>Vigente sin bloqueo</th><th>Presentaciones físicas</th><th>Control</th><th>Consulta</th></tr></thead><tbody>
                    @forelse($productos as $producto)
                        @php $resumen = $resumenes[(string)$producto->getKey()]; @endphp
                        <tr><td><strong>{{ $producto->nombre }}</strong><span class="catalog-secondary">{{ $producto->concentracion }} · {{ $producto->estado }}</span></td><td>{{ $producto->unidadBase?->nombre ?? 'Sin base' }}</td><td>{{ $resumen['fisico'] }}</td><td>{{ $resumen['vigente'] }}</td><td>@foreach($resumen['presentaciones'] as $fila)<span class="catalog-secondary">{{ $fila['unidad']->nombre }}: {{ $fila['cantidad'] }}</span>@endforeach</td><td>{{ $resumen['cuadra'] ? 'Cuadrado' : 'Requiere revisión' }}</td><td><a class="catalog-link" href="{{ route('inventario.productos.show',$producto) }}">Ver lotes</a></td></tr>
                    @empty<tr><td colspan="7">No se encontraron productos con estos filtros. Puedes incluir productos sin existencias.</td></tr>@endforelse
                </tbody></table>
            </div><div class="catalog-pagination">{{ $productos->links() }}</div></section>
        </main>
    </div>
</x-layouts.app>
