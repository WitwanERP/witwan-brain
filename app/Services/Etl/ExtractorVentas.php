<?php

namespace App\Services\Etl;

use Illuminate\Database\Connection;
use Illuminate\Support\LazyCollection;

/**
 * Extrae las ventas de una agencia, ya agregadas.
 *
 * La agregación se hace en la base de origen: nunca viajan filas
 * transaccionales, sólo celdas resumidas. Eso mantiene el volumen manejable y,
 * sobre todo, hace que ningún dato de un cliente final salga de su base.
 *
 * `servicio` es la tabla de hechos porque es la única fila que combina fecha de
 * venta, fecha de viaje, destino, tipo de producto, pax, importe y moneda.
 */
class ExtractorVentas
{
    /**
     * Estados que representan una venta caída.
     *
     * Salen del diccionario `filestatus`, que sí está poblado en producción
     * aunque `tiposervicio` esté vacía: CA cancelada, CO confirmada,
     * CL cerrada, RQ pendiente, PG en progreso, DV devolución.
     */
    public const ESTADOS_ANULADOS = ['CA', 'DV'];

    /**
     * Celdas de venta de una agencia dentro de la ventana pedida.
     *
     * Cada celda trae el importe en su moneda original; la conversión a dólares
     * se hace después, al escribir en el datamart, porque el grano incluye la
     * moneda y por lo tanto sigue siendo exacta.
     *
     * Devuelve un cursor y no una colección: las agencias grandes producen
     * decenas de miles de celdas, y materializarlas todas junto con el array
     * agrupado agota la memoria del proceso.
     */
    public function extraer(Connection $c, string $desde): LazyCollection
    {
        $anulados = "'".implode("','", self::ESTADOS_ANULADOS)."'";

        // Una venta cuenta como caída si la marca el estado del ítem, la
        // devolución explícita o la cancelación del expediente completo.
        $esAnulado = "(s.status IN ({$anulados}) OR s.devuelto = 1 OR r.fk_filestatus_id IN ({$anulados}))";
        $esVigente = "NOT {$esAnulado}";

        return $c->table('servicio as s')
            ->join('reserva as r', 'r.reserva_id', '=', 's.fk_reserva_id')
            ->where('r.fecha_alta', '>=', $desde)
            ->whereRaw("r.fecha_alta IS NOT NULL AND r.fecha_alta <> '0000-00-00'")
            ->selectRaw("
                YEAR(r.fecha_alta)  AS anio_venta,
                MONTH(r.fecha_alta) AS mes_venta,
                COALESCE(YEAR(NULLIF(s.vigencia_ini, '0000-00-00')), 0)  AS anio_viaje,
                COALESCE(MONTH(NULLIF(s.vigencia_ini, '0000-00-00')), 0) AS mes_viaje,
                s.fk_ciudad_id AS ciudad_origen,
                UPPER(TRIM(s.fk_tipoproducto_id)) AS tipo_producto,
                UPPER(TRIM(s.fk_moneda_id))       AS moneda,
                SUM(CASE WHEN {$esVigente} THEN s.total ELSE 0 END)  AS ventas,
                SUM(CASE WHEN {$esVigente} THEN s.costo ELSE 0 END)  AS costo,
                SUM(CASE WHEN {$esVigente} THEN s.renta ELSE 0 END)  AS renta,
                SUM(CASE WHEN {$esVigente} THEN
                    (s.adultos + s.menores + s.juniors + s.infante + s.jubilado)
                ELSE 0 END) AS pax,
                SUM(CASE WHEN {$esVigente} THEN 1 ELSE 0 END) AS cant_servicios,
                COUNT(DISTINCT CASE WHEN {$esVigente} THEN s.fk_reserva_id END) AS cant_reservas,
                SUM(CASE WHEN {$esAnulado} THEN 1 ELSE 0 END) AS cant_anuladas
            ")
            ->groupBy('anio_venta', 'mes_venta', 'anio_viaje', 'mes_viaje', 'ciudad_origen', 'tipo_producto', 'moneda')
            ->cursor();
    }

    /**
     * Total de control en moneda original, para reconciliar contra el datamart.
     * Es el único chequeo que prueba que el pipeline no pierde ni duplica plata.
     *
     * @return array<string, float>
     */
    public function totalesDeControl(Connection $c, string $desde): array
    {
        $anulados = "'".implode("','", self::ESTADOS_ANULADOS)."'";
        $esAnulado = "(s.status IN ({$anulados}) OR s.devuelto = 1 OR r.fk_filestatus_id IN ({$anulados}))";

        return $c->table('servicio as s')
            ->join('reserva as r', 'r.reserva_id', '=', 's.fk_reserva_id')
            ->where('r.fecha_alta', '>=', $desde)
            ->whereRaw("r.fecha_alta IS NOT NULL AND r.fecha_alta <> '0000-00-00'")
            ->whereRaw("NOT {$esAnulado}")
            ->selectRaw('UPPER(TRIM(s.fk_moneda_id)) moneda, SUM(s.total) total')
            ->groupBy('moneda')
            ->pluck('total', 'moneda')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    /** Moneda base del tenant, para saber cómo convertir los importes locales. */
    public function monedaBasica(Connection $c): string
    {
        $m = $c->table('moneda')->where('moneda_basica', 'Y')->value('moneda_id');

        return strtoupper(trim((string) ($m ?: 'ARS')));
    }
}
