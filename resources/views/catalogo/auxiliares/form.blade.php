@php
    $editar = $registro !== null;
    $esMedida = $catalogo === \App\Support\CatalogoFarmaceutico::Medida;
    $titulo = ($editar ? 'Editar ' : 'Nueva ').$catalogo->nombre();
    $parametros = ['catalogo' => $catalogo->value];
    $valor = static function (string $campo) use ($registro): string {
        $dato = old($campo, $registro?->{$campo});
        return is_string($dato) ? $dato : '';
    };
@endphp
<x-layouts.app :title="$titulo">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="catalogo" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación">
                <a href="{{ route('catalogo.productos.index') }}">Catálogo</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('catalogo.auxiliares.admin.index', $parametros) }}">{{ $catalogo->titulo() }}</a>
                <span aria-hidden="true">/</span>
                <span>{{ $editar ? 'Editar' : 'Nueva' }}</span>
            </nav>
            <header class="catalog-heading"><h1>{{ $titulo }}</h1></header>
            <x-catalogo-nav :active="$catalogo->value" />
            @include('inventario.avisos')

            <form method="POST" class="catalog-form" data-product-form data-unsaved="{{ $errors->any() ? 'true' : 'false' }}"
                action="{{ $editar ? route('catalogo.auxiliares.admin.update', $parametros + ['registro' => $registro->getKey()]) : route('catalogo.auxiliares.admin.store', $parametros) }}">
                @csrf
                @if($editar)
                    @method('PATCH')
                @endif
                <section class="catalog-panel">
                    <div class="catalog-form-grid">
                        <div @class(['catalog-field', 'catalog-form-full' => ! $esMedida])>
                            <label for="nombre">Nombre *</label>
                            <input type="text" id="nombre" name="nombre" maxlength="255" value="{{ $valor('nombre') }}" required
                                @error('nombre') aria-invalid="true" aria-describedby="nombre-error" @enderror>
                            @error('nombre')<p id="nombre-error" class="field-error">{{ $message }}</p>@enderror
                        </div>
                        @if($esMedida)
                            <div class="catalog-field">
                                <label for="sigla">Sigla *</label>
                                <input type="text" id="sigla" name="sigla" maxlength="255" value="{{ $valor('sigla') }}" required
                                    @error('sigla') aria-invalid="true" aria-describedby="sigla-error" @enderror>
                                @error('sigla')<p id="sigla-error" class="field-error">{{ $message }}</p>@enderror
                            </div>
                        @else
                            <div class="catalog-field catalog-form-full">
                                <label for="descripcion">Descripción <span class="catalog-optional">Opcional</span></label>
                                <textarea id="descripcion" name="descripcion" rows="5" maxlength="65535"
                                    @error('descripcion') aria-invalid="true" aria-describedby="descripcion-error" @enderror>{{ $valor('descripcion') }}</textarea>
                                @error('descripcion')<p id="descripcion-error" class="field-error">{{ $message }}</p>@enderror
                            </div>
                        @endif
                    </div>
                    @if($editar && $registro->productos_count > 0)
                        <p class="catalog-form-help">
                            {{ $registro->productos_count }} {{ $registro->productos_count === 1 ? 'producto asociado' : 'productos asociados' }}.
                            Los productos vinculados mostrarán la información actualizada.
                        </p>
                    @endif
                </section>
                <div class="catalog-form-footer">
                    <p data-product-form-status role="status" aria-live="polite">Sin cambios pendientes</p>
                    <div>
                        <a class="catalog-button-secondary" href="{{ route('catalogo.auxiliares.admin.index', $parametros) }}">Cancelar</a>
                        <button class="catalog-button" type="submit" data-product-submit>{{ $editar ? 'Guardar cambios' : 'Registrar '.$catalogo->nombre() }}</button>
                    </div>
                </div>
            </form>
        </main>
    </div>
</x-layouts.app>
