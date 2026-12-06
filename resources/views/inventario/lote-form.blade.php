@php
    $valor = static fn(string $campo, mixed $defecto=''): mixed => is_scalar(old($campo,$defecto)) || old($campo,$defecto)===null ? old($campo,$defecto) : $defecto;
    $previas = old('presentaciones',[]);
    $cantidades = [];
    if(is_array($previas)){foreach($previas as $fila){if(is_array($fila) && isset($fila['id_unidad_comercial']) && is_scalar($fila['id_unidad_comercial']) && is_scalar($fila['cantidad'] ?? null)){$cantidades[(string)$fila['id_unidad_comercial']]=$fila['cantidad'];}}}
@endphp
<x-layouts.app title="Registrar inventario inicial">
    <div class="dashboard-page catalog-page"><x-admin-header active="inventario" /><main id="main-content" class="catalog-main">
        <nav class="catalog-breadcrumb"><a href="{{ route('inventario.productos.show',$producto) }}">Inventario del producto</a><span>/</span><span>Nuevo lote</span></nav>
        <header class="catalog-heading"><div><p class="catalog-eyebrow">LOTE E INVENTARIO INICIAL</p><h1>{{ $producto->nombre }}</h1><p>Registra las existencias que ya están físicamente en la farmacia, sin crear compras ficticias.</p></div></header>
        @include('inventario.avisos')
        <div class="catalog-notice"><strong>Una sola operación documentada</strong><p>El lote, su matriz y la nota de inventario inicial se confirman juntos. La cantidad inicial suma cada presentación multiplicada por su factor. Los envases se cuentan completos.</p></div>
        <form method="POST" action="{{ route('inventario.lotes.store',$producto) }}" class="catalog-form" data-product-form data-unsaved="{{ $errors->any() ? 'true':'false' }}">@csrf<input type="hidden" name="clave_operacion" value="{{ $valor('clave_operacion',$clave) }}">
            <section class="catalog-panel"><h2>Identificación y ubicación</h2><div class="catalog-form-grid">
                <div class="catalog-field"><label for="codigo_lote">Código de lote *</label><input id="codigo_lote" name="codigo_lote" maxlength="255" required value="{{ $valor('codigo_lote') }}" @error('codigo_lote') aria-invalid="true" @enderror></div>
                <div class="catalog-field"><label for="id_posicion">Posición física *</label><select id="id_posicion" name="id_posicion" required><option value="">Selecciona ubicación</option>@foreach($posiciones as $posicion)<option value="{{ $posicion->id_posicion }}" @selected((string)$valor('id_posicion')===(string)$posicion->id_posicion)>{{ $posicion->etiqueta }}{{ $posicion->descripcion ? ' · '.$posicion->descripcion : '' }}</option>@endforeach</select>@if($posiciones === [])<p class="catalog-form-help">No hay posiciones registradas. @if(\Illuminate\Support\Facades\Route::has('inventario.ubicaciones.index'))<a class="catalog-link" href="{{ route('inventario.ubicaciones.index') }}">Registra las ubicaciones</a> antes de cargar el lote.@else Registra las ubicaciones antes de cargar el lote.@endif</p>@endif</div>
                <div class="catalog-field"><label for="fecha_fabricacion">Fecha de fabricación</label><input id="fecha_fabricacion" name="fecha_fabricacion" type="date" value="{{ $valor('fecha_fabricacion') }}"></div>
                <div class="catalog-field"><label for="fecha_vencimiento">Fecha de vencimiento{{ $producto->requiere_vencimiento ? ' *':'' }}</label><input id="fecha_vencimiento" name="fecha_vencimiento" type="date" @required($producto->requiere_vencimiento) value="{{ $valor('fecha_vencimiento') }}"></div>
            </div><p class="catalog-form-help">Si el lote ya está vencido, se registrará BLOQUEADO y no podrá utilizarse en salidas FIFO.</p></section>
            <section class="catalog-panel"><h2>Conteo físico del lote</h2><p class="catalog-form-help">Indica cajas cerradas, blísteres completos y piezas sueltas por separado. Una presentación con cantidad cero también tendrá su fila de existencia.</p><div class="catalog-form-grid">
                @foreach($producto->unidadesComerciales as $indice=>$unidad)<div class="catalog-field"><label for="cantidad_{{ $unidad->getKey() }}">{{ $unidad->nombre }} · factor {{ $unidad->factor_conversion_base }}{{ $unidad->es_unidad_base ? ' · unidad base':'' }}</label><input type="hidden" name="presentaciones[{{ $indice }}][id_unidad_comercial]" value="{{ $unidad->getKey() }}"><input id="cantidad_{{ $unidad->getKey() }}" name="presentaciones[{{ $indice }}][cantidad]" type="text" inputmode="numeric" pattern="0|[1-9][0-9]*" required value="{{ $cantidades[(string)$unidad->getKey()] ?? '0' }}"></div>@endforeach
            </div></section>
            <section class="catalog-panel"><div class="catalog-field"><label for="observacion">Observación</label><textarea id="observacion" name="observacion" maxlength="2000" rows="3">{{ $valor('observacion') }}</textarea></div></section>
            <div class="catalog-form-footer"><p data-product-form-status role="status">Sin cambios pendientes</p><div><a class="catalog-button-secondary" href="{{ route('inventario.productos.show',$producto) }}">Cancelar</a><button class="catalog-button" type="submit" data-product-submit>Registrar lote y existencias</button></div></div>
        </form>
    </main></div>
</x-layouts.app>
