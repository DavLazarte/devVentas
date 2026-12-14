<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <title>Presupuesto #{{ $registro->id }} - {{ $local->nombre ?? 'Qhatu' }}</title>
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      font-family: DejaVu Sans, sans-serif;
      font-size: 12px;
      color: #1F3D3A;
      padding: 28px 32px;
      line-height: 1.45;
    }
    .header {
      border-bottom: 3px solid #1F3D3A;
      padding-bottom: 14px;
      margin-bottom: 20px;
      width: 100%;
    }
    .header td { vertical-align: top; }
    .local-name { font-size: 20px; font-weight: bold; color: #1F3D3A; }
    .local-meta { font-size: 11px; color: #4A6360; margin-top: 3px; }
    .doc-badge {
      display: inline-block;
      background-color: #E2672A;
      color: #FFFFFF;
      font-size: 11px;
      font-weight: bold;
      padding: 4px 10px;
      border-radius: 4px;
      text-transform: uppercase;
      letter-spacing: 0.5px;
    }
    .doc-number { font-size: 13px; font-weight: bold; margin-top: 6px; color: #1F3D3A; }
    .doc-date { font-size: 11px; color: #4A6360; }

    .info-grid {
      width: 100%;
      margin-bottom: 18px;
      background-color: #FBF7EE;
      border: 1px solid #E4DFCD;
      border-radius: 6px;
      padding: 12px 14px;
    }
    .info-grid td { vertical-align: top; width: 50%; padding: 2px 6px; }
    .info-label {
      font-size: 10px;
      text-transform: uppercase;
      color: #6B7E7B;
      font-weight: bold;
      letter-spacing: 0.4px;
    }
    .info-val { font-size: 12px; font-weight: bold; color: #1F3D3A; margin-top: 1px; }
    .info-sub { font-size: 11px; color: #4A6360; }

    .section-title {
      font-size: 11px;
      font-weight: bold;
      text-transform: uppercase;
      color: #6B7E7B;
      letter-spacing: 0.5px;
      margin: 14px 0 6px;
    }
    .work-box {
      border: 1px solid #E4DFCD;
      border-radius: 6px;
      padding: 10px 12px;
      margin-bottom: 16px;
      background-color: #FFFFFF;
    }
    .work-title { font-size: 13px; font-weight: bold; color: #1F3D3A; }
    .work-detail { font-size: 11.5px; color: #334A47; margin-top: 4px; white-space: pre-wrap; }

    table.items {
      width: 100%;
      border-collapse: collapse;
      margin-top: 6px;
      margin-bottom: 16px;
    }
    table.items th {
      background-color: #1F3D3A;
      color: #FFFFFF;
      font-size: 10.5px;
      text-transform: uppercase;
      letter-spacing: 0.3px;
      padding: 8px 10px;
      text-align: left;
    }
    table.items td {
      padding: 8px 10px;
      border-bottom: 1px solid #E4DFCD;
      font-size: 11.5px;
    }
    table.items .num { text-align: right; white-space: nowrap; }
    table.items .center { text-align: center; }

    .total-box {
      width: 260px;
      margin-left: auto;
      border: 2px solid #1F3D3A;
      border-radius: 6px;
      background-color: #FBF7EE;
      padding: 10px 14px;
    }
    .total-box table { width: 100%; }
    .total-label { font-size: 12px; font-weight: bold; color: #1F3D3A; }
    .total-amount { font-size: 17px; font-weight: bold; color: #E2672A; text-align: right; }

    .footer {
      margin-top: 30px;
      padding-top: 10px;
      border-top: 1px solid #E4DFCD;
      font-size: 10px;
      color: #6B7E7B;
      text-align: center;
    }
  </style>
</head>
<body>
  <table class="header">
    <tr>
      <td style="width: 65%;">
        <div class="local-name">{{ $local->nombre ?? 'Comercio Qhatu' }}</div>
        <div class="local-meta">
          @if(!empty($local->direccion)) {{ $local->direccion }} @endif
          @if(!empty($local->localidad)) · {{ $local->localidad }} @endif
          @if(!empty($local->telefono)) <br>Tel / WhatsApp: {{ $local->telefono }} @endif
          @if(!empty($local->email)) · {{ $local->email }} @endif
        </div>
      </td>
      <td style="width: 35%; text-align: right;">
        <span class="doc-badge">
          {{ $registro->estado === 'presupuestado' ? 'Presupuesto' : 'Orden de Trabajo' }}
        </span>
        <div class="doc-number">N° {{ str_pad($registro->id, 5, '0', STR_PAD_LEFT) }}</div>
        <div class="doc-date">Fecha: {{ $fechaFmt }}</div>
      </td>
    </tr>
  </table>

  <table class="info-grid">
    <tr>
      <td>
        <div class="info-label">Cliente</div>
        <div class="info-val">{{ $cliente->nombre ?? 'Cliente' }}</div>
        @if(!empty($cliente->telefono))
          <div class="info-sub">Tel: {{ $cliente->telefono }}</div>
        @endif
      </td>
      <td>
        <div class="info-label">Ficha / Referencia</div>
        <div class="info-val">{{ $ficha->titulo ?? '-' }}</div>
        @if(!empty($ficha->identificador))
          <div class="info-sub">ID / Patente / Ref: {{ $ficha->identificador }}</div>
        @endif
      </td>
    </tr>
  </table>

  <div class="section-title">Detalle del trabajo / consulta</div>
  <div class="work-box">
    <div class="work-title">{{ $registro->titulo }}</div>
    @if(!empty($registro->detalle))
      <div class="work-detail">{{ $registro->detalle }}</div>
    @endif
    @if(!empty($proximoControlFmt))
      <div class="info-sub" style="margin-top: 6px;"><strong>Próximo control sugerido:</strong> {{ $proximoControlFmt }}</div>
    @endif
  </div>

  @if(count($items) > 0 || $manoObra > 0)
    <div class="section-title">Conceptos y costos</div>
    <table class="items">
      <thead>
        <tr>
          <th style="width: 52%;">Descripción</th>
          <th class="center" style="width: 12%;">Cant.</th>
          <th class="num" style="width: 18%;">Precio unit.</th>
          <th class="num" style="width: 18%;">Subtotal</th>
        </tr>
      </thead>
      <tbody>
        @foreach($items as $it)
          @php
            $cant = (float) ($it['cantidad'] ?? 1);
            $unit = (float) ($it['precio_unitario'] ?? 0);
            $sub  = (float) ($it['subtotal'] ?? ($cant * $unit));
          @endphp
          <tr>
            <td>{{ $it['nombre'] ?? 'Ítem' }}</td>
            <td class="center">{{ rtrim(rtrim(number_format($cant, 3, ',', '.'), '0'), ',') }}</td>
            <td class="num">${{ number_format($unit, 2, ',', '.') }}</td>
            <td class="num">${{ number_format($sub, 2, ',', '.') }}</td>
          </tr>
        @endforeach

        @if($manoObra > 0)
          <tr>
            <td>Mano de obra / Honorarios</td>
            <td class="center">1</td>
            <td class="num">${{ number_format($manoObra, 2, ',', '.') }}</td>
            <td class="num">${{ number_format($manoObra, 2, ',', '.') }}</td>
          </tr>
        @endif
      </tbody>
    </table>

    <div class="total-box">
      <table>
        <tr>
          <td class="total-label">TOTAL ESTIMADO</td>
          <td class="total-amount">${{ number_format($total, 2, ',', '.') }}</td>
        </tr>
      </table>
    </div>
  @endif

  <div class="footer">
    Documento generado con <strong>Qhatu</strong> · Los precios y plazos de este presupuesto pueden estar sujetos a disponibilidad de insumos/repuestos.
  </div>
</body>
</html>
