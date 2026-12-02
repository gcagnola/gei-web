<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('catalogo_impuestos', function (Blueprint $table) {
            $table->string('codigo_cobol', 8)->primary();
            $table->string('nombre', 100);
            $table->string('sigla', 20);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });
        // GIMB98, 449–467. AL y CR: códigos observados, descripción no confirmada.
        foreach (['SS'=>['Aguas Santafesinas','AG.SANTAF'], 'CL'=>['Cloacas','CLOACAS'],
            'GN'=>['Gas natural','GAS NAT.'], 'II'=>['Impuesto inmobiliario','I. INMOB.'],
            'PV'=>['Pavimento','PAVIMENT'], 'TM'=>['Tasa municipal','T. MUNIC.'],
            'AL'=>['Tipo COBOL AL','AL'], 'CR'=>['Tipo COBOL CR','CR']] as $codigo => [$nombre,$sigla]) {
            DB::table('catalogo_impuestos')->insert(['codigo_cobol'=>$codigo,'nombre'=>$nombre,'sigla'=>$sigla,'activo'=>true,'created_at'=>now(),'updated_at'=>now()]);
        }
    }
    public function down(): void { Schema::dropIfExists('catalogo_impuestos'); }
};
