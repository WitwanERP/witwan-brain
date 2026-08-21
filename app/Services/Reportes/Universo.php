<?php

namespace App\Services\Reportes;

use Illuminate\Support\Facades\DB;

/**
 * Sobre qué agencias se calcula un reporte, y para quién.
 *
 * Los tres reportes que existen se distinguen sólo por esto: el general mira
 * todas las agencias, el de país mira las de un país, y el comparativo mira un
 * agregado pero sabiendo que lo va a leer una agencia determinada.
 *
 * Ese último dato es el que importa para la privacidad. Cuando el reporte llega
 * a manos de una agencia, esa agencia ya conoce sus propias cifras con
 * exactitud: puede restarlas del agregado y quedarse con el resto. Por eso el
 * umbral de anonimato se cuenta sin ella.
 */
class Universo
{
    /**
     * @param  int[]|null  $agencias  ids a incluir; null es todas
     * @param  int|null  $receptor  agencia que va a leer el reporte
     */
    private function __construct(
        public readonly ?array $agencias,
        public readonly ?int $receptor,
        public readonly string $etiqueta,
        /**
         * Si el resultado se publica hacia afuera y por lo tanto hay que
         * anonimizarlo. Las cifras propias de una agencia no se suprimen:
         * son suyas y ya las conoce.
         */
        public readonly bool $publico = true,
    ) {}

    /** Todas las agencias, sin destinatario particular. */
    public static function todas(): self
    {
        return new self(null, null, 'Todos los mercados');
    }

    /** Las agencias de un país. */
    public static function pais(string $pais): self
    {
        return new self(self::idsDePais($pais), null, self::nombrePais($pais));
    }

    /**
     * Un agregado leído por una agencia concreta.
     *
     * $agencias delimita el mercado contra el que se compara; $receptor es
     * quien lo lee, y queda fuera del conteo del umbral.
     *
     * @param  int[]|null  $agencias
     */
    public static function paraAgencia(?array $agencias, int $receptor, string $etiqueta): self
    {
        return new self($agencias, $receptor, $etiqueta);
    }

    /**
     * Las cifras de una sola agencia, para mostrárselas a ella misma.
     * No se anonimizan: aplicarle el umbral a su propio dato lo borraría entero.
     */
    public static function propioDe(int $agenciaId, string $etiqueta): self
    {
        return new self([$agenciaId], null, $etiqueta, false);
    }

    /** El mismo universo pero sin la agencia receptora dentro de los datos. */
    public function sinElReceptor(): self
    {
        if ($this->receptor === null) {
            return $this;
        }

        $ids = $this->agencias ?? self::todosLosIds();

        return new self(
            array_values(array_diff($ids, [$this->receptor])),
            $this->receptor,
            $this->etiqueta.' (sin la agencia)',
            $this->publico,
        );
    }

    /** Sólo la agencia receptora. */
    public function soloElReceptor(): self
    {
        return new self([$this->receptor], null, $this->etiqueta, false);
    }

    /** Aplica el recorte de agencias a una consulta del datamart. */
    public function aplicar($query, string $columna = 'fk_agencia_id')
    {
        return $this->agencias === null
            ? $query
            : $query->whereIn($columna, $this->agencias ?: [0]);
    }

    public function cantidadAgencias(): int
    {
        return $this->agencias === null ? count(self::todosLosIds()) : count($this->agencias);
    }

    /** @return int[] */
    public static function idsDePais(string $pais): array
    {
        return DB::connection('datamart')->table('dm_agencia')->where('pais', $pais)->pluck('id')->all();
    }

    /** @return int[] */
    public static function todosLosIds(): array
    {
        return DB::connection('datamart')->table('dm_agencia')->pluck('id')->all();
    }

    /**
     * Países con suficientes agencias como para publicar un reporte propio.
     *
     * Por debajo del umbral, el agregado de un país es prácticamente el de sus
     * pocas agencias, así que no se genera.
     *
     * @return array<string, int>
     */
    public static function paisesPublicables(int $minimo): array
    {
        return DB::connection('datamart')->table('dm_agencia as a')
            ->join('dm_hecho_venta as h', 'h.fk_agencia_id', '=', 'a.id')
            ->selectRaw('a.pais, COUNT(DISTINCT a.id) n')
            ->groupBy('a.pais')
            ->havingRaw('COUNT(DISTINCT a.id) >= ?', [$minimo])
            ->pluck('n', 'pais')
            ->all();
    }

    public static function nombrePais(string $codigo): string
    {
        return [
            'AR' => 'Argentina',
            'CL' => 'Chile',
            'UY' => 'Uruguay',
            'BR' => 'Brasil',
            'PY' => 'Paraguay',
            'PE' => 'Perú',
            'CO' => 'Colombia',
            'MX' => 'México',
            'US' => 'Estados Unidos',
            'DO' => 'República Dominicana',
            'ES' => 'España',
        ][$codigo] ?? $codigo;
    }
}
