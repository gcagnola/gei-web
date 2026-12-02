<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('servicios_boletas_pagos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('boleta_id')->constrained('servicios_boletas')->restrictOnDelete();
            $table->date('fecha_pago');
            $table->decimal('importe',16,2);
            $table->string('referencia',160);
            $table->text('observaciones')->nullable();
            $table->foreignId('registrado_por_usuario_id')->constrained('usuarios')->restrictOnDelete();
            $table->timestampTz('anulado_at')->nullable();
            $table->foreignId('anulado_por_usuario_id')->nullable()->constrained('usuarios')->restrictOnDelete();
            $table->text('motivo_anulacion')->nullable();
            $table->timestampsTz();
            $table->unique(['boleta_id','referencia'],'serv_pago_boleta_ref_unique');
        });
        Schema::table('servicios_boletas', function (Blueprint $table): void {
            $table->text('verificacion_prestador')->nullable();
            $table->timestampTz('verificado_prestador_at')->nullable();
            $table->foreignId('verificado_prestador_por')->nullable()->constrained('usuarios')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE servicios_boletas_pagos ADD CONSTRAINT serv_pago_importe_positivo CHECK (importe > 0)');
    }
    public function down(): void
    {
        if (DB::table('servicios_boletas_pagos')->exists()) throw new RuntimeException('No se puede eliminar un historial de pagos registrado.');
        if (DB::table('servicios_boletas')->whereNotNull('verificado_prestador_at')->exists()) throw new RuntimeException('Hay verificaciones del prestador registradas.');
        Schema::table('servicios_boletas', function (Blueprint $table): void {
            $table->dropForeign(['verificado_prestador_por']);
            $table->dropColumn(['verificacion_prestador','verificado_prestador_at','verificado_prestador_por']);
        });
        Schema::dropIfExists('servicios_boletas_pagos');
    }
};
