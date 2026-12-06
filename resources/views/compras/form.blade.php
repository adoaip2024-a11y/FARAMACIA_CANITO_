@php
    $valor = static fn(string $campo,mixed $defecto=''): mixed => is_scalar(old($campo,$defecto)) || old($campo,$defecto)===null ? old($campo,$defecto) : $defecto;
    $editar = isset($compra);
    $previas = old('detalles', $lineas ?? []);
    $iniciales = [];
    foreach(is_array($previas) ? $previas : [] as $fila) {
        if(!is_array($fila) || !is_scalar($fila['id_unidad_comercial'] ?? null)){continue;}
        $id = (string)$fila['id_unidad_comercial'];
        $iniciales[] = ['unidad'=>$seleccionadas[$id] ?? ['id'=>$id,'nombre'=>'Presentación #'.$id,'presentacion'=>'Revisa la selección','factor'=>'1','cod_barra'=>null],
            'cantidad'=>is_scalar($fila['cantidad'] ?? null) ? (string)$fila['cantidad'] : '',
            'costo_unitario'=>is_scalar($fila['costo_unitario'] ?? null) ? (string)$fila['costo_unitario'] : ''];
    }
@endphp
<x-layouts.app :title="$editar ? 'Editar compra '.$compra->nro_documento : 'Nueva compra'">
    <div class="dashboard-page catalog-page"><x-admin-header active="compras" /><main id="main-content" class="catalog-main">
        <nav class="catalog-breadcrumb"><a href="{{ route('compras.index') }}">Compras</a><span>/</span>@if($editar)<a href="{{ route('compras.show', $compra) }}">Compra {{ $compra->nro_documento }}</a><span>/</span><span>Editar</span>@else<span>Nueva compra</span>@endif</nav>
        <header class="catalog-heading"><div><p class="catalog-eyebrow">DOCUMENTO DEL PROVEEDOR</p><h1>{{ $editar ? 'Editar compra' : 'Nueva compra' }}</h1><p>{{ $editar ? 'Corrige proveedor, fecha, documento o detalles. La compra sigue en BORRADOR y el inventario no cambia hasta recibir la mercancía.' : 'Guarda el documento y sus detalles. El inventario se actualizará después, al recibir todos los lotes.' }}</p></div></header>
        @include('inventario.avisos')
        <form method="POST" action="{{ $editar ? route('compras.update', $compra) : route('compras.store') }}" class="catalog-form" data-product-form data-purchase-form data-search-url="{{ route('compras.presentaciones') }}" data-unsaved="{{ $errors->any() ? 'true':'false' }}">@csrf @if($editar) @method('PATCH') @endif
            <script type="application/json" data-purchase-initial>@json($iniciales)</script>
            <section class="catalog-panel"><div class="catalog-form-grid">
                <div class="catalog-field"><label for="id_proveedor">Proveedor *</label><select name="id_proveedor" id="id_proveedor" required><option value="">Selecciona un proveedor</option>@foreach($proveedores as $proveedor)<option value="{{ $proveedor->getKey() }}" @selected((string)$valor('id_proveedor',$editar ? (string) $compra->id_proveedor : request('id_proveedor'))===(string)$proveedor->getKey())>{{ $proveedor->nombre }}{{ $proveedor->nit ? ' · '.$proveedor->nit : '' }}</option>@endforeach</select><a class="catalog-field-link" href="{{ route('compras.proveedores.create') }}">Registrar proveedor</a></div>
                <div class="catalog-field"><label for="fecha">Fecha del documento *</label><input id="fecha" name="fecha" type="date" required value="{{ $valor('fecha',$editar ? $compra->fecha->toDateString() : now('America/La_Paz')->toDateString()) }}"></div>
                <div class="catalog-field"><label for="nro_documento">Número completo del documento *</label><input id="nro_documento" name="nro_documento" maxlength="255" required value="{{ $valor('nro_documento',$editar ? $compra->nro_documento : '') }}"><p class="catalog-form-help">Incluye serie, prefijo y sucursal cuando correspondan. Debe ser único para este proveedor.</p></div>
            </div></section>
            <section class="catalog-panel"><h2>Productos y presentaciones</h2><div class="catalog-field"><label for="buscar_presentacion">Buscar producto o código de barras</label><div class="catalog-heading-actions"><input id="buscar_presentacion" type="search" maxlength="255" data-purchase-search placeholder="Nombre, concentración o código"><button class="catalog-button-secondary" type="button" data-purchase-search-button>Buscar</button></div></div><p role="status" data-purchase-search-status class="catalog-form-help">Solo se ofrecen presentaciones activas, habilitadas y con autorización comercial de compra.</p><ul data-purchase-results aria-label="Presentaciones disponibles"></ul><div data-purchase-lines></div>
                <noscript><p role="alert">Activa JavaScript para agregar los detalles de compra.</p></noscript>
            </section>
            <section class="catalog-panel"><h2>Total estimado: Bs <output data-purchase-total>0.0000</output></h2><p class="catalog-form-help">El costo se refiere a una presentación comercial completa. Usa punto decimal, con hasta cuatro decimales. Subtotales y total se vuelven a calcular al guardar.</p></section>
            <div class="catalog-form-footer"><p data-product-form-status role="status">Sin cambios pendientes</p><div><a class="catalog-button-secondary" href="{{ $editar ? route('compras.show', $compra) : route('compras.index') }}">Cancelar</a><button class="catalog-button" type="submit" data-product-submit>{{ $editar ? 'Guardar cambios del borrador' : 'Guardar compra como borrador' }}</button></div></div>
        </form>
    </main></div>
</x-layouts.app>
