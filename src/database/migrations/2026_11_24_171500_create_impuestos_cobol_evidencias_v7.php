<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('impuestos_cobol_evidencias_periodo', function (Blueprint $table): void {
            $table->id();
            // Cada NOVPART de cada fotografía es una evidencia, NO una boleta nueva.
            $table->foreignId('novedad_id')->unique('imp_cobol_ev_novedad_unique')
                ->constrained('impuestos_cobol_novedades')->restrictOnDelete();
            $table->foreignId('impuesto_cobol_vinculo_id')
                ->constrained('impuestos_cobol_vinculos')->restrictOnDelete();
            $table->foreignId('inmueble_id')->constrained('inmuebles')->restrictOnDelete();
            $table->foreignId('fotografia_id')
                ->constrained('impuestos_cobol_fotografias')->restrictOnDelete();
            $table->foreignId('contrato_id')->nullable()->constrained('contratos')->restrictOnDelete();
            $table->char('tipo', 2);
            $table->string('partida', 18);
            $table->char('sucursal_cobol', 1);
            $table->unsignedSmallInteger('cuota');
            $table->decimal('importe_nominal', 15, 2);
            $table->date('periodo_desde')->nullable();
            $table->date('periodo_hasta')->nullable();
            $table->date('vencimiento')->nullable();
            $table->char('fecha_desde_cobol', 8);
            $table->char('fecha_hasta_cobol', 8);
            $table->char('fecha_vencimiento_cobol', 8);
            $table->string('cuenta_propietario_foto', 11)->nullable();
            $table->string('cuenta_propietario_contrato', 11)->nullable();
            $table->string('cuenta_inquilino_contrato', 11)->nullable();
            $table->decimal('porcentaje_inquilino_foto', 7, 2)->nullable();
            $table->string('estado_conciliacion', 70);
            $table->char('sha256_informe_v6', 64);
            $table->timestampsTz();
            $table->index(['inmueble_id', 'periodo_desde'], 'imp_cobol_ev_inm_per_idx');
            $table->index(['cuenta_propietario_foto', 'periodo_desde'], 'imp_cobol_ev_prop_idx');
            $table->index(['cuenta_inquilino_contrato', 'periodo_desde'], 'imp_cobol_ev_inq_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('impuestos_cobol_evidencias_periodo');
    }
};
