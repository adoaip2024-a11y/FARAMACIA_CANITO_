@php
    $editar = $cliente->exists;
    $valor = static fn(string $campo): mixed => is_scalar(old($campo, $cliente->{$campo})) || old($campo, $cliente->{$campo}) === null ? old($campo, $cliente->{$campo}) : '';
    $campos = ['nombre' => 'Nombre *', 'apellido' => 'Apellido', 'ci' => 'CI', 'telefono' => 'Teléfono', 'direccion' => 'Dirección'];
@endphp
<x-layouts.app :title="$editar ? 'Editar cliente' : 'Nuevo cliente'">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="ventas" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('ventas.index') }}">Ventas</a><span aria-hidden="true">/</span><a href="{{ route('ventas.clientes.admin.index') }}">Clientes</a><span aria-hidden="true">/</span><span>{{ $editar ? 'Editar' : 'Nuevo' }}</span></nav>
            <header class="catalog-heading"><div><p class="catalog-eyebrow">DATOS DEL CLIENTE</p><h1>{{ $editar ? 'Editar cliente' : 'Nuevo cliente' }}</h1><p>El nombre es obligatorio. El CI, cuando se registra, no puede repetirse. Los demás datos son opcionales.</p></div></header>
            @include('inventario.avisos')
            <form method="POST" action="{{ $editar ? route('ventas.clientes.admin.update', $cliente) : route('ventas.clientes.admin.store') }}" class="catalog-form" data-product-form data-unsaved="{{ $errors->any() ? 'true' : 'false' }}">
                @csrf
                @if($editar) @method('PATCH') @endif
                <section class="catalog-panel"><div class="catalog-form-grid">
                    @foreach($campos as $campo => $etiqueta)
                        <div class="catalog-field"><label for="{{ $campo }}">{{ $etiqueta }}</label><input id="{{ $campo }}" name="{{ $campo }}" type="{{ $campo === 'telefono' ? 'tel' : 'text' }}" maxlength="255" value="{{ $valor($campo) }}" @required($campo === 'nombre') @if($campo === 'nombre' && ! $editar) autofocus @endif @error($campo) aria-invalid="true" aria-describedby="{{ $campo }}-error" @enderror>@error($campo)<p id="{{ $campo }}-error" class="field-error">{{ $message }}</p>@enderror</div>
                    @endforeach
                </div></section>
                @if($editar && (int) $cliente->ventas_count > 0)
                    <section class="catalog-panel"><p>Este cliente tiene {{ $cliente->ventas_count }} {{ (int) $cliente->ventas_count === 1 ? 'venta registrada' : 'ventas registradas' }}. Sus comprobantes mostrarán los datos actualizados.</p></section>
                @endif
                <div class="catalog-form-footer"><p data-product-form-status role="status">Sin cambios pendientes</p><div><a class="catalog-button-secondary" href="{{ $editar ? route('ventas.clientes.admin.show', $cliente) : route('ventas.clientes.admin.index') }}">Cancelar</a><button class="catalog-button" type="submit" data-product-submit>{{ $editar ? 'Guardar cambios' : 'Registrar cliente' }}</button></div></div>
            </form>
        </main>
    </div>
</x-layouts.app>
