<?php

namespace Tests\Feature;

use App\Services\ReporteIndustriaService;
use App\Services\Reportes\ComparativoAgencia;
use App\Services\Reportes\Universo;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Corre contra el datamart de desarrollo, que no se puede recrear con
 * RefreshDatabase porque las tablas legacy no tienen migraciones en el repo.
 */
class ComparativoAgenciaTest extends TestCase
{
    private function agenciaConVentas(): ?object
    {
        return DB::connection('datamart')->table('dm_agencia as a')
            ->join('dm_hecho_venta as h', 'h.fk_agencia_id', '=', 'a.id')
            ->where('a.pais', 'AR')
            ->selectRaw('a.id, a.licencia_base, a.pais, SUM(h.ventas_usd) u')
            ->groupBy('a.id', 'a.licencia_base', 'a.pais')
            ->orderByDesc('u')
            ->first();
    }

    /**
     * La propiedad que sostiene todo el reporte individual: la agencia que lo
     * recibe conoce sus propias cifras, así que puede restarlas del agregado.
     * Por eso el umbral tiene que contarse sin ella.
     */
    public function test_el_umbral_del_agregado_se_cuenta_sin_la_agencia_que_recibe(): void
    {
        $agencia = $this->agenciaConVentas();

        if ($agencia === null) {
            $this->markTestSkipped('El datamart no tiene datos cargados.');
        }

        $reportes = app(ReporteIndustriaService::class);
        $mercado = Universo::paraAgencia(Universo::idsDePais($agencia->pais), (int) $agencia->id, 'test');

        foreach ([$reportes->destinos(null, null, 100, $mercado), $reportes->rutasAereas(null, 100, $mercado)] as $r) {
            foreach ($r['items'] as $item) {
                $this->assertGreaterThanOrEqual(
                    ReporteIndustriaService::K_MINIMO,
                    $item['agencias'],
                    'Se publicó una celda que no alcanza el umbral una vez descontada la agencia receptora'
                );
            }
        }
    }

    /** Sus propias cifras no se anonimizan: son suyas y ya las conoce. */
    public function test_las_cifras_propias_de_la_agencia_no_se_suprimen(): void
    {
        $agencia = $this->agenciaConVentas();

        if ($agencia === null) {
            $this->markTestSkipped('El datamart no tiene datos cargados.');
        }

        $propio = Universo::propioDe((int) $agencia->id, 'propio');
        $mix = app(ReporteIndustriaService::class)->mixProducto($propio);

        $this->assertNotEmpty(
            $mix['items'],
            'El mix propio de la agencia quedó vacío: el umbral se aplicó donde no correspondía'
        );
        $this->assertSame(0, $mix['suprimidas']);
    }

    public function test_el_comparativo_no_menciona_a_otras_agencias(): void
    {
        $agencia = $this->agenciaConVentas();

        if ($agencia === null) {
            $this->markTestSkipped('El datamart no tiene datos cargados.');
        }

        $c = app(ComparativoAgencia::class)->para((int) $agencia->id);

        $this->assertNotNull($c);

        $serializado = json_encode($c);
        $otras = DB::connection('datamart')->table('dm_agencia')
            ->where('id', '<>', $agencia->id)
            ->pluck('licencia_base');

        foreach ($otras as $base) {
            $this->assertStringNotContainsString($base, $serializado, "El comparativo menciona a {$base}");
        }
    }

    public function test_solo_se_publican_reportes_de_paises_con_suficientes_agencias(): void
    {
        foreach (Universo::paisesPublicables(ReporteIndustriaService::K_MINIMO) as $pais => $n) {
            $this->assertGreaterThanOrEqual(ReporteIndustriaService::K_MINIMO, $n, "El país {$pais} no debería tener reporte propio");
        }
    }
}
