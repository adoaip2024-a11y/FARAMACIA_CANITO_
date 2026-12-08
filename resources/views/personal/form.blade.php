@php
    $editar = $empleado->exists;
    $esPropio = $esPropio ?? false;
    $valor = static function (string $campo) use ($empleado): mixed {
        $actual = $empleado->{$campo};
        if ($campo === 'fecha_contratacion' && $actual !== null) {
            $actual = $actual->format('Y-m-d');
        }
        if ($campo === 'sueldo' && $actual !== null) {
            $actual = \App\Support\Importe::mostrar($actual);
        }
        $viejo = old($campo, $actual);

        return is_scalar($viejo) || $viejo === null ? $viejo : '';
    };
    $campos = ['nombre' => ['Nombre *', 'text'], 'paterno' => ['Apellido paterno', 'text'], 'materno' => ['Apellido materno', 'text'], 'ci' => ['CI *', 'text'],
        'telefono' => ['Teléfono', 'tel'], 'direccion' => ['Dirección', 'text']];
    $titulo = $editar ? 'Editar empleado' : 'Nuevo empleado';
@endphp
<x-layouts.app :title="$titulo">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="personal" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('personal.index') }}">Personal</a><span aria-hidden="true">/</span>@if($editar)<a href="{{ route('personal.show', $empleado) }}">{{ $empleado->fullName() }}</a><span aria-hidden="true">/</span><span>Editar</span>@else<span>Nuevo</span>@endif</nav>
            <header class="catalog-heading"><div><p class="catalog-eyebrow">DATOS DEL EMPLEADO</p><h1>{{ $titulo }}</h1><p>Nombre, CI, sueldo y fecha de contratación son obligatorios, y al menos un apellido. El CI no puede repetirse.@unless($editar) Al registrar al empleado se abrirá su ficha. Allí podrás elegir o crear su cargo y asignárselo al crear su cuenta.@endunless</p></div></header>
            @include('inventario.avisos')
            <form method="POST" action="{{ $editar ? route('personal.update', $empleado) : route('personal.store') }}" class="catalog-form" data-product-form data-unsaved="{{ $errors->any() ? 'true' : 'false' }}">
                @csrf
                @if($editar) @method('PATCH') @endif
                <section class="catalog-panel"><div class="catalog-form-grid">
                    @foreach($campos as $campo => [$etiqueta, $tipo])
                        <div class="catalog-field"><label for="{{ $campo }}">{{ $etiqueta }}</label><input id="{{ $campo }}" name="{{ $campo }}" type="{{ $tipo }}" maxlength="255" value="{{ $valor($campo) }}" @required(in_array($campo, ['nombre', 'ci'], true)) @if($campo === 'nombre' && ! $editar) autofocus @endif @error($campo) aria-invalid="true" aria-describedby="{{ $campo }}-error" @enderror>@error($campo)<p id="{{ $campo }}-error" class="field-error">{{ $message }}</p>@enderror</div>
                    @endforeach
                    <div class="catalog-field"><label for="sueldo">Sueldo mensual Bs *</label><input id="sueldo" name="sueldo" type="text" inputmode="decimal" maxlength="19" value="{{ $valor('sueldo') }}" required placeholder="0.00" aria-describedby="sueldo-help @error('sueldo') sueldo-error @enderror" @error('sueldo') aria-invalid="true" @enderror><p id="sueldo-help" class="catalog-form-help">Usa punto para los decimales, por ejemplo 3500.50.</p>@error('sueldo')<p id="sueldo-error" class="field-error">{{ $message }}</p>@enderror</div>
                    <div class="catalog-field"><label for="fecha_contratacion">Fecha de contratación *</label><input id="fecha_contratacion" name="fecha_contratacion" type="date" max="{{ \Carbon\CarbonImmutable::now('America/La_Paz')->toDateString() }}" value="{{ $valor('fecha_contratacion') }}" required @error('fecha_contratacion') aria-invalid="true" aria-describedby="fecha_contratacion-error" @enderror>@error('fecha_contratacion')<p id="fecha_contratacion-error" class="field-error">{{ $message }}</p>@enderror</div>
                    @if($editar)
                        <div class="catalog-field"><label for="estado">Estado</label>
                            @if($esPropio)
                                <input type="hidden" name="estado" value="ACTIVO"><input id="estado" type="text" value="ACTIVO" readonly aria-describedby="estado-help"><p id="estado-help" class="catalog-form-help">Es tu propio registro: no puedes desactivarlo.</p>
                            @else
                                <select id="estado" name="estado" aria-describedby="estado-help @error('estado') estado-error @enderror" @error('estado') aria-invalid="true" @enderror>@foreach(['ACTIVO' => 'Activo', 'INACTIVO' => 'Inactivo'] as $opcion => $texto)<option value="{{ $opcion }}" @selected(old('estado', $empleado->estado) === $opcion)>{{ $texto }}</option>@endforeach</select>
                                <p id="estado-help" class="catalog-form-help">Un empleado inactivo no puede iniciar sesión aunque tenga cuenta.</p>
                                @error('estado')<p id="estado-error" class="field-error">{{ $message }}</p>@enderror
                            @endif
                        </div>
                    @endif
                </div></section>
                <div class="catalog-form-footer"><p data-product-form-status role="status">Sin cambios pendientes</p><div><a class="catalog-button-secondary" href="{{ $editar ? route('personal.show', $empleado) : route('personal.index') }}">Cancelar</a><button class="catalog-button" type="submit" data-product-submit>{{ $editar ? 'Guardar cambios' : 'Registrar empleado' }}</button></div></div>
            </form>
        </main>
    </div>
</x-layouts.app>
