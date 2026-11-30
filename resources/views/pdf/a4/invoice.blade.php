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
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<title>{{ $tipo_documento_nombre ?? 'FACTURA ELECTRÓNICA' }} {{ $numeroFormato }}</title>
<style>
  @page { margin: 14mm 14mm 15mm 14mm; }
  * { box-sizing: border-box; }
  body {
    font-family: DejaVu Sans, Arial, Helvetica, sans-serif;
    color: #0f172a;
    font-size: 9.5pt;
    line-height: 1.4;
    margin: 0;
    padding: 0;
  }
  .top-bar {
    height: 5px;
    background: #166534;
    margin-bottom: 14px;
  }
  table { border-collapse: collapse; width: 100%; }
  .header-table td { vertical-align: top; }
  .logo-img { height: 42px; width: auto; margin-bottom: 6px; }
  .company-name {
    font-size: 11.5pt;
    font-weight: bold;
    color: #0f291e;
    margin-bottom: 3px;
  }
  .company-meta {
    font-size: 8.5pt;
    color: #475569;
    line-height: 1.45;
  }
  .ruc-box {
    border: 2px solid #166534;
    border-radius: 5px;
    text-align: center;
    width: 215px;
  }
  .ruc-box .ruc-line {
    font-size: 10.5pt;
    font-weight: bold;
    color: #0f291e;
    padding: 7px 8px 6px 8px;
    background: #ffffff;
  }
  .ruc-box .doc-type {
    background: #166534;
    color: #ffffff;
    font-size: 9.8pt;
    font-weight: bold;
    padding: 6px 8px;
    letter-spacing: 0.3px;
  }
  .ruc-box .doc-num {
    font-size: 12pt;
    font-weight: bold;
    color: #0f172a;
    background: #f0fdf4;
    padding: 7px 8px;
  }
  .divider {
    border: none;
    border-top: 1.5px solid #e2e8f0;
    margin: 12px 0;
  }
  .client-box {
    background: #f8fafc;
    border: 1px solid #cbd5e1;
    border-radius: 4px;
    padding: 9px 12px;
    margin-bottom: 14px;
  }
  .client-table td {
    font-size: 8.8pt;
    padding: 2.5px 4px;
    vertical-align: top;
  }
  .client-table td.lbl {
    font-weight: bold;
    color: #334155;
    width: 105px;
    white-space: nowrap;
  }
  .items-table {
    margin-top: 4px;
    border: 1px solid #cbd5e1;
  }
  .items-table th {
    background: #0f291e;
    color: #ffffff;
    font-size: 8pt;
    font-weight: bold;
    text-transform: uppercase;
    padding: 7px 6px;
    text-align: left;
  }
  .items-table th.ctr, .items-table td.ctr { text-align: center; }
  .items-table th.num, .items-table td.num { text-align: right; white-space: nowrap; }
  .items-table td {
    font-size: 8.7pt;
    padding: 7px 6px;
    border-bottom: 1px solid #e2e8f0;
    color: #1e293b;
    vertical-align: top;
  }
  .items-table tr.alt td { background: #f8fafc; }
  .items-note {
    font-size: 7.6pt;
    color: #64748b;
    font-style: italic;
    margin-top: 4px;
  }
  .letras-bar {
    margin-top: 12px;
    padding: 7px 11px;
    background: #f0fdf4;
    border: 1px solid #bbf7d0;
    border-radius: 4px;
    font-size: 8.8pt;
    font-weight: bold;
    color: #14532d;
  }
  .summary-table {
    margin-top: 14px;
  }
  .summary-table > tbody > tr > td {
    vertical-align: top;
  }
  .qr-card {
    border: 1px solid #cbd5e1;
    border-radius: 4px;
    padding: 9px 10px;
    background: #ffffff;
  }
  .qr-img {
    width: 88px;
    height: 88px;
    border: 1px solid #e2e8f0;
    padding: 2px;
  }
  .qr-legal {
    font-size: 8pt;
    color: #334155;
    line-height: 1.45;
    padding-left: 10px;
    vertical-align: middle;
  }
  .totals-card {
    border: 1px solid #cbd5e1;
    border-radius: 4px;
    overflow: hidden;
  }
  .totals-table td {
    font-size: 8.8pt;
    padding: 6px 10px;
    border-bottom: 1px solid #e2e8f0;
  }
  .totals-table td.lbl {
    color: #475569;
    font-weight: bold;
  }
  .totals-table td.amt {
    text-align: right;
    font-weight: bold;
    color: #0f172a;
    white-space: nowrap;
  }
  .totals-table tr.grand td {
    background: #166534;
    color: #ffffff;
    font-size: 10.2pt;
    font-weight: bold;
    border-bottom: none;
    padding: 8px 10px;
  }
  .footer-bar {
    position: fixed;
    bottom: -6mm;
    left: 0;
    right: 0;
    border-top: 1px solid #cbd5e1;
    padding-top: 6px;
    text-align: center;
    font-size: 7.8pt;
    color: #64748b;
  }
</style>
</head>
<body>
  <div class="top-bar"></div>

  <table class="header-table">
    <tr>
      <td style="width: 64%; padding-right: 14px;">
        @if($logoBase64)
          <img src="{{ $logoBase64 }}" alt="Valle Fresco" class="logo-img"><br>
        @endif
        <div class="company-name">{{ strtoupper($company->razon_social ?? 'DISTRIBUIDORA VALLE FRESCO S.A.C.') }}</div>
        <div class="company-meta">
          @if(!empty($company->direccion))
            {{ $company->direccion }}@if(!empty($company->departamento)) - Perú @endif<br>
          @endif
          @if(!empty($company->telefono))
            Teléfono: {{ $company->telefono }}
          @endif
          @if(!empty($company->telefono) && !empty($company->email))
            &nbsp;&middot;&nbsp;
          @endif
          @if(!empty($company->email))
            Correo: {{ $company->email }}
          @endif
        </div>
      </td>
      <td style="width: 36%;" align="right">
        <div class="ruc-box">
          <div class="ruc-line">R.U.C. {{ $company->ruc ?? '' }}</div>
          <div class="doc-type">{{ strtoupper($tipo_documento_nombre ?? 'FACTURA ELECTRÓNICA') }}</div>
          <div class="doc-num">{{ $numeroFormato }}</div>
        </div>
      </td>
    </tr>
  </table>

  <hr class="divider">

  <div class="client-box">
    <table class="client-table">
      <tr>
        <td class="lbl">R.U.C. Cliente:</td>
        <td style="width: 44%;">{{ $client['numero_documento'] ?? 'N/A' }}</td>
        <td class="lbl">Fecha de Emisión:</td>
        <td>{{ $fecha_emision }}</td>
      </tr>
      <tr>
        <td class="lbl">Razón Social:</td>
        <td>{{ strtoupper($client['razon_social'] ?? 'CLIENTE') }}</td>
        <td class="lbl">Moneda:</td>
        <td>{{ $monedaNombre }}</td>
      </tr>
      <tr>
        <td class="lbl">Dirección:</td>
        <td>{{ !empty($client['direccion']) ? $client['direccion'] : '—' }}</td>
        <td class="lbl">Forma de Pago:</td>
        <td>{{ $formaPago }}@if(!empty($fecha_vencimiento) && $formaPago === 'CREDITO') (Vence: {{ $fecha_vencimiento }})@endif</td>
      </tr>
    </table>
  </div>

  <table class="items-table">
    <thead>
      <tr>
        <th class="ctr" style="width: 34px;">Ítem</th>
        <th style="width: 110px;">Código</th>
        <th>Descripción</th>
        <th class="ctr" style="width: 45px;">Unid.</th>
        <th class="num" style="width: 55px;">Cant.</th>
        <th class="num" style="width: 78px;">V. Unit.*</th>
        <th class="num" style="width: 82px;">Importe</th>
      </tr>
    </thead>
    <tbody>
      @foreach($detalles as $idx => $item)
        @php
          $cant = (float) ($item['cantidad'] ?? 0);
          $vUnit = (float) ($item['mto_valor_unitario'] ?? 0);
          $vVenta = isset($item['mto_valor_venta']) ? (float) $item['mto_valor_venta'] : round($cant * $vUnit, 2);
        @endphp
        <tr class="{{ $idx % 2 === 1 ? 'alt' : '' }}">
          <td class="ctr">{{ $idx + 1 }}</td>
          <td>{{ $item['codigo'] ?? '' }}</td>
          <td>{{ $item['descripcion'] ?? '' }}</td>
          <td class="ctr">{{ $item['unidad'] ?? 'NIU' }}</td>
          <td class="num">{{ number_format($cant, 2) }}</td>
          <td class="num">{{ number_format($vUnit, 4) }}</td>
          <td class="num">{{ number_format($vVenta, 2) }}</td>
        </tr>
      @endforeach
    </tbody>
  </table>
  <div class="items-note">* V. Unit.: Valor unitario sin IGV (4 decimales para precisión exacta en el subtotal).</div>

  <div class="letras-bar">
    SON: {{ strtoupper($total_en_letras ?? '') }} {{ strtoupper($totales['moneda_nombre'] ?? 'SOLES') }}
  </div>

  <table class="summary-table">
    <tr>
      <td style="width: 59%; padding-right: 14px;">
        <div class="qr-card">
          <table>
            <tr>
              <td style="width: 94px; vertical-align: middle;">
                @if(!empty($qr_code))
                  <img src="{{ $qr_code }}" alt="Código QR SUNAT" class="qr-img">
                @endif
              </td>
              <td class="qr-legal">
                <strong>Representación impresa de la Factura Electrónica</strong><br>
                Autorizado mediante Resolución de Superintendencia N° 097-2012/SUNAT.<br>
                Consulte la validez de este comprobante en el portal oficial de SUNAT.
              </td>
            </tr>
          </table>
        </div>
      </td>
      <td style="width: 41%;">
        <div class="totals-card">
          <table class="totals-table">
            <tr>
              <td class="lbl">Op. Gravadas</td>
              <td class="amt">{{ $monedaSimbolo }} {{ number_format($opGravadas, 2) }}</td>
            </tr>
            <tr>
              <td class="lbl">Op. Inafectas</td>
              <td class="amt">{{ $monedaSimbolo }} {{ number_format($opInafectas, 2) }}</td>
            </tr>
            <tr>
              <td class="lbl">Op. Exoneradas</td>
              <td class="amt">{{ $monedaSimbolo }} {{ number_format($opExoneradas, 2) }}</td>
            </tr>
            <tr>
              <td class="lbl">IGV (18%)</td>
              <td class="amt">{{ $monedaSimbolo }} {{ number_format($mtoIgv, 2) }}</td>
            </tr>
            <tr class="grand">
              <td class="lbl" style="color: #ffffff;">TOTAL A PAGAR</td>
              <td class="amt" style="color: #ffffff;">{{ $monedaSimbolo }} {{ number_format($mtoTotal, 2) }}</td>
            </tr>
          </table>
        </div>
      </td>
    </tr>
  </table>

  <div class="footer-bar">
    {{ strtoupper($company->razon_social ?? 'DISTRIBUIDORA VALLE FRESCO S.A.C.') }} &nbsp;&middot;&nbsp; RUC {{ $company->ruc ?? '' }} &nbsp;&middot;&nbsp; Comprobante electrónico emitido vía SUNAT
  </div>
</body>
</html>
