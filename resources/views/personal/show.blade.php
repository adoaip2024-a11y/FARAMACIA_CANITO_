@php
    $usuario = $empleado->usuario;
    $soloAdministrador = 'Hoy solo el rol '.\App\Models\Rol::ADMINISTRATOR.' entra a las pantallas de la farmacia. Una cuenta con otro rol solo puede cambiar su contraseña hasta que se definan los permisos de ese rol.';
@endphp
<x-layouts.app :title="'Personal · '.$empleado->fullName()">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="personal" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('personal.index') }}">Personal</a><span aria-hidden="true">/</span><span>{{ $empleado->fullName() }}</span></nav>
            <header class="catalog-heading">
                <div><p class="catalog-eyebrow">FICHA DEL EMPLEADO</p><h1>{{ $empleado->fullName() }}</h1><p>CI {{ $empleado->ci }} · {{ $empleado->estado === 'ACTIVO' ? 'Empleado activo' : 'Empleado inactivo' }}</p></div>
                <div class="catalog-heading-actions"><a class="catalog-button" href="{{ route('personal.edit', $empleado) }}">Editar datos</a></div>
            </header>
            @include('inventario.avisos')

            <section class="catalog-panel" aria-labelledby="datos-heading">
                <h2 id="datos-heading">Datos del empleado</h2>
                <dl class="catalog-info-grid">
                    <div><dt>Nombre</dt><dd>{{ $empleado->nombre }}</dd></div>
                    <div><dt>Apellido paterno</dt><dd>{{ $empleado->paterno ?? 'No indicado' }}</dd></div>
                    <div><dt>Apellido materno</dt><dd>{{ $empleado->materno ?? 'No indicado' }}</dd></div>
                    <div><dt>CI</dt><dd>{{ $empleado->ci }}</dd></div>
                    <div><dt>Teléfono</dt><dd>{{ $empleado->telefono ?? 'No indicado' }}</dd></div>
                    <div><dt>Dirección</dt><dd>{{ $empleado->direccion ?? 'No indicada' }}</dd></div>
                    <div><dt>Sueldo mensual Bs</dt><dd>{{ \App\Support\Importe::mostrar($empleado->sueldo) }}</dd></div>
                    <div><dt>Fecha de contratación</dt><dd>{{ $empleado->fecha_contratacion->format('d/m/Y') }}</dd></div>
                    <div><dt>Estado</dt><dd>{{ $empleado->estado }}</dd></div>
                </dl>
            </section>

            <section class="catalog-panel lote-estado" aria-labelledby="cuenta-heading">
                <div class="catalog-section-heading">
                    <h2 id="cuenta-heading">Cuenta para iniciar sesión</h2>
                    <span @class(['panel-status', 'is-good' => $acceso['habilitada'], 'is-notice' => ! $acceso['habilitada']])>{{ $acceso['texto'] }}</span>
                </div>

                @if(! $esPropio && $empleado->estado === 'ACTIVO')
                    @include('personal.registrar-cargo')
                @endif

                @if($usuario === null)
                    @if($empleado->estado !== 'ACTIVO')
                        <p class="catalog-notice"><strong>Sin cuenta.</strong> Activa al empleado antes de crearle una cuenta.</p>
                    @elseif($roles->isEmpty())
                        <p class="catalog-notice"><strong>No hay roles activos.</strong> Se necesita al menos un rol activo para crear una cuenta.</p>
                    @else
                        <p class="catalog-form-help">Este empleado todavía no tiene cuenta. Crea su usuario y una contraseña inicial, y entrégaselos en persona.</p>
                        <form method="POST" action="{{ route('personal.cuenta.store', $empleado) }}" class="catalog-form">
                            @csrf
                            <div class="catalog-form-grid">
                                <div class="catalog-field"><label for="login">Nombre de usuario *</label><input id="login" name="login" type="text" maxlength="255" autocomplete="off" autocapitalize="none" spellcheck="false" value="{{ is_string(old('login')) ? old('login') : '' }}" required aria-describedby="login-help @error('login') login-error @enderror" @error('login') aria-invalid="true" @enderror><p id="login-help" class="catalog-form-help">Un nombre como carla.quispe o un correo como carla@gmail.com. Sin espacios ni tildes; se guarda en minúsculas.</p>@error('login')<p id="login-error" class="field-error">{{ $message }}</p>@enderror</div>
                                <div class="catalog-field"><label for="id_rol">Cargo del empleado *</label><select id="id_rol" name="id_rol" required aria-describedby="id_rol-help @error('id_rol') id_rol-error @enderror" @error('id_rol') aria-invalid="true" @enderror><option value="">Elige un cargo</option>@foreach($roles as $rol)<option value="{{ $rol->getKey() }}" @selected((string) old('id_rol', session('cargo_registrado')) === (string) $rol->getKey())>{{ $rol->nombre }}</option>@endforeach</select><p id="id_rol-help" class="catalog-form-help">{{ $soloAdministrador }}</p>@error('id_rol')<p id="id_rol-error" class="field-error">{{ $message }}</p>@enderror</div>
                                @include('personal.campos-contrasena', ['etiqueta' => 'Contraseña inicial'])
                            </div>
                            <div class="catalog-form-footer"><p class="catalog-form-help">La cuenta queda activa al crearla.</p><button class="catalog-button" type="submit">Crear cuenta</button></div>
                        </form>
                    @endif
                @else
                    <dl class="catalog-info-grid">
                        <div><dt>Usuario</dt><dd>{{ $usuario->login }}</dd></div>
                        <div><dt>Cargo</dt><dd>{{ $usuario->rol?->nombre ?? 'Sin rol' }}@if($usuario->rol && $usuario->rol->estado !== 'ACTIVO') (rol inactivo)@endif</dd></div>
                        <div><dt>Estado de la cuenta</dt><dd>{{ $usuario->estado }}</dd></div>
                        <div><dt>Creada el</dt><dd>{{ $usuario->fecha_creacion?->timezone('America/La_Paz')->format('d/m/Y') ?? 'No registrada' }}</dd></div>
                    </dl>

                    @if($esPropio)
                        <p class="catalog-notice"><strong>Es tu propia cuenta.</strong> Tu rol y el estado de tu cuenta los cambia otro administrador. @if(\Illuminate\Support\Facades\Route::has('cuenta.contrasena.edit'))<a class="catalog-detail-link" href="{{ route('cuenta.contrasena.edit') }}">Cambiar mi contraseña</a>@endif</p>
                    @else
                        <details @if($errors->has('id_rol') || session()->has('cargo_registrado')) open @endif>
                            <summary class="catalog-secondary">Cambiar cargo</summary>
                            <form method="POST" action="{{ route('personal.cuenta.update', $empleado) }}" class="catalog-form">
                                @csrf
                                @method('PATCH')
                                <div class="catalog-form-grid">
                                    <div class="catalog-field"><label for="nuevo_rol">Nuevo cargo</label><select id="nuevo_rol" name="id_rol" required aria-describedby="nuevo_rol-help">@foreach($roles as $rol)<option value="{{ $rol->getKey() }}" @selected((string) old('id_rol', session('cargo_registrado', $usuario->id_rol)) === (string) $rol->getKey())>{{ $rol->nombre }}</option>@endforeach</select></div>
                                </div>
                                <div class="catalog-form-footer"><p id="nuevo_rol-help">{{ $soloAdministrador }}</p><button class="catalog-button-secondary" type="submit">Guardar cargo</button></div>
                            </form>
                        </details>

                        @if($usuario->estado === 'ACTIVO')
                            <details>
                                <summary class="catalog-secondary">Desactivar cuenta</summary>
                                <p class="catalog-form-help">La persona no podrá iniciar sesión. Sus ventas, compras y movimientos se conservan con su nombre. Puedes volver a activarla cuando quieras.</p>
                                <form method="POST" action="{{ route('personal.cuenta.update', $empleado) }}">@csrf @method('PATCH')<input type="hidden" name="estado" value="INACTIVO"><button class="catalog-button-secondary" type="submit" aria-label="Confirmar desactivación de la cuenta {{ $usuario->login }}">Confirmar desactivación</button></form>
                            </details>
                        @else
                            <details>
                                <summary class="catalog-secondary">Activar cuenta</summary>
                                <p class="catalog-form-help">La persona podrá volver a iniciar sesión con su usuario y su contraseña, si el empleado y su rol están activos.</p>
                                <form method="POST" action="{{ route('personal.cuenta.update', $empleado) }}">@csrf @method('PATCH')<input type="hidden" name="estado" value="ACTIVO"><button class="catalog-button" type="submit" aria-label="Confirmar activación de la cuenta {{ $usuario->login }}">Confirmar activación</button></form>
                            </details>
                        @endif

                        <details @if($errors->has('password') || $errors->has('password_confirmation')) open @endif>
                            <summary class="catalog-secondary">Restablecer contraseña</summary>
                            <p class="catalog-form-help">Úsalo si el empleado olvidó su contraseña. Escribe una nueva y entrégasela en persona; luego podrá cambiarla desde su cuenta.</p>
                            <form method="POST" action="{{ route('personal.cuenta.contrasena', $empleado) }}" class="catalog-form">
                                @csrf
                                @method('PATCH')
                                <div class="catalog-form-grid">@include('personal.campos-contrasena', ['prefijo' => 'nueva_'])</div>
                                <div class="catalog-form-footer"><p>La contraseña anterior deja de funcionar en cuanto guardes la nueva.</p><button class="catalog-button-secondary" type="submit">Restablecer contraseña</button></div>
                            </form>
                        </details>
                    @endif
                @endif
            </section>
        </main>
    </div>
</x-layouts.app>
