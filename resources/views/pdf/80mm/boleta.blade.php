@php
    $logoPath = public_path('logo_factura.png');
    $logoBase64 = file_exists($logoPath) ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoPath)) : null;
    $monedaSimbolo = ($totales['moneda'] ?? $document->moneda ?? 'PEN') === 'USD' ? 'US$' : 'S/';
    $monedaNombre = ($totales['moneda_nombre'] ?? 'SOLES') . ' (' . ($totales['moneda'] ?? $document->moneda ?? 'PEN') . ')';
    $numeroFormato = $document->numero_completo ?? ($document->serie . '-' . str_pad((string) $document->correlativo, 6, '0', STR_PAD_LEFT));
    $formaPago = strtoupper((string) ($document->forma_pago_tipo ?? 'CONTADO'));
    $opGravadas = (float) ($document->mto_oper_gravadas ?? $totales['subtotal'] ?? 0);
    $opInafectas = (float) ($document->mto_oper_inafectas ?? 0);
    $opExoneradas = (float) ($document->mto_oper_exoneradas ?? 0);
    $mtoIgv = (float) ($document->mto_igv ?? $totales['igv'] ?? 0);
    $mtoTotal = (float) ($document->mto_imp_venta ?? $totales['total'] ?? 0);
    $docTipoCliente = ((string) ($client['tipo_documento'] ?? '1')) === '6' ? 'RUC' : 'DNI';
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<title>{{ $tipo_documento_nombre ?? 'BOLETA DE VENTA ELECTRÓNICA' }} {{ $numeroFormato }}</title>
<style>
  @page { margin: 4mm 4mm 5mm 4mm; }
  * { box-sizing: border-box; }
  body {
    font-family: DejaVu Sans, Arial, Helvetica, sans-serif;
    color: #0f172a;
    font-size: 7.6pt;
    line-height: 1.35;
    margin: 0;
    padding: 0;
  }
  .top-bar {
    height: 3.5px;
    background: #166534;
    margin-bottom: 8px;
  }
  .center { text-align: center; }
  .logo-img {
    height: 26px;
    width: auto;
    margin-bottom: 5px;
  }
  .emisor-name {
    font-size: 8.6pt;
    font-weight: bold;
    color: #0f291e;
  }
  .emisor-sub {
    font-size: 7pt;
    color: #475569;
    margin-top: 2px;
    line-height: 1.35;
  }
  .dash {
    border: none;
    border-top: 1px dashed #64748b;
    margin: 7px 0;
  }
  .doc-banner {
    text-align: center;
    padding: 5px 6px;
    background: #f0fdf4;
    border: 1px solid #86efac;
    border-radius: 3px;
  }
  .doc-banner .t {
    font-size: 7.8pt;
    font-weight: bold;
    color: #14532d;
  }
  .doc-banner .n {
    font-size: 9.8pt;
    font-weight: bold;
    color: #0f172a;
    margin-top: 1px;
  }
  table { border-collapse: collapse; width: 100%; }
  .meta-table td {
    font-size: 7.2pt;
    padding: 1.5px 0;
    vertical-align: top;
  }
  .meta-table td.k {
    font-weight: bold;
    color: #334155;
    width: 78px;
    padding-right: 4px;
    white-space: nowrap;
  }
  .items-table th {
    border-bottom: 1.2px solid #0f291e;
    padding: 3px 1.5px;
    text-align: left;
    font-size: 6.8pt;
    font-weight: bold;
    text-transform: uppercase;
    color: #0f291e;
  }
  .items-table th.r, .items-table td.r {
    text-align: right;
    white-space: nowrap;
  }
  .items-table td {
    font-size: 7.1pt;
    padding: 3.5px 1.5px;
    border-bottom: 1px dotted #cbd5e1;
    vertical-align: top;
  }
  .item-code {
    display: block;
    font-size: 6.1pt;
    color: #64748b;
  }
  .totals-table td {
    font-size: 7.4pt;
    padding: 2px 0;
  }
  .totals-table td.r {
    text-align: right;
    font-weight: bold;
    white-space: nowrap;
  }
  .totals-table tr.grand td {
    padding-top: 4px;
    font-size: 8.8pt;
    font-weight: bold;
    color: #0f291e;
    border-top: 1.2px solid #0f291e;
  }
  .letras {
    margin-top: 6px;
    font-size: 6.8pt;
    font-weight: bold;
    color: #14532d;
    text-align: center;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    padding: 4px 5px;
    border-radius: 3px;
  }
  .qr-wrap {
    text-align: center;
    margin-top: 8px;
  }
  .qr-img {
    width: 82px;
    height: 82px;
    border: 1px solid #e2e8f0;
    padding: 2px;
  }
  .legal {
    margin-top: 6px;
    font-size: 6.4pt;
    color: #64748b;
    text-align: center;
    line-height: 1.35;
  }
  .thanks {
    margin-top: 6px;
    text-align: center;
    font-size: 7.4pt;
    font-weight: bold;
    color: #166534;
  }
