<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('LOCK TABLE impuestos_cobol_vinculos, inmuebles_servicios IN SHARE ROW EXCLUSIVE MODE');
        if (DB::table('inmuebles_servicios as s')->leftJoin('impuestos_cobol_vinculos as v','v.id','=','s.impuesto_cobol_vinculo_id')
            ->where(function ($q) {
                $q->where(fn($w) => $w->where('s.origen','COBOL_V5')->whereNull('v.id'))
                    ->orWhere(fn($w) => $w->whereNotNull('v.id')->where(function ($x) {
                        $x->whereRaw('s.inmueble_id IS DISTINCT FROM v.inmueble_id')->orWhereRaw('s.identificador_externo IS DISTINCT FROM v.partida');
                    }));
            })->exists()) {
            throw new \RuntimeException('Hay servicios V5 con vínculo ausente o inconsistente. Migración cancelada.');
        }
        DB::statement("ALTER TABLE inmuebles_servicios ADD COLUMN tipo_cobol char(2), ADD COLUMN partida_cobol varchar(18), ADD COLUMN sucursal_cobol char(1)");
        // Preserve existing IDs and the exact historical fiscal key.
        DB::statement('UPDATE inmuebles_servicios s SET tipo_cobol=v.tipo, partida_cobol=v.partida, sucursal_cobol=v.sucursal_cobol FROM impuestos_cobol_vinculos v WHERE s.impuesto_cobol_vinculo_id=v.id');
        DB::statement('ALTER TABLE inmuebles_servicios ALTER COLUMN inmueble_id DROP NOT NULL, ALTER COLUMN prestador_id DROP NOT NULL');
        DB::statement("ALTER TABLE inmuebles_servicios ADD CONSTRAINT inm_serv_identidad_fiscal_check CHECK ((tipo_cobol IS NOT NULL AND partida_cobol IS NOT NULL AND sucursal_cobol IS NOT NULL AND btrim(tipo_cobol) <> '' AND btrim(partida_cobol) <> '' AND btrim(sucursal_cobol) <> '' AND identificador_externo = partida_cobol AND ((impuesto_cobol_vinculo_id IS NULL AND inmueble_id IS NULL) OR (impuesto_cobol_vinculo_id IS NOT NULL AND inmueble_id IS NOT NULL))) OR (tipo_cobol IS NULL AND partida_cobol IS NULL AND sucursal_cobol IS NULL AND inmueble_id IS NOT NULL AND prestador_id IS NOT NULL AND impuesto_cobol_vinculo_id IS NULL))");
        DB::statement('ALTER TABLE inmuebles_servicios ADD CONSTRAINT inm_serv_clave_fiscal_unique UNIQUE (tipo_cobol, partida_cobol, sucursal_cobol)');
        foreach (['partidas','distribuciones','novedades'] as $fuente) {
            DB::statement('CREATE INDEX imp_cobol_'.$fuente.'_clave_global_idx ON impuestos_cobol_'.$fuente.' (tipo, partida, sucursal_cobol)');
        }
    }

    public function down(): void
    {
        // Never discard independent fiscal identities or their documents on rollback.
        if (DB::table('inmuebles_servicios')->whereNotNull('tipo_cobol')->where(function ($q) {
            $q->whereNull('impuesto_cobol_vinculo_id')->orWhereNull('inmueble_id')->orWhereNull('prestador_id');
        })->exists()) {
            throw new \RuntimeException('Rollback bloqueado: existen servicios fiscales independientes.');
        }
        foreach (['partidas','distribuciones','novedades'] as $fuente) {
            DB::statement('DROP INDEX imp_cobol_'.$fuente.'_clave_global_idx');
        }
        DB::statement('ALTER TABLE inmuebles_servicios DROP CONSTRAINT inm_serv_clave_fiscal_unique, DROP CONSTRAINT inm_serv_identidad_fiscal_check, ALTER COLUMN inmueble_id SET NOT NULL, ALTER COLUMN prestador_id SET NOT NULL, DROP COLUMN tipo_cobol, DROP COLUMN partida_cobol, DROP COLUMN sucursal_cobol');
    }
};
