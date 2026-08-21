<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Reporte de industria · Witwan</title>
    <style>
        /* dompdf no soporta flex ni grid: todo el layout va con tablas y floats. */
        @page { margin: 28mm 18mm 22mm 18mm; }

        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 9.5pt;
            line-height: 1.5;
            color: #14222A;
            margin: 0;
        }

        header {
            position: fixed;
            top: -18mm; left: 0; right: 0;
            height: 12mm;
            border-bottom: 0.6pt solid #D3DDE1;
            color: #6B838F;
            font-size: 7.5pt;
        }
        header .marca { float: left; letter-spacing: 0.08em; text-transform: uppercase; color: #0C6B6B; }
        header .periodo { float: right; }

        footer {
            position: fixed;
            bottom: -14mm; left: 0; right: 0;
            height: 10mm;
            border-top: 0.6pt solid #D3DDE1;
            padding-top: 2mm;
            color: #6B838F;
            font-size: 7pt;
        }
        footer .pagina:after { content: counter(page); }

        h1 {
            font-family: 'DejaVu Serif', serif;
            font-size: 22pt;
            margin: 0 0 2mm 0;
            color: #14222A;
        }
        .bajada { font-size: 10.5pt; color: #3D5561; margin: 0 0 8mm 0; }

        h2 {
            font-family: 'DejaVu Serif', serif;
            font-size: 13pt;
            margin: 9mm 0 3mm 0;
            padding-bottom: 1.5mm;
            border-bottom: 0.6pt solid #D3DDE1;
            color: #14222A;
        }
        h3 { font-size: 9.5pt; margin: 5mm 0 2mm 0; }
        p { margin: 0 0 3mm 0; }
        .nota { font-size: 8pt; color: #6B838F; }

        /* Indicadores: una tabla de 4 columnas hace de grilla. */
        table.tiles { width: 100%; border-collapse: separate; border-spacing: 2.5mm 0; margin: 0 -2.5mm; }
        table.tiles td {
            width: 25%;
            border: 0.6pt solid #D3DDE1;
            border-top: 2pt solid #0C6B6B;
            padding: 3mm;
            vertical-align: top;
        }
        .tile-n { font-family: 'DejaVu Serif', serif; font-size: 17pt; color: #0C6B6B; }
        .tile-l { font-size: 8pt; color: #3D5561; }
        .tile-h { font-size: 7pt; color: #6B838F; }

        table.datos { width: 100%; border-collapse: collapse; margin-bottom: 3mm; }
        table.datos th {
            text-align: left;
            font-size: 7pt;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: #6B838F;
            font-weight: normal;
            border-bottom: 0.6pt solid #D3DDE1;
            padding: 0 2mm 1.5mm 0;
        }
        table.datos td { padding: 1.6mm 2mm 1.6mm 0; border-bottom: 0.4pt solid #E4EBEE; }
        table.datos td.num, table.datos th.num { text-align: right; }
        .mono { font-family: 'DejaVu Sans Mono', monospace; font-size: 8.5pt; }

        /* Barra de proporción: un div de color con ancho porcentual. */
        .barra-bg { background: #E9EEF0; height: 2.6mm; width: 100%; }
        .barra { background: #0C6B6B; height: 2.6mm; }

        .destacado {
            background: #F2F5F6;
            border-left: 2pt solid #0C6B6B;
            padding: 3mm 4mm;
            margin: 4mm 0;
        }
        .alerta { border-left-color: #9C5D08; }

        ul { margin: 0 0 3mm 0; padding-left: 5mm; }
        li { margin-bottom: 1.5mm; }

        .salto { page-break-before: always; }
    </style>
</head>
<body>

<header>
    <span class="marca">Witwan · {{ $resumen['etiqueta'] ?? 'Reporte de industria' }}</span>
    <span class="periodo">{{ $resumen['periodo_desde'] }} — {{ $resumen['periodo_hasta'] }}</span>
</header>

<footer>
    Datos anonimizados · se omiten celdas con menos de {{ $resumen['k_minimo'] }} agencias
    <span style="float:right">Página <span class="pagina"></span></span>
</footer>

<h1>{{ $titulo ?? 'El mercado en cifras' }}</h1>
<p class="bajada">
    Consolidado de ventas de {{ $resumen['agencias'] }} agencias de viaje,
    entre {{ $resumen['periodo_desde'] }} y {{ $resumen['periodo_hasta'] }}.
</p>

<table class="tiles">
    <tr>
        <td>
            <div class="tile-n">{{ $fmt['usdCorto']($resumen['ventas_usd']) }}</div>
            <div class="tile-l">Facturación</div>
            <div class="tile-h">dólares al cambio de cada venta</div>
        </td>
        <td>
            <div class="tile-n">{{ $fmt['usd']($resumen['ticket_promedio']) }}</div>
            <div class="tile-l">Ticket promedio</div>
            <div class="tile-h">{{ $fmt['n']($resumen['servicios']) }} servicios</div>
        </td>
        <td>
            <div class="tile-n">{{ $fmt['n']($resumen['pax']) }}</div>
            <div class="tile-l">Pasajeros</div>
            <div class="tile-h">en servicios vigentes</div>
        </td>
        <td>
            <div class="tile-n">{{ $resumen['aereo_anticipacion'] }} días</div>
            <div class="tile-l">Anticipación aérea</div>
            <div class="tile-h">entre la compra y el vuelo</div>
        </td>
    </tr>
</table>

<h2>Qué se vende</h2>
<p>
    Participación de cada tipo de producto en la facturación total del período.
    Estas cifras cubren el 100% de las ventas, porque no dependen de que el destino esté cargado.
</p>

<table class="datos">
    <thead>
        <tr>
            <th>Producto</th>
            <th style="width:32%">Participación</th>
            <th class="num">Facturación</th>
            <th class="num">Ticket</th>
            <th class="num">Agencias</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($mix['items'] as $p)
            <tr>
                <td>{{ $p['nombre'] }}</td>
                <td>
                    <div class="barra-bg">
                        <div class="barra" style="width: {{ $maxMix > 0 ? round($p['usd'] / $maxMix * 100) : 0 }}%"></div>
                    </div>
                </td>
                <td class="num">{{ $fmt['usd']($p['usd']) }}</td>
                <td class="num">{{ $fmt['usd']($p['ticket']) }}</td>
                <td class="num">{{ $p['agencias'] }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<div class="destacado">
    <strong>Tasa de anulación del período: {{ $fmt['pct']($resumen['tasa_anulacion']) }}.</strong>
    Las ventas anuladas y devueltas no suman a la facturación; se informan aparte.
</div>

<h2>Hacia dónde se vuela</h2>
<p>
    Rutas ordenadas por cantidad de tramos emitidos, sobre {{ $fmt['n']($resumen['aereo_tramos']) }} tramos
    de {{ $resumen['aereo_agencias'] }} agencias emisoras. El origen y el destino provienen del sistema de
    reservas aéreas, no de la carga manual, por lo que la cobertura es completa.
</p>

<table class="datos">
    <thead>
        <tr>
            <th>Ruta</th>
            <th style="width:26%">Volumen</th>
            <th class="num">Tramos</th>
            <th class="num">Anticipación</th>
            <th class="num">Agencias</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($rutas['items'] as $r)
            <tr>
                <td class="mono">{{ $r['origen'] }} &rarr; {{ $r['destino'] }}</td>
                <td>
                    <div class="barra-bg">
                        <div class="barra" style="width: {{ $maxRuta > 0 ? round($r['tramos'] / $maxRuta * 100) : 0 }}%"></div>
                    </div>
                </td>
                <td class="num">{{ $fmt['n']($r['tramos']) }}</td>
                <td class="num">{{ $r['anticipacion'] }} días</td>
                <td class="num">{{ $r['agencias'] }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
<p class="nota">
    Se omiten {{ $fmt['n']($rutas['suprimidas']) }} rutas de {{ $fmt['n']($rutas['total_celdas']) }}
    por no alcanzar el mínimo de agencias.
</p>

<div class="salto"></div>

<h2>Destinos por facturación</h2>
<div class="destacado alerta">
    <strong>Cobertura parcial: {{ $fmt['pct']($resumen['cobertura_destino']) }} de las ventas.</strong>
    El resto de las operaciones no tiene la ciudad de destino cargada en el sistema de origen.
    Este ranking describe ese subconjunto, no el total del mercado.
</div>

<table class="datos">
    <thead>
        <tr>
            <th>Destino</th>
            <th>País</th>
            <th class="num">Facturación</th>
            <th class="num">Pasajeros</th>
            <th class="num">Agencias</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($destinos['items'] as $d)
            <tr>
                <td>{{ $d['destino'] }}</td>
                <td>{{ $d['pais'] }}</td>
                <td class="num">{{ $fmt['usd']($d['usd']) }}</td>
                <td class="num">{{ $fmt['n']($d['pax']) }}</td>
                <td class="num">{{ $d['agencias'] }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<h2>Estacionalidad</h2>
<p>Facturación por trimestre, según la fecha en que se concretó la venta.</p>

<table class="datos">
    <thead>
        <tr>
            <th>Trimestre</th>
            <th style="width:42%">Facturación</th>
            <th class="num">USD</th>
            <th class="num">Pasajeros</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($estacionalidad['items'] as $t)
            <tr>
                <td class="mono">{{ $t['anio'] }} · T{{ $t['trimestre'] }}</td>
                <td>
                    <div class="barra-bg">
                        <div class="barra" style="width: {{ $maxTrim > 0 ? round($t['usd'] / $maxTrim * 100) : 0 }}%"></div>
                    </div>
                </td>
                <td class="num">{{ $fmt['usd']($t['usd']) }}</td>
                <td class="num">{{ $fmt['n']($t['pax']) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<h2>Cómo se construye este reporte</h2>
<ul>
    <li>
        <strong>Anonimización.</strong> Se omite toda cifra que provenga de menos de
        {{ $resumen['k_minimo'] }} agencias, o donde una sola supere el 50% del total, de modo que
        ninguna agencia pueda deducir las cifras de otra por diferencia.
    </li>
    <li>
        <strong>Moneda.</strong> Los importes se expresan en dólares, convertidos al tipo de cambio
        vigente en el momento de cada venta.
    </li>
    <li>
        <strong>Alcance.</strong> Se incluyen únicamente las licencias marcadas como productivas.
        Las ventas anuladas y las devoluciones quedan excluidas de la facturación.
    </li>
    <li>
        <strong>Vuelos y ventas se miden por separado</strong> y no deben sumarse entre sí: provienen
        de fuentes distintas dentro del sistema y responden preguntas diferentes.
    </li>
    <li>
        <strong>Los totales no siempre cierran</strong> con la suma de las filas visibles, precisamente
        porque hay celdas omitidas por anonimización.
    </li>
</ul>

<p class="nota">
    Generado el {{ $generado }} · Última consolidación de datos: {{ $resumen['ultima_corrida'] ?? 'sin registro' }}
</p>

</body>
</html>
