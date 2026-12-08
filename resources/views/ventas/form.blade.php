@php
    $valor = static fn(string $campo,mixed $defecto=''): mixed => is_scalar(old($campo,$defecto)) || old($campo,$defecto)===null ? old($campo,$defecto) : $defecto;
    $iniciales=[];
    foreach(is_array(old('detalles')) ? old('detalles') : [] as $fila){
        if(!is_array($fila) || !is_scalar($fila['id_unidad_comercial'] ?? null)){continue;}
        $id=(string)$fila['id_unidad_comercial']; $iniciales[]=['unidad'=>$seleccionadas[$id] ?? ['id'=>$id,'nombre'=>'Presentación #'.$id,'presentacion'=>'Revisa la selección','precio_unitario'=>'0.0000','factor'=>'1'],'cantidad'=>is_scalar($fila['cantidad'] ?? null)?(string)$fila['cantidad']:''];
    }
    $pagosPrevios=array_slice(array_values(array_filter(is_array(old('pagos'))?old('pagos'):[], 'is_array')),0,2);
    $codigosActivos=array_map('strval',array_keys($mediosActivos));
    $dividido=count($pagosPrevios)===2 && count($codigosActivos)>=2;
    $lineasPago=[];
    foreach([0,1] as $i){
        $previo=$pagosPrevios[$i] ?? [];
        $medio=is_string($previo['medio'] ?? null) ? \Illuminate\Support\Str::upper(\Illuminate\Support\Str::squish($previo['medio'])) : '';
        if(!array_key_exists($medio,$mediosActivos)){$medio=$codigosActivos[$i] ?? $codigosActivos[0] ?? '';}
        $lineasPago[$i]=['medio'=>$medio,'monto'=>is_scalar($previo['monto'] ?? null)?(string)$previo['monto']:'','referencia_pago'=>is_scalar($previo['referencia_pago'] ?? null)?(string)$previo['referencia_pago']:''];
    }
    $metodosPagoUrl=auth()->user()->isAdministrator() && \Illuminate\Support\Facades\Route::has('ventas.metodos-pago.index') ? route('ventas.metodos-pago.index') : null;
    $idCliente=is_scalar(old('id_cliente')) ? (string) old('id_cliente') : '';
