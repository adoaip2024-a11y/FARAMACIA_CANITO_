<x-layouts.app title="Mi cuenta">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="cuenta" />
        <main id="main-content" class="catalog-main">
            <header class="catalog-heading">
                <div>
                    <p class="catalog-eyebrow">{{ $user->rol->nombre }}</p>
                    <h1>Bienvenido, {{ $user->empleado->nombre }}</h1>
                </div>
                @if($user->puedeOperarVentas())
                    <div class="catalog-heading-actions">
                        <a class="catalog-button" href="{{ route('ventas.create') }}">Nueva venta</a>
                        <a class="catalog-button-secondary" href="{{ route('ventas.index') }}">Mis ventas y comprobantes</a>
                    </div>
                @endif
            </header>
            <section class="catalog-panel">
                <h2>Mi cuenta</h2>
                <p>{{ $user->empleado->fullName() }} · {{ $user->login }}</p>
                <a class="catalog-detail-link" href="{{ route('cuenta.contrasena.edit') }}">Cambiar mi contraseña</a>
            </section>
        </main>
    </div>
</x-layouts.app>
