<?php

namespace App\Http\Controllers;

use App\Services\ReporteIndustriaService;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReporteIndustriaController extends Controller
{
    public function __construct(private ReporteIndustriaService $reportes) {}

    public function index(Request $request)
    {
        $pais = $request->input('pais');
        $producto = $request->input('producto');
        $eje = $request->input('eje') === 'viaje' ? 'viaje' : 'venta';

        return Inertia::render('Reportes/Industria', [
            'resumen' => $this->reportes->resumen(),
            'destinos' => $this->reportes->destinos($pais, $producto),
            'rutas' => $this->reportes->rutasAereas(),
            'estacionalidad' => $this->reportes->estacionalidad($eje),
            'mix' => $this->reportes->mixProducto(),
            'filters' => ['pais' => $pais, 'producto' => $producto, 'eje' => $eje],
        ]);
    }

    /**
     * Reporte completo en PDF, pensado para entregar a un tercero.
     *
     * Usa el mismo servicio que la pantalla, así que la supresión por anonimato
     * se aplica igual. La metodología va impresa en el propio documento: si el
     * reporte se comercializa, quien lo recibe tiene que poder saber cómo se
     * construyó y por qué algunos totales no cierran con sus partes.
     */
    public function pdf()
    {
        $datos = [
            'resumen' => $this->reportes->resumen(),
            'mix' => $this->reportes->mixProducto(),
            'rutas' => $this->reportes->rutasAereas(null, 20),
            'destinos' => $this->reportes->destinos(null, null, 20),
            'estacionalidad' => $this->reportes->estacionalidad(),
            'generado' => now()->format('d/m/Y H:i'),
            'fmt' => [
                'usd' => fn ($n) => 'USD '.number_format((float) $n, 0, ',', '.'),
                'usdCorto' => fn ($n) => 'USD '.number_format((float) $n / 1_000_000, 1, ',', '.').' M',
                'n' => fn ($n) => number_format((float) $n, 0, ',', '.'),
                'pct' => fn ($n) => number_format((float) $n * 100, 1, ',', '.').'%',
            ],
        ];

        $datos['maxMix'] = max(array_column($datos['mix']['items'], 'usd') ?: [1]);
        $datos['maxRuta'] = max(array_column($datos['rutas']['items'], 'tramos') ?: [1]);
        $datos['maxTrim'] = max(array_column($datos['estacionalidad']['items'], 'usd') ?: [1]);

        return response($this->generarPdf($datos), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="witwan-industria-'.now()->format('Y-m-d').'.pdf"',
        ]);
    }

    /**
     * Render del PDF.
     *
     * `isRemoteEnabled` queda apagado a propósito: el documento no debe poder
     * traer nada de la red al generarse.
     *
     * @param  array<string, mixed>  $datos
     */
    public function generarPdf(array $datos): string
    {
        $opciones = new Options;
        $opciones->set('isRemoteEnabled', false);
        $opciones->set('defaultFont', 'DejaVu Sans');
        $opciones->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($opciones);
        $dompdf->loadHtml(view('reportes.industria-pdf', $datos)->render(), 'UTF-8');
        $dompdf->setPaper('a4', 'portrait');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * Exporta un corte del reporte.
     *
     * Pasa por el mismo servicio que la pantalla, así que la supresión se
     * aplica igual: el CSV no puede mostrar nada que el panel oculte.
     */
    public function export(Request $request, string $reporte): StreamedResponse
    {
        [$filas, $cabecera] = match ($reporte) {
            'rutas' => [
                $this->reportes->rutasAereas(null, 1000)['items'],
                ['origen', 'destino', 'tramos', 'tickets', 'usd', 'agencias', 'anticipacion'],
            ],
            'mix' => [
                $this->reportes->mixProducto()['items'],
                ['nombre', 'usd', 'serv', 'pax', 'ticket', 'agencias'],
            ],
            default => [
                $this->reportes->destinos($request->input('pais'), $request->input('producto'), 1000)['items'],
                ['destino', 'pais', 'usd', 'serv', 'pax', 'agencias'],
            ],
        };

        $nombre = "witwan-industria-{$reporte}-".now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($filas, $cabecera) {
            $salida = fopen('php://output', 'w');

            // La metodología viaja con el archivo: si el reporte se comercializa,
            // el comprador tiene que poder saber cómo se construyó.
            fputcsv($salida, ['Witwan - Reporte de industria']);
            fputcsv($salida, ['Generado', now()->format('Y-m-d H:i')]);
            fputcsv($salida, ['Anonimización', 'Se omiten las celdas con menos de '.ReporteIndustriaService::K_MINIMO.' agencias o donde una supere el 50% del total']);
            fputcsv($salida, ['Moneda', 'USD al tipo de cambio del momento de la venta']);
            fputcsv($salida, []);
            fputcsv($salida, $cabecera);

            foreach ($filas as $fila) {
                fputcsv($salida, array_map(fn ($c) => $fila[$c] ?? '', $cabecera));
            }

            fclose($salida);
        }, $nombre, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
