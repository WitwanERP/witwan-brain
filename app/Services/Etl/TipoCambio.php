<?php

namespace App\Services\Etl;

use Illuminate\Database\Connection;

/**
 * Convierte importes a dólares.
 *
 * El sondeo mostró que `servicio.total` está expresado en la moneda de
 * `fk_moneda_id`, y que `cotventa` es el valor del dólar en la moneda básica
 * del tenant (~1.066 en 2025, ~1.429 en 2026 para las agencias argentinas).
 *
 * El problema es que `cotventa` viene sucia en las filas que ya están en
 * moneda local: mezcla 1 con el valor del dólar en la misma columna. Por eso
 * no se usa fila por fila, sino que se deriva un tipo de cambio mensual a
 * partir de las filas en USD, que sí son consistentes y además son el 87% del
 * volumen.
 */
class TipoCambio
{
    /** Debajo de esto un cotventa es ruido (1 = "misma moneda", 0 = sin cargar). */
    private const COTIZACION_MINIMA = 10;

    /** @var array<string, float> 'YYYY-MM' => dólar en moneda básica */
    private array $porMes = [];

    private array $mesesOrdenados = [];

    public function __construct(public readonly string $monedaBasica) {}

    /**
     * Deriva el tipo de cambio mensual de una agencia leyendo sus propias
     * ventas en dólares. Se usa la mediana ponderada y no el promedio, porque
     * hay cotizaciones absurdas cargadas a mano (vimos hasta 6.164) que
     * desplazarían la media.
     */
    public static function derivarDe(Connection $c, string $monedaBasica, string $desde): self
    {
        $tc = new self($monedaBasica);

        $filas = $c->table('servicio as s')
            ->join('reserva as r', 'r.reserva_id', '=', 's.fk_reserva_id')
            ->where('r.fecha_alta', '>=', $desde)
            ->where('s.fk_moneda_id', 'USD')
            ->where('s.cotventa', '>', self::COTIZACION_MINIMA)
            ->selectRaw('YEAR(r.fecha_alta) anio, MONTH(r.fecha_alta) mes, s.cotventa, COUNT(*) n')
            ->groupBy('anio', 'mes', 's.cotventa')
            ->get();

        $agrupado = [];

        foreach ($filas as $f) {
            $mes = sprintf('%04d-%02d', $f->anio, $f->mes);
            $agrupado[$mes][] = ['valor' => (float) $f->cotventa, 'peso' => (int) $f->n];
        }

        foreach ($agrupado as $mes => $valores) {
            $tc->porMes[$mes] = self::medianaPonderada($valores);
        }

        ksort($tc->porMes);
        $tc->mesesOrdenados = array_keys($tc->porMes);

        return $tc;
    }

    /**
     * Tipo de cambio de un mes. Si ese mes no tiene ventas en dólares, se usa
     * el mes conocido más cercano: preferible a descartar la venta, y el error
     * es acotado porque el tipo de cambio no salta de un mes al otro.
     */
    public function para(int $anio, int $mes): ?float
    {
        if ($this->porMes === []) {
            return null;
        }

        $clave = sprintf('%04d-%02d', $anio, $mes);

        if (isset($this->porMes[$clave])) {
            return $this->porMes[$clave];
        }

        $masCercano = null;
        $distanciaMinima = PHP_INT_MAX;

        foreach ($this->mesesOrdenados as $conocido) {
            $distancia = abs($this->aIndice($conocido) - $this->aIndice($clave));

            if ($distancia < $distanciaMinima) {
                $distanciaMinima = $distancia;
                $masCercano = $conocido;
            }
        }

        return $masCercano !== null ? $this->porMes[$masCercano] : null;
    }

    /**
     * Importe de una celda ya agregada, convertido a dólares.
     *
     * Se aplica sobre celdas y no sobre filas sueltas porque el grano del
     * datamart incluye la moneda: cada celda tiene una sola, así que la
     * conversión sigue siendo exacta.
     *
     * Devuelve null cuando no se puede convertir; esas celdas van a dm_rechazo
     * en vez de sumarse como cero y desinflar el total en silencio.
     */
    public function aDolares(float $monto, string $moneda, int $anio, int $mes): ?float
    {
        $moneda = strtoupper(trim($moneda));

        if ($moneda === 'USD') {
            return $monto;
        }

        $tc = $this->para($anio, $mes);

        if ($tc === null || $tc <= 0) {
            return null;
        }

        // La moneda local ya está expresada en unidades de la moneda básica.
        if ($moneda === $this->monedaBasica || $moneda === '') {
            return $monto / $tc;
        }

        // Terceras monedas (EUR y similares): son marginales, y su cotventa
        // fila a fila es la única referencia disponible. Sin ella no se convierte.
        return null;
    }

    /** @return array<string, float> */
    public function tabla(): array
    {
        return $this->porMes;
    }

    /** @param array<int, array{valor: float, peso: int}> $valores */
    private static function medianaPonderada(array $valores): float
    {
        usort($valores, fn ($a, $b) => $a['valor'] <=> $b['valor']);

        $total = array_sum(array_column($valores, 'peso'));
        $mitad = $total / 2;
        $acumulado = 0;

        foreach ($valores as $v) {
            $acumulado += $v['peso'];

            if ($acumulado >= $mitad) {
                return $v['valor'];
            }
        }

        return end($valores)['valor'];
    }

    private function aIndice(string $mes): int
    {
        [$anio, $m] = array_map('intval', explode('-', $mes));

        return $anio * 12 + $m;
    }
}
