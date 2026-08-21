<?php

namespace App\Http\Controllers;

use App\Services\ReporteIndustriaService;
use App\Services\Reportes\GeneradorPdf;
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
     * Reporte general en PDF.
     *
     * Delega en el mismo generador que usa el comando, así el PDF que se baja
     * del panel y el que se genera para entregar son idénticos.
     */
    public function pdf(GeneradorPdf $generador)
    {
        return response($generador->general(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="witwan-industria-'.now()->format('Y-m-d').'.pdf"',
        ]);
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
