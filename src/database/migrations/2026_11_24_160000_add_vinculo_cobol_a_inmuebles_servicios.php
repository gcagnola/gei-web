<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('inmuebles_servicios', function (Blueprint $table): void {
            $table->foreignId('impuesto_cobol_vinculo_id')->nullable()
                ->unique('inm_serv_cobol_vinculo_unique')
                ->constrained('impuestos_cobol_vinculos')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('inmuebles_servicios', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('impuesto_cobol_vinculo_id');
        });
    }
};
