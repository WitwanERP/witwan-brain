<?php

namespace Tests\Unit;

use App\Services\TenantClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TenantClassifierTest extends TestCase
{
    private TenantClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = new TenantClassifier;
    }

    #[DataProvider('licenciasDeEntorno')]
    public function test_detecta_entornos_no_productivos(string $nombre, string $base, string $url, array $esperadas): void
    {
        $this->assertSame(
            $esperadas,
            $this->classifier->reglasQueExcluyen($nombre, $base, $url)
        );
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: array<int, string>}> */
    public static function licenciasDeEntorno(): array
    {
        return [
            // Casos reales de la tabla licencia.
            'Demo' => ['Demo', 'witwan_demo', 'demo.witwan.com', ['nombre', 'base', 'url']],
            'Demo CL' => ['Demo CL', 'witwan_democl', 'democl.witwan.com', ['nombre', 'base', 'url']],
            'test literal' => ['test', 'witwan_ipacaa', 'testi.witwan.com', ['nombre', 'url']],
            'Tower desarrollo' => ['Tower desarrollo', 'witwan_tower_dev', 'dev.towertravel.com.ar', ['nombre', 'base', 'url']],
            'Servir Desarrollo' => ['Servir Desarrollo', 'witwan_servir_dev', 'servirdev.witwan.com', ['nombre', 'base', 'url']],
            'Training Morisan' => ['Training Morisan', 'witwan_trainingmorisan', 'trainingmorisan.witwan.com', ['nombre', 'base', 'url']],

            // "test" no va precedido de "_" en la base, así que R2 no dispara.
            'Be Fun Test' => ['Be Fun Test', 'witwan_befuntest', 'befuntest.witwan.com', ['nombre', 'url']],
        ];
    }

    #[DataProvider('licenciasProductivas')]
    public function test_no_marca_licencias_productivas(string $nombre, string $base, string $url): void
    {
        $this->assertSame(
            [],
            $this->classifier->reglasQueExcluyen($nombre, $base, $url),
            "La licencia '{$nombre}' es productiva y no debería quedar excluida"
        );
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function licenciasProductivas(): array
    {
        return [
            'Tower' => ['Tower', 'witwan_tower', 'www.witwan.com'],
            // "Discover" y "Destiny" contienen "dev"/"test"? No, pero son los nombres
            // largos donde un patrón sin delimitar sería más propenso a fallar.
            'Discover The World' => ['Discover The World', 'witwan_discover', 'discover.witwan.com'],
            'All Destiny' => ['All Destiny', 'witwan_lozadaaaa', 'alldestiny.witwan.com'],
            'Newstilo' => ['Newstilo', 'witwan_newstilo', 'newstilo.witwan.com'],
            'Intertravel' => ['Intertravel', 'witwan_intertravel', 'intertravel.witwan.com'],
            'Mutual 18 de Julio, sin url' => ['Mutual 18 de Julio', 'witwan_mutual18', ''],
            // El typo en la base no es señal de entorno.
            'Expert con base rota' => ['Expert', 'witwan_expertttt', ''],
            // Falso negativo aceptado y documentado: no hay palabra de entorno.
            'Mini' => ['Mini', 'witwan_mini', 'mini.witwan.com'],
        ];
    }

    public function test_dev_embebido_en_un_nombre_comercial_no_excluye_la_licencia(): void
    {
        // "Devoto" contiene "dev" en las tres columnas, pero en ninguna cierra
        // el segmento. Una agencia real no puede quedar fuera del reporte por esto.
        $this->assertSame(
            [],
            $this->classifier->reglasQueExcluyen('Devoto Viajes', 'witwan_devoto', 'devoto.com.ar')
        );
    }

    #[DataProvider('hostsDeDesarrollo')]
    public function test_dev_que_cierra_el_host_si_excluye(string $url): void
    {
        $this->assertContains(
            'url',
            $this->classifier->reglasQueExcluyen('', '', $url),
            "El host '{$url}' es de desarrollo y debería disparar la regla de url"
        );
    }

    /** @return array<int, array{0: string}> */
    public static function hostsDeDesarrollo(): array
    {
        return [
            ['witwandev.towertravel.com.ar'],
            ['mybedsdev.witwan.com'],
            ['secontur-t1dev.witwan.com'],
            ['dev.towertravel.com.ar'],
            ['mediterraneadev.witwan.com'],
        ];
    }

    public function test_dev_que_cierra_el_segmento_de_base_si_excluye(): void
    {
        // witwan_med_dev2: "dev" seguido de dígito.
        $this->assertContains('base', $this->classifier->reglasQueExcluyen('', 'witwan_med_dev2', ''));
        // witwan_tower_dev: "dev" al final.
        $this->assertContains('base', $this->classifier->reglasQueExcluyen('', 'witwan_tower_dev', ''));
    }

    public function test_la_url_es_la_unica_regla_que_marca_la_fila_64(): void
    {
        // Caso real: nombre vacío, apunta a la base de producción witwan_tower,
        // pero el host es de desarrollo. La fila se excluye; el tenant se rescata
        // más arriba porque tiene otras 3 filas productivas.
        $reglas = $this->classifier->reglasQueExcluyen('', 'witwan_tower', 'witwandev.towertravel.com.ar');

        $this->assertSame(['url'], $reglas);
    }

    public function test_agrupa_filas_de_la_misma_base_en_un_solo_tenant(): void
    {
        // witwan_tower aparece en 4 filas: son dominios distintos sobre la misma base.
        $this->assertSame('witwan_tower', $this->classifier->tenantKey('witwan_tower', 1));
        $this->assertSame('witwan_tower', $this->classifier->tenantKey(' WITWAN_TOWER ', 64));
    }

    public function test_filas_sin_base_no_se_fusionan_entre_si(): void
    {
        $this->assertNotSame(
            $this->classifier->tenantKey('', 10),
            $this->classifier->tenantKey('', 20)
        );
    }

    public function test_tolera_nulls(): void
    {
        $this->assertSame([], $this->classifier->reglasQueExcluyen(null, null, null));
        $this->assertTrue($this->classifier->esProductiva(null, null, null));
    }
}
