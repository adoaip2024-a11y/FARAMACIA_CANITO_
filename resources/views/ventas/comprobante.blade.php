@php
    $cliente = trim($venta->cliente->nombre.' '.($venta->cliente->apellido ?? ''));
    $atendio = $venta->usuario?->empleado?->fullName() ?? $venta->usuario?->login ?? 'No registrado';
    $valida = $venta->estado === 'CONFIRMADA';
@endphp
<x-layouts.app :title="'Comprobante '.$venta->nro_comprobante">
    <div class="receipt-page">
        <div class="receipt-toolbar">
            <a class="catalog-button-secondary" href="{{ route('ventas.show', $venta) }}">Volver a la venta</a>
            <p id="receipt-help">Se abrirá la ventana de impresión: en «Destino» elige «Guardar como PDF».</p>
            <button type="button" class="catalog-button" data-print aria-describedby="receipt-help">Guardar como PDF</button>
        </div>

        <main id="main-content">
            <article class="receipt-sheet" aria-labelledby="receipt-title">
                <header class="receipt-header">
                    <div class="receipt-brand">
                        <x-brand-logo class="receipt-logo" />
                        <div>
                            <p class="receipt-pharmacy">FARMACIA CANITO</p>
                            <h1 id="receipt-title">Comprobante de venta</h1>
                        </div>
                    </div>
                    <dl class="receipt-meta">
                        <div><dt>N.º de comprobante</dt><dd>{{ $venta->nro_comprobante }}</dd></div>
                        <div><dt>Fecha</dt><dd>{{ $venta->fecha->format('d/m/Y') }}</dd></div>
                        <div><dt>Hora</dt><dd>{{ $venta->hora }}</dd></div>
                    </dl>
                </header>

                @unless ($valida)
                    <p class="receipt-warning" role="status">Esta venta está en estado {{ $venta->estado }}. Este comprobante no es válido.</p>
                @endunless

                <dl class="receipt-parties">
                    <div><dt>Cliente</dt><dd>{{ $cliente }}</dd></div>
                    <div><dt>CI</dt><dd>{{ $venta->cliente->ci ?? 'No indicado' }}</dd></div>
                    <div><dt>Atendido por</dt><dd>{{ $atendio }}</dd></div>
                </dl>

                <table class="receipt-table">
                    <caption class="sr-only">Productos vendidos</caption>
                    <thead>
                        <tr><th scope="col">Cant.</th><th scope="col">Descripción</th><th scope="col" class="receipt-amount">Precio unitario Bs</th><th scope="col" class="receipt-amount">Subtotal Bs</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($venta->detalles as $detalle)
                            <tr>
                                <td class="receipt-quantity">{{ $detalle->cantidad }}</td>
                                <td>
                                    <strong>{{ $detalle->unidadComercial->producto->nombre }} {{ $detalle->unidadComercial->producto->concentracion }}</strong>
                                    <span class="receipt-secondary">{{ $detalle->unidadComercial->nombre }}</span>
                                    @foreach ($detalle->asignacionesLote as $asignacion)
                                        <span class="receipt-secondary">Lote {{ $asignacion->lote->codigo_lote }}@if ($asignacion->lote->fecha_vencimiento) · vence {{ $asignacion->lote->fecha_vencimiento->format('d/m/Y') }}@endif</span>
                                    @endforeach
                                </td>
                                <td class="receipt-amount">{{ \App\Support\Importe::mostrar($detalle->precio_unitario) }}</td>
                                <td class="receipt-amount">{{ \App\Support\Importe::mostrar($detalle->subtotal) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr><th scope="row" colspan="3">Total Bs</th><td class="receipt-amount">{{ \App\Support\Importe::mostrar($venta->monto_total) }}</td></tr>
                    </tfoot>
                </table>

                <section class="receipt-payments" aria-labelledby="receipt-payments-title">
                    <h2 id="receipt-payments-title">Forma de pago</h2>
                    <table class="receipt-table">
                        <thead>
                            <tr><th scope="col">Método</th><th scope="col">Referencia</th><th scope="col" class="receipt-amount">Monto Bs</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($venta->pagos as $pago)
                                <tr>
                                    <td>{{ $pago->tipoPago->nombre }}</td>
                                    <td>{{ $pago->referencia_pago ?? '—' }}</td>
                                    <td class="receipt-amount">{{ \App\Support\Importe::mostrar($pago->monto) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </section>

                <footer class="receipt-footer">
                    <p>Gracias por su compra.</p>
                    <p>Comprobante interno de venta. No reemplaza a la factura. Emitido el {{ $emitido->format('d/m/Y') }} a las {{ $emitido->format('H:i') }}.</p>
                </footer>
            </article>
        </main>
    </div>
</x-layouts.app>
