<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'

            CREATE TABLE impuestos_garantizados_pdfs (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,

                impuesto_garantizado_id bigint NOT NULL
                    REFERENCES impuestos_garantizados(id)
                    ON DELETE RESTRICT,

                ruta_privada text NOT NULL UNIQUE,

                sha256 char(64) NOT NULL
                    CHECK (sha256 ~ '^[0-9a-f]{64}$'),

                bytes bigint NOT NULL
                    CHECK (bytes > 0),

                hash_lote char(64) NOT NULL
                    CHECK (hash_lote ~ '^[0-9a-f]{64}$'),

                hash_manifest char(64) NOT NULL
                    CHECK (hash_manifest ~ '^[0-9a-f]{64}$'),

                estado varchar(30) NOT NULL
                    DEFAULT 'SIMULACION_NO_PUBLICABLE'
                    CHECK (estado = 'SIMULACION_NO_PUBLICABLE'),

                created_at timestamptz NOT NULL DEFAULT now(),

                UNIQUE (impuesto_garantizado_id, hash_lote)
            );

            CREATE FUNCTION ig_proteger_pdf()
                RETURNS trigger
                LANGUAGE plpgsql
                AS $$
                BEGIN
                    RAISE EXCEPTION
                        'El registro documental es inmutable';
                END;
                $$;

            CREATE TRIGGER ig_pdf_inmutable
                BEFORE UPDATE OR DELETE
                ON impuestos_garantizados_pdfs
                FOR EACH ROW
                EXECUTE FUNCTION ig_proteger_pdf();

        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('impuestos_garantizados_pdfs');

        DB::statement(
            'DROP FUNCTION IF EXISTS ig_proteger_pdf()'
        );
    }
};
