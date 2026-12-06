@props(['active'])

<nav class="catalog-heading-actions" aria-label="Secciones del catálogo">
    @if(\Illuminate\Support\Facades\Route::has('catalogo.categorias.admin.index'))
        <a href="{{ route('catalogo.categorias.admin.index') }}"
            @class(['admin-nav-link', 'is-current' => $active === 'categorias'])
            @if($active === 'categorias') aria-current="page" @endif>Categorías</a>
    @endif
    @if(\Illuminate\Support\Facades\Route::has('catalogo.auxiliares.admin.index'))
        @foreach(\App\Support\CatalogoFarmaceutico::cases() as $catalogoAuxiliar)
            <a href="{{ route('catalogo.auxiliares.admin.index', ['catalogo' => $catalogoAuxiliar->value]) }}"
                @class(['admin-nav-link', 'is-current' => $active === $catalogoAuxiliar->value])
                @if($active === $catalogoAuxiliar->value) aria-current="page" @endif>{{ $catalogoAuxiliar->titulo() }}</a>
        @endforeach
    @endif
    <a href="{{ route('catalogo.productos.index') }}"
        @class(['admin-nav-link', 'is-current' => $active === 'productos'])
        @if($active === 'productos') aria-current="page" @endif>Productos</a>
</nav>
