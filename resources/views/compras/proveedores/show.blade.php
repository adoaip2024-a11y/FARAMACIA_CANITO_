<x-layouts.app :title="'Proveedor · '.$proveedor->nombre">
    <div class="dashboard-page catalog-page"><x-admin-header active="compras" /><main id="main-content" class="catalog-main">
        <nav class="catalog-breadcrumb"><a href="{{ route('compras.proveedores.index') }}">Proveedores</a><span>/</span><span>{{ $proveedor->nombre }}</span></nav>
        <header class="catalog-heading"><div><p class="catalog-eyebrow">INFORMACIÓN DEL PROVEEDOR</p><h1>{{ $proveedor->nombre }}</h1><p>{{ $proveedor->razon_social }}</p></div><a class="catalog-button-secondary" href="{{ route('compras.proveedores.edit',$proveedor) }}">Editar proveedor</a></header>
        @include('inventario.avisos')
        <section class="catalog-panel"><dl class="catalog-info-grid">@foreach(['nit'=>'NIT','telefono'=>'Teléfono','correo'=>'Correo electrónico','direccion'=>'Dirección'] as $campo=>$etiqueta)<div><dt>{{ $etiqueta }}</dt><dd>{{ $proveedor->{$campo} ?? 'No indicado' }}</dd></div>@endforeach<div><dt>Compras registradas</dt><dd>{{ $proveedor->compras_count }}</dd></div></dl></section>
        <div class="catalog-heading-actions"><a class="catalog-button" href="{{ route('compras.create',['id_proveedor'=>$proveedor->getKey()]) }}">Registrar compra</a><a class="catalog-button-secondary" href="{{ route('compras.index',['id_proveedor'=>$proveedor->getKey()]) }}">Historial de compras del proveedor</a></div>
    </main></div>
</x-layouts.app>
