<?php

namespace App\Services\Reportes;

use App\Services\ReporteIndustriaService;
use Illuminate\Support\Facades\DB;

/**
 * Compara una agencia contra su mercado local y contra el total.
 *
 * Es el reporte que se le entrega a la agencia, así que combina dos clases de
 * dato con reglas distintas: sus propias cifras van completas y sin anonimizar
 * —son suyas—, mientras que los agregados se calculan sin contarla a ella para
 * el umbral, porque al conocer su parte podría despejar el resto por resta.
 *
 * Se muestran dos versiones de cada agregado: el mercado completo, que coincide
 * con lo que dice el reporte general, y el resto del mercado, que es el
 * benchmark limpio contra sus competidores.
 */
class ComparativoAgencia
{
    public function __construct(private ReporteIndustriaService $reportes) {}

    /**
     * @return array<string, mixed>|null null si la agencia no tiene ventas
     */
    public function para(int $agenciaId): ?array
    {
        $agencia = DB::connection('datamart')->table('dm_agencia')->find($agenciaId);

        if ($agencia === null) {
            return null;
        }

        $propio = Universo::propioDe($agenciaId, $agencia->alias);
        $resumenPropio = $this->reportes->resumen($propio);

        if ($resumenPropio['ventas_usd'] <= 0) {
            return null;
        }

        $paisNombre = Universo::nombrePais($agencia->pais);
        $idsPais = Universo::idsDePais($agencia->pais);

        // El mercado local sólo sirve como referencia si hay contra quién
        // compararse: con menos agencias que el umbral, la línea se omite.
        $hayMercadoLocal = count($idsPais) - 1 >= ReporteIndustriaService::K_MINIMO;

        $mercadoPais = Universo::paraAgencia($idsPais, $agenciaId, $paisNombre);
        $mercadoTotal = Universo::paraAgencia(null, $agenciaId, 'Todos los mercados');

        $series = [
            'agencia' => ['etiqueta' => 'Tu agencia', 'resumen' => $resumenPropio],
            'total' => ['etiqueta' => 'Todos los mercados', 'resumen' => $this->reportes->resumen($mercadoTotal)],
            'resto_total' => ['etiqueta' => 'Resto de los mercados', 'resumen' => $this->reportes->resumen($mercadoTotal->sinElReceptor())],
        ];

        if ($hayMercadoLocal) {
            $series['pais'] = ['etiqueta' => $paisNombre, 'resumen' => $this->reportes->resumen($mercadoPais)];
            $series['resto_pais'] = ['etiqueta' => 'Resto de '.$paisNombre, 'resumen' => $this->reportes->resumen($mercadoPais->sinElReceptor())];
        }

        $referencia = $hayMercadoLocal ? $series['resto_pais']['resumen'] : $series['resto_total']['resumen'];

        return [
            'agencia' => [
                'alias' => $agencia->alias,
                'nombre' => $agencia->licencia_base,
                'pais' => $agencia->pais,
                'pais_nombre' => $paisNombre,
            ],
            'hay_mercado_local' => $hayMercadoLocal,
            'series' => $series,
            'indicadores' => $this->indicadores($resumenPropio, $referencia, $series),
            'participacion' => $this->participacion($resumenPropio, $series),
            'mix' => [
                'agencia' => $this->reportes->mixProducto($propio),
                'referencia' => $this->reportes->mixProducto($hayMercadoLocal ? $mercadoPais : $mercadoTotal),
            ],
            'estacionalidad' => [
                'agencia' => $this->reportes->estacionalidad('venta', $propio),
                'referencia' => $this->reportes->estacionalidad('venta', $hayMercadoLocal ? $mercadoPais : $mercadoTotal),
            ],
            'referencia_etiqueta' => $hayMercadoLocal ? 'Resto de '.$paisNombre : 'Resto de los mercados',
        ];
    }

    /**
     * Indicadores comparables entre agencias de tamaños distintos.
     *
     * El índice toma como base 100 al resto del mercado: por encima de 100 la
     * agencia está por arriba de sus competidores. Es lo que hace legible la
     * comparación sin depender del volumen.
     *
     * @return array<int, array<string, mixed>>
     */
    private function indicadores(array $propio, array $referencia, array $series): array
    {
        $indicadores = [
            [
                'nombre' => 'Ticket promedio',
                'unidad' => 'usd',
                'agencia' => $propio['ticket_promedio'],
                'referencia' => $referencia['ticket_promedio'],
                'mejor' => 'alto',
            ],
            [
                'nombre' => 'Anticipación de compra aérea',
                'unidad' => 'dias',
                'agencia' => $propio['aereo_anticipacion'],
                'referencia' => $referencia['aereo_anticipacion'],
                'mejor' => 'neutro',
            ],
            [
                'nombre' => 'Tasa de anulación',
                'unidad' => 'pct',
                'agencia' => $propio['tasa_anulacion'],
                'referencia' => $referencia['tasa_anulacion'],
                'mejor' => 'bajo',
            ],
            [
                'nombre' => 'Pasajeros por servicio',
                'unidad' => 'num',
                'agencia' => $propio['servicios'] > 0 ? $propio['pax'] / $propio['servicios'] : 0,
                'referencia' => $referencia['servicios'] > 0 ? $referencia['pax'] / $referencia['servicios'] : 0,
                'mejor' => 'neutro',
            ],
        ];

        foreach ($indicadores as &$i) {
            $i['indice'] = $i['referencia'] > 0 ? $i['agencia'] / $i['referencia'] * 100 : null;
        }

        return $indicadores;
    }

    /**
     * Cuánto pesa la agencia dentro de cada mercado.
     *
     * @return array<int, array<string, mixed>>
     */
    private function participacion(array $propio, array $series): array
    {
        $out = [];

        foreach (['pais', 'total'] as $clave) {
            if (! isset($series[$clave])) {
                continue;
            }

            $mercado = $series[$clave]['resumen'];

            $out[] = [
                'mercado' => $series[$clave]['etiqueta'],
                'agencias' => $mercado['agencias'],
                'ventas_mercado' => $mercado['ventas_usd'],
                'participacion' => $mercado['ventas_usd'] > 0 ? $propio['ventas_usd'] / $mercado['ventas_usd'] : 0,
            ];
        }

        return $out;
    }
}
