<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('resoluciones_domicilios_fiscales', function (Blueprint $t): void {
            $t->id();
            $t->char('sucursal_cobol', 1);
            $t->string('rol', 20);
            $t->string('cuenta', 11);
            $t->string('decision', 20);
            $t->string('domicilio', 220)->nullable();
            $t->jsonb('evidencia');
            $t->text('motivo');
            $t->foreignId('usuario_id')->constrained('usuarios')->restrictOnDelete();
            $t->timestampTz('revertido_at')->nullable();
            $t->foreignId('usuario_reversion_id')->nullable()->constrained('usuarios')->restrictOnDelete();
            $t->text('motivo_reversion')->nullable();
            $t->timestampsTz();
            $t->index(['sucursal_cobol','rol','cuenta'], 'rdf_cuenta_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resoluciones_domicilios_fiscales');
    }
};