@endphp
<x-layouts.app title="Nueva venta">
    <div class="dashboard-page catalog-page"><x-admin-header active="ventas" /><main id="main-content" class="catalog-main">
        <nav class="catalog-breadcrumb"><a href="{{ route('ventas.index') }}">Ventas</a><span>/</span><span>Nueva venta</span></nav><header class="catalog-heading"><div><p class="catalog-eyebrow">VENTA Y PAGO COMPLETO</p><h1>Nueva venta</h1><p>Elige cómo se lleva el producto el cliente: caja, tira o unidad. Al confirmar, el sistema abre los empaques necesarios del lote que vence primero (FEFO).</p></div></header>
        @include('inventario.avisos')
        @if($errorCatalogo)<div class="catalog-alert" role="alert">{{ $errorCatalogo }}@if($metodosPagoUrl) <a class="catalog-field-link" href="{{ $metodosPagoUrl }}">Revisar métodos de pago</a>@endif</div>@endif
        <form method="POST" action="{{ route('ventas.store') }}" class="catalog-form" data-product-form data-sale-form data-search-url="{{ route('ventas.presentaciones') }}" data-clients-url="{{ route('ventas.clientes') }}" data-catalog-ready="{{ $errorCatalogo ? 'false':'true' }}" data-unsaved="{{ $errors->any()?'true':'false' }}">@csrf
            <script type="application/json" data-sale-initial>@json($iniciales)</script>
            <section class="catalog-panel"><div class="catalog-form-grid"><div class="catalog-field"><label for="nro_comprobante">Comprobante único</label><input id="nro_comprobante" name="nro_comprobante" maxlength="255" required readonly value="{{ $valor('nro_comprobante',$comprobante) }}"><p class="catalog-form-help">Conserva este comprobante si debes reintentar la confirmación.</p></div><div class="catalog-field"><label for="id_cliente">Cliente</label><select id="id_cliente" name="id_cliente" data-sale-client aria-describedby="id_cliente_ayuda"><option value="">Cliente no registrado</option>@foreach($clientes as $cliente)<option value="{{ $cliente['id'] }}" @selected($idCliente === $cliente['id'])>{{ $cliente['nombre'] }}{{ $cliente['ci'] ? ' · CI '.$cliente['ci'] : '' }}</option>@endforeach @if($clienteSeleccionado && ! in_array((string) $clienteSeleccionado->getKey(), array_column($clientes, 'id'), true))<option value="{{ $clienteSeleccionado->getKey() }}" selected>{{ $clienteSeleccionado->nombre }} {{ $clienteSeleccionado->apellido }}{{ $clienteSeleccionado->ci ? ' · CI '.$clienteSeleccionado->ci : '' }}</option>@endif</select><p id="id_cliente_ayuda" class="catalog-form-help" role="status" data-sale-client-status>Escribe nombre, apellido o CI para encontrarlo. Si no está registrado, deja Cliente no registrado.</p>@if(auth()->user()->isAdministrator() && \Illuminate\Support\Facades\Route::has('ventas.clientes.admin.create'))<a class="catalog-field-link" href="{{ route('ventas.clientes.admin.create') }}" target="_blank" rel="noopener" data-sale-client-register>Registrar un cliente nuevo (se abre en otra pestaña)</a>@endif</div></div></section>
            <section class="catalog-panel"><h2>Carrito de venta</h2><div class="catalog-field"><label for="buscar_producto">Agregar producto a la venta</label><select id="buscar_producto" data-sale-search aria-describedby="ayuda-buscar-producto"><option value="">Elige una presentación</option></select><p id="ayuda-buscar-producto" class="catalog-form-help">Abre la lista o escribe para buscar. Si solo aparece la caja, revisa en la ficha que la unidad tenga precio y esté habilitada para venta, y que la caja y la tira estén configuradas para abrirse.</p></div><p role="status" data-sale-search-status class="catalog-form-help"></p><div data-sale-lines></div><noscript><p role="alert">Activa JavaScript para utilizar el carrito de venta.</p></noscript></section>
            <section class="catalog-panel"><h2>Total a cobrar: Bs <output data-sale-total>0.00</output></h2><p class="catalog-form-help">El precio de cada presentación se obtiene del catálogo. Los importes se comprueban nuevamente al confirmar.</p></section>
            <section class="catalog-panel"><h2>Pago de la venta</h2><div class="catalog-field"><label for="forma_cobro">Forma de cobro</label><select id="forma_cobro" data-sale-payment-split><option value="UNO" @selected(! $dividido)>Un solo método</option><option value="DIVIDIDO" @selected($dividido) @disabled(count($codigosActivos) < 2)>Dividir entre dos métodos{{ count($codigosActivos) < 2 ? ' (requiere dos métodos activos)' : '' }}</option></select>@if($mediosInactivos !== [] && ! $errorCatalogo)<p class="catalog-form-help" data-sale-payment-inactive>Desactivados en Métodos de pago: {{ implode(', ', $mediosInactivos) }}.@if($metodosPagoUrl) <a class="catalog-field-link" href="{{ $metodosPagoUrl }}">Revisar métodos de pago</a>@endif</p>@endif</div>
                @foreach($lineasPago as $indice => $linea)
                    <fieldset class="catalog-panel" data-sale-payment-line="{{ $indice }}" @disabled($indice === 1 && ! $dividido) @if($indice === 1 && ! $dividido) hidden @endif><legend>{{ $indice === 0 ? 'Pago' : 'Segundo pago' }}</legend>
                        <label class="catalog-field">Método *<select name="pagos[{{ $indice }}][medio]" data-sale-payment-method required>@foreach($mediosActivos as $codigo => $etiqueta)<option value="{{ $codigo }}" @selected($linea['medio'] === (string) $codigo)>{{ $etiqueta }}</option>@endforeach</select></label>
                        <label class="catalog-field">Monto Bs *<input name="pagos[{{ $indice }}][monto]" data-sale-payment-amount type="text" inputmode="decimal" pattern="(0|[1-9][0-9]*)(\.[0-9]{1,4})?" maxlength="19" required value="{{ $linea['monto'] }}"></label>
                        <label class="catalog-field" data-sale-payment-reference @if($linea['medio'] === \App\Services\VentaPagoService::EFECTIVO) hidden @endif>Referencia del pago (opcional)<input name="pagos[{{ $indice }}][referencia_pago]" maxlength="255" value="{{ $linea['referencia_pago'] }}" @disabled($linea['medio'] === \App\Services\VentaPagoService::EFECTIVO)></label>
                    </fieldset>
                @endforeach
                <button type="button" class="catalog-button-secondary" data-sale-complete-remainder @if(! $dividido) hidden @endif>Completar saldo en el segundo pago</button><p data-sale-payment-status role="status">Registra los importes efectivamente recibidos. No se admiten pagos parciales ni crédito.</p>
            </section>
            <div class="catalog-form-footer"><p data-product-form-status role="status">Sin cambios pendientes</p><div><a class="catalog-button-secondary" href="{{ route('ventas.index') }}">Cancelar</a><button class="catalog-button" type="submit" data-product-submit @disabled($errorCatalogo)>Confirmar venta y pago</button></div></div>
        </form>
    </main></div>
</x-layouts.app>
