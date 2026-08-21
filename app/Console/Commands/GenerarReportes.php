<?php

namespace App\Console\Commands;

use App\Services\ReporteIndustriaService;
use App\Services\Reportes\GeneradorPdf;
use App\Services\Reportes\Universo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Genera los tres tipos de reporte en PDF.
 *
 * El general y los de país son los mismos para todos y pueden publicarse tal
 * cual. Los individuales son confidenciales: cada uno lleva las cifras propias
 * de una agencia y se entrega sólo a ella.
 */
class GenerarReportes extends Command
{
    protected $signature = 'witwan:reportes
        {--tipo=todos : general, paises, agencias o todos}
        {--salida= : Carpeta de destino. Por defecto storage/app/reportes}
        {--agencia=* : Bases puntuales, para el reporte individual}';

    protected $description = 'Genera los reportes de industria en PDF: general, por país y por agencia';

    public function __construct(private GeneradorPdf $generador)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $salida = $this->option('salida') ?: storage_path('app/reportes');

        if (! is_dir($salida) && ! mkdir($salida, 0755, true) && ! is_dir($salida)) {
            $this->error("No se pudo crear {$salida}");

            return self::FAILURE;
        }

        $tipo = $this->option('tipo');
        $generados = 0;

        if (in_array($tipo, ['todos', 'general'], true)) {
            $generados += $this->general($salida);
        }

        if (in_array($tipo, ['todos', 'paises'], true)) {
            $generados += $this->porPais($salida);
        }

        if (in_array($tipo, ['todos', 'agencias'], true)) {
            $generados += $this->porAgencia($salida);
        }

        $this->newLine();
        $this->info("{$generados} reporte(s) en {$salida}");

        return self::SUCCESS;
    }

    private function general(string $salida): int
    {
        $this->line('<fg=cyan>Reporte general</>');

        return $this->escribir($salida, 'industria-general', fn () => $this->generador->general())
            ? 1 : 0;
    }

    private function porPais(string $salida): int
    {
        $this->line('<fg=cyan>Reportes por país</>');

        $paises = Universo::paisesPublicables(ReporteIndustriaService::K_MINIMO);

        if ($paises === []) {
            $this->warn('  Ningún país alcanza el mínimo de '.ReporteIndustriaService::K_MINIMO.' agencias.');

            return 0;
        }

        $n = 0;

        foreach ($paises as $pais => $cantidad) {
            $nombre = 'industria-'.Str::slug(Universo::nombrePais($pais));

            if ($this->escribir($salida, $nombre, fn () => $this->generador->general(Universo::pais($pais)), "{$cantidad} agencias")) {
                $n++;
            }
        }

        return $n;
    }

    private function porAgencia(string $salida): int
    {
        $this->line('<fg=cyan>Reportes individuales</>');

        $agencias = DB::connection('datamart')->table('dm_agencia as a')
            ->join('dm_hecho_venta as h', 'h.fk_agencia_id', '=', 'a.id')
            ->when($this->option('agencia'), fn ($q, $bases) => $q->whereIn('a.licencia_base', $bases))
            ->selectRaw('a.id, a.licencia_base, a.alias, a.pais, SUM(h.ventas_usd) usd')
            ->groupBy('a.id', 'a.licencia_base', 'a.alias', 'a.pais')
            ->havingRaw('SUM(h.ventas_usd) > 0')
            ->orderByDesc('usd')
            ->get();

        $carpeta = $salida.'/agencias';

        if (! is_dir($carpeta)) {
            mkdir($carpeta, 0755, true);
        }

        $n = 0;

        foreach ($agencias as $a) {
            // El archivo lleva el nombre de la base y no el alias: estos
            // reportes son confidenciales y hay que saber a quién mandarlos.
            $nombre = 'comparativo-'.Str::slug($a->licencia_base);

            if ($this->escribir($carpeta, $nombre, fn () => $this->generador->comparativo($a->id), $a->pais)) {
                $n++;
            }
        }

        return $n;
    }

    /** @param callable(): (string|null) $generar */
    private function escribir(string $carpeta, string $nombre, callable $generar, string $detalle = ''): bool
    {
        try {
            $pdf = $generar();

            if ($pdf === null) {
                $this->line("  <fg=yellow>–</> {$nombre}: sin datos suficientes");

                return false;
            }

            $ruta = $carpeta.'/'.$nombre.'-'.now()->format('Y-m-d').'.pdf';
            file_put_contents($ruta, $pdf);

            $this->line(sprintf('  <fg=green>✓</> %-42s %6s KB  %s',
                basename($ruta), number_format(strlen($pdf) / 1024), $detalle));

            return true;
        } catch (Throwable $e) {
            $this->line("  <fg=red>✗</> {$nombre}: ".mb_substr($e->getMessage(), 0, 100));

            return false;
        }
    }
}
