<x-layouts.app :title="$producto->nombre">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="catalogo" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('dashboard') }}">Panel</a><span aria-hidden="true">/</span><a href="{{ route('catalogo.productos.index') }}">Catálogo</a><span aria-hidden="true">/</span><span>Ficha del producto</span></nav>
            <header class="catalog-heading">
                <div><p class="catalog-eyebrow">FICHA DEL PRODUCTO</p><h1>{{ $producto->nombre }}</h1><p>{{ $producto->concentracion }} · {{ $producto->formaFarmaceutica?->nombre }}</p></div>
                <div class="catalog-heading-actions"><span @class(['catalog-status', 'is-active' => $producto->estado === 'ACTIVO', 'is-inactive' => $producto->estado === 'INACTIVO'])>{{ $producto->estado === 'ACTIVO' ? 'Activo' : 'Inactivo' }}</span><a class="catalog-button-secondary" href="{{ route('catalogo.productos.edit', $producto) }}">Editar producto</a></div>
            </header>
            @if(session('status'))<div class="catalog-success" role="status"><x-icon name="check" class="size-5" /><span>{{ session('status') }}</span></div>@endif
            <div class="catalog-detail-grid">
                <section class="catalog-panel" aria-labelledby="information-heading">
                    <h2 id="information-heading">Información del producto</h2>
                    <dl class="catalog-info-grid">
                        <div><dt>Concentración</dt><dd>{{ $producto->concentracion }}</dd></div>
                        <div><dt>Contenido</dt><dd>{{ $producto->contenido }}</dd></div>
                        <div><dt>Forma farmacéutica</dt><dd>{{ $producto->formaFarmaceutica?->nombre }}</dd></div>
                        <div><dt>Unidad de medida</dt><dd>{{ $producto->medida?->nombre }} ({{ $producto->medida?->sigla }})</dd></div>
                        <div><dt>Categoría</dt><dd>{{ $producto->categoria?->nombre }}@if($producto->categoria?->estado === 'INACTIVO')<span class="catalog-secondary">Categoría inactiva</span>@endif</dd></div>
                        <div><dt>Fecha de vencimiento</dt><dd>{{ $producto->requiere_vencimiento ? 'Requerida para sus lotes' : 'No requerida' }}</dd></div>
                        <div><dt>Stock mínimo</dt><dd>{{ $producto->stock_minimo }} <span class="catalog-secondary">En unidades base</span></dd></div>
                    </dl>
                    <div class="catalog-description"><h3>Descripción</h3><p>{{ $producto->descripcion ?? 'Sin descripción registrada.' }}</p></div>
                </section>
                <section class="catalog-panel catalog-base-panel" aria-labelledby="base-heading">
                    <span class="catalog-base-icon"><x-icon name="check" class="size-7" /></span>
                    <p class="catalog-eyebrow">CONTROL DE CANTIDADES</p><h2 id="base-heading">Unidad base</h2>
                    <strong class="catalog-base-name">{{ $producto->unidadBase?->nombre ?? 'Sin configurar' }}</strong>
                    <p>Los factores de conversión se expresan respecto a esta presentación.</p>
                    @if($producto->unidadBase)
                        <dl class="catalog-base-details"><div><dt>Factor</dt><dd>{{ $producto->unidadBase->factor_conversion_base }}</dd></div><div><dt>Sigla</dt><dd>{{ $producto->unidadBase->sigla }}</dd></div><div><dt>Estado</dt><dd>{{ $producto->unidadBase->estado }}</dd></div></dl>
                    @endif
                </section>
            </div>
            <section class="catalog-results" aria-labelledby="presentations-heading">
                <div class="catalog-results-heading"><h2 id="presentations-heading">Presentaciones comerciales</h2><span>{{ $producto->unidadesComerciales->count() }} presentaciones</span><a class="catalog-button-secondary" href="{{ route('catalogo.unidades.create', $producto) }}">Nueva presentación</a></div>
                @if($producto->unidadBase)
                    <div class="catalog-results-heading"><p><strong>Existencia total en unidades de {{ $producto->unidadBase->nombre }}: {{ $totalFisico }}</strong></p>
                        <a class="catalog-field-link" href="{{ route('catalogo.unidades.edit', ['producto' => $producto, 'unidad' => $producto->unidadBase]).'#precio_venta' }}">Calcular precios de venta por unidad</a>
                    </div>
                @endif
                <div class="catalog-results-heading"><p class="catalog-form-help">El total incluye las unidades dentro de los empaques. Si solo quedan cajas cerradas, puedes tener cero unidades sueltas y venderlas al abrir una caja aprobada. La existencia física cuenta cajas cerradas, blísteres completos y unidades sueltas tal como están registrados. Puede incluir lotes bloqueados o vencidos. Consulta Inventario para ver el detalle por lote.</p></div>
                <div class="catalog-table-scroll" role="region" aria-label="Presentaciones del producto" tabindex="0">
                    <table class="catalog-table catalog-presentations"><thead><tr><th scope="col">Presentación</th><th scope="col">Factor base</th><th scope="col">Existencia física</th><th scope="col">Estado</th><th scope="col">Compra</th><th scope="col">Venta</th><th scope="col">Precio de venta</th><th scope="col">Código de barras</th><th scope="col">Fracciona en</th><th scope="col">Administración</th></tr></thead><tbody>
                        @forelse($producto->unidadesComerciales as $unidad)
                            <tr><td><strong>{{ $unidad->nombre }}</strong><span class="catalog-secondary">{{ $unidad->sigla }}</span>@if($unidad->es_unidad_base)<span class="catalog-pill is-base">Unidad base</span>@endif</td>
                                <td>{{ $unidad->factor_conversion_base }}</td><td>{{ $existencias[$unidad->getKey()]['cantidad'] }}</td><td>{{ $unidad->estado }}</td><td>{{ $unidad->habilitada_compra ? 'Sí' : 'No' }}</td><td>{{ $unidad->habilitada_venta ? 'Sí' : 'No' }}</td><td>{{ $unidad->precio_venta === null ? 'Sin precio' : \App\Support\Importe::mostrar($unidad->precio_venta) }}</td>
                                <td class="catalog-code">{{ $unidad->cod_barra ?? 'Sin código' }}</td><td>{{ $producto->unidadesComerciales->firstWhere('id_unidad_comercial', $unidad->id_unidad_fraccionamiento)?->nombre ?? '—' }}</td><td><a class="catalog-link" href="{{ route('catalogo.unidades.edit', ['producto' => $producto, 'unidad' => $unidad]) }}">Editar presentación</a></td></tr>
                        @empty
                            <tr><td colspan="10">No hay presentaciones asociadas.</td></tr>
                        @endforelse
                    </tbody></table>
                </div>
            </section>
            <div class="catalog-heading-actions"><a class="catalog-button-secondary" href="{{ route('inventario.productos.show',$producto) }}">Consultar inventario y lotes</a><a class="catalog-back" href="{{ route('catalogo.productos.index') }}"><x-icon name="arrow-right" class="size-4" />Volver al catálogo</a></div>
        </main>
    </div>
</x-layouts.app>
