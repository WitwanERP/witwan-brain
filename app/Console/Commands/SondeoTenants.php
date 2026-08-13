<?php

namespace App\Console\Commands;

use App\Services\Etl\ConexionTenant;
use App\Services\Etl\NormalizadorNombre;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Throwable;

/**
 * Fase 0 del datamart de industria: descubrimiento.
 *
 * El esquema operativo que tenemos de referencia (witwan_indices_test) está
 * vacío, así que hay cosas que no se pueden saber sin mirar una base real:
 * qué código de estado significa "anulado", qué tipo de producto es aéreo, y
 * sobre todo cuán parecidos son los catálogos de ciudad entre agencias.
 *
 * Este comando SÓLO LEE y sólo imprime. No escribe en ninguna base.
 */
class SondeoTenants extends Command
{
    protected $signature = 'witwan:sondeo
        {--base=* : Bases a sondear. Si se omite, toma las primeras --cantidad de tenants productivos}
        {--cantidad=3 : Cuántos tenants sondear cuando no se pasan bases explícitas}
        {--json= : Ruta donde volcar el resultado crudo en JSON}';

    protected $description = 'Sondea bases de agencias para resolver diccionarios, volumen y calidad de la dimensión geográfica';

    public function __construct(
        private ConexionTenant $conexion,
        private NormalizadorNombre $norm,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if (config('database.connections.tenant.username') === null) {
            $this->error('Falta configurar TENANT_DB_USERNAME / TENANT_DB_PASSWORD en el .env.');
            $this->line('Se necesita un usuario MySQL de sólo lectura con SELECT sobre las bases witwan_*.');

            return self::FAILURE;
        }

        $bases = $this->basesASondear();

        if ($bases === []) {
            $this->error('No hay bases para sondear.');

            return self::FAILURE;
        }

        $this->info('Sondeando '.count($bases).' base(s): '.implode(', ', $bases));
        $this->newLine();

        $resultado = [];

        foreach ($bases as $base) {
            $this->line("<fg=cyan>═══ {$base} ═══</>");

            [$datos, $error] = $this->conexion->intentar($base, fn (Connection $c) => $this->sondear($c));

            if ($error !== null) {
                $this->error("  No se pudo leer {$base}: {$error}");
                $resultado[$base] = ['error' => $error];

                continue;
            }

            $resultado[$base] = $datos;
            $this->mostrar($datos);
            $this->newLine();
        }

        $this->compararCatalogosGeo($resultado);

        if ($ruta = $this->option('json')) {
            file_put_contents($ruta, json_encode($resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $this->info("JSON crudo escrito en {$ruta}");
        }

        return self::SUCCESS;
    }

    /** @return string[] */
    private function basesASondear(): array
    {
        if ($bases = $this->option('base')) {
            return $bases;
        }

        $tenants = $this->conexion->tenantsProductivos();

        return array_slice(array_column($tenants, 'base'), 0, (int) $this->option('cantidad'));
    }

    /** @return array<string, mixed> */
    private function sondear(Connection $c): array
    {
        return [
            'diccionarios' => $this->diccionarios($c),
            'estados_en_uso' => $this->estadosEnUso($c),
            'volumen' => $this->volumen($c),
            'importes' => $this->importes($c),
            'geo' => $this->geo($c),
            'columnas' => $this->columnas($c),
        ];
    }

    /**
     * Los catálogos que faltan para poder filtrar anulaciones y segmentar
     * por tipo de producto. Sin esto el ETL no se puede escribir.
     *
     * @return array<string, mixed>
     */
    private function diccionarios(Connection $c): array
    {
        $tablas = [
            'filestatus' => ['filestatus_id', 'filestatus_nombre'],
            'tiposervicio' => ['tiposervicio_id', 'tiposervicio_nombre'],
            'sistema' => ['sistema_id', 'sistema_nombre'],
            'moneda' => ['moneda_id', 'moneda_nombre', 'moneda_basica'],
        ];

        $out = [];

        foreach ($tablas as $tabla => $_) {
            try {
                $out[$tabla] = $c->table($tabla)->limit(60)->get()->map(fn ($f) => (array) $f)->all();
            } catch (Throwable $e) {
                $out[$tabla] = ['error' => $this->resumirError($e)];
            }
        }

        return $out;
    }

    /**
     * Qué valores de estado aparecen realmente en los datos, con su peso.
     * Un código que existe en el diccionario pero no se usa nunca no importa;
     * uno que se usa mucho y no está documentado, sí.
     *
     * @return array<string, mixed>
     */
    private function estadosEnUso(Connection $c): array
    {
        $columnas = [
            'servicio' => ['status', 'devuelto', 'facturado', 'origen', 'fk_tipoproducto_id'],
            'reserva' => ['fk_filestatus_id', 'escotizacion'],
            'factura' => ['statusfactura'],
        ];

        $out = [];

        foreach ($columnas as $tabla => $cols) {
            foreach ($cols as $col) {
                try {
                    $out["{$tabla}.{$col}"] = $c->table($tabla)
                        ->select($col.' as valor', $c->raw('COUNT(*) as n'))
                        ->groupBy($col)
                        ->orderByDesc('n')
                        ->limit(15)
                        ->get()
                        ->map(fn ($f) => [(string) $f->valor => (int) $f->n])
                        ->all();
                } catch (Throwable $e) {
                    $out["{$tabla}.{$col}"] = ['error' => $this->resumirError($e)];
                }
            }
        }

        return $out;
    }

    /**
     * Cuántas filas hay que procesar y en qué rango de fechas. Define si el
     * ETL puede ser un solo GROUP BY o necesita chunking por mes.
     *
     * @return array<string, mixed>
     */
    private function volumen(Connection $c): array
    {
        $tablas = [
            'reserva' => 'fecha_alta',
            'servicio' => 'vigencia_ini',
            'pnraereo' => 'pnraereo_fechaemision',
            'factura' => 'factura_fecha',
        ];

        $out = [];

        foreach ($tablas as $tabla => $fecha) {
            try {
                $r = $c->table($tabla)
                    ->select(
                        $c->raw('COUNT(*) as filas'),
                        $c->raw("MIN(NULLIF({$fecha}, '0000-00-00')) as desde"),
                        $c->raw("MAX(NULLIF({$fecha}, '0000-00-00')) as hasta")
                    )
                    ->first();

                $ultimos3 = $c->table($tabla)
                    ->where($fecha, '>=', now()->subYears(3)->toDateString())
                    ->count();

                $out[$tabla] = [
                    'filas' => (int) $r->filas,
                    'desde' => $r->desde,
                    'hasta' => $r->hasta,
                    'ultimos_3_anios' => $ultimos3,
                ];
            } catch (Throwable $e) {
                $out[$tabla] = ['error' => $this->resumirError($e)];
            }
        }

        return $out;
    }

    /**
     * servicio.total y servicio.totalservicio son homónimos de semántica
     * indeterminada; elegir mal desplaza todos los importes del reporte.
     * También verifica que el tipo de cambio congelado sea usable.
     *
     * @return array<string, mixed>
     */
    private function importes(Connection $c): array
    {
        try {
            $r = $c->table('servicio')
                ->select(
                    $c->raw('COUNT(*) as filas'),
                    $c->raw('SUM(total) as suma_total'),
                    $c->raw('SUM(totalservicio) as suma_totalservicio'),
                    $c->raw('SUM(CASE WHEN total = totalservicio THEN 1 ELSE 0 END) as iguales'),
                    $c->raw('SUM(CASE WHEN cotventa IS NULL OR cotventa = 0 THEN 1 ELSE 0 END) as cotventa_cero'),
                    $c->raw('SUM(CASE WHEN cotcosto IS NULL OR cotcosto = 0 THEN 1 ELSE 0 END) as cotcosto_cero'),
                    $c->raw('MIN(cotventa) as cotventa_min'),
                    $c->raw('MAX(cotventa) as cotventa_max')
                )
                ->first();

            return (array) $r;
        } catch (Throwable $e) {
            return ['error' => $this->resumirError($e)];
        }
    }

    /**
     * El sondeo más importante: mide si agrupar destinos por nombre es viable.
     *
     * @return array<string, mixed>
     */
    private function geo(Connection $c): array
    {
        $out = [];

        try {
            $out['ciudades'] = $c->table('ciudad')->count();
            $out['ciudades_con_codigo'] = $c->table('ciudad')->whereRaw("TRIM(ciudad_codigo) <> ''")->count();
            $out['ciudades_aeropuerto'] = $c->table('ciudad')->where('ap', 1)->count();
            $out['paises'] = $c->table('pais')->count();
            $out['paises_con_codigo'] = $c->table('pais')->whereRaw("TRIM(pais_codigo) <> ''")->count();
        } catch (Throwable $e) {
            $out['catalogo'] = ['error' => $this->resumirError($e)];
        }

        // Qué porcentaje de las ventas apunta a una ciudad que existe en el catálogo.
        try {
            $r = $c->table('servicio as s')
                ->leftJoin('ciudad as c', 'c.ciudad_id', '=', 's.fk_ciudad_id')
                ->select(
                    $c->raw('COUNT(*) as servicios'),
                    $c->raw('SUM(CASE WHEN s.fk_ciudad_id = 0 THEN 1 ELSE 0 END) as sin_ciudad'),
                    $c->raw('SUM(CASE WHEN s.fk_ciudad_id <> 0 AND c.ciudad_id IS NULL THEN 1 ELSE 0 END) as ciudad_huerfana')
                )
                ->first();

            $out['resolucion_destino'] = (array) $r;
        } catch (Throwable $e) {
            $out['resolucion_destino'] = ['error' => $this->resumirError($e)];
        }

        // Top de destinos por facturación: es lo que hay que curar primero.
        try {
            $out['top_destinos'] = $c->table('servicio as s')
                ->join('ciudad as c', 'c.ciudad_id', '=', 's.fk_ciudad_id')
                ->join('pais as p', 'p.pais_id', '=', 'c.fk_pais_id')
                ->select(
                    'c.ciudad_nombre',
                    'p.pais_nombre',
                    $c->raw('COUNT(*) as servicios'),
                    $c->raw('SUM(s.total / NULLIF(s.cotventa, 0)) as ventas_usd')
                )
                ->groupBy('c.ciudad_nombre', 'p.pais_nombre')
                ->orderByDesc('ventas_usd')
                ->limit(50)
                ->get()
                ->map(fn ($f) => [
                    'ciudad' => $f->ciudad_nombre,
                    'ciudad_norm' => $this->norm->normalizar($f->ciudad_nombre),
                    'pais' => $f->pais_nombre,
                    'pais_norm' => $this->norm->normalizar($f->pais_nombre),
                    'servicios' => (int) $f->servicios,
                    'ventas_usd' => round((float) $f->ventas_usd, 2),
                ])
                ->all();
        } catch (Throwable $e) {
            $out['top_destinos'] = ['error' => $this->resumirError($e)];
        }

        return $out;
    }

    /**
     * Firma de columnas por tabla, para detectar drift entre bases legacy que
     * evolucionaron por separado. Asumir esquema idéntico es el error más
     * probable de este proyecto.
     *
     * @return array<string, array<int, string>>
     */
    private function columnas(Connection $c): array
    {
        $out = [];

        foreach (['servicio', 'reserva', 'ciudad', 'pais', 'factura', 'pnraereo'] as $tabla) {
            try {
                $out[$tabla] = $c->getSchemaBuilder()->getColumnListing($tabla);
            } catch (Throwable $e) {
                $out[$tabla] = ['error' => $this->resumirError($e)];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $d */
    private function mostrar(array $d): void
    {
        foreach (['filestatus', 'tiposervicio'] as $dic) {
            $filas = $d['diccionarios'][$dic] ?? [];

            if (isset($filas['error'])) {
                $this->warn("  {$dic}: {$filas['error']}");

                continue;
            }

            $this->line("  <fg=yellow>{$dic}</> — ".count($filas).' filas');

            foreach (array_slice($filas, 0, 20) as $f) {
                $this->line('    '.implode(' | ', array_map(fn ($v) => (string) $v, array_slice((array) $f, 0, 3))));
            }
        }

        if (! isset($d['volumen']['servicio']['error'])) {
            $v = $d['volumen']['servicio'];
            $this->line("  <fg=yellow>servicio</> — {$v['filas']} filas, {$v['ultimos_3_anios']} en los últimos 3 años ({$v['desde']} → {$v['hasta']})");
        }

        $geo = $d['geo'];

        if (isset($geo['ciudades'])) {
            $this->line("  <fg=yellow>geo</> — {$geo['ciudades']} ciudades, {$geo['ciudades_con_codigo']} con código, {$geo['ciudades_aeropuerto']} aeropuertos, {$geo['paises']} países");
        }

        if (isset($geo['resolucion_destino']['servicios'])) {
            $r = $geo['resolucion_destino'];
            $this->line("  <fg=yellow>destinos</> — {$r['servicios']} servicios, {$r['sin_ciudad']} sin ciudad, {$r['ciudad_huerfana']} con ciudad inexistente");
        }

        if (! isset($d['importes']['error'])) {
            $i = $d['importes'];
            $this->line('  <fg=yellow>importes</> — total≠totalservicio en '.((int) $i['filas'] - (int) $i['iguales'])." de {$i['filas']} filas; cotventa en cero: {$i['cotventa_cero']}");
        }
    }

    /**
     * La pregunta que decide el esfuerzo de curación: ¿las agencias escriben
     * los destinos parecido, o cada una a su manera?
     *
     * @param  array<string, mixed>  $resultado
     */
    private function compararCatalogosGeo(array $resultado): void
    {
        $porBase = [];

        foreach ($resultado as $base => $datos) {
            $top = $datos['geo']['top_destinos'] ?? null;

            if (! is_array($top) || isset($top['error'])) {
                continue;
            }

            $porBase[$base] = array_column($top, 'ciudad_norm');
        }

        if (count($porBase) < 2) {
            return;
        }

        $this->line('<fg=cyan>═══ Solapamiento de destinos entre bases ═══</>');

        $bases = array_keys($porBase);

        for ($i = 0; $i < count($bases); $i++) {
            for ($j = $i + 1; $j < count($bases); $j++) {
                $a = $porBase[$bases[$i]];
                $b = $porBase[$bases[$j]];
                $comunes = count(array_intersect($a, $b));
                $menor = max(1, min(count($a), count($b)));
                $pct = round($comunes / $menor * 100, 1);

                $this->line("  {$bases[$i]} ∩ {$bases[$j]}: {$comunes} nombres en común ({$pct}% del más chico)");
            }
        }

        $this->newLine();
        $this->line('  Si el solapamiento es alto, agrupar por nombre es viable y la curación es acotada.');
        $this->line('  Si es bajo, cada agencia escribe los destinos a su manera y hay que presupuestar curación pesada.');
    }

    private function resumirError(Throwable $e): string
    {
        return mb_substr(explode("\n", $e->getMessage())[0], 0, 200);
    }
}
