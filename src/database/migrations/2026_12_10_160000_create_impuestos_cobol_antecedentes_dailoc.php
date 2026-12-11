<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('impuestos_cobol_antecedentes_dailoc', function (Blueprint $t): void {
            $t->id();
            $t->char('periodo_liquidacion', 6);
            $t->string('archivo_origen', 255);
            $t->char('sha256_origen', 64);
            $t->unsignedInteger('ordinal');
            $t->char('tipo', 2);
            $t->string('partida', 18);
            $t->char('sucursal_cobol', 1);
            $t->char('cuenta_propietario_cobol', 11);
            $t->unsignedBigInteger('numero');
            $t->unsignedSmallInteger('cuota');
            $t->unsignedSmallInteger('anio');
            $t->decimal('importe', 15, 2);
            $t->decimal('porcentaje_propietario', 8, 2);
            $t->decimal('importe_propietario', 15, 2);
            $t->char('periodo_impreso', 6)->nullable();
            $t->string('domicilio_impreso', 100);
            $t->unique(['archivo_origen', 'sha256_origen', 'ordinal'], 'ig_dailoc_archivo_fila');
            $t->index(['tipo','partida','sucursal_cobol'], 'ig_dailoc_clave');
        });
    }
    public function down(): void { Schema::dropIfExists('impuestos_cobol_antecedentes_dailoc'); }
};
