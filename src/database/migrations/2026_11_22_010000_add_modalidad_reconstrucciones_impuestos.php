<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE impuestos_garantizados_reconstrucciones
                ADD COLUMN modalidad varchar(12)
                    NOT NULL DEFAULT 'DETALLADA',
                ALTER COLUMN total_impuestos DROP NOT NULL,
                DROP CONSTRAINT
                    impuestos_garantizados_reconstrucciones_cantidad_items_check;

            ALTER TABLE impuestos_garantizados_reconstrucciones
                ADD CONSTRAINT ig_reconstruccion_modalidad_check
                CHECK (
                    (
                        modalidad = 'DETALLADA'
                        AND cantidad_items > 0
                        AND total_impuestos IS NOT NULL
                    )
                    OR
                    (
                        modalidad = 'PARCIAL'
                        AND cantidad_items = 0
                        AND total_impuestos IS NULL
                    )
                );
        SQL);
    }

    public function down(): void
    {
        if (
            DB::table('impuestos_garantizados_reconstrucciones')
                ->where('modalidad', 'PARCIAL')->exists()
        ) {
            throw new RuntimeException(
                'Existen reconstrucciones parciales registradas'
            );
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE impuestos_garantizados_reconstrucciones
                DROP CONSTRAINT ig_reconstruccion_modalidad_check,
                DROP COLUMN modalidad,
                ALTER COLUMN total_impuestos SET NOT NULL,
                ADD CONSTRAINT
                    impuestos_garantizados_reconstrucciones_cantidad_items_check
                    CHECK (cantidad_items > 0);
        SQL);
    }
};
