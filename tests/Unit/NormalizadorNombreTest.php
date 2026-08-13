<?php

namespace Tests\Unit;

use App\Services\Etl\NormalizadorNombre;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NormalizadorNombreTest extends TestCase
{
    private NormalizadorNombre $norm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->norm = new NormalizadorNombre;
    }

    #[DataProvider('variantesDeBuenosAires')]
    public function test_las_variantes_de_un_mismo_destino_colapsan(string $entrada): void
    {
        $this->assertSame('BUENOS AIRES', $this->norm->normalizar($entrada));
    }

    /** @return array<int, array{0: string}> */
    public static function variantesDeBuenosAires(): array
    {
        return [
            ['Buenos Aires'],
            ['BUENOS AIRES'],
            ['  Buenos   Aires  '],
            ['Buenos Aires (EZE)'],
            ['Buenos Aires, Argentina'],
            ['Buenos Aires - Argentina'],
            ['buenos aires.'],
        ];
    }

    public function test_saca_diacriticos(): void
    {
        $this->assertSame('CORDOBA', $this->norm->normalizar('Córdoba'));
        $this->assertSame('SAO PAULO', $this->norm->normalizar('São Paulo'));
        $this->assertSame('LA CORUNA', $this->norm->normalizar('La Coruña'));
        $this->assertSame('RIO DE JANEIRO', $this->norm->normalizar('Río de Janeiro'));
    }

    public function test_conserva_los_guiones_internos_de_nombres_legitimos(): void
    {
        // Cortar en cualquier guión partiría estos nombres por la mitad.
        $this->assertSame('WINSTON SALEM', $this->norm->normalizar('Winston-Salem'));
        $this->assertSame('BADEN BADEN', $this->norm->normalizar('Baden-Baden'));
    }

    public function test_corta_el_calificador_de_pais(): void
    {
        $this->assertSame('CORDOBA', $this->norm->normalizar('Cordoba, Argentina'));
        $this->assertSame('SANTIAGO', $this->norm->normalizar('Santiago - Chile'));
    }

    public function test_normaliza_abreviaturas_con_puntos(): void
    {
        $this->assertSame('S C DE BARILOCHE', $this->norm->normalizar('S.C. de Bariloche'));
    }

    public function test_tolera_vacios_y_nulls(): void
    {
        $this->assertSame('', $this->norm->normalizar(null));
        $this->assertSame('', $this->norm->normalizar(''));
        $this->assertSame('', $this->norm->normalizar('   '));
        $this->assertSame('', $this->norm->normalizar('(EZE)'));
    }

    public function test_el_pais_separa_ciudades_homonimas(): void
    {
        $cordobaAr = $this->norm->claveDestino(1, 'Córdoba');
        $cordobaEs = $this->norm->claveDestino(2, 'Cordoba');

        $this->assertNotSame($cordobaAr, $cordobaEs);
    }

    public function test_el_mismo_destino_en_dos_tenants_da_la_misma_clave(): void
    {
        $this->assertSame(
            $this->norm->claveDestino(1, 'Buenos Aires (EZE)'),
            $this->norm->claveDestino(1, '  buenos aires  ')
        );
    }

    public function test_la_similitud_propone_candidatos_pero_no_decide(): void
    {
        // Un typo de un carácter se detecta como candidato a revisión.
        $this->assertSame(1, $this->norm->similitud('BARILOCHE', 'BARILOCHF'));

        // Nombres cortos o muy dispares no se comparan: demasiado ruido.
        $this->assertNull($this->norm->similitud('LIMA', 'LOMA'));
        $this->assertNull($this->norm->similitud('BUENOS AIRES', 'ROMA'));
        $this->assertNull($this->norm->similitud('MADRID', 'MADRID'));
    }
}
