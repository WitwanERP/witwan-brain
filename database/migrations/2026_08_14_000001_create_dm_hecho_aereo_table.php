<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Demanda aérea por ruta.
 *
 * Va en una tabla propia y no en dm_hecho_venta porque no hay forma de unir un
 * vuelo con su venta: `pnraereo` no tiene FK a `servicio` ni a `reserva`, su
 * `fk_ocupacion_id` apunta a una tabla que ya no existe, y `codigo_reserva` es
 * el localizador del GDS, no el del expediente.
 *
 * Al mantenerlas separadas, cada una es válida en su dominio y no hay riesgo de
 * doble conteo: dm_hecho_venta responde cuánto se vendió, ésta responde hacia
 * dónde se voló.
 */
return new class extends Migration
{
    private function schema(): \Illuminate\Database\Schema\Builder
    {
        return Schema::connection('datamart');
    }

    public function up(): void
    {
        $this->schema()->create('dm_hecho_aereo', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('fk_agencia_id');
            $table->unsignedSmallInteger('anio_emision');
            $table->unsignedTinyInteger('mes_emision');
            // 0 = el tramo no tiene fecha de vuelo cargada.
            $table->unsignedSmallInteger('anio_vuelo')->default(0);
            $table->unsignedTinyInteger('mes_vuelo')->default(0);
            // Códigos IATA tal como vienen del GDS; son comparables entre
            // agencias sin conformar, a diferencia de los ids de ciudad.
            $table->string('origen', 5)->default('');
            $table->string('destino', 5)->default('');
            $table->string('aerolinea', 10)->default('');
            $table->boolean('internacional')->default(false);

            $table->unsignedInteger('tramos')->default(0);
            $table->unsignedInteger('tickets')->default(0);
            // La tarifa del PNR se reparte entre sus tramos, para que sumar
            // rutas no infle el total con el mismo ticket contado varias veces.
            $table->decimal('tarifa_usd', 18, 2)->default(0);
            $table->decimal('comision_usd', 18, 2)->default(0);
            // Días entre emisión y vuelo, acumulados: dividido por tramos da el
            // promedio de anticipación de compra, la métrica más vendible.
            $table->bigInteger('dias_anticipacion_acum')->default(0);
            $table->timestamps();

            $table->unique([
                'fk_agencia_id', 'anio_emision', 'mes_emision', 'anio_vuelo',
                'mes_vuelo', 'origen', 'destino', 'aerolinea',
            ], 'dm_aereo_grano_unique');

            $table->index(['anio_emision', 'mes_emision']);
            $table->index(['origen', 'destino']);
            $table->index('aerolinea');
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists('dm_hecho_aereo');
    }
};
