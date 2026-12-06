@php
    $editar = $registro->exists;
    $valor = static fn(string $campo): mixed => is_scalar(old($campo, $registro->{$campo})) || old($campo, $registro->{$campo}) === null ? old($campo, $registro->{$campo}) : '';
    $pantalla = match ($nivel) {
        'estante' => [
            'titulo' => $editar ? 'Editar estante '.$registro->codigo : 'Nuevo estante',
            'eyebrow' => 'DATOS DEL ESTANTE',
            'ayuda' => 'El código identifica el estante y no puede repetirse. Indica también dónde está, por ejemplo, sala de ventas o depósito.',
            'accion' => $editar ? route('inventario.ubicaciones.estantes.update', $registro) : route('inventario.ubicaciones.estantes.store'),
            'volver' => $editar ? route('inventario.ubicaciones.estantes.show', $registro) : route('inventario.ubicaciones.index'),
            'boton' => $editar ? 'Guardar cambios' : 'Registrar estante',
        ],
        'fila' => [
            'titulo' => ($editar ? 'Editar fila '.$registro->codigo : 'Nueva fila').' del estante '.$estante->codigo,
            'eyebrow' => 'DATOS DE LA FILA',
            'ayuda' => 'El código no puede repetirse dentro del mismo estante.',
            'accion' => $editar ? route('inventario.ubicaciones.filas.update', ['estante' => $estante, 'fila' => $registro]) : route('inventario.ubicaciones.filas.store', $estante),
            'volver' => route('inventario.ubicaciones.estantes.show', $estante).($editar ? '#fila-'.$registro->getKey() : ''),
            'boton' => $editar ? 'Guardar cambios' : 'Registrar fila',
        ],
        'posicion' => [
            'titulo' => ($editar ? 'Editar posición '.$registro->codigo : 'Nueva posición').' de la fila '.$fila->codigo,
            'eyebrow' => 'ESTANTE '.$estante->codigo.' · FILA '.$fila->codigo,
            'ayuda' => 'El código no puede repetirse dentro de la misma fila. Cada lote se guarda en una posición.',
            'accion' => $editar ? route('inventario.ubicaciones.posiciones.update', ['estante' => $estante, 'fila' => $fila, 'posicion' => $registro]) : route('inventario.ubicaciones.posiciones.store', ['estante' => $estante, 'fila' => $fila]),
            'volver' => route('inventario.ubicaciones.estantes.show', $estante).'#fila-'.$fila->getKey(),
            'boton' => $editar ? 'Guardar cambios' : 'Registrar posición',
        ],
    };
@endphp
<x-layouts.app :title="$pantalla['titulo']">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="inventario" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('inventario.ubicaciones.index') }}">Ubicaciones</a>@if($estante)<span aria-hidden="true">/</span><a href="{{ route('inventario.ubicaciones.estantes.show', $estante) }}">Estante {{ $estante->codigo }}</a>@endif<span aria-hidden="true">/</span><span>{{ $editar ? 'Editar' : 'Nuevo registro' }}</span></nav>
            <header class="catalog-heading"><div><p class="catalog-eyebrow">{{ $pantalla['eyebrow'] }}</p><h1>{{ $pantalla['titulo'] }}</h1><p>{{ $pantalla['ayuda'] }}</p></div></header>
            @include('inventario.avisos')
            <form method="POST" action="{{ $pantalla['accion'] }}" class="catalog-form" data-product-form data-unsaved="{{ $errors->any() ? 'true' : 'false' }}">
                @csrf
                @if($editar) @method('PATCH') @endif
                <section class="catalog-panel"><div class="catalog-form-grid">
                    <div class="catalog-field"><label for="codigo">Código *</label><input id="codigo" name="codigo" type="text" maxlength="255" value="{{ $valor('codigo') }}" required @if(! $editar) autofocus @endif @error('codigo') aria-invalid="true" aria-describedby="codigo-error" @enderror>@error('codigo')<p id="codigo-error" class="field-error">{{ $message }}</p>@enderror</div>
                    @if($nivel === 'estante')
                        <div class="catalog-field"><label for="ubicacion">Ubicación *</label><input id="ubicacion" name="ubicacion" type="text" maxlength="255" value="{{ $valor('ubicacion') }}" required placeholder="Sala de ventas, depósito…" @error('ubicacion') aria-invalid="true" aria-describedby="ubicacion-error" @enderror>@error('ubicacion')<p id="ubicacion-error" class="field-error">{{ $message }}</p>@enderror</div>
                    @endif
                    <div class="catalog-field catalog-field-wide"><label for="descripcion">Descripción</label><textarea id="descripcion" name="descripcion" rows="3" maxlength="65535" @error('descripcion') aria-invalid="true" @enderror>{{ $valor('descripcion') }}</textarea></div>
                </div></section>
                @if($editar && $nivel === 'estante' && (int) $registro->filas_count > 0)
                    <section class="catalog-panel"><p>Este estante tiene {{ $registro->filas_count }} {{ (int) $registro->filas_count === 1 ? 'fila' : 'filas' }} y {{ $registro->posiciones_count }} {{ (int) $registro->posiciones_count === 1 ? 'posición' : 'posiciones' }}. Cambiar su código o su ubicación no las modifica.</p></section>
                @elseif($editar && $nivel === 'fila' && (int) $registro->posiciones_count > 0)
                    <section class="catalog-panel"><p>Esta fila tiene {{ $registro->posiciones_count }} {{ (int) $registro->posiciones_count === 1 ? 'posición' : 'posiciones' }}. Cambiar su código no las modifica.</p></section>
                @elseif($editar && $nivel === 'posicion' && (int) $registro->lotes_count > 0)
                    <section class="catalog-panel"><p>Esta posición tiene {{ $registro->lotes_count }} {{ (int) $registro->lotes_count === 1 ? 'lote registrado' : 'lotes registrados' }}. Cambiar su código o su descripción no los mueve: los lotes mostrarán la nueva identificación.</p></section>
                @elseif(! $editar && $nivel === 'posicion')
                    <section class="catalog-panel"><p>@if($fila->posiciones->isEmpty())Esta fila aún no tiene posiciones.@else Posiciones ya registradas en esta fila: {{ $fila->posiciones->pluck('codigo')->join(', ') }}.@endif</p></section>
                @endif
                <div class="catalog-form-footer"><p data-product-form-status role="status">Sin cambios pendientes</p><div><a class="catalog-button-secondary" href="{{ $pantalla['volver'] }}">{{ $nivel === 'posicion' && ! $editar ? 'Volver al estante' : 'Cancelar' }}</a><button class="catalog-button" type="submit" data-product-submit>{{ $pantalla['boton'] }}</button></div></div>
            </form>
        </main>
    </div>
</x-layouts.app>
