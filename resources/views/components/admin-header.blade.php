@props(['active' => 'dashboard'])

<header class="dashboard-header admin-header">
    <a class="dashboard-brand" href="{{ route('dashboard') }}" aria-label="FARMACIA CANITO, inicio">
        <x-brand-logo class="size-12 shrink-0" />
        <span><span class="dashboard-brand-label">FARMACIA</span><strong>CANITO</strong></span>
    </a>
    @if(auth()->user()?->isAdministrator())
    <nav class="admin-nav" aria-label="Navegación principal">
        <a href="{{ route('dashboard') }}" @class(['admin-nav-link', 'is-current' => $active === 'dashboard']) @if($active === 'dashboard') aria-current="page" @endif>Panel</a>
        <a href="{{ route('catalogo.productos.index') }}" @class(['admin-nav-link', 'is-current' => $active === 'catalogo']) @if($active === 'catalogo') aria-current="page" @endif>Catálogo</a>
        <a href="{{ route('inventario.index') }}" @class(['admin-nav-link', 'is-current' => $active === 'inventario']) @if($active === 'inventario') aria-current="page" @endif>Inventario</a>
        <a href="{{ route('compras.index') }}" @class(['admin-nav-link', 'is-current' => $active === 'compras']) @if($active === 'compras') aria-current="page" @endif>Compras</a>
        <a href="{{ route('ventas.index') }}" @class(['admin-nav-link', 'is-current' => $active === 'ventas']) @if($active === 'ventas') aria-current="page" @endif>Ventas</a>
        @if(\Illuminate\Support\Facades\Route::has('personal.index'))
            <a href="{{ route('personal.index') }}" @class(['admin-nav-link', 'is-current' => $active === 'personal']) @if($active === 'personal') aria-current="page" @endif>Personal</a>
        @endif
    </nav>
    @endif
    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit" class="logout-button"><x-icon name="logout" class="size-5" /><span>Cerrar sesión</span></button>
    </form>
</header>
