<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Consultas del panel de industria, con anonimización aplicada.
 *
 * Toda cifra que sale de acá pasó por el filtro de supresión. La regla vive en
 * un solo lugar a propósito: el panel y la exportación usan los mismos métodos,
 * así que un CSV nunca puede ser una puerta trasera a datos que la pantalla
 * oculta.
 */
class ReporteIndustriaService
{
    /**
     * Mínimo de agencias que tienen que aportar a una celda para publicarla.
     *
     * Con 25 agencias activas el umbral cubre el 80% de las ventas con destino
     * y el 74% del volumen aéreo: se pierde la cola larga, no el grueso.
     */
    public const K_MINIMO = 5;

    /**
     * Participación máxima de una sola agencia dentro de una celda.
     *
     * El umbral de k por sí solo no alcanza: en un destino con 6 agencias donde
     * una concentra el 90%, las otras cinco pueden despejar su cifra por resta.
     */
    public const DOMINANCIA_MAXIMA = 0.5;

    public function resumen(): array
    {
        $dm = DB::connection('datamart');

        $v = $dm->table('dm_hecho_venta')
            ->selectRaw('SUM(ventas_usd) usd, SUM(cant_servicios) serv, SUM(pax) pax,
                         SUM(cant_anuladas) anul, COUNT(DISTINCT fk_agencia_id) agencias,
                         MIN(anio_venta * 100 + mes_venta) desde, MAX(anio_venta * 100 + mes_venta) hasta')
            ->first();

        $conDestino = (float) $dm->table('dm_hecho_venta')->where('fk_destino_id', '<>', 0)->sum('ventas_usd');
        $usd = (float) $v->usd;

        $a = $dm->table('dm_hecho_aereo')
            ->selectRaw('SUM(tramos) tramos, SUM(tickets) tickets, COUNT(DISTINCT fk_agencia_id) agencias,
                         SUM(dias_anticipacion_acum) dias')
            ->first();

        $ultimaCorrida = $dm->table('dm_etl_run')->where('estado', 'ok')->max('fin');

        return [
            'ventas_usd' => $usd,
            'servicios' => (int) $v->serv,
            'pax' => (int) $v->pax,
            'agencias' => (int) $v->agencias,
            'ticket_promedio' => $v->serv > 0 ? $usd / (int) $v->serv : 0,
            'tasa_anulacion' => ($v->serv + $v->anul) > 0 ? (int) $v->anul / ((int) $v->serv + (int) $v->anul) : 0,
            'cobertura_destino' => $usd > 0 ? $conDestino / $usd : 0,
            'periodo_desde' => $this->formatearPeriodo((int) $v->desde),
            'periodo_hasta' => $this->formatearPeriodo((int) $v->hasta),
            'aereo_tramos' => (int) $a->tramos,
            'aereo_tickets' => (int) $a->tickets,
            'aereo_agencias' => (int) $a->agencias,
            'aereo_anticipacion' => $a->tramos > 0 ? round((int) $a->dias / (int) $a->tramos) : 0,
            'ultima_corrida' => $ultimaCorrida,
            'k_minimo' => self::K_MINIMO,
        ];
    }

    /**
     * Ranking de destinos. Cubre sólo las ventas que tienen la ciudad cargada,
     * que son una minoría: el panel muestra la cobertura al lado para que
     * nadie lea este ranking como si fuera el negocio completo.
     */
    public function destinos(?string $pais = null, ?string $producto = null, int $limite = 40): array
    {
        $q = DB::connection('datamart')->table('dm_hecho_venta as h')
            ->join('dm_destino as d', 'd.id', '=', 'h.fk_destino_id')
            ->leftJoin('dm_pais as p', 'p.id', '=', 'd.fk_pais_id')
            ->where('h.fk_destino_id', '<>', 0)
            ->when($pais, fn ($q) => $q->where('p.nombre_display', $pais))
            ->when($producto, fn ($q) => $q->where('h.tipo_producto', $producto))
            ->selectRaw('d.id, d.nombre_display destino, COALESCE(p.nombre_display, ?) pais,
                         h.fk_agencia_id, SUM(h.ventas_usd) usd, SUM(h.pax) pax, SUM(h.cant_servicios) serv', ['Sin país'])
            ->groupBy('d.id', 'd.nombre_display', 'p.nombre_display', 'h.fk_agencia_id');

        return $this->agruparYSuprimir($q->get(), 'id', ['destino', 'pais'], $limite);
    }

    /**
     * Rutas aéreas origen-destino. A diferencia de los destinos de venta, acá
     * el dato viene completo: los tramos traen códigos IATA del GDS.
     */
    public function rutasAereas(?bool $internacional = null, int $limite = 40): array
    {
        $q = DB::connection('datamart')->table('dm_hecho_aereo')
            ->when($internacional !== null, fn ($q) => $q->where('internacional', $internacional))
            ->selectRaw("CONCAT(origen, '-', destino) id, origen, destino, fk_agencia_id,
                         SUM(tarifa_usd) usd, SUM(tramos) tramos, SUM(tickets) tickets,
                         SUM(dias_anticipacion_acum) dias")
            ->groupBy('origen', 'destino', 'fk_agencia_id');

        $filas = $this->agruparYSuprimir($q->get(), 'id', ['origen', 'destino'], $limite, 'tramos');

        foreach ($filas['items'] as &$item) {
            $item['anticipacion'] = $item['tramos'] > 0 ? round($item['dias'] / $item['tramos']) : 0;
            unset($item['dias']);
        }

        return $filas;
    }

    /**
     * Estacionalidad por trimestre. El grano es trimestral y no mensual porque
     * con 25 agencias las celdas mensuales casi siempre caen bajo el umbral.
     *
     * Se puede leer por fecha de venta o por fecha de viaje: son curvas
     * distintas y la diferencia entre ambas es la anticipación de compra.
     */
    public function estacionalidad(string $eje = 'venta'): array
    {
        $campoAnio = $eje === 'viaje' ? 'anio_viaje' : 'anio_venta';
        $campoMes = $eje === 'viaje' ? 'mes_viaje' : 'mes_venta';

        $trimestre = "FLOOR(({$campoMes} - 1) / 3) + 1";

        // El SELECT sólo devuelve columnas que están en el GROUP BY: con
        // ONLY_FULL_GROUP_BY activo, MySQL no reconoce que un CONCAT sobre el
        // mes es funcionalmente dependiente del trimestre agrupado. La clave
        // compuesta se arma después, en PHP.
        $filas = DB::connection('datamart')->table('dm_hecho_venta')
            ->where($campoAnio, '>', 0)
            ->selectRaw("{$campoAnio} anio, {$trimestre} trimestre,
                         fk_agencia_id, SUM(ventas_usd) usd, SUM(pax) pax, SUM(cant_servicios) serv")
            ->groupByRaw("{$campoAnio}, {$trimestre}, fk_agencia_id")
            ->get()
            ->each(function ($f) {
                $f->id = $f->anio.'-T'.$f->trimestre;
            });

        $r = $this->agruparYSuprimir($filas, 'id', ['anio', 'trimestre'], 100);

        usort($r['items'], fn ($a, $b) => [$a['anio'], $a['trimestre']] <=> [$b['anio'], $b['trimestre']]);

        return $r;
    }

    /**
     * Mix de producto. Es una de las métricas que cubre el 100% de la plata,
     * porque no depende de que el destino esté cargado.
     */
    public function mixProducto(): array
    {
        $filas = DB::connection('datamart')->table('dm_hecho_venta')
            ->whereRaw("TRIM(tipo_producto) <> ''")
            ->selectRaw('tipo_producto id, tipo_producto, fk_agencia_id,
                         SUM(ventas_usd) usd, SUM(pax) pax, SUM(cant_servicios) serv')
            ->groupBy('tipo_producto', 'fk_agencia_id')
            ->get();

        $r = $this->agruparYSuprimir($filas, 'id', ['tipo_producto'], 20);

        foreach ($r['items'] as &$item) {
            $item['nombre'] = self::NOMBRES_PRODUCTO[$item['tipo_producto']] ?? $item['tipo_producto'];
            $item['ticket'] = $item['serv'] > 0 ? $item['usd'] / $item['serv'] : 0;
        }

        return $r;
    }

    /**
     * Nombres de los códigos de producto.
     *
     * `tiposervicio` está vacía incluso en producción, así que el diccionario
     * se arma acá a partir de los códigos que realmente aparecen en los datos.
     */
    public const NOMBRES_PRODUCTO = [
        'AER' => 'Aéreo',
        'AEP' => 'Aéreo paquete',
        'HOT' => 'Hotelería',
        'TRA' => 'Traslado',
        'TRN' => 'Transporte',
        'EXC' => 'Excursión',
        'PAQ' => 'Paquete',
        'AUT' => 'Alquiler de auto',
        'ASI' => 'Asistencia al viajero',
        'ASV' => 'Asistencia al viajero',
        'CAE' => 'Cargo administrativo',
        'EVT' => 'Evento',
        'FEE' => 'Fee de servicio',
        'ADM' => 'Administrativo',
        'OTR' => 'Otros',
        'CRU' => 'Crucero',
    ];

    /**
     * Agrupa por dimensión sumando las agencias, y descarta las celdas que no
     * resisten el anonimato.
     *
     * Las suprimidas se cuentan y se devuelven aparte en vez de desaparecer sin
     * más: un total que no cierra con la suma de sus partes visibles tiene que
     * ser explicable.
     *
     * @param  Collection<int, object>  $filas  una fila por (dimensión, agencia)
     * @param  string[]  $atributos
     */
    private function agruparYSuprimir(Collection $filas, string $clave, array $atributos, int $limite, string $ordenarPor = 'usd'): array
    {
        $celdas = [];

        foreach ($filas as $f) {
            $id = (string) $f->{$clave};

            if (! isset($celdas[$id])) {
                $celdas[$id] = ['agencias' => [], 'usd' => 0.0, 'pax' => 0, 'serv' => 0, 'tramos' => 0, 'tickets' => 0, 'dias' => 0];

                foreach ($atributos as $a) {
                    $celdas[$id][$a] = $f->{$a};
                }
            }

            $usd = (float) ($f->usd ?? 0);
            $celdas[$id]['agencias'][] = $ordenarPor === 'tramos' ? (float) ($f->tramos ?? 0) : $usd;
            $celdas[$id]['usd'] += $usd;
            $celdas[$id]['pax'] += (int) ($f->pax ?? 0);
            $celdas[$id]['serv'] += (int) ($f->serv ?? 0);
            $celdas[$id]['tramos'] += (int) ($f->tramos ?? 0);
            $celdas[$id]['tickets'] += (int) ($f->tickets ?? 0);
            $celdas[$id]['dias'] += (int) ($f->dias ?? 0);
        }

        $visibles = [];
        $suprimidas = 0;
        $usdSuprimido = 0.0;

        foreach ($celdas as $id => $c) {
            $aportes = $c['agencias'];
            $total = array_sum($aportes);

            $pocasAgencias = count($aportes) < self::K_MINIMO;
            $dominada = $total > 0 && (max($aportes) / $total) > self::DOMINANCIA_MAXIMA;

            if ($pocasAgencias || $dominada) {
                $suprimidas++;
                $usdSuprimido += $c['usd'];

                continue;
            }

            $c['id'] = $id;
            $c['agencias'] = count($aportes);
            $visibles[] = $c;
        }

        usort($visibles, fn ($a, $b) => $b[$ordenarPor] <=> $a[$ordenarPor]);

        return [
            'items' => array_slice($visibles, 0, $limite),
            'suprimidas' => $suprimidas,
            'usd_suprimido' => $usdSuprimido,
            'total_celdas' => count($celdas),
        ];
    }

    private function formatearPeriodo(int $aaaamm): string
    {
        if ($aaaamm <= 0) {
            return '—';
        }

        $meses = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

        return $meses[($aaaamm % 100) - 1].' '.intdiv($aaaamm, 100);
    }
}
