<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('impuestos_cobol_fotografias', function (Blueprint $t): void {
            $t->id();
            $t->string('codigo', 70)->unique();
            $t->string('carpeta_origen', 500);
            $t->char('sha256_maepart', 64);
            $t->char('sha256_novpart', 64);
            $t->char('sha256_impacar', 64);
            $t->unsignedInteger('cantidad_partidas');
            $t->unsignedInteger('cantidad_novedades');
            $t->unsignedInteger('cantidad_distribuciones');
            $t->timestampsTz();
        });

        Schema::create('impuestos_cobol_partidas', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('fotografia_id')->constrained('impuestos_cobol_fotografias')->restrictOnDelete();
            $t->char('tipo', 2);
            $t->string('partida', 18);
            $t->char('sucursal_cobol', 1);
            $t->string('cuenta_propietario_cobol', 11);
            $t->string('domicilio_fiscal', 35);
            $t->boolean('baja');
            $t->string('registro_hex', 172);
            $t->unique(['fotografia_id', 'tipo', 'partida', 'sucursal_cobol'], 'imp_cobol_partidas_foto_clave');
            $t->index(['cuenta_propietario_cobol', 'domicilio_fiscal'], 'imp_cobol_prop_dir_idx');
        });
        Schema::create('impuestos_cobol_novedades', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('fotografia_id')->constrained('impuestos_cobol_fotografias')->restrictOnDelete();
            $t->char('tipo', 2);
            $t->string('partida', 18);
            $t->char('sucursal_cobol', 1);
            $t->unsignedSmallInteger('cuota');
            $t->decimal('importe', 15, 2);
            $t->char('fecha_vencimiento_cobol', 8);
            $t->char('fecha_desde_cobol', 8);
            $t->char('fecha_hasta_cobol', 8);
            $t->char('registro_hex', 120);
            $t->unique(['fotografia_id', 'tipo', 'partida', 'sucursal_cobol'], 'imp_cobol_novedades_foto_clave');
        });
        Schema::create('impuestos_cobol_distribuciones', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('fotografia_id')->constrained('impuestos_cobol_fotografias')->restrictOnDelete();
            $t->char('tipo', 2);
            $t->string('partida', 18);
            $t->char('sucursal_cobol', 1);
            $t->string('cuenta_inquilino_cobol', 11);
            $t->decimal('porcentaje_cobol', 7, 2);
            $t->char('garantia_cobol', 1);
            $t->char('registro_hex', 112);
            $t->unique(['fotografia_id', 'tipo', 'partida', 'sucursal_cobol', 'cuenta_inquilino_cobol'], 'imp_cobol_dist_foto_clave');
            $t->index('cuenta_inquilino_cobol', 'imp_cobol_dist_inq_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('impuestos_cobol_distribuciones');
        Schema::dropIfExists('impuestos_cobol_novedades');
        Schema::dropIfExists('impuestos_cobol_partidas');
        Schema::dropIfExists('impuestos_cobol_fotografias');
    }
};
