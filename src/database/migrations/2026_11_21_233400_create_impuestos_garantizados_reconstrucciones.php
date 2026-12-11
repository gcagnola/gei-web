<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared("
            CREATE TABLE impuestos_garantizados_reconstrucciones (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                sucursal_id bigint NOT NULL REFERENCES sucursales(id),
                periodo varchar(6) NOT NULL
                    CHECK (periodo ~ '^(19|20)[0-9]{2}(0[1-9]|1[0-2])$'),
                cuenta varchar(11) NOT NULL
                    CHECK (cuenta ~ '^2202[0-9]{7}$'),
                propietario varchar(255) NOT NULL,
                fecha_proceso date NOT NULL,
                fecha_corte date NOT NULL,
                fecha_liquidacion date NOT NULL,
                cantidad_items integer NOT NULL CHECK (cantidad_items > 0),
                total_impuestos numeric(18,2) NOT NULL,
                total_propietario numeric(18,2) NOT NULL,
                comision_contabilizada numeric(18,2) NOT NULL,
                percepcion_contabilizada numeric(18,2) NOT NULL,
                ruta_privada text NOT NULL UNIQUE,
                sha256 char(64) NOT NULL CHECK (sha256 ~ '^[a-f0-9]{64}$'),
                bytes bigint NOT NULL CHECK (bytes > 0),
                hash_lote char(64) NOT NULL
                    CHECK (hash_lote ~ '^[a-f0-9]{64}$'),
                hash_manifest char(64) NOT NULL
                    CHECK (hash_manifest ~ '^[a-f0-9]{64}$'),
                estado varchar(32) NOT NULL
                    DEFAULT 'RECONSTRUCCION_NO_PUBLICABLE'
                    CHECK (estado = 'RECONSTRUCCION_NO_PUBLICABLE'),
                datos_origen jsonb NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),

                UNIQUE (sucursal_id, periodo, cuenta, hash_lote),

                CHECK (periodo = to_char(fecha_proceso, 'YYYYMM')),
                CHECK (periodo = to_char(fecha_corte, 'YYYYMM')),
                CHECK (periodo = to_char(fecha_liquidacion, 'YYYYMM')),
                CHECK (fecha_proceso <= fecha_corte),
                CHECK (fecha_corte < fecha_liquidacion)
            );

            CREATE FUNCTION ig_reconstruccion_inmutable()
            RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                RAISE EXCEPTION 'La reconstruccion historica es inmutable';
            END;
            \$\$;

            CREATE TRIGGER ig_reconstruccion_inmutable
            BEFORE UPDATE OR DELETE
            ON impuestos_garantizados_reconstrucciones
            FOR EACH ROW
            EXECUTE FUNCTION ig_reconstruccion_inmutable();
        ");
    }

    public function down(): void
    {
        DB::statement(
            'DROP TABLE IF EXISTS impuestos_garantizados_reconstrucciones'
        );

        DB::statement(
            'DROP FUNCTION IF EXISTS ig_reconstruccion_inmutable()'
        );
    }
};
