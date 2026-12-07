@php $administrador = $user->isAdministrator(); @endphp
<x-layouts.app title="Cambiar contraseña">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="cuenta" />
        <main id="main-content" class="catalog-main">
            @if($administrador)
                <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('dashboard') }}">Panel</a><span aria-hidden="true">/</span><span>Cambiar contraseña</span></nav>
            @endif
            <header class="catalog-heading"><div><p class="catalog-eyebrow">TU CUENTA · {{ $user->login }}</p><h1>Cambiar contraseña</h1><p>Escribe tu contraseña actual y luego la nueva dos veces. La nueva se usará desde tu próximo inicio de sesión.</p></div></header>
            @include('inventario.avisos')
            <form method="POST" action="{{ route('cuenta.contrasena.update') }}" class="catalog-form">
                @csrf
                @method('PATCH')
                <section class="catalog-panel"><div class="catalog-form-grid">
                    <div class="catalog-field"><label for="password_actual">Contraseña actual *</label><input id="password_actual" name="password_actual" type="password" autocomplete="current-password" maxlength="4096" required autofocus @error('password_actual') aria-invalid="true" aria-describedby="password_actual-error" @enderror>@error('password_actual')<p id="password_actual-error" class="field-error">{{ $message }}</p>@enderror</div>
                </div><div class="catalog-form-grid">
                    @include('personal.campos-contrasena')
                </div></section>
                <div class="catalog-form-footer"><p class="catalog-form-help">Nadie de la farmacia necesita conocer tu contraseña. No la compartas.</p><div>@if($administrador)<a class="catalog-button-secondary" href="{{ route('dashboard') }}">Cancelar</a>@endif<button class="catalog-button" type="submit">Cambiar contraseña</button></div></div>
            </form>
        </main>
    </div>
</x-layouts.app>
