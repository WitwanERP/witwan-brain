<?php

namespace App\Services\Reportes;

use App\Services\ReporteIndustriaService;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * Arma los tres reportes en PDF.
 *
 * Los tres salen del mismo servicio de consultas, así que la anonimización es
 * la misma en todos: el reporte individual no puede mostrar nada que el general
 * oculte, sólo agrega las cifras propias de quien lo recibe.
 */
class GeneradorPdf
{
    public function __construct(
        private ReporteIndustriaService $reportes,
        private ComparativoAgencia $comparativo,
    ) {}

    /** Reporte de mercado: sirve tanto para el total como para un país. */
    public function general(?Universo $u = null): string
    {
        $u ??= Universo::todas();

        $datos = [
            'resumen' => $this->reportes->resumen($u),
            'mix' => $this->reportes->mixProducto($u),
            'rutas' => $this->reportes->rutasAereas(null, 20, $u),
            'destinos' => $this->reportes->destinos(null, null, 20, $u),
            'estacionalidad' => $this->reportes->estacionalidad('venta', $u),
            'titulo' => $u->agencias === null ? 'El mercado en cifras' : 'El mercado en '.$u->etiqueta,
            'generado' => now()->format('d/m/Y H:i'),
            'fmt' => $this->formateadores(),
        ];

        $datos['maxMix'] = max(array_column($datos['mix']['items'], 'usd') ?: [1]);
        $datos['maxRuta'] = max(array_column($datos['rutas']['items'], 'tramos') ?: [1]);
        $datos['maxTrim'] = max(array_column($datos['estacionalidad']['items'], 'usd') ?: [1]);

        return $this->render('reportes.industria-pdf', $datos);
    }

    /** Reporte de una agencia contra su mercado. Null si no tiene ventas. */
    public function comparativo(int $agenciaId): ?string
    {
        $c = $this->comparativo->para($agenciaId);

        if ($c === null) {
            return null;
        }

        $c['generado'] = now()->format('d/m/Y H:i');
        $c['fmt'] = $this->formateadores();
        $c['maxMix'] = max(array_column($c['mix']['agencia']['items'], 'participacion') ?: [1]);

        return $this->render('reportes.comparativo-pdf', $c);
    }

    /** @return array<string, callable> */
    private function formateadores(): array
    {
        return [
            'usd' => fn ($n) => 'USD '.number_format((float) $n, 0, ',', '.'),
            'usdCorto' => fn ($n) => 'USD '.number_format((float) $n / 1_000_000, 1, ',', '.').' M',
            'n' => fn ($n) => number_format((float) $n, 0, ',', '.'),
            'dec' => fn ($n, $d = 1) => number_format((float) $n, $d, ',', '.'),
            'pct' => fn ($n) => number_format((float) $n * 100, 1, ',', '.').'%',
        ];
    }

    /**
     * `isRemoteEnabled` queda apagado a propósito: el documento no debe poder
     * traer nada de la red al generarse.
     *
     * @param  array<string, mixed>  $datos
     */
    private function render(string $vista, array $datos): string
    {
        $opciones = new Options;
        $opciones->set('isRemoteEnabled', false);
        $opciones->set('defaultFont', 'DejaVu Sans');
        $opciones->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($opciones);
        $dompdf->loadHtml(view($vista, $datos)->render(), 'UTF-8');
        $dompdf->setPaper('a4', 'portrait');
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
