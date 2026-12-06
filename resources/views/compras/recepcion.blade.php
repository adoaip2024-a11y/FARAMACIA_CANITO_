@php $previos=is_array(old('detalles')) ? old('detalles') : []; $porDetalle=[]; foreach($previos as $p){if(is_array($p) && is_scalar($p['id_detalle_compra'] ?? null) && is_array($p['lotes'] ?? null)){$porDetalle[(string)$p['id_detalle_compra']]=$p['lotes'];}} @endphp
<x-layouts.app :title="'Recepción · '.$compra->nro_documento">
    <div class="dashboard-page catalog-page"><x-admin-header active="compras" /><main id="main-content" class="catalog-main">
        <nav class="catalog-breadcrumb"><a href="{{ route('compras.show',$compra) }}">Compra {{ $compra->nro_documento }}</a><span>/</span><span>Recepción completa</span></nav>
        <header class="catalog-heading"><div><p class="catalog-eyebrow">ENTREGA ÚNICA DEL PROVEEDOR</p><h1>Recibir mercancía</h1><p>Asigna toda la cantidad de cada detalle a uno o varios lotes. No se admiten recepciones parciales.</p></div></header>
        @include('inventario.avisos')
        @if($posiciones === [])<div class="catalog-notice" role="status"><strong>No hay posiciones registradas</strong><p>Cada lote recibido necesita una posición. @if(\Illuminate\Support\Facades\Route::has('inventario.ubicaciones.index'))<a class="catalog-link" href="{{ route('inventario.ubicaciones.index') }}">Registra las ubicaciones</a> y vuelve a esta recepción.@else Registra las ubicaciones y vuelve a esta recepción.@endif</p></div>@endif
        <form method="POST" action="{{ route('compras.recepcion.store',$compra) }}" class="catalog-form" data-product-form data-reception-form data-unsaved="{{ $errors->any() ? 'true':'false' }}">@csrf
            @foreach($compra->detalles as $indice=>$detalle)
                @php $lotesPrevios=$porDetalle[(string)$detalle->getKey()] ?? [[]]; if($lotesPrevios===[]){$lotesPrevios=[[]];} @endphp
                <section class="catalog-panel" data-reception-detail data-detail-index="{{ $indice }}" data-expected="{{ $detalle->cantidad }}" data-factor="{{ $detalle->unidadComercial->factor_conversion_base }}">
                    <h2>{{ $detalle->unidadComercial->producto->nombre }} · {{ $detalle->unidadComercial->nombre }}</h2><p>Cantidad comprada: <strong>{{ $detalle->cantidad }}</strong> · Factor base: {{ $detalle->unidadComercial->factor_conversion_base }}</p>
                    <input type="hidden" name="detalles[{{ $indice }}][id_detalle_compra]" value="{{ $detalle->getKey() }}">
                    <div data-reception-lots>@foreach($lotesPrevios as $loteIndice=>$datosLote)
                        @include('compras.lote-campos',['indiceDetalle'=>$indice,'indiceLote'=>$loteIndice,'valores'=>is_array($datosLote)?$datosLote:[],'obligatorio'=>$detalle->unidadComercial->producto->requiere_vencimiento])
                    @endforeach</div>
                    <template data-reception-template>@include('compras.lote-campos',['indiceDetalle'=>$indice,'indiceLote'=>'__LOTE__','valores'=>[],'obligatorio'=>$detalle->unidadComercial->producto->requiere_vencimiento])</template>
                    <div class="catalog-form-footer"><p data-reception-balance role="status">Asigna todas las presentaciones compradas.</p><button class="catalog-button-secondary" type="button" data-reception-add>Agregar otro lote</button></div>
                </section>
            @endforeach
            <div class="catalog-notice"><strong>Confirmación completa y única</strong><p>Se crearán los lotes, la matriz de presentaciones y un único movimiento de compra. No se genera otra entrada por una nota de ingreso.</p></div>
            <div class="catalog-form-footer"><p data-product-form-status role="status">Sin cambios pendientes</p><div><a class="catalog-button-secondary" href="{{ route('compras.show',$compra) }}">Volver a la compra</a><button class="catalog-button" type="submit" data-product-submit>Confirmar recepción completa</button></div></div>
        </form>
    </main></div>
</x-layouts.app>
