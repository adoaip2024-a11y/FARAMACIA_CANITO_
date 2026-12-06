@php
    $editando = $producto !== null;
    $valor = static function (string $campo, mixed $defecto = ''): mixed {
        $dato = old($campo, $defecto);
        return is_scalar($dato) || $dato === null ? $dato : $defecto;
    };
    $vencimientoSeleccionado = $conHistorial ? (int) $producto->requiere_vencimiento : $valor('requiere_vencimiento', $producto === null ? '' : (int) $producto->requiere_vencimiento);
    if (is_bool($vencimientoSeleccionado)) {
        $vencimientoSeleccionado = (int) $vencimientoSeleccionado;
    }
@endphp
<x-layouts.app :title="$editando ? 'Editar producto' : 'Nuevo producto'">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="catalogo" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('dashboard') }}">Panel</a><span aria-hidden="true">/</span><a href="{{ route('catalogo.productos.index') }}">Catálogo</a><span aria-hidden="true">/</span><span>{{ $editando ? 'Editar producto' : 'Nuevo producto' }}</span></nav>
            <header class="catalog-heading"><div><p class="catalog-eyebrow">ADMINISTRACIÓN DEL CATÁLOGO</p><h1>{{ $editando ? 'Editar producto' : 'Nuevo producto' }}</h1><p>{{ $editando ? 'Actualiza sus datos conservando el inventario y sus presentaciones.' : 'Registra sus datos farmacéuticos y define explícitamente su unidad base.' }}</p></div></header>
            @if($errors->any())
                <div class="catalog-alert" role="alert" tabindex="-1" data-product-errors><strong>Revisa el resultado del guardado.</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
            @endif
            @if($conHistorial)
                <div class="catalog-notice"><strong>Producto con historial.</strong><p>La concentración, el contenido, la forma, la medida y la condición de vencimiento conservan su valor original. Las presentaciones y cantidades no se modifican.</p></div>
            @endif
            <form class="catalog-product-form" method="POST" action="{{ $editando ? route('catalogo.productos.update', $producto) : route('catalogo.productos.store') }}" data-product-form data-unsaved="{{ $errors->any() ? 'true' : 'false' }}">
                @csrf
                @if($editando) @method('PATCH') @endif
                <section class="catalog-panel" aria-labelledby="product-data-heading">
                    <div class="catalog-section-heading"><h2 id="product-data-heading">Datos del producto</h2><span>Los campos con * son obligatorios</span></div>
                    <div class="catalog-form-grid">
                        <div class="catalog-field catalog-form-full"><label for="nombre">Nombre del producto *</label><input id="nombre" name="nombre" type="text" maxlength="255" required value="{{ $valor('nombre', $producto?->nombre) }}" autocomplete="off" @error('nombre') aria-invalid="true" aria-describedby="error-nombre" @enderror>@error('nombre')<p class="field-error" id="error-nombre">{{ $message }}</p>@enderror</div>
                        @foreach(['concentracion' => 'Concentración', 'contenido' => 'Contenido'] as $campo => $etiqueta)
                            <div class="catalog-field"><label for="{{ $campo }}">{{ $etiqueta }} *</label><input id="{{ $campo }}" name="{{ $campo }}" type="text" maxlength="255" required value="{{ $conHistorial ? $producto->{$campo} : $valor($campo, $producto?->{$campo}) }}" @readonly($conHistorial) @error($campo) aria-invalid="true" aria-describedby="error-{{ $campo }}" @enderror>@error($campo)<p class="field-error" id="error-{{ $campo }}">{{ $message }}</p>@enderror</div>
                        @endforeach
                        <p class="catalog-form-help catalog-form-full">Incluye las magnitudes necesarias en los textos de concentración y contenido, por ejemplo «500 mg» o «120 mL». La medida seleccionada no convierte automáticamente magnitudes diferentes.</p>
                        @foreach([
                            'id_forma_farmaceutica' => ['Forma farmacéutica', $formas, 'catalogo.auxiliares.admin.create', ['catalogo' => 'formas-farmaceuticas']],
                            'id_medida' => ['Unidad de medida', $medidas, 'catalogo.auxiliares.admin.create', ['catalogo' => 'unidades-medida']],
                            'id_categoria' => ['Categoría', $categorias, 'catalogo.categorias.admin.create', []],
                        ] as $campo => [$etiqueta, $opciones, $rutaAlta, $parametrosAlta])
                            @php $bloqueado = $conHistorial && $campo !== 'id_categoria'; $seleccionado = $bloqueado ? $producto->{$campo} : $valor($campo, $producto?->{$campo}); @endphp
                            <div class="catalog-field"><label for="{{ $campo }}">{{ $etiqueta }} *</label>
                                <select id="{{ $campo }}" name="{{ $campo }}" required @disabled($bloqueado) @error($campo) aria-invalid="true" aria-describedby="error-{{ $campo }}" @enderror>
                                    <option value="">Selecciona una opción</option>
                                    @foreach($opciones as $opcion)
                                        <option value="{{ $opcion->getKey() }}" @selected((string) $seleccionado === (string) $opcion->getKey())>{{ $opcion->nombre }}{{ $campo === 'id_medida' ? ' ('.$opcion->sigla.')' : '' }}{{ $campo === 'id_categoria' && $opcion->estado === 'INACTIVO' ? ' (inactiva, asociación actual)' : '' }}</option>
                                    @endforeach
                                </select>
                                @if($bloqueado)<input type="hidden" name="{{ $campo }}" value="{{ $producto->{$campo} }}">@endif
                                @if($opciones->isEmpty() && \Illuminate\Support\Facades\Route::has($rutaAlta))
                                    <p class="catalog-form-help"><a class="catalog-link" href="{{ route($rutaAlta, $parametrosAlta) }}">Registrar {{ \Illuminate\Support\Str::lower($etiqueta) }}</a></p>
                                @endif
                                @error($campo)<p class="field-error" id="error-{{ $campo }}">{{ $message }}</p>@enderror
                            </div>
                        @endforeach
                        <div class="catalog-field"><label for="estado">Estado del producto *</label><select id="estado" name="estado" required @error('estado') aria-invalid="true" aria-describedby="error-estado" @enderror><option value="ACTIVO" @selected($valor('estado', $producto?->estado ?? 'ACTIVO') === 'ACTIVO')>Activo</option><option value="INACTIVO" @selected($valor('estado', $producto?->estado ?? 'ACTIVO') === 'INACTIVO')>Inactivo</option></select>@error('estado')<p class="field-error" id="error-estado">{{ $message }}</p>@enderror</div>
                        <div class="catalog-field"><label for="stock_minimo">Stock mínimo en unidades base *</label><input id="stock_minimo" name="stock_minimo" type="text" inputmode="numeric" pattern="[0-9]+" maxlength="20" required value="{{ $valor('stock_minimo', $producto?->stock_minimo ?? '0') }}" @error('stock_minimo') aria-invalid="true" aria-describedby="error-stock" @enderror>@error('stock_minimo')<p class="field-error" id="error-stock">{{ $message }}</p>@enderror</div>
                        <div class="catalog-field"><label for="requiere_vencimiento">¿Requiere vencimiento en sus lotes? *</label><select id="requiere_vencimiento" name="requiere_vencimiento" required @disabled($conHistorial) @error('requiere_vencimiento') aria-invalid="true" aria-describedby="error-vencimiento" @enderror>
                            <option value="">Selecciona una opción</option>
                            <option value="1" @selected((string) $vencimientoSeleccionado === '1')>Sí, requiere fecha</option>
                            <option value="0" @selected((string) $vencimientoSeleccionado === '0')>No requiere fecha</option>
                        </select>@if($conHistorial)<input type="hidden" name="requiere_vencimiento" value="{{ (int) $producto->requiere_vencimiento }}">@endif @error('requiere_vencimiento')<p class="field-error" id="error-vencimiento">{{ $message }}</p>@enderror</div>
                        <div class="catalog-field catalog-form-full"><label for="descripcion">Descripción <span class="catalog-optional">Opcional</span></label><textarea id="descripcion" name="descripcion" rows="4" @error('descripcion') aria-invalid="true" aria-describedby="error-descripcion" @enderror>{{ $valor('descripcion', $producto?->descripcion) }}</textarea>@error('descripcion')<p class="field-error" id="error-descripcion">{{ $message }}</p>@enderror</div>
                    </div>
                </section>
                <section class="catalog-panel catalog-base-form" aria-labelledby="base-data-heading">
                    <div class="catalog-section-heading"><h2 id="base-data-heading">Unidad base</h2><span class="catalog-pill is-base">Factor fijo: 1</span></div>
                    @if($editando)
                        <p class="catalog-form-help">Esta edición conserva la unidad base y todas las presentaciones. No cambia factores ni cantidades.</p>
                        <div class="catalog-base-summary"><strong>{{ $producto->unidadBase?->nombre ?? 'Sin configurar' }}</strong><span>{{ $producto->unidadBase?->sigla }}</span><span>Estado: {{ $producto->unidadBase?->estado ?? 'Sin configurar' }}</span></div>
                    @else
                        <p class="catalog-form-help">Define la pieza o envase completo que contará el inventario. No se deduce de la forma farmacéutica. No se crearán presentaciones adicionales.</p>
                        <div class="catalog-form-grid">
                            @foreach(['nombre' => 'Nombre de la unidad base', 'sigla' => 'Sigla'] as $campo => $etiqueta)
                                <div class="catalog-field"><label for="base_{{ $campo }}">{{ $etiqueta }} *</label><input id="base_{{ $campo }}" name="base[{{ $campo }}]" type="text" maxlength="255" required value="{{ $valor('base.'.$campo) }}" @error('base.'.$campo) aria-invalid="true" @enderror>@error('base.'.$campo)<p class="field-error">{{ $message }}</p>@enderror</div>
                            @endforeach
                            <div class="catalog-field catalog-form-full"><label for="base_cod_barra">Código de barras de la unidad base <span class="catalog-optional">Opcional</span></label><input id="base_cod_barra" name="base[cod_barra]" type="text" maxlength="255" value="{{ $valor('base.cod_barra') }}" autocomplete="off" @error('base.cod_barra') aria-invalid="true" aria-describedby="error-codigo-base" @enderror><p class="catalog-form-help">Déjalo vacío si ese código identifica una caja u otra presentación. El código pertenece a la unidad comercial.</p>@error('base.cod_barra')<p class="field-error" id="error-codigo-base">{{ $message }}</p>@enderror</div>
                            <div class="catalog-field catalog-form-full"><label for="base_descripcion">Descripción de la unidad base <span class="catalog-optional">Opcional</span></label><textarea id="base_descripcion" name="base[descripcion]" rows="2" @error('base.descripcion') aria-invalid="true" aria-describedby="error-descripcion-base" @enderror>{{ $valor('base.descripcion') }}</textarea>@error('base.descripcion')<p class="field-error" id="error-descripcion-base">{{ $message }}</p>@enderror</div>
                        </div>
                        <div class="catalog-notice"><strong>Configuración inicial</strong><p>Unidad base ACTIVO, factor 1 y sin fraccionamiento. Compra y venta quedan deshabilitadas y sin precio hasta completar su configuración comercial.</p></div>
                    @endif
                </section>
                <div class="catalog-form-footer"><p data-product-form-status role="status" aria-live="polite">Sin cambios pendientes</p><div><a class="catalog-button-secondary" href="{{ $editando ? route('catalogo.productos.show', $producto) : route('catalogo.productos.index') }}">Cancelar</a><button class="catalog-button" type="submit" data-product-submit>{{ $editando ? 'Guardar cambios' : 'Registrar producto y base' }}</button></div></div>
            </form>
        </main>
    </div>
</x-layouts.app>
