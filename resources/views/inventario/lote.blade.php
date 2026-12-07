@php
    $u = $producto->unidadesComerciales->keyBy('id_unidad_comercial');
    $conversion = app(\App\Services\ConversionPresentacionService::class);
    $valor = static fn(string $campo, mixed $defecto=''): mixed => is_scalar(old($campo,$defecto)) || old($campo,$defecto)===null ? old($campo,$defecto) : $defecto;
    $ajustePrevio = old('operacion') !== null;
@endphp
<x-layouts.app :title="'Lote '.$lote->codigo_lote">
    <div class="dashboard-page catalog-page"><x-admin-header active="inventario" /><main id="main-content" class="catalog-main">
        <nav class="catalog-breadcrumb"><a href="{{ route('inventario.productos.show',$producto) }}">{{ $producto->nombre }}</a><span>/</span><span>Lote {{ $lote->codigo_lote }}</span></nav>
        <header class="catalog-heading"><div><p class="catalog-eyebrow">TRAZABILIDAD DEL LOTE</p><h1>{{ $lote->codigo_lote }}</h1><p>{{ $producto->nombre }} · {{ $lote->estado }}</p></div><a class="catalog-button-secondary" href="{{ route('inventario.movimientos.index',['id_producto'=>$producto->getKey(),'id_lote'=>$lote->getKey()]) }}">Movimientos del lote</a></header>
        @include('inventario.avisos')
        <section class="catalog-panel"><dl class="catalog-info-grid"><div><dt>Ubicación</dt><dd>{{ $lote->ubicacion() }}</dd></div><div><dt>Fecha de fabricación</dt><dd>{{ $lote->fecha_fabricacion?->format('d/m/Y') ?? 'No indicada' }}</dd></div><div><dt>Fecha de vencimiento</dt><dd>{{ $lote->fecha_vencimiento?->format('d/m/Y') ?? 'No requerida' }}</dd></div><div><dt>Cantidad inicial en base</dt><dd>{{ $lote->cantidad_inicial }}</dd></div><div><dt>Disponible en base</dt><dd>{{ $lote->cantidad_disponible }}</dd></div><div><dt>Ingreso documentado UTC</dt><dd>{{ $lote->fecha_ingreso_fifo ?? 'Sin origen documentado' }}</dd></div><div><dt>Origen</dt><dd>{{ $lote->id_detalle_compra !== null ? 'Detalle de compra #'.$lote->id_detalle_compra : 'Nota de inventario inicial' }}</dd></div><div><dt>Cuadre físico</dt><dd>{{ $resumen['lotes'][(string)$lote->getKey()]['cuadra'] ? 'Correcto':'Requiere revisión' }}</dd></div></dl></section>
        @if(\Illuminate\Support\Facades\Route::has('inventario.lotes.bloquear'))
            <section class="catalog-panel lote-estado" aria-labelledby="lote-estado-titulo">
                <div class="catalog-section-heading">
                    <h2 id="lote-estado-titulo">Estado del lote</h2>
                    <span @class(['panel-status', 'is-good' => $lote->estado === 'ACTIVO', 'is-critical' => $lote->estado === 'BLOQUEADO', 'is-notice' => ! in_array($lote->estado, ['ACTIVO', 'BLOQUEADO'], true)])>{{ $lote->estado }}</span>
                </div>
                @if($lote->estado === 'ACTIVO')
                    <p class="catalog-form-help">El lote se usa en ventas y salidas FIFO por orden de vencimiento.</p>
                    <details>
                        <summary class="catalog-secondary">Bloquear este lote</summary>
                        <p class="catalog-form-help">Un lote bloqueado no se vende ni se usa en salidas FIFO. Sus existencias se conservan y puedes retirarlas con un ajuste de salida. Úsalo ante un retiro sanitario, un daño o una duda sobre el producto. Puedes desbloquearlo después.</p>
                        <form method="POST" action="{{ route('inventario.lotes.bloquear', ['producto' => $producto, 'lote' => $lote]) }}">@csrf<button class="catalog-button-secondary" type="submit" aria-label="Confirmar bloqueo del lote {{ $lote->codigo_lote }}">Confirmar bloqueo</button></form>
                    </details>
                @elseif($lote->estado === 'BLOQUEADO')
                    <p class="catalog-form-help">El lote no se vende ni se usa en salidas FIFO. Sus existencias se conservan.</p>
                    @if($impedimentoDesbloqueo !== null)
                        <p class="catalog-notice"><strong>No se puede desbloquear.</strong> {{ $impedimentoDesbloqueo }}</p>
                    @else
                        <details>
                            <summary class="catalog-secondary">Desbloquear este lote</summary>
                            <p class="catalog-form-help">El lote vuelve a venderse y a usarse en salidas FIFO por orden de vencimiento.</p>
                            <form method="POST" action="{{ route('inventario.lotes.desbloquear', ['producto' => $producto, 'lote' => $lote]) }}">@csrf<button class="catalog-button" type="submit" aria-label="Confirmar desbloqueo del lote {{ $lote->codigo_lote }}">Confirmar desbloqueo</button></form>
                        </details>
                    @endif
                @else
                    <p class="catalog-form-help">Este estado lo controla la recepción de la compra o el inventario inicial. No se bloquea ni se desbloquea desde aquí.</p>
                @endif
            </section>
        @endif
        <section class="catalog-results"><div class="catalog-results-heading"><h2>Existencias físicas</h2></div><div class="catalog-table-scroll"><table class="catalog-table"><thead><tr><th>Presentación</th><th>Cantidad física</th><th>Factor base</th><th>Equivalencia en base</th><th>Estado</th></tr></thead><tbody>
            @foreach($lote->existenciasPresentacion as $existencia)@php $unidad=$u->get($existencia->id_unidad_comercial); @endphp<tr><td>{{ $unidad->nombre }}</td><td>{{ $existencia->cantidad }}</td><td>{{ $unidad->factor_conversion_base }}</td><td>{{ $conversion->cantidadBase($existencia->cantidad,$unidad->factor_conversion_base) }}</td><td>{{ $unidad->estado }}</td></tr>@endforeach
        </tbody></table></div></section>
        <section class="catalog-panel"><h2>Ajuste autorizado</h2><p class="catalog-form-help">Documenta una diferencia física con su motivo. No modifica la cantidad inicial ni sustituye una compra o venta. Permite retirar existencias vencidas o bloqueadas mediante una nota de egreso.</p>
            <form method="POST" action="{{ route('inventario.ajustes.store',$producto) }}" class="catalog-form" data-product-form data-unsaved="{{ $errors->any() && $ajustePrevio ? 'true':'false' }}">@csrf<input type="hidden" name="clave_operacion" value="{{ $ajustePrevio ? $valor('clave_operacion',$claveAjuste) : $claveAjuste }}"><input type="hidden" name="id_lote" value="{{ $lote->getKey() }}">
                <div class="catalog-form-grid"><div class="catalog-field"><label for="operacion">Operación *</label><select id="operacion" name="operacion" required><option value="ENTRADA" @selected($ajustePrevio && $valor('operacion')==='ENTRADA')>Entrada por ajuste</option><option value="SALIDA" @selected($ajustePrevio && $valor('operacion')==='SALIDA')>Salida por ajuste</option></select></div>
                <div class="catalog-field"><label for="ajuste_unidad">Presentación *</label><select id="ajuste_unidad" name="id_unidad_comercial" required>@foreach($producto->unidadesComerciales as $unidad)<option value="{{ $unidad->getKey() }}" @selected($ajustePrevio && (string)$valor('id_unidad_comercial')===(string)$unidad->getKey())>{{ $unidad->nombre }}</option>@endforeach</select></div>
                <div class="catalog-field"><label for="ajuste_cantidad">Cantidad física positiva *</label><input id="ajuste_cantidad" name="cantidad" required type="text" inputmode="numeric" pattern="[1-9][0-9]*" value="{{ $ajustePrevio ? $valor('cantidad') : '' }}"></div>
                <div class="catalog-field"><label for="ajuste_motivo">Motivo obligatorio *</label><input id="ajuste_motivo" name="motivo" required maxlength="1000" value="{{ $ajustePrevio ? $valor('motivo') : '' }}"></div></div>
                <div class="catalog-form-footer"><p data-product-form-status role="status">Sin cambios pendientes</p><button class="catalog-button" type="submit" data-product-submit>Documentar ajuste</button></div>
            </form>
        </section>
        <section class="catalog-panel"><h2>Apertura de presentación</h2><p class="catalog-form-help">Abre cajas o blísteres sin cambiar las unidades base del lote. Exige una política de envase aprobada; nunca fracciona el contenido de frascos, tubos ni envases primarios.</p>
            <form method="POST" action="{{ route('inventario.aperturas.store',$producto) }}" class="catalog-form" data-product-form data-unsaved="{{ $errors->any() && !$ajustePrevio ? 'true':'false' }}">@csrf<input type="hidden" name="clave_operacion" value="{{ !$ajustePrevio ? $valor('clave_operacion',$claveApertura) : $claveApertura }}"><input type="hidden" name="id_lote" value="{{ $lote->getKey() }}">
                <div class="catalog-form-grid"><div class="catalog-field"><label for="apertura_unidad">Presentación de origen *</label><select id="apertura_unidad" name="id_unidad_comercial" required><option value="">Selecciona una presentación no base</option>@foreach($producto->unidadesComerciales->where('es_unidad_base',false) as $unidad)<option value="{{ $unidad->getKey() }}" @selected(!$ajustePrevio && (string)$valor('id_unidad_comercial')===(string)$unidad->getKey())>{{ $unidad->nombre }} · factor {{ $unidad->factor_conversion_base }}</option>@endforeach</select></div>
                <div class="catalog-field"><label for="apertura_cantidad">Cantidad de envases a abrir *</label><input id="apertura_cantidad" name="cantidad" required type="text" inputmode="numeric" pattern="[1-9][0-9]*" value="{{ !$ajustePrevio ? $valor('cantidad') : '' }}"></div>
                <div class="catalog-field catalog-form-full"><label for="apertura_motivo">Motivo *</label><input id="apertura_motivo" name="motivo" required maxlength="1000" value="{{ !$ajustePrevio ? $valor('motivo') : '' }}"></div></div>
                <div class="catalog-form-footer"><p data-product-form-status role="status">Sin cambios pendientes</p><button class="catalog-button-secondary" type="submit" data-product-submit>Registrar apertura</button></div>
            </form>
        </section>
    </main></div>
</x-layouts.app>
