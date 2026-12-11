<?php
namespace App\Services;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
final class AntecedentesDailocFiscalService
{
    public function paraPartidas(Collection $partidas): Collection
    {
        if ($partidas->isEmpty() || !Schema::hasTable('impuestos_cobol_antecedentes_dailoc')) return collect();
        $resultado = collect();
        foreach ($partidas->unique(fn($p)=>json_encode([$p->tipo,$p->partida,(string)$p->sucursal_cobol]))->chunk(100) as $chunk) {
            $q = DB::table('impuestos_cobol_antecedentes_dailoc')->where(function ($q) use ($chunk) {
                foreach ($chunk as $p) $q->orWhere(fn($q)=>$q->where('tipo',$p->tipo)->where('partida',$p->partida)->where('sucursal_cobol',(string)$p->sucursal_cobol));
            });
            $resultado = $resultado->concat($q->get());
        }
        return $resultado->sortByDesc(fn($r)=>sprintf('%04d%02d%s',$r->anio,$r->cuota,$r->periodo_liquidacion))->values();
    }
}
