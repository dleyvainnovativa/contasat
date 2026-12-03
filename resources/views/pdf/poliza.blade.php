<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { color:#1a1a1a; font-size:11px; margin:0; }
        .head { border-bottom:2px solid #333; padding-bottom:10px; margin-bottom:12px; }
        .head .org { font-size:15px; font-weight:bold; }
        .head .rfc { color:#666; font-size:11px; }
        .meta { width:100%; border-collapse:collapse; margin-bottom:12px; }
        .meta td { padding:3px 0; font-size:11px; }
        .meta .lbl { color:#888; text-transform:uppercase; letter-spacing:.03em; font-size:9px; }
        .tag { display:inline-block; border:1px solid #333; border-radius:4px; padding:2px 8px; font-weight:bold; font-size:12px; }
        table.lines { width:100%; border-collapse:collapse; margin-top:4px; }
        table.lines th { background:#f1f1f1; text-align:left; font-size:9px; text-transform:uppercase; letter-spacing:.03em; color:#555; padding:6px 8px; border-bottom:1px solid #ccc; }
        table.lines td { padding:6px 8px; border-bottom:1px solid #eee; vertical-align:top; }
        table.lines td.r { text-align:right; font-variant-numeric:tabular-nums; }
        table.lines .cta { font-weight:bold; }
        table.lines .con { color:#666; font-size:10px; }
        .sumas td { border-top:2px solid #333; font-weight:bold; padding-top:8px; font-size:12px; }
        .sumas td.r { text-align:right; font-variant-numeric:tabular-nums; }
        .firmas { width:100%; margin-top:48px; border-collapse:collapse; }
        .firmas td { width:25%; text-align:center; font-size:9px; color:#666; padding:0 8px; }
        .firmas .line { border-top:1px solid #333; padding-top:4px; margin-top:34px; }
        .cancel { color:#c0392b; font-weight:bold; font-size:11px; }
        .muted { color:#999; font-size:9px; }
    </style>
</head>
<body>
    @php
        $tipoLabel = $poliza->tipoSatLabel() ?? $poliza->tipo;
        $folio = $poliza->folio ?? $poliza->num_iden;
    @endphp

    <div class="head">
        <div class="org">{{ $client->razon_social ?? $client->display_name }}</div>
        <div class="rfc">RFC {{ $client->rfc }} · {{ $period->label ?? ($period->month.'/'.$period->year) }}</div>
    </div>

    <table class="meta">
        <tr>
            <td style="width:55%;">
                <div class="lbl">Concepto</div>
                <div>{{ $poliza->concepto }}</div>
            </td>
            <td style="width:20%;">
                <div class="lbl">Póliza</div>
                <div><span class="tag">{{ $poliza->tipo_sat }} · {{ $tipoLabel }} {{ $folio }}</span></div>
            </td>
            <td style="width:25%;">
                <div class="lbl">Fecha</div>
                <div>{{ optional($poliza->fecha)->format('d/m/Y') }}</div>
                @if ($poliza->isCancelada())
                    <div class="cancel">CANCELADA</div>
                @elseif ($poliza->isReversa())
                    <div class="cancel">REVERSA</div>
                @endif
            </td>
        </tr>
    </table>

    <table class="lines">
        <thead>
            <tr>
                <th style="width:16%;">Cuenta</th>
                <th style="width:54%;">Nombre / Concepto</th>
                <th style="width:15%; text-align:right;">Debe</th>
                <th style="width:15%; text-align:right;">Haber</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($poliza->lines as $line)
            <tr>
                <td class="cta">{{ $line->numero_cuenta }}</td>
                <td>
                    {{ $line->nombre_cuenta }}
                    @if ($line->concepto && $line->concepto !== $poliza->concepto)
                        <div class="con">{{ $line->concepto }}</div>
                    @endif
                </td>
                <td class="r">{{ (float) $line->cargo > 0 ? '$'.number_format($line->cargo, 2) : '' }}</td>
                <td class="r">{{ (float) $line->abono > 0 ? '$'.number_format($line->abono, 2) : '' }}</td>
            </tr>
            @endforeach
            <tr class="sumas">
                <td colspan="2">SUMAS IGUALES</td>
                <td class="r">${{ number_format($poliza->total_cargo, 2) }}</td>
                <td class="r">${{ number_format($poliza->total_abono, 2) }}</td>
            </tr>
        </tbody>
    </table>

    <table class="firmas">
        <tr>
            <td><div class="line">Hecho por{{ $poliza->capturadoPor ? ' · '.$poliza->capturadoPor->name : '' }}</div></td>
            <td><div class="line">Revisado</div></td>
            <td><div class="line">Autorizado</div></td>
            <td><div class="line">Auxiliar</div></td>
        </tr>
    </table>

    <p class="muted" style="margin-top:20px;">
        Generado por ContaSAT el {{ now()->format('d/m/Y H:i') }}.
    </p>
</body>
</html>
