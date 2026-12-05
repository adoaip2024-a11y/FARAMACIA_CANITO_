<x-layouts.app :title="'Movimiento #'.$movimiento->id_movimiento_presentacion">
    <div class="dashboard-page catalog-page"><x-admin-header active="inventario" /><main id="main-content" class="catalog-main">
        <header class="catalog-heading"><div><p class="catalog-eyebrow">TRAZABILIDAD DE INVENTARIO</p><h1>Movimiento #{{ $movimiento->id_movimiento_presentacion }}</h1><p>{{ $movimiento->tipo }} · {{ $movimiento->fecha }} UTC · {{ $movimiento->usuario_login }}</p></div><a class="catalog-button-secondary" href="{{ route('inventario.movimientos.index') }}">Historial</a></header>
        @include('inventario.avisos')
        <section class="catalog-panel"><dl class="catalog-info-grid"><div><dt>Clave de operación</dt><dd class="catalog-code">{{ $movimiento->clave_operacion }}</dd></div><div><dt>Observación</dt><dd>{{ $movimiento->observacion ?? 'Sin observación' }}</dd></div><div><dt>Documento de ingreso / egreso</dt><dd>{{ $movimiento->id_ingreso ?? '—' }} / {{ $movimiento->id_egreso ?? '—' }}</dd></div></dl></section>
        <section class="catalog-results"><div class="catalog-results-heading"><h2>Detalle por lote y presentación</h2></div><div class="catalog-table-scroll"><table class="catalog-table"><thead><tr><th>Producto</th><th>Lote</th><th>Presentación</th><th>Cantidad física con signo</th><th>Equivalencia base con signo</th></tr></thead><tbody>
            @foreach($detalles as $detalle)<tr><td>{{ $detalle->producto_nombre }}</td><td><a href="{{ route('inventario.lotes.show',['producto'=>$detalle->id_producto,'lote'=>$detalle->id_lote]) }}">{{ $detalle->codigo_lote }}</a></td><td>{{ $detalle->presentacion_nombre }}</td><td>{{ str_starts_with($detalle->cantidad,'-') ? $detalle->cantidad : '+'.$detalle->cantidad }}</td><td>{{ $equivalencias[$detalle->id_detalle_movimiento_presentacion] }}</td></tr>@endforeach
        </tbody></table></div></section>
        <p class="catalog-form-help">El signo indica entrada o salida. Los saldos físicos permanecen no negativos. Una apertura conserva exactamente las unidades base entre sus dos líneas.</p>
    </main></div>
</x-layouts.app>
