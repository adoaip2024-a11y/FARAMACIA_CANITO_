@props(['active'])

<nav class="catalog-heading-actions" aria-label="Secciones del catálogo">
    <a href="{{ route('catalogo.productos.index') }}"
        @class(['admin-nav-link', 'is-current' => $active === 'productos'])
        @if($active === 'productos') aria-current="page" @endif>Productos</a>
    @if(\Illuminate\Support\Facades\Route::has('catalogo.categorias.admin.index'))
        <a href="{{ route('catalogo.categorias.admin.index') }}"
            @class(['admin-nav-link', 'is-current' => $active === 'categorias'])
            @if($active === 'categorias') aria-current="page" @endif>Categorías</a>
    @endif
</nav>
