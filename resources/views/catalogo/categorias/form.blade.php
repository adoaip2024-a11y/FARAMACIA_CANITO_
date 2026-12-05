@php
    $editar = $categoria->exists;
    $valor = static fn(string $campo): mixed => is_scalar(old($campo, $categoria->{$campo})) || old($campo, $categoria->{$campo}) === null ? old($campo, $categoria->{$campo}) : '';
@endphp
<x-layouts.app :title="$editar ? 'Editar categoría' : 'Nueva categoría'">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="catalogo" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('catalogo.categorias.admin.index') }}">Categorías</a><span aria-hidden="true">/</span><span>{{ $editar ? 'Editar' : 'Nueva' }}</span></nav>
            <header class="catalog-heading"><div><p class="catalog-eyebrow">DATOS DE LA CATEGORÍA</p><h1>{{ $editar ? 'Editar categoría' : 'Nueva categoría' }}</h1><p>El nombre es obligatorio y no puede duplicar otra categoría. La descripción es opcional.</p></div></header>
            @include('inventario.avisos')
            <form method="POST" action="{{ $editar ? route('catalogo.categorias.admin.update', $categoria) : route('catalogo.categorias.admin.store') }}" class="catalog-form" data-product-form data-unsaved="{{ $errors->any() ? 'true' : 'false' }}">
                @csrf
                @if($editar) @method('PATCH') @endif
                <section class="catalog-panel"><div class="catalog-form-grid">
                    <div class="catalog-field"><label for="nombre">Nombre *</label><input id="nombre" name="nombre" type="text" maxlength="255" value="{{ $valor('nombre') }}" required @error('nombre') aria-invalid="true" aria-describedby="nombre-error" @enderror>@error('nombre')<p id="nombre-error" class="field-error">{{ $message }}</p>@enderror</div>
                    <div class="catalog-field"><label for="estado">Estado *</label><select id="estado" name="estado" required @error('estado') aria-invalid="true" @enderror><option value="ACTIVO" @selected($valor('estado') === 'ACTIVO')>Activo</option><option value="INACTIVO" @selected($valor('estado') === 'INACTIVO')>Inactivo</option></select></div>
                    <div class="catalog-field catalog-field-wide"><label for="descripcion">Descripción</label><textarea id="descripcion" name="descripcion" rows="4" maxlength="65535" @error('descripcion') aria-invalid="true" @enderror>{{ $valor('descripcion') }}</textarea></div>
                </div></section>
                @if($editar && $categoria->productos_count > 0)
                    <section class="catalog-panel"><p>Esta categoría tiene {{ $categoria->productos_count }} {{ $categoria->productos_count === 1 ? 'producto asociado' : 'productos asociados' }}. Cambiar su estado no modifica ni desvincula esos productos. Una categoría inactiva sigue visible en su historial y deja de ofrecerse para nuevas asignaciones.</p></section>
                @endif
                <div class="catalog-form-footer"><p data-product-form-status role="status">Sin cambios pendientes</p><div><a class="catalog-button-secondary" href="{{ route('catalogo.categorias.admin.index') }}">Cancelar</a><button class="catalog-button" type="submit" data-product-submit>{{ $editar ? 'Guardar cambios' : 'Registrar categoría' }}</button></div></div>
            </form>
        </main>
    </div>
</x-layouts.app>
