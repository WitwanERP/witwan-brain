<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Datamart de reportería de industria.
 *
 * Vive en su propia conexión para no mezclarse con el esquema legacy de
 * witwan_brain, que no está versionado y es MyISAM sin integridad referencial.
 *
 * Convención de sentinels: las columnas de dimensión usan 0 para "desconocido"
 * en lugar de NULL, porque en MySQL un índice UNIQUE trata cada NULL como
 * distinto y el upsert del ETL insertaría duplicados en cada corrida.
 */
return new class extends Migration
{
    private function schema(): \Illuminate\Database\Schema\Builder
    {
        return Schema::connection('datamart');
    }

    public function up(): void
    {
        // Una fila por tenant productivo. El alias es lo único que sale en los
        // reportes exportables; el nombre real nunca entra al datamart.
        $this->schema()->create('dm_agencia', function (Blueprint $table) {
            $table->id();
            $table->string('licencia_base', 150)->unique();
            $table->string('alias', 12)->unique();
            $table->string('pais', 5)->default('');
            $table->boolean('activa')->default(true);
            $table->unsignedSmallInteger('filas_licencia')->default(1);
            $table->date('primera_venta')->nullable();
            $table->date('ultima_venta')->nullable();
            $table->timestamps();
        });

        // Se conforma antes que las ciudades: es lo que evita que Córdoba (AR)
        // se fusione con Córdoba (ES).
        $this->schema()->create('dm_pais', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 10)->default('');
            $table->string('nombre_norm', 100);
            $table->string('nombre_display', 100);
            $table->string('region', 100)->default('');
            $table->unique('nombre_norm');
            $table->index('codigo');
        });

        // Dimensión geográfica conformada. La clave natural es
        // (país, nombre normalizado): el código no sirve porque sólo está
        // poblado en las ciudades con aeropuerto.
        $this->schema()->create('dm_destino', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('fk_pais_id')->default(0);
            $table->string('nombre_norm', 150);
            $table->string('nombre_display', 150);
            $table->string('codigo', 20)->default('');
            $table->boolean('es_aeropuerto')->default(false);
            // 'alta' = conformado sin ambigüedad; 'revisar' = homónimo dentro del
            // mismo país, o con candidatos de fusión pendientes de decisión humana.
            $table->enum('confianza', ['alta', 'revisar'])->default('alta');
            $table->unsignedSmallInteger('agencias_que_lo_usan')->default(0);
            // Ordena la cola de curación: conviene revisar por plata, no por
            // cantidad de nombres distintos.
            $table->decimal('ventas_usd_acum', 18, 2)->default(0);
            $table->timestamps();
            $table->unique(['fk_pais_id', 'nombre_norm']);
            $table->index('confianza');
            $table->index('ventas_usd_acum');
        });

        // Cómo nombraba cada tenant a ese destino. Permite auditar y corregir la
        // conformación sin volver a leer las bases de origen.
        $this->schema()->create('dm_destino_alias', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('fk_destino_id');
            $table->string('licencia_base', 150);
            $table->unsignedBigInteger('ciudad_id_origen');
            $table->string('nombre_origen', 150);
            $table->string('nombre_norm', 150);
            $table->unique(['licencia_base', 'ciudad_id_origen']);
            $table->index('fk_destino_id');
            $table->index('nombre_norm');
        });

        // Fusiones curadas a mano: BS AS / CABA / CAPITAL FEDERAL -> BUENOS AIRES.
        // Es la única vía de fusión de variantes que la normalización no resuelve;
        // el ETL nunca fusiona solo por similitud.
        $this->schema()->create('dm_destino_sinonimo', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('fk_pais_id')->default(0);
            $table->string('nombre_norm', 150);
            $table->unsignedBigInteger('fk_destino_id');
            $table->string('nota', 255)->default('');
            $table->timestamps();
            $table->unique(['fk_pais_id', 'nombre_norm']);
        });

        // Tabla de hechos, ya agregada. Ninguna fila transaccional individual
        // llega hasta acá: el ETL hace el GROUP BY en la base de origen.
        //
        // El grano incluye la agencia a propósito: sin eso no se puede contar
        // cuántas agencias aportan a cada celda, y el k-anonimato del panel
        // sería imposible de calcular.
        $this->schema()->create('dm_hecho_venta', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('fk_agencia_id');
            $table->unsignedSmallInteger('anio_venta');
            $table->unsignedTinyInteger('mes_venta');
            // 0 = el servicio no tiene fecha de viaje cargada.
            $table->unsignedSmallInteger('anio_viaje')->default(0);
            $table->unsignedTinyInteger('mes_viaje')->default(0);
            // 0 = destino no resuelto contra el catálogo del tenant.
            $table->unsignedBigInteger('fk_destino_id')->default(0);
            $table->string('tipo_producto', 5)->default('');
            $table->string('moneda_origen', 5)->default('');

            $table->decimal('ventas_usd', 18, 2)->default(0);
            $table->decimal('costo_usd', 18, 2)->default(0);
            $table->decimal('renta_usd', 18, 2)->default(0);
            $table->unsignedInteger('pax')->default(0);
            $table->unsignedInteger('cant_servicios')->default(0);
            $table->unsignedInteger('cant_reservas')->default(0);
            $table->unsignedInteger('cant_anuladas')->default(0);
            $table->timestamps();

            $table->unique([
                'fk_agencia_id', 'anio_venta', 'mes_venta', 'anio_viaje',
                'mes_viaje', 'fk_destino_id', 'tipo_producto', 'moneda_origen',
            ], 'dm_hecho_grano_unique');

            $table->index(['anio_venta', 'mes_venta']);
            $table->index(['anio_viaje', 'mes_viaje']);
            $table->index('fk_destino_id');
            $table->index('tipo_producto');
        });

        // Auditoría de corridas. Sin esto, un tenant que falla en silencio se
        // lee como "esa agencia no vendió".
        $this->schema()->create('dm_etl_run', function (Blueprint $table) {
            $table->id();
            $table->string('licencia_base', 150);
            $table->timestamp('inicio');
            $table->timestamp('fin')->nullable();
            $table->unsignedBigInteger('filas_leidas')->default(0);
            $table->unsignedBigInteger('celdas_escritas')->default(0);
            $table->unsignedBigInteger('rechazos')->default(0);
            $table->enum('estado', ['corriendo', 'ok', 'error', 'omitido'])->default('corriendo');
            $table->text('error')->nullable();
            $table->index(['licencia_base', 'inicio']);
            $table->index('estado');
        });

        // Qué se descartó y por qué, agregado. Sin datos personales.
        $this->schema()->create('dm_rechazo', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('fk_etl_run_id');
            $table->string('licencia_base', 150);
            $table->string('motivo', 40);
            $table->unsignedBigInteger('cantidad')->default(0);
            $table->string('muestra_codigo', 150)->default('');
            $table->index('fk_etl_run_id');
            $table->index('motivo');
        });
    }

    public function down(): void
    {
        foreach ([
            'dm_rechazo', 'dm_etl_run', 'dm_hecho_venta', 'dm_destino_sinonimo',
            'dm_destino_alias', 'dm_destino', 'dm_pais', 'dm_agencia',
        ] as $tabla) {
            $this->schema()->dropIfExists($tabla);
        }
    }
};
