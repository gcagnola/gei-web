<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cobol_impresiones', function (Blueprint $table): void {
            $table->string('numero_recibo', 6)->nullable();
            $table->index(
                ['origen', 'tipo_documento', 'estado', 'cuenta', 'importe_total', 'fecha_documento'],
                'cobol_impresiones_buscar_recibo_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('cobol_impresiones', function (Blueprint $table): void {
            $table->dropIndex('cobol_impresiones_buscar_recibo_idx');
            $table->dropColumn('numero_recibo');
        });
    }
};
