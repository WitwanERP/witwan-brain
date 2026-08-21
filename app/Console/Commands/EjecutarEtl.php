<?php

namespace App\Console\Commands;

use App\Services\Etl\ConexionTenant;
use App\Services\Etl\ConformadorDestinos;
use App\Services\Etl\ExtractorAereo;
use App\Services\Etl\ExtractorVentas;
use App\Services\Etl\TipoCambio;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * Carga el datamart de industria con las ventas de todas las agencias.
 *
 * Lee de las bases de producción sólo con SELECT, agrega en el origen y escribe
 * únicamente celdas resumidas. Un tenant que falla no aborta la corrida: queda
 * registrado en dm_etl_run, porque una agencia que falla en silencio se lee
 * después como "esa agencia no vendió".
 */
class EjecutarEtl extends Command
{
    protected $signature = 'witwan:etl
        {--base=* : Bases puntuales a procesar. Por defecto, todos los tenants productivos}
        {--desde= : Fecha de corte AAAA-MM-DD. Por defecto, 3 años atrás}
        {--dry-run : Extrae y muestra el resumen sin escribir en el datamart}';

    protected $description = 'Consolida las ventas de las agencias en el datamart de industria';

    public function __construct(
        private ConexionTenant $conexion,
        private ConformadorDestinos $conformador,
        private ExtractorVentas $extractor,
        private ExtractorAereo $extractorAereo,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if (config('database.connections.tenant.username') === null) {
            $this->error('Falta configurar TENANT_DB_USERNAME / TENANT_DB_PASSWORD en el .env.');

            return self::FAILURE;
        }

        $desde = $this->option('desde') ?: now()->subYears(3)->toDateString();
        $seco = (bool) $this->option('dry-run');

        $tenants = $this->tenantsAProcesar();

        $this->info(($seco ? '[dry-run] ' : '').'Procesando '.count($tenants)." agencia(s) desde {$desde}");
        $this->newLine();

        $totales = ['ok' => 0, 'error' => 0, 'celdas' => 0, 'usd' => 0.0, 'rechazos' => 0];

        foreach ($tenants as $key => $tenant) {
            $r = $this->procesar($key, $tenant, $desde, $seco);

            $totales['ok'] += $r['ok'] ? 1 : 0;
            $totales['error'] += $r['ok'] ? 0 : 1;
            $totales['celdas'] += $r['celdas'];
            $totales['usd'] += $r['usd'];
            $totales['rechazos'] += $r['rechazos'];
        }

        if (! $seco) {
            $this->recalcularDimensiones();
        }

        $this->newLine();
        $this->info(sprintf(
            'Listo: %d agencias ok, %d con error, %s celdas, USD %s, %s celdas rechazadas',
            $totales['ok'], $totales['error'],
            number_format($totales['celdas']),
            number_format($totales['usd'], 2),
            number_format($totales['rechazos'])
        ));

        return $totales['error'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return array<string, array{base: string, pais: string, licencia_ids: int[]}> */
    private function tenantsAProcesar(): array
    {
        $todos = $this->conexion->tenantsProductivos();

        if ($bases = $this->option('base')) {
            return array_filter($todos, fn ($t) => in_array($t['base'], $bases, true));
        }

        return $todos;
    }

    /**
     * @param  array{base: string, pais: string, licencia_ids: int[]}  $tenant
     * @return array{ok: bool, celdas: int, usd: float, rechazos: int}
     */
    private function procesar(string $key, array $tenant, string $desde, bool $seco): array
    {
        $base = $tenant['base'];
        $vacio = ['ok' => false, 'celdas' => 0, 'usd' => 0.0, 'rechazos' => 0];

        $agenciaId = $seco ? 0 : $this->registrarAgencia($key, $tenant);
        $runId = $seco ? 0 : $this->abrirRun($base);

        // El armado ocurre dentro del closure a propósito: extraer() devuelve un
        // cursor, y la conexión 'tenant' se reapunta a otra base en cuanto se
        // procesa el siguiente tenant. Consumirlo afuera dejaría el cursor
        // colgando de una conexión que ya cambió de base.
        [$datos, $error] = $this->conexion->intentar($base, function (Connection $c) use ($desde, $base, $seco, $agenciaId) {
            $monedaBasica = $this->extractor->monedaBasica($c);
            $tc = TipoCambio::derivarDe($c, $monedaBasica, $desde);
            $destinos = $this->conformador->conformarPara($c, $base, ! $seco);

            return [
                'tc' => $tc,
                'destinos' => $destinos,
                'armado' => $this->armarFilas($this->extractor->extraer($c, $desde), $tc, $destinos['mapa'], $agenciaId),
                'moneda_basica' => $monedaBasica,
            ];
        }, $tenant['host'] ?? null);

        if ($error !== null) {
            $this->line("  <fg=red>✗</> {$base}: ".mb_substr($error, 0, 90));

            if (! $seco) {
                $this->cerrarRun($runId, 'error', $error);
            }

            return $vacio;
        }

        $armado = $datos['armado'];

        if ($seco) {
            $this->mostrarResumen($base, $armado, $datos);

            return ['ok' => true, 'celdas' => count($armado['filas']), 'usd' => $armado['usd'], 'rechazos' => array_sum($armado['rechazos'])];
        }

        $this->escribir($agenciaId, $armado['filas'], $desde);
        $aereo = $this->procesarAereo($base, $agenciaId, $desde, $datos['tc'], $tenant['host'] ?? null);
        $this->guardarRechazos($runId, $base, $armado['rechazos']);
        $this->actualizarRangoAgencia($agenciaId, $armado['filas']);
        $this->cerrarRun($runId, 'ok', null, $armado['leidas'], count($armado['filas']), array_sum($armado['rechazos']));

        $this->line(sprintf(
            '  <fg=green>✓</> %-24s %5d celdas  USD %14s  rutas aéreas: %-5d rechazos: %d',
            $base, count($armado['filas']), number_format($armado['usd'], 2),
            $aereo, array_sum($armado['rechazos'])
        ));

        return ['ok' => true, 'celdas' => count($armado['filas']), 'usd' => $armado['usd'], 'rechazos' => array_sum($armado['rechazos'])];
    }

    /**
     * Convierte las celdas crudas a filas del datamart: mapea el destino local
     * al conformado y pasa los importes a dólares.
     *
     * Consume el cursor de a una fila y acumula sólo el array agrupado, que es
     * mucho más chico que el resultado crudo. Materializar ambos a la vez es lo
     * que agotaba la memoria en las agencias grandes.
     *
     * @param  array<int, int>  $mapa
     * @return array{filas: array<string, array<string, mixed>>, usd: float, rechazos: array<string, int>, leidas: int}
     */
    private function armarFilas(LazyCollection $celdas, TipoCambio $tc, array $mapa, int $agenciaId): array
    {
        $filas = [];
        $rechazos = [];
        $usdTotal = 0.0;
        $leidas = 0;

        // Un string calculado una sola vez, en vez de dos objetos Carbon por
        // fila: con decenas de miles de celdas, esos objetos eran la mayor
        // fuente de memoria de todo el proceso.
        $ahora = now()->toDateTimeString();

        foreach ($celdas as $celda) {
            $leidas++;
            $anio = (int) $celda->anio_venta;
            $mes = (int) $celda->mes_venta;

            $ventas = $tc->aDolares((float) $celda->ventas, (string) $celda->moneda, $anio, $mes);

            if ($ventas === null) {
                // Sin tipo de cambio la celda no se puede expresar en dólares.
                // Se cuenta aparte en vez de sumarse como cero, que desinflaría
                // el total sin dejar rastro.
                $rechazos['sin_tipo_cambio'] = ($rechazos['sin_tipo_cambio'] ?? 0) + 1;

                continue;
            }

            $costo = $tc->aDolares((float) $celda->costo, (string) $celda->moneda, $anio, $mes) ?? 0.0;
            $renta = $tc->aDolares((float) $celda->renta, (string) $celda->moneda, $anio, $mes) ?? 0.0;

            $ciudadOrigen = (int) $celda->ciudad_origen;
            $destinoId = $mapa[$ciudadOrigen] ?? 0;

            if ($destinoId === 0) {
                $rechazos[$ciudadOrigen === 0 ? 'sin_destino_cargado' : 'destino_no_resuelto']
                    = ($rechazos[$ciudadOrigen === 0 ? 'sin_destino_cargado' : 'destino_no_resuelto'] ?? 0) + 1;
            }

            $usdTotal += $ventas;

            $tipo = mb_substr((string) $celda->tipo_producto, 0, 5);
            $moneda = mb_substr((string) $celda->moneda, 0, 5);

            // Dos ciudades distintas del catálogo local pueden conformar al
            // mismo destino ("Buenos Aires" y "BUENOS AIRES"). Cuando pasa, sus
            // celdas comparten el grano del datamart y hay que sumarlas: si se
            // insertaran por separado chocarían contra el índice único.
            $clave = implode('|', [
                $anio, $mes, (int) $celda->anio_viaje, (int) $celda->mes_viaje,
                $destinoId, $tipo, $moneda,
            ]);

            if (! isset($filas[$clave])) {
                $filas[$clave] = [
                    'fk_agencia_id' => $agenciaId,
                    'anio_venta' => $anio,
                    'mes_venta' => $mes,
                    'anio_viaje' => (int) $celda->anio_viaje,
                    'mes_viaje' => (int) $celda->mes_viaje,
                    'fk_destino_id' => $destinoId,
                    'tipo_producto' => $tipo,
                    'moneda_origen' => $moneda,
                    'ventas_usd' => 0.0,
                    'costo_usd' => 0.0,
                    'renta_usd' => 0.0,
                    'pax' => 0,
                    'cant_servicios' => 0,
                    'cant_reservas' => 0,
                    'cant_anuladas' => 0,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ];
            }

            $filas[$clave]['ventas_usd'] += $ventas;
            $filas[$clave]['costo_usd'] += $costo;
            $filas[$clave]['renta_usd'] += $renta;
            $filas[$clave]['pax'] += max(0, (int) $celda->pax);
            $filas[$clave]['cant_servicios'] += (int) $celda->cant_servicios;
            // cant_reservas se suma aunque un mismo expediente pueda tocar dos
            // ciudades que conforman al mismo destino: el sobreconteo es acotado
            // y preferible a perder la escala del denominador.
            $filas[$clave]['cant_reservas'] += (int) $celda->cant_reservas;
            $filas[$clave]['cant_anuladas'] += (int) $celda->cant_anuladas;
        }

        // Sin array_values() ni una segunda pasada de redondeo: cada copia del
        // array pesa lo mismo que el original. El redondeo se hace por lote al
        // insertar, donde la memoria está acotada.
        return ['filas' => $filas, 'usd' => $usdTotal, 'rechazos' => $rechazos, 'leidas' => $leidas];
    }

    /**
     * Carga la demanda aérea de la agencia.
     *
     * Va aparte de las ventas porque no hay forma de unir un vuelo con su
     * venta, y justamente por eso tampoco hay riesgo de doble conteo: las dos
     * tablas responden preguntas distintas y nunca se suman entre sí.
     *
     * Es la única fuente con destino completo, ya que los tramos traen códigos
     * IATA del GDS en vez de ids de ciudad de cada catálogo local.
     */
    private function procesarAereo(string $base, int $agenciaId, string $desde, TipoCambio $tc, ?string $host = null): int
    {
        $dm = DB::connection('datamart');
        [$anioCorte, $mesCorte] = array_map('intval', explode('-', substr($desde, 0, 7)));

        $dm->table('dm_hecho_aereo')
            ->where('fk_agencia_id', $agenciaId)
            ->whereRaw('(anio_emision * 100 + mes_emision) >= ?', [$anioCorte * 100 + $mesCorte])
            ->delete();

        // Se agrupa en streaming: el cursor viene ordenado por la clave del
        // grano, así que al cambiar de clave la celda anterior ya está completa
        // y se puede escribir. Acumular todas las rutas antes de insertar
        // agotaba la memoria en las agencias con mucho aéreo.
        [$escritas, $error] = $this->conexion->intentar($base, function (Connection $c) use ($desde, $tc, $agenciaId, $dm) {
            $ahora = now()->toDateTimeString();
            $lote = [];
            $actual = null;
            $claveActual = null;
            $escritas = 0;

            $volcar = function (array &$lote, bool $forzar = false) use ($dm, &$escritas) {
                if ($lote === [] || (! $forzar && count($lote) < 500)) {
                    return;
                }

                foreach ($lote as $i => $f) {
                    $lote[$i]['tarifa_usd'] = round($f['tarifa_usd'], 2);
                    $lote[$i]['comision_usd'] = round($f['comision_usd'], 2);
                }

                $dm->table('dm_hecho_aereo')->insert($lote);
                $escritas += count($lote);
                $lote = [];
            };

            foreach ($this->extractorAereo->extraer($c, $desde) as $r) {
                $origen = mb_substr((string) $r->origen, 0, 5);
                $destino = mb_substr((string) $r->destino, 0, 5);

                // Un tramo sin ruta no aporta nada al reporte de destinos.
                if ($origen === '' || $destino === '') {
                    continue;
                }

                $anio = (int) $r->anio_emision;
                $mes = (int) $r->mes_emision;
                $aerolinea = mb_substr((string) $r->aerolinea, 0, 10);

                $clave = implode('|', [$anio, $mes, (int) $r->anio_vuelo, (int) $r->mes_vuelo, $origen, $destino, $aerolinea]);

                if ($clave !== $claveActual) {
                    if ($actual !== null) {
                        $lote[] = $actual;
                        $volcar($lote);
                    }

                    $claveActual = $clave;
                    $actual = [
                        'fk_agencia_id' => $agenciaId,
                        'anio_emision' => $anio,
                        'mes_emision' => $mes,
                        'anio_vuelo' => (int) $r->anio_vuelo,
                        'mes_vuelo' => (int) $r->mes_vuelo,
                        'origen' => $origen,
                        'destino' => $destino,
                        'aerolinea' => $aerolinea,
                        'internacional' => (bool) $r->internacional,
                        'tramos' => 0,
                        'tickets' => 0,
                        'tarifa_usd' => 0.0,
                        'comision_usd' => 0.0,
                        'dias_anticipacion_acum' => 0,
                        'created_at' => $ahora,
                        'updated_at' => $ahora,
                    ];
                }

                // La moneda no entra en el grano: dos monedas sobre la misma
                // ruta y mes se acumulan ya convertidas a dólares.
                $actual['tarifa_usd'] += $tc->aDolares((float) $r->tarifa, (string) $r->moneda, $anio, $mes) ?? 0.0;
                $actual['comision_usd'] += $tc->aDolares((float) $r->comision, (string) $r->moneda, $anio, $mes) ?? 0.0;
                $actual['tramos'] += (int) $r->tramos;
                $actual['tickets'] += (int) $r->tickets;
                $actual['dias_anticipacion_acum'] += (int) $r->dias_anticipacion;
            }

            if ($actual !== null) {
                $lote[] = $actual;
            }

            $volcar($lote, true);

            return $escritas;
        }, $host);

        return $error === null ? (int) $escritas : 0;
    }

    /** @param array<string, array<string, mixed>> $filas */
    private function escribir(int $agenciaId, array $filas, string $desde): void
    {
        $dm = DB::connection('datamart');

        $dm->transaction(function () use ($dm, $agenciaId, $filas, $desde) {
            [$anio, $mes] = array_map('intval', explode('-', substr($desde, 0, 7)));

            // Se reemplaza la ventana completa en vez de hacer upsert: si una
            // venta se borró en el origen, su celda tiene que desaparecer acá.
            $dm->table('dm_hecho_venta')
                ->where('fk_agencia_id', $agenciaId)
                ->whereRaw('(anio_venta * 100 + mes_venta) >= ?', [$anio * 100 + $mes])
                ->delete();

            // array_chunk descarta las claves compuestas y devuelve listas, que
            // es lo que espera insert().
            foreach (array_chunk($filas, 500) as $lote) {
                foreach ($lote as $i => $f) {
                    $lote[$i]['ventas_usd'] = round($f['ventas_usd'], 2);
                    $lote[$i]['costo_usd'] = round($f['costo_usd'], 2);
                    $lote[$i]['renta_usd'] = round($f['renta_usd'], 2);
                }

                $dm->table('dm_hecho_venta')->insert($lote);
            }
        });
    }

    /** @param array{base: string, pais: string, licencia_ids: int[]} $tenant */
    private function registrarAgencia(string $key, array $tenant): int
    {
        $dm = DB::connection('datamart');

        $dm->table('dm_agencia')->upsert([[
            'licencia_base' => $tenant['base'],
            'alias' => $this->conexion->alias($key),
            'pais' => mb_substr($tenant['pais'], 0, 5),
            'activa' => true,
            'filas_licencia' => count($tenant['licencia_ids']),
            'created_at' => now(),
            'updated_at' => now(),
        ]], ['licencia_base'], ['alias', 'pais', 'activa', 'filas_licencia', 'updated_at']);

        return (int) $dm->table('dm_agencia')->where('licencia_base', $tenant['base'])->value('id');
    }

    /** @param array<int, array<string, mixed>> $filas */
    private function actualizarRangoAgencia(int $agenciaId, array $filas): void
    {
        if ($filas === []) {
            return;
        }

        $claves = array_map(fn ($f) => $f['anio_venta'] * 100 + $f['mes_venta'], $filas);
        $min = min($claves);
        $max = max($claves);

        DB::connection('datamart')->table('dm_agencia')->where('id', $agenciaId)->update([
            'primera_venta' => sprintf('%04d-%02d-01', intdiv($min, 100), $min % 100),
            'ultima_venta' => sprintf('%04d-%02d-01', intdiv($max, 100), $max % 100),
            'updated_at' => now(),
        ]);
    }

    private function abrirRun(string $base): int
    {
        return (int) DB::connection('datamart')->table('dm_etl_run')->insertGetId([
            'licencia_base' => $base,
            'inicio' => now(),
            'estado' => 'corriendo',
        ]);
    }

    private function cerrarRun(int $runId, string $estado, ?string $error, int $leidas = 0, int $escritas = 0, int $rechazos = 0): void
    {
        if ($runId === 0) {
            return;
        }

        DB::connection('datamart')->table('dm_etl_run')->where('id', $runId)->update([
            'fin' => now(),
            'estado' => $estado,
            'error' => $error !== null ? mb_substr($error, 0, 2000) : null,
            'filas_leidas' => $leidas,
            'celdas_escritas' => $escritas,
            'rechazos' => $rechazos,
        ]);
    }

    /** @param array<string, int> $rechazos */
    private function guardarRechazos(int $runId, string $base, array $rechazos): void
    {
        foreach ($rechazos as $motivo => $cantidad) {
            DB::connection('datamart')->table('dm_rechazo')->insert([
                'fk_etl_run_id' => $runId,
                'licencia_base' => $base,
                'motivo' => $motivo,
                'cantidad' => $cantidad,
                'muestra_codigo' => '',
            ]);
        }
    }

    /**
     * Deja en la dimensión de destinos cuánto pesa cada uno: es lo que ordena
     * la cola de curación por plata en vez de por cantidad de nombres.
     */
    private function recalcularDimensiones(): void
    {
        $dm = DB::connection('datamart');

        $dm->statement('
            UPDATE dm_destino d
            LEFT JOIN (
                SELECT fk_destino_id,
                       SUM(ventas_usd) AS usd,
                       COUNT(DISTINCT fk_agencia_id) AS agencias
                FROM dm_hecho_venta
                GROUP BY fk_destino_id
            ) h ON h.fk_destino_id = d.id
            SET d.ventas_usd_acum = COALESCE(h.usd, 0),
                d.agencias_que_lo_usan = COALESCE(h.agencias, 0)
        ');
    }

    private function mostrarResumen(string $base, array $armado, array $datos): void
    {
        $this->line("  <fg=cyan>{$base}</>");
        $this->line(sprintf('    celdas: %d | USD: %s | destinos nuevos: %d',
            count($armado['filas']), number_format($armado['usd'], 2), $datos['destinos']['nuevos']));

        foreach ($armado['rechazos'] as $motivo => $n) {
            $this->line("    rechazo {$motivo}: {$n}");
        }

        $tc = $datos['tc']->tabla();

        if ($tc !== []) {
            $ultimo = array_key_last($tc);
            $this->line("    tipo de cambio {$ultimo}: ".number_format($tc[$ultimo], 2)." {$datos['moneda_basica']}/USD");
        }
    }
}
