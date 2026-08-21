<?php

namespace App\Services\Etl;

use Illuminate\Database\Connection;
use Illuminate\Support\LazyCollection;

/**
 * Extrae la demanda aérea de una agencia, por ruta origen-destino.
 *
 * Es la única parte del esquema donde el destino está bien cargado: los tramos
 * traen códigos IATA reales que vienen del GDS, y son comparables entre
 * agencias sin necesidad de conformar nada, a diferencia de los ids de ciudad.
 *
 * La tarifa del PNR se prorratea entre sus tramos. Sin eso, un vuelo con escala
 * contaría su tarifa completa en cada ruta y el total quedaría inflado.
 */
class ExtractorAereo
{
    public function extraer(Connection $c, string $desde): LazyCollection
    {
        // Cantidad de tramos por PNR, para prorratear la tarifa.
        $tramosPorPnr = $c->table('pnrsegment')
            ->selectRaw('fk_pnraereo_id, COUNT(*) tramos')
            ->groupBy('fk_pnraereo_id');

        return $c->table('pnrsegment as g')
            ->join('pnraereo as p', 'p.pnraereo_id', '=', 'g.fk_pnraereo_id')
            ->joinSub($tramosPorPnr, 't', fn ($j) => $j->on('t.fk_pnraereo_id', '=', 'p.pnraereo_id'))
            ->where('p.pnraereo_fechaemision', '>=', $desde)
            ->whereRaw("p.pnraereo_fechaemision IS NOT NULL AND p.pnraereo_fechaemision <> '0000-00-00'")
            // Un ticket anulado o desestimado no es demanda.
            ->where('p.pnraereo_void', 0)
            ->where('p.desestimado', 0)
            ->selectRaw("
                YEAR(p.pnraereo_fechaemision)  AS anio_emision,
                MONTH(p.pnraereo_fechaemision) AS mes_emision,
                COALESCE(YEAR(NULLIF(g.pnrsegment_fechain, '0000-00-00 00:00:00')), 0)  AS anio_vuelo,
                COALESCE(MONTH(NULLIF(g.pnrsegment_fechain, '0000-00-00 00:00:00')), 0) AS mes_vuelo,
                UPPER(TRIM(g.pnrsegment_origen)) AS origen,
                UPPER(TRIM(g.pnrsegment_ciudad)) AS destino,
                UPPER(TRIM(COALESCE(p.fk_aerolinea_id, ''))) AS aerolinea,
                MAX(p.internacional) AS internacional,
                UPPER(TRIM(p.fk_moneda_id)) AS moneda,
                COUNT(*) AS tramos,
                COUNT(DISTINCT p.pnraereo_id) AS tickets,
                SUM(p.pnraereo_tarifa  / GREATEST(t.tramos, 1)) AS tarifa,
                SUM(p.pnraereo_comision / GREATEST(t.tramos, 1)) AS comision,
                SUM(
                    CASE WHEN g.pnrsegment_fechain > p.pnraereo_fechaemision
                    THEN DATEDIFF(g.pnrsegment_fechain, p.pnraereo_fechaemision)
                    ELSE 0 END
                ) AS dias_anticipacion
            ")
            ->groupBy('anio_emision', 'mes_emision', 'anio_vuelo', 'mes_vuelo', 'origen', 'destino', 'aerolinea', 'moneda')
            // El orden es parte del contrato: quien consume el cursor agrupa en
            // streaming y vuelca cada celda al cambiar de clave, en vez de
            // acumularlas todas. Las agencias con mucho aéreo generan decenas de
            // miles de rutas y no entran en memoria.
            ->orderBy('anio_emision')
            ->orderBy('mes_emision')
            ->orderBy('anio_vuelo')
            ->orderBy('mes_vuelo')
            ->orderBy('origen')
            ->orderBy('destino')
            ->orderBy('aerolinea')
            ->cursor();
    }
}
