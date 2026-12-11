<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'

            CREATE TABLE impuestos_garantizados_numeraciones (
                numero integer GENERATED ALWAYS AS IDENTITY
                    PRIMARY KEY
                    CHECK (numero BETWEEN 1 AND 99999999),

                sucursal_id bigint NOT NULL
                    REFERENCES sucursales(id)
                    ON DELETE RESTRICT,

                periodo varchar(6) NOT NULL
                    CHECK (
                        periodo ~ '^[0-9]{4}(0[1-9]|1[0-2])$'
                    ),

                cuenta varchar(11) NOT NULL
                    CHECK (cuenta ~ '^[0-9]{11}$'),

                created_at timestamptz NOT NULL DEFAULT now(),

                CONSTRAINT ig_numeracion_identidad_unique
                    UNIQUE (sucursal_id, periodo, cuenta)
            );

            ALTER TABLE impuestos_garantizados
                ADD CONSTRAINT ig_documento_numeracion_fk
                FOREIGN KEY (numero_comprobante)
                REFERENCES impuestos_garantizados_numeraciones(numero)
                ON DELETE RESTRICT;

            CREATE FUNCTION ig_proteger_numeracion()
                RETURNS trigger
                LANGUAGE plpgsql
                AS $$
                BEGIN
                    RAISE EXCEPTION
                        'La numeracion fiscal es inmutable';
                END;
                $$;

            CREATE TRIGGER ig_numeracion_inmutable
                BEFORE UPDATE OR DELETE
                ON impuestos_garantizados_numeraciones
                FOR EACH ROW
                EXECUTE FUNCTION ig_proteger_numeracion();

        SQL);
    }

    public function down(): void
    {
        DB::statement("
            ALTER TABLE impuestos_garantizados
            DROP CONSTRAINT ig_documento_numeracion_fk
        ");

        Schema::dropIfExists(
            'impuestos_garantizados_numeraciones'
        );

        DB::statement(
            'DROP FUNCTION IF EXISTS ig_proteger_numeracion()'
        );
    }
};
