@php
    $valor = static fn(string $campo,mixed $defecto=''): mixed => is_scalar(old($campo,$defecto)) || old($campo,$defecto)===null ? old($campo,$defecto) : $defecto;
    $iniciales=[];
    foreach(is_array(old('detalles')) ? old('detalles') : [] as $fila){
        if(!is_array($fila) || !is_scalar($fila['id_unidad_comercial'] ?? null)){continue;}
        $id=(string)$fila['id_unidad_comercial']; $iniciales[]=['unidad'=>$seleccionadas[$id] ?? ['id'=>$id,'nombre'=>'Presentación #'.$id,'presentacion'=>'Revisa la selección','precio_unitario'=>'0.0000','factor'=>'1'],'cantidad'=>is_scalar($fila['cantidad'] ?? null)?(string)$fila['cantidad']:''];
    }
    $pagosPrevios=[]; foreach(is_array(old('pagos'))?old('pagos'):[] as $p){if(is_array($p) && in_array($p['medio']??null,['EFECTIVO','QR'],true)){$pagosPrevios[$p['medio']]=$p;}}
    $modo=count($pagosPrevios)===2?'MIXTO':(isset($pagosPrevios['QR'])?'QR':'EFECTIVO');
    $pagoValor=static fn(string $medio,string $campo): string => is_scalar($pagosPrevios[$medio][$campo]??null)?(string)$pagosPrevios[$medio][$campo]:'';
@endphp
<x-layouts.app title="Nueva venta">
    <div class="dashboard-page catalog-page"><x-admin-header active="ventas" /><main id="main-content" class="catalog-main">
        <nav class="catalog-breadcrumb"><a href="{{ route('ventas.index') }}">Ventas</a><span>/</span><span>Nueva venta</span></nav><header class="catalog-heading"><div><p class="catalog-eyebrow">VENTA Y PAGO COMPLETO</p><h1>Nueva venta</h1><p>Selecciona presentaciones completas. El sistema asignará lotes vigentes por FEFO y documentará las aperturas necesarias.</p></div></header>
        @include('inventario.avisos')
        @if($errorCatalogo)<div class="catalog-alert" role="alert">{{ $errorCatalogo }}</div>@endif
        <form method="POST" action="{{ route('ventas.store') }}" class="catalog-form" data-product-form data-sale-form data-search-url="{{ route('ventas.presentaciones') }}" data-clients-url="{{ route('ventas.clientes') }}" data-catalog-ready="{{ $errorCatalogo ? 'false':'true' }}" data-unsaved="{{ $errors->any()?'true':'false' }}">@csrf
            <script type="application/json" data-sale-initial>@json($iniciales)</script>
            <section class="catalog-panel"><div class="catalog-form-grid"><div class="catalog-field"><label for="nro_comprobante">Comprobante único</label><input id="nro_comprobante" name="nro_comprobante" maxlength="255" required readonly value="{{ $valor('nro_comprobante',$comprobante) }}"><p class="catalog-form-help">Conserva este comprobante si debes reintentar la confirmación.</p></div><div class="catalog-field"><label for="id_cliente">Cliente</label><select id="id_cliente" name="id_cliente" data-sale-client><option value="">Cliente no registrado</option>@if($clienteSeleccionado)<option value="{{ $clienteSeleccionado->getKey() }}" selected>{{ $clienteSeleccionado->nombre }} {{ $clienteSeleccionado->apellido }}{{ $clienteSeleccionado->ci ? ' · CI '.$clienteSeleccionado->ci : '' }}</option>@endif</select></div></div><div class="catalog-field"><label for="buscar_cliente">Buscar cliente registrado</label><div class="catalog-heading-actions"><input id="buscar_cliente" type="search" maxlength="255" data-sale-client-search placeholder="Nombre, apellido o CI"><button type="button" class="catalog-button-secondary" data-sale-client-button>Buscar cliente</button></div></div><p role="status" data-sale-client-status class="catalog-form-help">Si no está registrado, conserva la opción Cliente no registrado.</p><ul data-sale-client-results aria-label="Clientes encontrados"></ul></section>
            <section class="catalog-panel"><h2>Carrito de venta</h2><div class="catalog-field"><label for="buscar_producto">Producto o código de barras</label><div class="catalog-heading-actions"><input id="buscar_producto" type="search" maxlength="255" data-sale-search placeholder="Nombre, concentración o código"><button type="button" class="catalog-button-secondary" data-sale-search-button>Buscar producto</button></div></div><p role="status" data-sale-search-status class="catalog-form-help">Solo se ofrecen presentaciones activas, autorizadas para venta y con inventario completo.</p><ul data-sale-results aria-label="Presentaciones de venta disponibles"></ul><div data-sale-lines></div><noscript><p role="alert">Activa JavaScript para utilizar el carrito de venta.</p></noscript></section>
            <section class="catalog-panel"><h2>Total a cobrar: Bs <output data-sale-total>0.0000</output></h2><p class="catalog-form-help">El precio de cada presentación se obtiene del catálogo. Los importes se comprueban nuevamente al confirmar.</p></section>
            <section class="catalog-panel"><h2>Pago de la venta</h2><div class="catalog-field"><label for="modo_pago">Medio de pago</label><select id="modo_pago" data-sale-payment-mode><option value="EFECTIVO" @selected($modo==='EFECTIVO')>Efectivo</option><option value="QR" @selected($modo==='QR')>QR</option><option value="MIXTO" @selected($modo==='MIXTO')>Mixto: efectivo + QR</option></select></div>
                @foreach(['EFECTIVO'=>0,'QR'=>1] as $medio=>$indice)
                    <fieldset class="catalog-panel" data-sale-payment="{{ $medio }}"><legend>{{ $medio==='EFECTIVO'?'Efectivo':'QR' }}</legend><input type="hidden" name="pagos[{{ $indice }}][medio]" value="{{ $medio }}"><label class="catalog-field">Monto Bs *<input name="pagos[{{ $indice }}][monto]" data-sale-payment-amount type="text" inputmode="decimal" pattern="(0|[1-9][0-9]*)(\.[0-9]{1,4})?" maxlength="19" required value="{{ $pagoValor($medio,'monto') }}"></label>
                    @if($medio==='QR')<label class="catalog-field">Referencia del pago QR<input name="pagos[{{ $indice }}][referencia_pago]" maxlength="255" value="{{ $pagoValor($medio,'referencia_pago') }}"></label>@endif
                    </fieldset>
                @endforeach
                <button type="button" class="catalog-button-secondary" data-sale-complete-qr>Completar saldo en QR</button><p data-sale-payment-status role="status">Registra los importes efectivamente recibidos. No se admiten pagos parciales ni crédito.</p>
            </section>
            <div class="catalog-form-footer"><p data-product-form-status role="status">Sin cambios pendientes</p><div><a class="catalog-button-secondary" href="{{ route('ventas.index') }}">Cancelar</a><button class="catalog-button" type="submit" data-product-submit @disabled($errorCatalogo)>Confirmar venta y pago</button></div></div>
        </form>
    </main></div>
</x-layouts.app>