</style>
</head>
<body>
  <div class="top-bar"></div>

  <div class="center">
    @if($logoBase64)
      <img src="{{ $logoBase64 }}" alt="Valle Fresco" class="logo-img"><br>
    @endif
    <div class="emisor-name">{{ strtoupper($company->razon_social ?? 'DISTRIBUIDORA VALLE FRESCO S.A.C.') }}</div>
    <div class="emisor-sub">
      R.U.C.: {{ $company->ruc ?? '' }}<br>
      @if(!empty($company->direccion))
        {{ $company->direccion }}<br>
      @endif
      @if(!empty($company->telefono))Tel: {{ $company->telefono }}@endif
      @if(!empty($company->telefono) && !empty($company->email)) &middot; @endif
      @if(!empty($company->email)){{ $company->email }}@endif
    </div>
  </div>

  <hr class="dash">

  <div class="doc-banner">
    <div class="t">BOLETA DE VENTA ELECTRÓNICA</div>
    <div class="n">{{ $numeroFormato }}</div>
  </div>

  <hr class="dash">

  <table class="meta-table">
    <tr><td class="k">Fecha Emisión:</td><td>{{ $fecha_emision }}</td></tr>
    <tr><td class="k">Moneda:</td><td>{{ $monedaNombre }}</td></tr>
    <tr><td class="k">Forma de Pago:</td><td>{{ $formaPago }}</td></tr>
    <tr><td class="k">Cliente:</td><td>{{ $client['razon_social'] ?? 'CLIENTE' }}</td></tr>
    <tr><td class="k">{{ $docTipoCliente }}:</td><td>{{ $client['numero_documento'] ?? 'N/A' }}</td></tr>
  </table>

  <hr class="dash">

  <table class="items-table">
    <thead>
      <tr>
        <th style="width: 38px;">Cant.</th>
        <th>Descripción</th>
        <th class="r" style="width: 36px;">P. Unit.</th>
        <th class="r" style="width: 40px;">Total</th>
      </tr>
    </thead>
    <tbody>
      @foreach($detalles as $item)
        @php
          $cant = (float) ($item['cantidad'] ?? 0);
          $cantTexto = fmod($cant, 1.0) === 0.0 ? (string) (int) $cant : number_format($cant, 2);
          $pUnit = isset($item['mto_precio_unitario'])
              ? (float) $item['mto_precio_unitario']
              : (isset($item['precio_con_igv']) ? (float) $item['precio_con_igv'] : round(((float) ($item['mto_valor_unitario'] ?? 0)) * (1 + ((float) ($item['porcentaje_igv'] ?? 18)) / 100), 2));
          $totalLinea = round($cant * $pUnit, 2);
        @endphp
        <tr>
          <td style="white-space: nowrap;">{{ $cantTexto }} {{ $item['unidad'] ?? 'NIU' }}</td>
          <td>
            {{ $item['descripcion'] ?? '' }}
            @if(!empty($item['codigo']))
              <span class="item-code">{{ $item['codigo'] }}</span>
            @endif
          </td>
          <td class="r">{{ number_format($pUnit, 2) }}</td>
          <td class="r">{{ number_format($totalLinea, 2) }}</td>
        </tr>
      @endforeach
    </tbody>
  </table>

  <hr class="dash">

  <table class="totals-table">
    <tr><td>OP. GRAVADA</td><td class="r">{{ $monedaSimbolo }} {{ number_format($opGravadas, 2) }}</td></tr>
    @if($opExoneradas > 0)
      <tr><td>OP. EXONERADA</td><td class="r">{{ $monedaSimbolo }} {{ number_format($opExoneradas, 2) }}</td></tr>
    @endif
    @if($opInafectas > 0)
      <tr><td>OP. INAFECTA</td><td class="r">{{ $monedaSimbolo }} {{ number_format($opInafectas, 2) }}</td></tr>
    @endif
    <tr><td>IGV (18%)</td><td class="r">{{ $monedaSimbolo }} {{ number_format($mtoIgv, 2) }}</td></tr>
    <tr class="grand"><td>TOTAL A PAGAR</td><td class="r">{{ $monedaSimbolo }} {{ number_format($mtoTotal, 2) }}</td></tr>
  </table>

  <div class="letras">SON: {{ strtoupper($total_en_letras ?? '') }} {{ strtoupper($totales['moneda_nombre'] ?? 'SOLES') }}</div>

  @if(!empty($qr_code))
    <div class="qr-wrap">
      <img src="{{ $qr_code }}" alt="Código QR SUNAT" class="qr-img">
    </div>
  @endif

  <div class="legal">
    Representación impresa de la Boleta de Venta Electrónica.<br>
    Autorizado mediante R.S. N° 097-2012/SUNAT.<br>
    Consulte su comprobante en el portal oficial de SUNAT.
  </div>
  <div class="thanks">¡Gracias por su compra en Valle Fresco!</div>
</body>
</html>
