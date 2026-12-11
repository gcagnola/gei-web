<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('impuestos_cobol_antecedentes_nominales', function (Blueprint $t): void {
            $t->id();
            $t->char('sede_origen', 2);
            $t->string('archivo_origen', 64);
            $t->char('sha256_origen', 64);
            $t->unsignedInteger('linea_origen');
            $t->char('tipo', 2);
            $t->string('partida', 18);
            $t->char('sucursal_cobol', 1);
            $t->unsignedSmallInteger('cuota');
            $t->decimal('importe', 15, 2);
            $t->char('fecha_vencimiento_cobol', 8);
            $t->char('fecha_desde_cobol', 8);
            $t->char('fecha_hasta_cobol', 8);
            $t->char('registro_hex', 120);
            $t->unique(['sede_origen','archivo_origen','sha256_origen','linea_origen'], 'ig_nominal_origen_linea');
            $t->index(['tipo','partida','sucursal_cobol','sede_origen'], 'ig_nominal_clave');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('impuestos_cobol_antecedentes_nominales');
    }
};
