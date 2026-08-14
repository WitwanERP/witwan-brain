<?php

namespace App\Services\Etl;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Unifica los catálogos geográficos de todas las agencias en una sola dimensión.
 *
 * Cada tenant tiene su propia tabla `ciudad` con ids propios, así que "Buenos
 * Aires" en 25 bases son 25 registros sin relación entre sí. La única clave
 * compartida es el nombre.
 *
 * El país se conforma primero y entra en la clave de la ciudad: sin eso,
 * Córdoba de Argentina y Córdoba de España se fusionarían en un solo destino
 * y mezclarían sus ventas.
 *
 * Nunca fusiona por similitud automáticamente. Los dos errores posibles no son
 * simétricos: un destino partido en variantes se nota enseguida en el ranking y
 * se corrige con una fila de sinónimo, mientras que dos destinos fusionados por
 * error quedan sumados sin dejar rastro y ya no se pueden separar.
 */
class ConformadorDestinos
{
    /** @var array<string, int> nombre_norm => dm_pais.id */
    private array $paises = [];

    /** @var array<string, int> "pais_id|nombre_norm" => dm_destino.id */
    private array $destinos = [];

    /** @var array<string, int> "pais_id|nombre_norm" => dm_destino.id (curados a mano) */
    private array $sinonimos = [];

    private bool $cargado = false;

    /** Timestamp compartido: crear un Carbon por destino nuevo pesa de más. */
    private ?string $ahora = null;

    public function __construct(private NormalizadorNombre $norm) {}

    /** Ids provisorios para el modo simulación, que no puede tocar la base. */
    private int $idSimulado = -1;

    /**
     * Mapea los ids de ciudad de un tenant a los ids del datamart.
     *
     * Con $persistir en false no escribe nada: resuelve todo en memoria y
     * asigna ids negativos a los destinos que habría creado. Es lo que permite
     * que witwan:etl --dry-run sea de verdad de sólo lectura.
     *
     * @return array{mapa: array<int, int>, nuevos: int, sin_pais: int}
     */
    public function conformarPara(Connection $c, string $licenciaBase, bool $persistir = true): array
    {
        $this->cargarCache();

        $paisesLocales = $c->table('pais')
            ->select('pais_id', 'pais_nombre', 'pais_codigo')
            ->get()
            ->keyBy('pais_id');

        $ciudades = $c->table('ciudad')
            ->select('ciudad_id', 'ciudad_nombre', 'ciudad_codigo', 'fk_pais_id', 'ap')
            ->get();

        $mapa = [];
        $nuevos = 0;
        $sinPais = 0;
        $alias = [];

        foreach ($ciudades as $ciudad) {
            $nombreNorm = $this->norm->normalizar($ciudad->ciudad_nombre);

            // Una ciudad sin nombre no se puede conformar: el nombre es la clave.
            if ($nombreNorm === '') {
                continue;
            }

            $paisLocal = $paisesLocales[$ciudad->fk_pais_id] ?? null;
            $paisId = $paisLocal !== null
                ? $this->paisId($paisLocal->pais_nombre, $paisLocal->pais_codigo, $persistir)
                : 0;

            if ($paisId === 0) {
                $sinPais++;
            }

            $clave = $paisId.'|'.$nombreNorm;

            // Los sinónimos curados ganan sobre el match por nombre.
            $destinoId = $this->sinonimos[$clave]
                ?? $this->destinos[$clave]
                ?? null;

            if ($destinoId === null) {
                $destinoId = $persistir
                    ? $this->crearDestino($paisId, $nombreNorm, $ciudad)
                    : $this->idSimulado--;
                $this->destinos[$clave] = $destinoId;
                $nuevos++;
            }

            $mapa[(int) $ciudad->ciudad_id] = $destinoId;

            $alias[] = [
                'fk_destino_id' => $destinoId,
                'licencia_base' => $licenciaBase,
                'ciudad_id_origen' => (int) $ciudad->ciudad_id,
                'nombre_origen' => mb_substr((string) $ciudad->ciudad_nombre, 0, 150),
                'nombre_norm' => mb_substr($nombreNorm, 0, 150),
            ];
        }

        if ($persistir) {
            $this->guardarAlias($alias);
        }

        return ['mapa' => $mapa, 'nuevos' => $nuevos, 'sin_pais' => $sinPais];
    }

