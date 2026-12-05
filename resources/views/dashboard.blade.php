<x-layouts.app title="Panel de administración">
    <div class="dashboard-page">
        <x-admin-header />

        <main id="main-content" class="dashboard-content">
            <span class="orange-accent" aria-hidden="true"></span>
            <p class="dashboard-eyebrow">Panel de administración</p>
            <h1>Bienvenido, {{ $user->empleado->nombre }}</h1>
            <p class="dashboard-intro">Has iniciado sesión en FARMACIA CANITO.</p>

            <section class="account-card" aria-labelledby="account-heading">
                <div class="account-card-heading">
                    <div class="account-avatar" aria-hidden="true">{{ mb_substr($user->empleado->nombre, 0, 1) }}{{ mb_substr($user->empleado->paterno, 0, 1) }}</div>
                    <div class="min-w-0">
                        <h2 id="account-heading">Tu cuenta</h2>
                        <p>{{ $user->empleado->fullName() }}</p>
                    </div>
                    <span class="active-badge"><span aria-hidden="true"></span>Cuenta activa</span>
                </div>

                <dl class="account-details">
                    <div>
                        <dt><x-icon name="user" class="size-5" />Usuario</dt>
                        <dd>{{ $user->login }}</dd>
                    </div>
                    <div>
                        <dt><x-icon name="shield" class="size-5" />Rol de acceso</dt>
                        <dd>{{ $user->rol->nombre }}</dd>
                    </div>
                </dl>
            </section>

            <p class="dashboard-secure-caption"><x-icon name="lock" class="size-4" />Sesión protegida</p>
        </main>
    </div>
</x-layouts.app>
