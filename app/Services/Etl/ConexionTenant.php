<?php

namespace App\Services\Etl;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Acceso de sólo lectura a las bases operativas de las agencias.
 *
 * Reapunta la conexión 'tenant' a una base distinta por cada licencia. Es la
 * única puerta de entrada a datos de producción de clientes, así que concentra
 * acá el manejo de credenciales y de tenants caídos.
 */
class ConexionTenant
{
    /**
     * Conexión base tal como viene del .env.
     *
     * Se guarda al construir porque para() sobrescribe la config viva: sin
     * esta copia, el host o las credenciales de una agencia quedarían como
     * fallback de la siguiente, y el ETL leería la base equivocada sin avisar.
     *
     * @var array<string, mixed>
     */
    private array $base;

    public function __construct()
    {
        $this->base = config('database.connections.tenant');
    }

    /**
     * Reapunta la conexión 'tenant' a la base indicada.
     *
     * purge() es obligatorio: sin él Laravel reusa el PDO ya abierto contra la
     * base anterior y el ETL leería la agencia equivocada sin dar ningún error.
     *
     * El host sale de licencia.host_db cuando está cargado, porque no todas las
     * agencias viven necesariamente en el mismo servidor. Las credenciales
     * salen del .env: por defecto las generales, y si un host tiene usuario
     * propio se define en config('database.tenant_hosts').
     */
    public function para(string $base, ?string $host = null): Connection
    {
        $host = trim((string) $host) ?: (string) $this->base['host'];
        $propias = config('database.tenant_hosts.'.$host, []);

        Config::set('database.connections.tenant', array_merge($this->base, [
            'database' => $base,
            'host' => $host,
            'port' => $propias['port'] ?? $this->base['port'],
            'username' => $propias['username'] ?? $this->base['username'],
            'password' => $propias['password'] ?? $this->base['password'],
        ]));

        DB::purge('tenant');

        return DB::connection('tenant');
    }

    /**
     * Corre una consulta contra un tenant devolviendo null si la base no está
     * disponible. Un tenant caído no puede abortar la corrida entera: se
     * registra en dm_etl_run y el ETL sigue con el resto.
     *
     * @template T
     *
     * @param  callable(Connection): T  $callback
     * @return array{0: T|null, 1: string|null} [resultado, error]
     */
    public function intentar(string $base, callable $callback, ?string $host = null): array
    {
        try {
            return [$callback($this->para($base, $host)), null];
        } catch (Throwable $e) {
            return [null, $e->getMessage()];
        }
    }

    /** Valor de licencia.app_type que marca un entorno productivo. */
    public const TIPO_PRODUCCION = 'production';

    /**
     * Bases de los tenants productivos, ya deduplicadas.
     *
     * El entorno lo declara `licencia.app_type`: es un dato explícito y
     * mantenido a mano, así que se respeta tal cual, sin heurísticas encima.
     * Si una licencia de prueba queda marcada como productiva, se corrige en la
     * tabla y no acá.
     *
     * Después de ese filtro quedan dos agrupaciones:
     *  - por licencia_base, porque varias licencias son dominios distintos
     *    sobre la misma base (witwan_tower aparece en varias filas);
     *  - se sacan las bases que son colectoras de otras, para no contar dos
     *    veces las ventas que ya llegan por las bases individuales.
     *
     * @return array<string, array{base: string, pais: string, host: string, licencia_ids: int[]}>
     */
    public function tenantsProductivos(): array
    {
        $filas = DB::table('licencia')
            ->where('app_type', self::TIPO_PRODUCCION)
            ->select('licencia_id', 'licencia_nombre', 'licencia_base', 'licencia_url', 'licencia_pais', 'host_db')
            ->orderBy('licencia_id')
            ->get();

        $colectoras = DB::table('licencia')
            ->whereRaw("TRIM(base_colectora) <> ''")
            ->pluck('base_colectora')
            ->map(fn ($b) => strtolower(trim((string) $b)))
            ->unique()
            ->all();

        $tenants = [];

        foreach ($filas as $fila) {
            $key = $this->tenantKey($fila->licencia_base, $fila->licencia_id);

            if (in_array($key, $colectoras, true)) {
                continue;
            }

            if (! isset($tenants[$key])) {
                $tenants[$key] = [
                    'base' => trim((string) $fila->licencia_base),
                    // El país sale de la fila de menor id, que aproxima la original.
                    'pais' => (string) $fila->licencia_pais,
                    // host_db suele venir con un espacio adelante en el esquema legacy.
                    'host' => trim((string) ($fila->host_db ?? '')),
                    'licencia_ids' => [],
                ];
            }

            $tenants[$key]['licencia_ids'][] = (int) $fila->licencia_id;
        }

        return $tenants;
    }

    /**
     * Clave de tenant de una fila.
     *
     * Varias licencias pueden compartir base: son dominios distintos sobre la
     * misma base de datos, o sea el mismo cliente. El fallback por id evita que
     * dos filas con la base vacía se fusionen en un tenant fantasma.
     */
    public function tenantKey(?string $base, int $licenciaId): string
    {
        $key = strtolower(trim((string) $base));

        return $key === '' ? 'lic:'.$licenciaId : $key;
    }

    /**
     * Alias estable de una agencia. Se deriva de la base y no del id, para que
     * sobreviva a altas y bajas de licencias.
     */
    public function alias(string $tenantKey): string
    {
        return 'AG-'.strtoupper(substr(md5('witwan|'.$tenantKey), 0, 5));
    }
}
