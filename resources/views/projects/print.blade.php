@php
    $fabrication = $order && $order['kind'] === 'fabrication';
    $delivery = $order && $order['kind'] === 'delivery';
    $title = $fabrication ? 'Orden de fabricación' : ($delivery ? 'Orden de entrega' : ($receipt ? 'Recibo interno de pago' : 'Cotización'));
    $number = $order['number'] ?? ($receipt ? 'REC-'.str_pad((string) $receipt->id, 6, '0', STR_PAD_LEFT) : $quote['reference']);
    $date = fn ($value) => $value ? substr((string) $value, 0, 10) : '—';
    $money = fn ($value) => 'L '.number_format((float) $value, 2);
    $quantity = fn ($value) => $value === null ? '—' : rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
    $sections = collect($lines)->groupBy('section');
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} {{ $number }}</title>
    <style>
        * { box-sizing: border-box } body { color: #17242c; font: 14px/1.35 Arial, sans-serif; margin: 1.5rem auto; max-width: 58rem; padding: 0 1rem }
        header { display:flex; align-items:center; gap:1rem; border-bottom:2px solid #20535d; padding-bottom:.75rem }
        header img { width: 8rem; height: auto } h1 { font-size:1.5rem; margin-bottom:.25rem } header p { margin:.12rem 0 }
        .details { display:grid; grid-template-columns:repeat(2,1fr); gap:.25rem 1rem; margin:1rem 0 }
        table { border-collapse: collapse; width: 100%; margin: 1rem 0 } td,th { padding:.42rem; border:1px solid #aeb8bc; text-align:left; vertical-align:top }
        thead, .group td { background:#e8eff0; font-weight:bold } .number { text-align:right; white-space:nowrap }
        .signatures { display:flex; justify-content:space-around; gap:2rem; margin-top:4rem } .signatures div { min-width:35%; border-top:1px solid; text-align:center }
        .notes { white-space:pre-wrap } .notice { font-weight:bold } .controls { margin-bottom:1rem; text-align:right } tr { break-inside:avoid }
        @media print { @page { margin: 14mm } body { max-width:none; margin:0; padding:0; font-size:11px } .controls { display:none } thead { display:table-header-group } .signatures { break-inside:avoid } }
    </style>
</head>
<body>
    <div class="controls"><button type="button" id="print">Imprimir / Guardar PDF</button></div>
    <header>
        <img src="{{ asset('branding/vidrieria-maradiaga.jpg') }}" alt="Vidriería Maradiaga" width="409" height="227">
        <div><strong>VIDRIERÍA MARADIAGA</strong>
            <p>Col. Julio Midence, Choluteca</p><p>RTN 07141998002776</p>
            <p>vidreriamaradiaga@gmail.com</p>
        </div>
    </header>
    <h1>{{ $title }} {{ $number }}</h1>
    @if ($order && $order['status'] === 'cancelled')<p class="notice">ORDEN ANULADA</p>@endif
    @if (!$order)<p class="notice">{{ $receipt ? 'Recibo interno sin validez fiscal' : 'Cotización sin validez fiscal' }}</p>@endif
    <div class="details">
        <div><strong>Referencia comercial</strong> {{ $quote['reference'] }}</div>
        <div><strong>Fecha</strong> {{ $date($order['issued_on'] ?? $receipt?->paid_on ?? $quote['issued_on']) }}</div>
        <div><strong>Cliente</strong> {{ $quote['customer']['name'] }}</div>
        <div><strong>Proyecto</strong> {{ $quote['name'] }}</div>
        <div><strong>{{ $delivery ? 'Domicilio de entrega' : 'Lugar de la obra' }}</strong> {{ $quote['site'] }}</div>
        <div><strong>Sucursal</strong> {{ $quote['branch'] === 'SL' ? 'San Lorenzo' : 'Choluteca' }}</div>
        <div><strong>Vendedor</strong> {{ $quote['seller'] }} {{ $quote['seller_phone'] ?? '' }}</div>
        @if (!$receipt && !$order)<div><strong>Válida hasta</strong> {{ $date($quote['expires_on']) }}</div>@endif
        @if (!$receipt && !$delivery)<div><strong>Fecha límite de entrega</strong> {{ $date($order['due_on'] ?? $quote['due_on']) }}</div>@endif
        @if ($order)<div><strong>{{ $fabrication ? 'Fabricador' : 'Encargado de entrega' }}</strong> {{ $order['responsible'] }}</div>@endif
    </div>
    @if ($receipt)
        <p><strong>Importe recibido</strong> {{ $money($receipt->amount) }}</p>
        <p><strong>Medio de pago</strong> {{ ['cash'=>'Efectivo','bank_transfer'=>'Transferencia','card'=>'Tarjeta','check'=>'Cheque','other'=>'Otro'][$receipt->method] ?? $receipt->method }}</p>
        @if($receipt->reference)<p><strong>Referencia del pago</strong> {{ $receipt->reference }}</p>@endif
    @else
        <table>
            <thead><tr>
                @if (!$order)<th>Ítem</th>@endif
                @if ($delivery)<th>Cantidad</th>@endif
                <th>Descripción</th>
                @if (!$delivery)<th>Ancho</th><th>Alto</th><th>Cantidad</th>@endif
                @if (!$order)<th>Precio unitario</th><th>Subtotal</th>@endif
            </tr></thead>
            <tbody>
                @php $index = 0; @endphp
                @foreach ($sections as $section => $items)
                    <tr class="group"><td colspan="{{ !$order ? 7 : ($delivery ? 2 : 4) }}">{{ $section }}</td></tr>
                    @foreach ($items as $line)
                        <tr>
                            @if (!$order)<td>{{ ++$index }}</td>@endif
                            @if ($delivery)<td class="number">{{ $quantity($line->quantity) }}</td>@endif
                            <td>{{ $line->description }}</td>
                            @if (!$delivery)
                                <td class="number">{{ $quantity($line->width) }} {{ $line->width !== null ? $line->measure_unit : '' }}</td>
                                <td class="number">{{ $quantity($line->height) }} {{ $line->height !== null ? $line->measure_unit : '' }}</td>
                                <td class="number">{{ $quantity($line->quantity) }}</td>
                            @endif
                            @if (!$order)<td class="number">{{ $money($line->unit_price) }}</td><td class="number">{{ $money($line->subtotal) }}</td>@endif
                        </tr>
                    @endforeach
                @endforeach
                @if (!$order)<tr><th colspan="6" class="number">Total</th><th class="number">{{ $money($quote['total']) }}</th></tr>@endif
            </tbody>
        </table>
    @endif
    @if ($delivery)
        <p><strong>Observaciones de entrega</strong></p>
        <p class="notes">{{ $order['completion_notes'] ?: ($order['notes'] ?: '________________________________________________________________________________') }}</p>
        @if ($order['received_by'])<p>Conformidad registrada el {{ $date($order['completed_on']) }} por {{ $order['received_by'] }}.</p>@endif
        <p>El cliente o su representante confirma la recepción e inspección de las partidas y cantidades indicadas. Cualquier diferencia, daño visible o faltante debe consignarse en observaciones.</p>
        <div class="signatures"><div>Recibí conforme</div><div>Encargado de entrega</div></div>
    @elseif (!$receipt && ($order['notes'] ?? $quote['notes'] ?? null))
        <p><strong>Observaciones</strong></p><p class="notes">{{ $order ? $order['notes'] : $quote['notes'] }}</p>
    @endif
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">document.getElementById('print').addEventListener('click', () => window.print());</script>
</body>
</html>
