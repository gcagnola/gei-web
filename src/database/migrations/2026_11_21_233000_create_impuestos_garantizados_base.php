<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'impuestos_garantizados_fotografias',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('sucursal_id')
                    ->constrained('sucursales')
                    ->restrictOnDelete();

                $table->char('periodo', 6);
                $table->date('fecha_proceso');

                $table->string('origen', 32);
                $table->string('estado_evidencia', 32);

                $table->timestampTz('capturada_at')->nullable();

                $table->text('ruta_privada');
                $table->char('hash_manifest', 64);
                $table->jsonb('manifest');

                $table->text('observaciones')->nullable();

                $table->timestampTz('created_at')->useCurrent();

                $table->unique(
                    [
                        'sucursal_id',
                        'fecha_proceso',
                        'hash_manifest',
                    ],
                    'ig_fotografia_identidad_unique'
                );

                $table->index(
                    ['sucursal_id', 'periodo'],
                    'ig_fotografia_sucursal_periodo_idx'
                );
            }
        );

        DB::statement("
            ALTER TABLE impuestos_garantizados_fotografias
            ADD CONSTRAINT ig_fotografia_origen_check
            CHECK (
                origen IN ('ORIGINAL', 'RECONSTRUIDA', 'SINTETICA')
            )
        ");

        DB::statement("
            ALTER TABLE impuestos_garantizados_fotografias
            ADD CONSTRAINT ig_fotografia_evidencia_check
            CHECK (
                estado_evidencia IN (
                    'NO_CERTIFICADA',
                    'CERTIFICADA'
                )
                AND (
                    estado_evidencia <> 'CERTIFICADA'
                    OR (
                        origen = 'ORIGINAL'
                        AND capturada_at IS NOT NULL
                    )
                )
            )
        ");

        DB::statement("
            ALTER TABLE impuestos_garantizados_fotografias
            ADD CONSTRAINT ig_fotografia_periodo_check
            CHECK (
                periodo = to_char(fecha_proceso, 'YYYYMM')
            )
        ");

        DB::statement("
            ALTER TABLE impuestos_garantizados_fotografias
            ADD CONSTRAINT ig_fotografia_hash_check
            CHECK (
                hash_manifest ~ '^[0-9a-f]{64}$'
            )
        ");

        Schema::create(
            'impuestos_garantizados_procesos',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('fotografia_id')
                    ->constrained(
                        'impuestos_garantizados_fotografias',
                        'id',
                        'ig_proceso_fotografia_fk'
                    )
                    ->restrictOnDelete();

                $table->string('version_motor', 32);
                $table->char('hash_motor', 64);

                $table->string('estado', 32)
                    ->default('PENDIENTE');

                $table->string('modo_parametros', 32);
                $table->jsonb('parametros_calculo');

                $table->unsignedInteger('documentos')->default(0);
                $table->unsignedInteger('renglones')->default(0);

                $table->decimal(
                    'total_impuestos', 18, 2
                )->default(0);

                $table->decimal(
                    'total_propietario', 18, 2
                )->default(0);

                $table->decimal(
                    'total_comision_impresa', 18, 2
                )->default(0);

                $table->text('resultado_ruta')->nullable();
                $table->char('resultado_hash', 64)->nullable();

                $table->jsonb('resumen')->nullable();
                $table->text('mensaje_error')->nullable();

                $table->timestampTz('iniciado_at')->nullable();
                $table->timestampTz('finalizado_at')->nullable();

                $table->timestampsTz();

                $table->index(
                    ['fotografia_id', 'estado'],
                    'ig_proceso_fotografia_estado_idx'
                );
            }
        );

        DB::statement("
            ALTER TABLE impuestos_garantizados_procesos
            ADD CONSTRAINT ig_proceso_estado_check
            CHECK (
                estado IN (
                    'PENDIENTE',
                    'EJECUTANDO',
                    'CALCULADO',
                    'ERROR'
                )
            )
        ");

        DB::statement("
            ALTER TABLE impuestos_garantizados_procesos
            ADD CONSTRAINT ig_proceso_parametros_check
            CHECK (
                modo_parametros IN (
                    'ARCHIVOS_COBOL',
                    'MANUAL_PROVISIONAL'
                )
            )
        ");

        DB::statement("
            ALTER TABLE impuestos_garantizados_procesos
            ADD CONSTRAINT ig_proceso_resultado_check
            CHECK (
                (resultado_ruta IS NULL)
                = (resultado_hash IS NULL)
                AND (
                    estado <> 'CALCULADO'
                    OR (
                        resultado_ruta IS NOT NULL
                        AND finalizado_at IS NOT NULL
                    )
                )
            )
        ");

        DB::statement("
            ALTER TABLE impuestos_garantizados_procesos
            ADD CONSTRAINT ig_proceso_hash_check
            CHECK (
                hash_motor ~ '^[0-9a-f]{64}$'
                AND (
                    resultado_hash IS NULL
                    OR resultado_hash ~ '^[0-9a-f]{64}$'
                )
            )
        ");

        // Una fotografia ya registrada no se modifica ni elimina.
        DB::unprepared("
            CREATE FUNCTION ig_proteger_fotografia()
            RETURNS trigger
            LANGUAGE plpgsql
            AS \$\$
            BEGIN
                RAISE EXCEPTION
                    'La fotografia fiscal es inmutable';
            END;
            \$\$;

            CREATE TRIGGER ig_fotografia_inmutable
            BEFORE UPDATE OR DELETE
            ON impuestos_garantizados_fotografias
            FOR EACH ROW
            EXECUTE FUNCTION ig_proteger_fotografia();
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'impuestos_garantizados_procesos'
        );

        Schema::dropIfExists(
            'impuestos_garantizados_fotografias'
        );

        DB::statement(
            'DROP FUNCTION IF EXISTS ig_proteger_fotografia()'
        );
    }
};
