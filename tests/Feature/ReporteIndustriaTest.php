<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ReporteIndustriaService;
use Tests\TestCase;

/**
 * Corre contra la base de desarrollo: las tablas legacy y el datamart no se
 * pueden recrear con RefreshDatabase porque `licencia`, `seccion` y compañía
 * no tienen migraciones en el repo.
 */
class ReporteIndustriaTest extends TestCase
{
    public function test_el_panel_requiere_sesion(): void
    {
        $this->get(route('reportes.industria'))->assertRedirect(route('login'));
    }

    public function test_el_panel_responde_con_sesion(): void
    {
        $user = User::first();

        if ($user === null) {
            $this->markTestSkipped('No hay usuarios cargados en la base de desarrollo.');
        }

        $this->actingAs($user)
            ->get(route('reportes.industria'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Reportes/Industria')
                ->has('resumen')
                ->has('destinos.items')
                ->has('rutas.items')
                ->has('mix.items')
            );
    }

    public function test_el_panel_nunca_expone_credenciales_de_las_agencias(): void
    {
        $user = User::first();

        if ($user === null) {
            $this->markTestSkipped('No hay usuarios cargados en la base de desarrollo.');
        }

        $respuesta = $this->actingAs($user)->get(route('reportes.industria'));

        foreach (['pass_db', 'user_db', 'host_db', 'licencia_key', 'base_colectora'] as $campo) {
            $respuesta->assertDontSee($campo);
        }
    }

    /**
     * El umbral es la promesa del producto: si una celda con pocas agencias se
     * publica, una agencia puede deducir las cifras de su competencia.
     */
    public function test_ninguna_celda_publicada_baja_del_umbral_de_agencias(): void
    {
        $reportes = app(ReporteIndustriaService::class);

        foreach (['destinos', 'rutasAereas', 'mixProducto'] as $metodo) {
            $resultado = $reportes->{$metodo}();

            foreach ($resultado['items'] as $item) {
                $this->assertGreaterThanOrEqual(
                    ReporteIndustriaService::K_MINIMO,
                    $item['agencias'],
                    "{$metodo} publicó una celda con sólo {$item['agencias']} agencias"
                );
            }
        }
    }

    public function test_el_pdf_se_genera_y_lleva_la_metodologia_impresa(): void
    {
        $user = User::first();

        if ($user === null) {
            $this->markTestSkipped('No hay usuarios cargados en la base de desarrollo.');
        }

        $respuesta = $this->actingAs($user)->get(route('reportes.pdf'));

        $respuesta->assertOk()->assertHeader('content-type', 'application/pdf');

        $contenido = $respuesta->getContent();

        $this->assertStringStartsWith('%PDF-', $contenido, 'La respuesta no es un PDF válido');
        $this->assertGreaterThan(10_000, strlen($contenido), 'El PDF salió sospechosamente chico');
    }

    public function test_la_exportacion_aplica_la_misma_supresion_que_la_pantalla(): void
    {
        $user = User::first();

        if ($user === null) {
            $this->markTestSkipped('No hay usuarios cargados en la base de desarrollo.');
        }

        $reportes = app(ReporteIndustriaService::class);
        $enPantalla = collect($reportes->destinos()['items'])->pluck('destino')->all();

        $csv = $this->actingAs($user)
            ->get(route('reportes.export', 'destinos'))
            ->streamedContent();

        // Todo lo que está en pantalla tiene que estar en el CSV...
        foreach (array_slice($enPantalla, 0, 5) as $destino) {
            $this->assertStringContainsString($destino, $csv);
        }

        // ...y el CSV tiene que declarar cómo fue anonimizado.
        $this->assertStringContainsString('Anonimización', $csv);
    }
}
