<x-layouts.app :title="'Cliente · '.$cliente->nombre">
    <div class="dashboard-page catalog-page">
        <x-admin-header active="ventas" />
        <main id="main-content" class="catalog-main">
            <nav class="catalog-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('ventas.index') }}">Ventas</a><span aria-hidden="true">/</span><a href="{{ route('ventas.clientes.admin.index') }}">Clientes</a><span aria-hidden="true">/</span><span>{{ $cliente->nombre }} {{ $cliente->apellido }}</span></nav>
            <header class="catalog-heading">
                <div><p class="catalog-eyebrow">DATOS DEL CLIENTE</p><h1>{{ $cliente->nombre }} {{ $cliente->apellido }}</h1><p>{{ $cliente->ci ? 'CI '.$cliente->ci : 'Sin CI registrado' }}</p></div>
                <div class="catalog-heading-actions">
                    <a class="catalog-button-secondary" href="{{ route('ventas.index', ['id_cliente' => $cliente->getKey()]) }}">Ver todas sus ventas</a>
                    @unless($cliente->esReservado())<a class="catalog-button" href="{{ route('ventas.clientes.admin.edit', $cliente) }}">Editar cliente</a>@endunless
                </div>
            </header>
            @include('inventario.avisos')
            @if(is_array(session('cliente_guardado')))
                <script type="application/json" data-client-saved>@json(session('cliente_guardado'))</script>
                <div class="catalog-notice" role="status" data-client-saved-notice hidden><strong>Cliente seleccionado en la venta</strong><p>La venta que dejaste abierta ya tiene a este cliente. Puedes cerrar esta pestaña y continuar allí.</p></div>
            @endif
            @if($cliente->esReservado())
                <div class="catalog-notice"><strong>Registro reservado</strong><p>Ventas usa este registro cuando no se identifica al cliente. No se edita ni se elimina desde aquí.</p></div>
            @endif
            <section class="catalog-panel"><dl class="catalog-info-grid">
                @foreach(['nombre' => 'Nombre', 'apellido' => 'Apellido', 'ci' => 'CI', 'telefono' => 'Teléfono', 'direccion' => 'Dirección'] as $campo => $etiqueta)
                    <div><dt>{{ $etiqueta }}</dt><dd>{{ $cliente->{$campo} ?? 'No indicado' }}</dd></div>
                @endforeach
                <div><dt>Ventas registradas</dt><dd>{{ $cliente->ventas_count }}</dd></div>
            </dl></section>
            <section class="catalog-results" aria-labelledby="ventas-heading">
                <div class="catalog-results-heading"><h2 id="ventas-heading">Últimas ventas</h2><span>{{ $ventas->count() }} de {{ $cliente->ventas_count }}</span></div>
                @if($ventas->isEmpty())
                    <p class="catalog-empty">Este cliente aún no tiene ventas.</p>
                @else
                    <div class="catalog-table-scroll" role="region" aria-label="Últimas ventas del cliente" tabindex="0">
                        <table class="catalog-table"><thead><tr><th scope="col">Comprobante</th><th scope="col">Fecha y hora local</th><th scope="col">Total Bs</th><th scope="col">Estado</th><th scope="col">Consulta</th></tr></thead><tbody>
                            @foreach($ventas as $venta)
                                <tr><td><strong>{{ $venta->nro_comprobante }}</strong></td><td>{{ $venta->fecha->format('d/m/Y') }} {{ $venta->hora }}</td><td>{{ \App\Support\Importe::mostrar($venta->monto_total) }}</td><td>{{ $venta->estado }}</td><td><a class="catalog-link" href="{{ route('ventas.show', $venta) }}">Ver venta</a></td></tr>
                            @endforeach
                        </tbody></table>
                    </div>
                @endif
            </section>
            @if(! $cliente->esReservado() && (int) $cliente->ventas_count === 0)
                <section class="catalog-panel"><details><summary class="catalog-secondary">Eliminar cliente sin ventas</summary><p class="catalog-secondary">La eliminación es permanente.</p><form method="POST" action="{{ route('ventas.clientes.admin.destroy', $cliente) }}">@csrf @method('DELETE')<button class="catalog-button-secondary" type="submit" aria-label="Confirmar eliminación de {{ $cliente->nombre }} {{ $cliente->apellido }}">Confirmar eliminación</button></form></details></section>
            @elseif(! $cliente->esReservado())
                <p class="catalog-secondary">No se elimina: tiene ventas registradas.</p>
            @endif
        </main>
    </div>
</x-layouts.app>
