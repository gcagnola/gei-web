<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prestadores_servicios', function (Blueprint $table): void {
            $table->id();
            $table->string('codigo', 30)->unique();
            $table->string('nombre', 120);
            $table->boolean('activo')->default(true);
            $table->timestampsTz();
        });

        Schema::create('inmuebles_servicios', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inmueble_id')->constrained('inmuebles')->restrictOnDelete();
            $table->foreignId('prestador_id')->constrained('prestadores_servicios')->restrictOnDelete();
            $table->string('identificador_externo', 100);
            $table->date('vigencia_desde')->nullable();
            $table->date('vigencia_hasta')->nullable();
            $table->string('origen', 30)->default('MANUAL');
            $table->boolean('activo')->default(true);
            $table->text('observaciones')->nullable();
            $table->unsignedBigInteger('creado_por_usuario_id')->nullable();
            $table->timestampsTz();
            $table->unique(['inmueble_id', 'prestador_id', 'identificador_externo'], 'inm_serv_unique');
            $table->index(['prestador_id', 'identificador_externo'], 'inm_serv_externo_idx');
        });
        DB::statement('ALTER TABLE inmuebles_servicios ADD CONSTRAINT inm_serv_vigencia_check CHECK (vigencia_desde IS NULL OR vigencia_hasta IS NULL OR vigencia_desde <= vigencia_hasta)');

        Schema::create('servicios_boletas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inmueble_servicio_id')->constrained('inmuebles_servicios')->restrictOnDelete();
            $table->char('periodo', 6); // Período fiscal, no necesariamente el de liquidación.
            $table->unsignedSmallInteger('cuota')->default(0);
            $table->string('numero_boleta', 100)->nullable();
            $table->decimal('importe', 15, 2);
            $table->date('vencimiento')->nullable();
            $table->date('periodo_desde')->nullable();
            $table->date('periodo_hasta')->nullable();
            $table->string('origen', 30)->default('MANUAL');
            $table->string('estado_prestador', 30)->default('NO_VERIFICADO');
            $table->string('estado_gei', 30)->default('SIN_DISTRIBUIR');
            $table->string('ruta_pdf', 260)->nullable();
            $table->char('sha256_pdf', 64)->nullable();
            $table->char('clave_idempotencia', 64)->unique();
            $table->text('observaciones')->nullable();
            $table->unsignedBigInteger('creado_por_usuario_id')->nullable();
            $table->timestampsTz();
            $table->index(['inmueble_servicio_id', 'periodo'], 'serv_boletas_serv_periodo_idx');
        });
        DB::statement("ALTER TABLE servicios_boletas ADD CONSTRAINT serv_boletas_periodo_check CHECK (periodo ~ '^[0-9]{4}(0[1-9]|1[0-2])$')");
        DB::statement('ALTER TABLE servicios_boletas ADD CONSTRAINT serv_boletas_importe_check CHECK (importe >= 0)');

        Schema::create('servicios_boletas_distribuciones', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('boleta_id')->constrained('servicios_boletas')->restrictOnDelete();
            $table->string('rol', 20); // PROPIETARIO / INQUILINO
            $table->foreignId('cliente_cuenta_id')->nullable()->constrained('clientes_cuentas')->restrictOnDelete();
            $table->decimal('porcentaje', 7, 4);
            $table->decimal('importe', 15, 2);
            $table->string('estado', 30)->default('SIMULADO');
            $table->jsonb('evidencia_regla')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE servicios_boletas_distribuciones ADD CONSTRAINT serv_dist_rol_check CHECK (rol IN ('PROPIETARIO','INQUILINO'))");
        DB::statement('ALTER TABLE servicios_boletas_distribuciones ADD CONSTRAINT serv_dist_porcentaje_check CHECK (porcentaje >= 0 AND porcentaje <= 100)');

        $ahora = now();
        DB::table('prestadores_servicios')->insert([
            ['codigo'=>'API','nombre'=>'API Santa Fe - Impuesto inmobiliario','activo'=>true,'created_at'=>$ahora,'updated_at'=>$ahora],
            ['codigo'=>'MUNICIPAL','nombre'=>'Tasa municipal','activo'=>true,'created_at'=>$ahora,'updated_at'=>$ahora],
            ['codigo'=>'ASSA','nombre'=>'Aguas Santafesinas','activo'=>true,'created_at'=>$ahora,'updated_at'=>$ahora],
            ['codigo'=>'LITORAL_GAS','nombre'=>'Litoral Gas','activo'=>true,'created_at'=>$ahora,'updated_at'=>$ahora],
            ['codigo'=>'EPE','nombre'=>'Empresa Provincial de la Energía','activo'=>true,'created_at'=>$ahora,'updated_at'=>$ahora],
            ['codigo'=>'OTRO','nombre'=>'Otro impuesto o servicio','activo'=>true,'created_at'=>$ahora,'updated_at'=>$ahora],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('servicios_boletas_distribuciones');
        Schema::dropIfExists('servicios_boletas');
        Schema::dropIfExists('inmuebles_servicios');
        Schema::dropIfExists('prestadores_servicios');
    }
};
