<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Comparativo de mercado · Witwan</title>
    <style>
        @page { margin: 28mm 18mm 22mm 18mm; }

        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5pt; line-height: 1.5; color: #14222A; margin: 0; }

        header {
            position: fixed; top: -18mm; left: 0; right: 0; height: 12mm;
            border-bottom: 0.6pt solid #D3DDE1; color: #6B838F; font-size: 7.5pt;
        }
        header .marca { float: left; letter-spacing: 0.08em; text-transform: uppercase; color: #0C6B6B; }
        header .periodo { float: right; }

        footer {
            position: fixed; bottom: -14mm; left: 0; right: 0; height: 10mm;
            border-top: 0.6pt solid #D3DDE1; padding-top: 2mm; color: #6B838F; font-size: 7pt;
        }
        footer .pagina:after { content: counter(page); }

        h1 { font-family: 'DejaVu Serif', serif; font-size: 21pt; margin: 0 0 2mm 0; }
        .bajada { font-size: 10.5pt; color: #3D5561; margin: 0 0 7mm 0; }

        h2 {
            font-family: 'DejaVu Serif', serif; font-size: 13pt; margin: 8mm 0 3mm 0;
            padding-bottom: 1.5mm; border-bottom: 0.6pt solid #D3DDE1;
        }
        p { margin: 0 0 3mm 0; }
        .nota { font-size: 8pt; color: #6B838F; }

        table.datos { width: 100%; border-collapse: collapse; margin-bottom: 3mm; }
        table.datos th {
            text-align: left; font-size: 7pt; text-transform: uppercase; letter-spacing: 0.06em;
            color: #6B838F; font-weight: normal; border-bottom: 0.6pt solid #D3DDE1; padding: 0 2mm 1.5mm 0;
        }
        table.datos td { padding: 1.8mm 2mm 1.8mm 0; border-bottom: 0.4pt solid #E4EBEE; }
        table.datos td.num, table.datos th.num { text-align: right; }
        table.datos tr.propia td { background: #F2F5F6; font-weight: bold; }

        /* El índice compara contra el resto del mercado, con 100 como paridad. */
        .indice { font-weight: bold; }
        .arriba { color: #1B7A4B; }
        .abajo { color: #9E2B2B; }
        .par { color: #6B838F; }

        .destacado { background: #F2F5F6; border-left: 2pt solid #0C6B6B; padding: 3mm 4mm; margin: 4mm 0; }
        .alerta { border-left-color: #9C5D08; }

        /* Barra doble: la de la agencia arriba, la del mercado abajo. */
        .barra-bg { background: #E9EEF0; height: 2.2mm; width: 100%; margin-bottom: 0.6mm; }
        .barra { background: #0C6B6B; height: 2.2mm; }
        .barra-ref { background: #9DB3BB; height: 2.2mm; }

        ul { margin: 0 0 3mm 0; padding-left: 5mm; }
        li { margin-bottom: 1.5mm; }
        .salto { page-break-before: always; }
    </style>
</head>
<body>

<header>
    <span class="marca">Witwan · Comparativo de mercado</span>
    <span class="periodo">{{ $series['agencia']['resumen']['periodo_desde'] }} — {{ $series['agencia']['resumen']['periodo_hasta'] }}</span>
</header>

<footer>
    Confidencial · preparado para {{ $agencia['nombre'] }}
    <span style="float:right">Página <span class="pagina"></span></span>
</footer>

<h1>Cómo te comparás con el mercado</h1>
<p class="bajada">
    Posición de tu agencia frente a {{ $agencia['pais_nombre'] }} y al conjunto de los mercados
    donde opera Witwan, entre {{ $series['agencia']['resumen']['periodo_desde'] }}
    y {{ $series['agencia']['resumen']['periodo_hasta'] }}.
</p>

<h2>Tu posición</h2>

<table class="datos">
    <thead>
        <tr>
            <th>Mercado</th>
            <th class="num">Agencias</th>
            <th class="num">Facturación del mercado</th>
            <th class="num">Tu participación</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($participacion as $p)
            <tr>
                <td>{{ $p['mercado'] }}</td>
                <td class="num">{{ $p['agencias'] }}</td>
                <td class="num">{{ $fmt['usd']($p['ventas_mercado']) }}</td>
                <td class="num"><strong>{{ $fmt['pct']($p['participacion']) }}</strong></td>
            </tr>
        @endforeach
    </tbody>
</table>

<p class="nota">
    Tu facturación del período: {{ $fmt['usd']($series['agencia']['resumen']['ventas_usd']) }}
    en {{ $fmt['n']($series['agencia']['resumen']['servicios']) }} servicios.
</p>

<h2>Indicadores frente a tus competidores</h2>
<p>
    El índice toma como base 100 a {{ strtolower($referencia_etiqueta) }}, es decir el mercado sin
    contar tus propias ventas. Por encima de 100 estás por arriba de tus competidores.
</p>

<table class="datos">
    <thead>
        <tr>
            <th>Indicador</th>
            <th class="num">Tu agencia</th>
            <th class="num">{{ $referencia_etiqueta }}</th>
            <th class="num">Índice</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($indicadores as $i)
            @php
                $fmtVal = match ($i['unidad']) {
                    'usd' => fn ($v) => $fmt['usd']($v),
                    'pct' => fn ($v) => $fmt['pct']($v),
                    'dias' => fn ($v) => $fmt['n']($v).' días',
                    default => fn ($v) => $fmt['dec']($v, 2),
                };
                // Para la tasa de anulación, estar por debajo del mercado es bueno.
                $bueno = $i['indice'] === null ? null
                    : ($i['mejor'] === 'bajo' ? $i['indice'] < 95 : ($i['mejor'] === 'alto' ? $i['indice'] > 105 : null));
                $clase = $i['indice'] === null ? 'par'
                    : ($bueno === true ? 'arriba' : ($bueno === false ? 'abajo' : 'par'));
            @endphp
            <tr>
                <td>{{ $i['nombre'] }}</td>
                <td class="num">{{ $fmtVal($i['agencia']) }}</td>
                <td class="num">{{ $fmtVal($i['referencia']) }}</td>
                <td class="num indice {{ $clase }}">
                    {{ $i['indice'] === null ? '—' : $fmt['n']($i['indice']) }}
                </td>
            </tr>
        @endforeach
    </tbody>
</table>

@if (! $hay_mercado_local)
    <div class="destacado alerta">
        <strong>Sin comparación local.</strong>
        En {{ $agencia['pais_nombre'] }} no hay suficientes agencias como para construir un promedio
        de mercado sin exponer cifras individuales, así que la comparación se hace contra el total.
    </div>
@endif

<div class="salto"></div>

<h2>Qué vendés vos y qué vende el mercado</h2>
<p>
    Participación de cada producto en tu facturación, contra la del mercado de referencia.
    La barra oscura es tu agencia; la clara, el mercado.
</p>

@php
    $refMix = collect($mix['referencia']['items'])->keyBy('tipo_producto');
@endphp

<table class="datos">
    <thead>
        <tr>
            <th>Producto</th>
            <th style="width:30%">Tu mix vs mercado</th>
            <th class="num">Vos</th>
            <th class="num">Mercado</th>
            <th class="num">Tu ticket</th>
        </tr>
    </thead>
    <tbody>
        @foreach (array_slice($mix['agencia']['items'], 0, 12) as $m)
            @php $r = $refMix->get($m['tipo_producto']); @endphp
            <tr>
                <td>{{ $m['nombre'] }}</td>
                <td>
                    <div class="barra-bg">
                        <div class="barra" style="width: {{ round($m['participacion'] * 100) }}%"></div>
                    </div>
                    <div class="barra-bg">
                        <div class="barra-ref" style="width: {{ $r ? round($r['participacion'] * 100) : 0 }}%"></div>
                    </div>
                </td>
                <td class="num">{{ $fmt['pct']($m['participacion']) }}</td>
                <td class="num">{{ $r ? $fmt['pct']($r['participacion']) : '—' }}</td>
                <td class="num">{{ $fmt['usd']($m['ticket']) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<p class="nota">
    Un guión en la columna del mercado significa que esa cifra quedó omitida por anonimización:
    la aportaban muy pocas agencias como para publicarla.
</p>

<h2>Tu estacionalidad</h2>
<p>Facturación por trimestre, según la fecha de venta.</p>

@php
    $refEst = collect($estacionalidad['referencia']['items'])->keyBy('id');
    $totalAgencia = array_sum(array_column($estacionalidad['agencia']['items'], 'usd')) ?: 1;
    $totalRef = array_sum(array_column($estacionalidad['referencia']['items'], 'usd')) ?: 1;
@endphp

<table class="datos">
    <thead>
        <tr>
            <th>Trimestre</th>
            <th class="num">Tu facturación</th>
            <th class="num">Tu peso</th>
            <th class="num">Peso del mercado</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($estacionalidad['agencia']['items'] as $t)
            @php $r = $refEst->get($t['id']); @endphp
            <tr>
                <td>{{ $t['anio'] }} · T{{ $t['trimestre'] }}</td>
                <td class="num">{{ $fmt['usd']($t['usd']) }}</td>
                <td class="num">{{ $fmt['pct']($t['usd'] / $totalAgencia) }}</td>
                <td class="num">{{ $r ? $fmt['pct']($r['usd'] / $totalRef) : '—' }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<h2>Cómo leer este reporte</h2>
<ul>
    <li>
        <strong>Tus cifras son tuyas y van completas.</strong> Los agregados de mercado, en cambio,
        se calculan sin contar tus ventas y omiten toda cifra que provenga de menos de
        {{ $series['agencia']['resumen']['k_minimo'] }} agencias, para que ninguna agencia pueda
        deducir las de otra.
    </li>
    <li>
        <strong>El índice usa base 100.</strong> Un valor de 120 significa que estás un 20% por
        encima del promedio de tus competidores en ese indicador.
    </li>
    <li>
        <strong>Los importes están en dólares</strong>, convertidos al tipo de cambio vigente al
        momento de cada venta.
    </li>
    <li>
        <strong>Un ticket promedio bajo no es necesariamente malo</strong>: depende del mix. Una
        agencia con mucho aéreo suelto tendrá tickets menores que una que vende paquetes.
    </li>
</ul>

<p class="nota">Generado el {{ $generado }} · Documento confidencial preparado para {{ $agencia['nombre'] }}</p>

</body>
</html>
