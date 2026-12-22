<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_campanas', function (Blueprint $table): void {
            $table->id();
            $table->string('codigo', 63)->unique();
            $table->string('asunto');
            $table->string('url_base');
            $table->text('html');
            $table->text('texto');
            $table->string('gif_sha256', 64);
            $table->unsignedInteger('clientes_con_email');
            $table->unsignedInteger('emails_invalidos');
            $table->unsignedInteger('direcciones_duplicadas');
            $table->unsignedInteger('destinatarios_unicos');
            $table->unsignedInteger('destinatarios_excluidos');
            $table->timestampsTz();
        });

        Schema::create('portal_campana_destinatarios', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campana_id')->constrained('portal_campanas')->restrictOnDelete();
            $table->string('email', 254);
            $table->string('estado', 24)->default('pendiente');
            $table->unsignedInteger('intentos')->default(0);
            $table->string('message_id', 255)->nullable()->unique();
            $table->string('postfix_id', 64)->nullable();
            $table->timestampTz('reservado_at')->nullable();
            $table->timestampTz('en_cola_at')->nullable();
            $table->timestampTz('aceptado_at')->nullable();
            $table->timestampTz('ultimo_evento_at')->nullable();
            $table->text('ultimo_error')->nullable();
            $table->timestampsTz();
            $table->unique(['campana_id', 'email'], 'portal_camp_dest_email_unique');
            $table->index(['campana_id', 'estado'], 'portal_camp_dest_estado_idx');
            $table->index('reservado_at');
        });

        Schema::create('portal_campana_destinatario_clientes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('destinatario_id')->constrained('portal_campana_destinatarios')->restrictOnDelete();
            // Identificador histórico: no se bloquea una fusión o eliminación posterior de clientes.
            $table->unsignedBigInteger('cliente_id')->index('portal_camp_clientes_cliente_idx');
            $table->unique(['destinatario_id', 'cliente_id'], 'portal_camp_clientes_dest_unique');
        });

        Schema::create('portal_campana_eventos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('destinatario_id')->constrained('portal_campana_destinatarios')->restrictOnDelete();
            $table->string('clave', 64)->unique();
            $table->string('estado', 24);
            $table->string('postfix_id', 64)->nullable();
            $table->text('detalle')->nullable();
            $table->timestampTz('ocurrido_at');
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_campana_eventos');
        Schema::dropIfExists('portal_campana_destinatario_clientes');
        Schema::dropIfExists('portal_campana_destinatarios');
        Schema::dropIfExists('portal_campanas');
    }
};
