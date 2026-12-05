@php
    $editar = $proveedor->exists;
    $valor = static fn(string $campo): mixed => is_scalar(old($campo,$proveedor->{$campo})) || old($campo,$proveedor->{$campo})===null ? old($campo,$proveedor->{$campo}) : '';
@endphp
<x-layouts.app :title="$editar ? 'Editar proveedor' : 'Nuevo proveedor'">
    <div class="dashboard-page catalog-page"><x-admin-header active="compras" /><main id="main-content" class="catalog-main">
        <nav class="catalog-breadcrumb"><a href="{{ route('compras.proveedores.index') }}">Proveedores</a><span>/</span><span>{{ $editar ? 'Editar' : 'Nuevo' }}</span></nav>
        <header class="catalog-heading"><div><p class="catalog-eyebrow">DATOS DEL PROVEEDOR</p><h1>{{ $editar ? 'Editar proveedor' : 'Nuevo proveedor' }}</h1><p>El nombre es obligatorio. El NIT, cuando se registra, debe ser único.</p></div></header>
        @include('inventario.avisos')
        <form method="POST" action="{{ $editar ? route('compras.proveedores.update',$proveedor) : route('compras.proveedores.store') }}" class="catalog-form" data-product-form data-unsaved="{{ $errors->any() ? 'true':'false' }}">@csrf @if($editar) @method('PATCH') @endif
            <section class="catalog-panel"><div class="catalog-form-grid">
                @foreach(['nombre'=>'Nombre *','razon_social'=>'Razón social','nit'=>'NIT','telefono'=>'Teléfono','correo'=>'Correo electrónico','direccion'=>'Dirección'] as $campo=>$etiqueta)
                    <div class="catalog-field"><label for="{{ $campo }}">{{ $etiqueta }}</label><input id="{{ $campo }}" name="{{ $campo }}" type="{{ $campo==='correo' ? 'email':'text' }}" maxlength="255" value="{{ $valor($campo) }}" @required($campo==='nombre') @error($campo) aria-invalid="true" @enderror></div>
                @endforeach
            </div></section>
            <div class="catalog-form-footer"><p data-product-form-status role="status">Sin cambios pendientes</p><div><a class="catalog-button-secondary" href="{{ route('compras.proveedores.index') }}">Cancelar</a><button class="catalog-button" type="submit" data-product-submit>Guardar proveedor</button></div></div>
        </form>
    </main></div>
</x-layouts.app>
