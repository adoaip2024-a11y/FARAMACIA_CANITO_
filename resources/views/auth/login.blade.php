<x-layouts.app title="Iniciar sesión">
    <main class="login-page">
        <div class="login-card">
            <section class="brand-panel" aria-label="FARMACIA CANITO">
                <svg class="brand-decoration brand-decoration-top" viewBox="0 0 260 260" fill="none" aria-hidden="true">
                    <path d="M-20 190H70V110H150V-20" stroke="currentColor" stroke-width="18" stroke-linejoin="round" />
                </svg>
                <svg class="brand-decoration brand-decoration-bottom" viewBox="0 0 260 260" fill="none" aria-hidden="true">
                    <path d="M80 280V200H160V120H280" stroke="currentColor" stroke-width="18" stroke-linejoin="round" />
                </svg>

                <div class="brand-identity">
                    <x-brand-logo class="brand-symbol" />
                    <p class="brand-name"><span>FARMACIA</span><strong>CANITO</strong></p>
                </div>
                <p class="brand-caption">Acceso al sistema</p>
            </section>

            <section class="login-panel" aria-labelledby="login-heading">
                <div class="login-content">
                    <header class="login-heading">
                        <span class="orange-accent" aria-hidden="true"></span>
                        <h1 id="login-heading">Bienvenido de nuevo</h1>
                        <p>Ingresa tus datos para continuar.</p>
                    </header>

                    @if (session('status'))
                        <div class="status-message" role="status">
                            <x-icon name="check" class="size-5 shrink-0" />
                            <p>{{ session('status') }}</p>
                        </div>
                    @endif

                    <form method="POST" action="{{ route('login.store') }}" class="login-form" data-login-form novalidate>
                        @csrf

                        <div class="form-field">
                            <label for="login">Usuario</label>
                            <div @class(['input-shell', 'input-shell-invalid' => $errors->has('login')])>
                                <span class="input-icon"><x-icon name="user" class="size-7" /></span>
                                <input
                                    type="text"
                                    id="login"
                                    name="login"
                                    value="{{ is_string(old('login')) ? old('login') : '' }}"
                                    placeholder="Tu usuario"
                                    autocomplete="username"
                                    autocapitalize="none"
                                    spellcheck="false"
                                    maxlength="255"
                                    required
                                    @if ($errors->has('login')) aria-invalid="true" aria-describedby="login-error" @endif
                                >
                            </div>
                            @error('login')
                                <p id="login-error" class="field-error" role="alert">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="form-field">
                            <label for="password">Contraseña</label>
                            <div @class(['input-shell', 'input-shell-invalid' => $errors->has('password')])>
                                <span class="input-icon"><x-icon name="lock" class="size-7" /></span>
                                <input
                                    type="password"
                                    id="password"
                                    name="password"
                                    placeholder="••••••••"
                                    autocomplete="current-password"
                                    maxlength="4096"
                                    required
                                    @if ($errors->has('password')) aria-invalid="true" aria-describedby="password-error" @endif
                                >
                                <button type="button" class="password-toggle" data-password-toggle aria-label="Mostrar contraseña" aria-controls="password" aria-pressed="false">
                                    <x-icon name="eye" class="size-7" data-eye-visible />
                                    <x-icon name="eye-off" class="size-7" data-eye-hidden hidden />
                                </button>
                            </div>
                            @error('password')
                                <p id="password-error" class="field-error" role="alert">{{ $message }}</p>
                            @enderror
                        </div>

                        <button type="submit" class="login-button" data-login-submit>
                            <span data-submit-label>Iniciar sesión</span>
                            <x-icon name="arrow-right" class="size-7" />
                        </button>
                    </form>

                    <p class="secure-caption"><x-icon name="lock" class="size-6" />Acceso seguro</p>
                </div>
            </section>
        </div>
    </main>
</x-layouts.app>
