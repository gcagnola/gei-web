<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('impuestos_cobol_vinculos', function (Blueprint $table): void {
            $table->id();
            $table->char('tipo', 2);
            $table->string('partida', 18);
            $table->char('sucursal_cobol', 1);
            $table->foreignId('inmueble_id')->constrained('inmuebles')->restrictOnDelete();
            $table->string('estado', 30)->default('CORROBORADO');
            $table->string('metodo', 80)->default('COBOL_CUENTAS_PROPIETARIO_E_INQUILINO_V3');
            $table->jsonb('evidencia')->nullable();
            $table->timestampsTz();
            $table->unique(['tipo', 'partida', 'sucursal_cobol'], 'imp_cobol_vinculos_clave_unique');
            $table->index('inmueble_id', 'imp_cobol_vinculos_inmueble_idx');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('impuestos_cobol_vinculos');
    }
};