    /**
     * Destinos con más de un nombre parecido dentro del mismo país. No se
     * fusionan: se listan para que alguien decida y cargue el sinónimo.
     *
     * @return array<int, array{pais: string, a: string, b: string, distancia: int}>
     */
    public function candidatosAFusion(int $distanciaMaxima = 2): array
    {
        $destinos = DB::connection('datamart')
            ->table('dm_destino as d')
            ->leftJoin('dm_pais as p', 'p.id', '=', 'd.fk_pais_id')
            ->select('d.id', 'd.fk_pais_id', 'd.nombre_norm', 'd.ventas_usd_acum', 'p.nombre_display as pais')
            ->orderByDesc('d.ventas_usd_acum')
            ->get()
            ->groupBy('fk_pais_id');

        $candidatos = [];

        foreach ($destinos as $delPais) {
            $lista = $delPais->all();

            for ($i = 0; $i < count($lista); $i++) {
                for ($j = $i + 1; $j < count($lista); $j++) {
                    $d = $this->norm->similitud($lista[$i]->nombre_norm, $lista[$j]->nombre_norm);

                    if ($d !== null && $d <= $distanciaMaxima) {
                        $candidatos[] = [
                            'pais' => $lista[$i]->pais ?? '(sin país)',
                            'a' => $lista[$i]->nombre_norm,
                            'b' => $lista[$j]->nombre_norm,
                            'distancia' => $d,
                        ];
                    }
                }
            }
        }

        return $candidatos;
    }

    private function paisId(?string $nombre, ?string $codigo, bool $persistir = true): int
    {
        $norm = $this->norm->normalizar($nombre);

        if ($norm === '') {
            return 0;
        }

        if (isset($this->paises[$norm])) {
            return $this->paises[$norm];
        }

        if (! $persistir) {
            return $this->paises[$norm] = $this->idSimulado--;
        }

        $id = (int) DB::connection('datamart')->table('dm_pais')->insertGetId([
            'codigo' => mb_substr(trim((string) $codigo), 0, 10),
            'nombre_norm' => mb_substr($norm, 0, 100),
            'nombre_display' => mb_substr(trim((string) $nombre), 0, 100),
            'region' => '',
        ]);

        return $this->paises[$norm] = $id;
    }

    private function crearDestino(int $paisId, string $nombreNorm, object $ciudad): int
    {
        return (int) DB::connection('datamart')->table('dm_destino')->insertGetId([
            'fk_pais_id' => $paisId,
            'nombre_norm' => mb_substr($nombreNorm, 0, 150),
            'nombre_display' => mb_substr(trim((string) $ciudad->ciudad_nombre), 0, 150),
            'codigo' => mb_substr(trim((string) $ciudad->ciudad_codigo), 0, 20),
            'es_aeropuerto' => (int) $ciudad->ap === 1,
            // Sin país no hay desambiguador posible, así que el destino queda
            // marcado para revisión aunque el nombre haya matcheado.
            'confianza' => $paisId === 0 ? 'revisar' : 'alta',
            'agencias_que_lo_usan' => 0,
            'ventas_usd_acum' => 0,
            'created_at' => $this->ahora ??= now()->toDateTimeString(),
            'updated_at' => $this->ahora,
        ]);
    }

    /** @param array<int, array<string, mixed>> $alias */
    private function guardarAlias(array $alias): void
    {
        foreach (array_chunk($alias, 500) as $lote) {
            DB::connection('datamart')->table('dm_destino_alias')->upsert(
                $lote,
                ['licencia_base', 'ciudad_id_origen'],
                ['fk_destino_id', 'nombre_origen', 'nombre_norm']
            );
        }
    }

    private function cargarCache(): void
    {
        if ($this->cargado) {
            return;
        }

        $dm = DB::connection('datamart');

        $this->paises = $dm->table('dm_pais')->pluck('id', 'nombre_norm')->all();

        $this->destinos = $dm->table('dm_destino')
            ->select('id', 'fk_pais_id', 'nombre_norm')
            ->get()
            ->mapWithKeys(fn ($d) => [$d->fk_pais_id.'|'.$d->nombre_norm => (int) $d->id])
            ->all();

        $this->sinonimos = $dm->table('dm_destino_sinonimo')
            ->select('fk_destino_id', 'fk_pais_id', 'nombre_norm')
            ->get()
            ->mapWithKeys(fn ($s) => [$s->fk_pais_id.'|'.$s->nombre_norm => (int) $s->fk_destino_id])
            ->all();

        $this->cargado = true;
    }
}
