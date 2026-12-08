@php
    $editando = $unidad !== null;
    $esBase = $unidad?->es_unidad_base === true;
    $valor = static function (string $campo, mixed $defecto = ''): mixed {
        $dato = old($campo, $defecto);
        return is_scalar($dato) || $dato === null ? $dato : $defecto;
    };
@endphp
<x-layouts.app :title="$editando ? 'Editar presentación' : 'Nueva presentación'">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="catalogo" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('catalogo.productos.index') }}">Catálogo</a><span aria-hidden="true">/</span><a href="{{ route('catalogo.productos.show', $producto) }}">{{ $producto->nombre }}</a><span aria-hidden="true">/</span><span>{{ $editando ? 'Editar presentación' : 'Nueva presentación' }}</span></nav>
            <header class="catalog-heading"><div><p class="catalog-eyebrow">UNIDADES COMERCIALES</p><h1>{{ $editando ? 'Editar presentación' : 'Nueva presentación' }}</h1><p>{{ $producto->nombre }} · Unidad base: {{ $base->nombre }} (factor 1).</p></div></header>
            @if($errors->any())<div class="catalog-alert" role="alert" tabindex="-1" data-product-errors><strong>Revisa el resultado del guardado.</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
            @unless($editando)
                <div class="catalog-notice"><strong>Habilitación comercial pendiente</strong><p>Las presentaciones nuevas quedan INACTIVO y sin compra ni venta. El registro completa sus existencias en cero para los lotes del producto, conservando todos los saldos anteriores. No genera movimientos. La habilitación comercial requiere revisión y autorización operativa.</p></div>
            @endunless
            <form method="POST" action="{{ $editando ? route('catalogo.unidades.update', ['producto' => $producto, 'unidad' => $unidad]) : route('catalogo.unidades.store', $producto) }}" class="catalog-form" data-product-form data-unsaved="{{ $errors->any() ? 'true' : 'false' }}">
                @csrf
                @if($editando) @method('PATCH') @endif
                <section class="catalog-panel" aria-labelledby="identificacion-heading">
                    <div class="catalog-section-heading"><h2 id="identificacion-heading">Identificación de la presentación</h2>@if($esBase)<span class="catalog-pill is-base">Unidad base protegida</span>@endif</div>
                    <div class="catalog-form-grid">
                        @foreach(['nombre' => 'Nombre', 'sigla' => 'Sigla'] as $campo => $etiqueta)
                            <div class="catalog-field"><label for="{{ $campo }}">{{ $etiqueta }} *</label><input id="{{ $campo }}" name="{{ $campo }}" type="text" required maxlength="255" value="{{ $valor($campo, $unidad?->{$campo}) }}" @error($campo) aria-invalid="true" aria-describedby="error-{{ $campo }}" @enderror>@error($campo)<p class="field-error" id="error-{{ $campo }}">{{ $message }}</p>@enderror</div>
                        @endforeach
                        <div class="catalog-field"><label for="cod_barra">Código de barras <span class="catalog-optional">Opcional</span></label><input id="cod_barra" name="cod_barra" type="text" maxlength="255" autocomplete="off" value="{{ $valor('cod_barra', $unidad?->cod_barra) }}" @error('cod_barra') aria-invalid="true" @enderror><p class="catalog-form-help">Identifica esta presentación; conserva sus ceros iniciales.</p>@error('cod_barra')<p class="field-error">{{ $message }}</p>@enderror</div>
                        <div class="catalog-field"><label for="precio_venta">Precio de venta de {{ $esBase ? '1 '.$base->nombre : ($unidad ? '1 '.$unidad->nombre : 'una presentación completa') }} (Bs) <span class="catalog-optional">Opcional mientras no esté habilitada la venta</span></label><input id="precio_venta" name="precio_venta" type="text" inputmode="decimal" value="{{ $valor('precio_venta', \App\Support\Importe::mostrar($unidad?->precio_venta)) }}" @error('precio_venta') aria-invalid="true" @enderror><p class="catalog-form-help">{{ $esBase ? 'Escribe cuánto cobras por una sola unidad. Abajo puedes calcular los precios de las demás presentaciones.' : 'Escribe lo que paga el cliente por la presentación completa. Por ejemplo, una tira de 5 a Bs 2 por pieza cuesta Bs 10.' }}</p>@error('precio_venta')<p class="field-error">{{ $message }}</p>@enderror</div>
                        @if($esBase && $producto->unidadesComerciales->count() > 1)
                            <div class="catalog-field catalog-form-full" id="precios" data-pack-prices>
                                <input type="hidden" name="calcular_precios" value="0">
                                <label class="catalog-check" for="calcular_precios"><input type="checkbox" id="calcular_precios" name="calcular_precios" value="1" @checked((string) $valor('calcular_precios', (int) $producto->unidadesComerciales->every(fn ($u) => $u->precio_venta === null)) === '1')>Calcular y guardar todos los precios a partir del precio por unidad ({{ $base->nombre }})</label>
                                <p class="catalog-form-help">Al marcar esta opción y guardar, se reemplazará el precio de cada presentación de este producto. Revisa los importes antes de guardar.</p>
                                <ul aria-live="polite">
                                    @foreach($producto->unidadesComerciales as $presentacion)
                                        @unless($presentacion->es_unidad_base)
                                            <li>{{ $presentacion->nombre }} ({{ $presentacion->factor_conversion_base }} × precio por unidad) · Precio actual: {{ $presentacion->precio_venta === null ? 'Sin precio' : 'Bs '.\App\Support\Importe::mostrar($presentacion->precio_venta) }} · Calculado: <output data-price-factor="{{ $presentacion->factor_conversion_base }}">—</output></li>
                                        @endunless
                                    @endforeach
                                </ul>
                            </div>
                        @elseif(! $esBase && $base->exists)
                            <div class="catalog-field catalog-form-full"><a class="catalog-field-link" href="{{ route('catalogo.unidades.edit', ['producto' => $producto, 'unidad' => $base]).'#precios' }}">Calcular los precios desde la unidad base</a></div>
                        @endif
                        <div class="catalog-field catalog-form-full"><label for="descripcion">Descripción <span class="catalog-optional">Opcional</span></label><textarea id="descripcion" name="descripcion" rows="3" @error('descripcion') aria-invalid="true" @enderror>{{ $valor('descripcion', $unidad?->descripcion) }}</textarea>@error('descripcion')<p class="field-error">{{ $message }}</p>@enderror</div>
                    </div>
                </section>
                <section class="catalog-panel" aria-labelledby="conversion-heading">
                    <h2 id="conversion-heading">Conversión a la unidad base</h2>
                    <p class="catalog-form-help">Cantidad base = cantidad comercial × factor. El factor debe ser un entero positivo y múltiplo exacto del factor del destino. Tener factor 1 no convierte una presentación adicional en unidad base.</p>
                    @if($estructuraProtegida)<div class="catalog-notice"><strong>Estructura protegida.</strong><p>Se conservan el factor y el destino por la unidad base, existencias o historial de esta presentación o sus contenedoras.</p></div>@endif
                    <div class="catalog-form-grid">
                        <div class="catalog-field"><label for="factor_conversion_base">Factor hacia la unidad base *</label><input id="factor_conversion_base" name="factor_conversion_base" type="text" inputmode="numeric" pattern="[1-9][0-9]{0,19}" required maxlength="20" value="{{ $estructuraProtegida ? $unidad->factor_conversion_base : $valor('factor_conversion_base', $unidad?->factor_conversion_base) }}" @readonly($estructuraProtegida) @error('factor_conversion_base') aria-invalid="true" @enderror>@error('factor_conversion_base')<p class="field-error">{{ $message }}</p>@enderror</div>
                        <div class="catalog-field"><label for="id_unidad_fraccionamiento">Destino inmediato {{ $esBase ? '' : '*' }}</label>
                            <select id="id_unidad_fraccionamiento" name="id_unidad_fraccionamiento" @required(! $esBase) @disabled($estructuraProtegida) @error('id_unidad_fraccionamiento') aria-invalid="true" @enderror>
                                <option value="">{{ $esBase ? 'La unidad base no se fracciona' : 'Selecciona una presentación del producto' }}</option>
                                @foreach($producto->unidadesComerciales as $destino)
                                    @if(! $editando || (string) $destino->getKey() !== (string) $unidad->getKey())
                                        <option value="{{ $destino->getKey() }}" @selected((string) ($estructuraProtegida ? $unidad->id_unidad_fraccionamiento : $valor('id_unidad_fraccionamiento', $unidad?->id_unidad_fraccionamiento)) === (string) $destino->getKey())>{{ $destino->nombre }} · factor {{ $destino->factor_conversion_base }} · {{ $destino->estado }}</option>
                                    @endif
                                @endforeach
                            </select>
                            @if($estructuraProtegida)<input type="hidden" name="id_unidad_fraccionamiento" value="{{ $unidad->id_unidad_fraccionamiento }}">@endif
                            @error('id_unidad_fraccionamiento')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    <p class="catalog-form-help">Frascos, tubos y envases se cuentan completos. El contenido en mL o gramos no define el factor comercial.</p>
                </section>
                <section class="catalog-panel" aria-labelledby="disponibilidad-heading">
                    <h2 id="disponibilidad-heading">Estado y disponibilidad comercial</h2>
                    @if($editando)
                        @php
                            $operacionesAprobadas = match ($politica['operaciones'] ?? null) {
                                ['compra', 'venta'] => 'compra y venta', ['compra'] => 'solo compra', ['venta'] => 'solo venta', default => 'sin compra ni venta',
                            };
                        @endphp
                        <div class="catalog-form-grid">
                            <div class="catalog-field"><label for="estado">Estado *</label><select id="estado" name="estado" required @error('estado') aria-invalid="true" @enderror><option value="INACTIVO" @selected($valor('estado', $unidad->estado) === 'INACTIVO')>INACTIVO</option><option value="ACTIVO" @selected($valor('estado', $unidad->estado) === 'ACTIVO')>ACTIVO</option></select>@error('estado')<p class="field-error">{{ $message }}</p>@enderror</div>
                            <div class="catalog-field"><label for="tipo_envase_primario">Tipo de envase primario</label><select id="tipo_envase_primario" name="tipo_envase_primario" aria-describedby="ayuda-envase" @error('tipo_envase_primario') aria-invalid="true" @enderror><option value="">Elige cómo viene la unidad base</option>@foreach($envases as $clave => $nombreEnvase)<option value="{{ $clave }}" @selected($valor('tipo_envase_primario', $envase) === $clave)>{{ $nombreEnvase }}</option>@endforeach</select><p class="catalog-form-help" id="ayuda-envase">Se aplica a todo el producto. Es necesario para activar o habilitar.</p>@error('tipo_envase_primario')<p class="field-error">{{ $message }}</p>@enderror</div>
                            @foreach(['habilitada_compra' => 'Habilitada para compra', 'habilitada_venta' => 'Habilitada para venta'] as $campo => $etiqueta)
                                <div class="catalog-field"><input type="hidden" name="{{ $campo }}" value="0"><label class="catalog-check" for="{{ $campo }}"><input id="{{ $campo }}" name="{{ $campo }}" type="checkbox" value="1" @checked((string) $valor($campo, (int) $unidad->{$campo}) === '1')> {{ $etiqueta }}</label>@error($campo)<p class="field-error">{{ $message }}</p>@enderror</div>
                            @endforeach
                        </div>
                        <p class="catalog-form-help">Al guardar, el sistema aprueba esta presentación con el tipo de envase elegido y comprueba sus existencias. Para vender necesita precio.</p>
                        <p class="catalog-form-help" data-approval-status>Aprobación: {{ $politica === null ? 'pendiente. Elige el tipo de envase y marca lo que quieras habilitar.' : $envases[$politica['tipo_envase_primario']].' · '.$operacionesAprobadas.' · versión '.$politica['version'].'.' }}</p>
                    @else
                        <dl class="catalog-info-grid"><div><dt>Estado inicial</dt><dd>INACTIVO</dd></div><div><dt>Compra</dt><dd>Deshabilitada</dd></div><div><dt>Venta</dt><dd>Deshabilitada</dd></div></dl>
                        <p class="catalog-form-help">Después de registrarla, edítala para activarla y habilitarla.</p>
                    @endif
                </section>
                <div class="catalog-form-footer"><p data-product-form-status role="status" aria-live="polite">Sin cambios pendientes</p><div><a class="catalog-button-secondary" href="{{ route('catalogo.productos.show', $producto) }}">Cancelar</a><button class="catalog-button" type="submit" data-product-submit>{{ $editando ? 'Guardar presentación' : 'Registrar presentación inactiva' }}</button></div></div>
            </form>
        </main>
    </div>
</x-layouts.app>
