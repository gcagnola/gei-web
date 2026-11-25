<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Consultas de evidencias COBOL corroboradas. Nunca infiere deudas o pagos. */
final class ImpuestosCobolFichaConsultaService
{
    public function cantidadVinculadas(int $inmuebleId): int
    {
        return DB::table('impuestos_cobol_vinculos')
            ->where('inmueble_id', $inmuebleId)->count();
    }

    public function paraInmueble(int $inmuebleId): array
    {
        $vinculos = DB::table('impuestos_cobol_vinculos as v')
            ->where('v.inmueble_id', $inmuebleId)
            ->orderBy('v.tipo')->orderBy('v.partida')
            ->select('v.tipo', 'v.partida', 'v.sucursal_cobol')->get();

        $fotografias = DB::table('impuestos_cobol_vinculos as v')
            ->join('impuestos_cobol_partidas as p', function ($j): void {
                $j->on('p.tipo', '=', 'v.tipo')->on('p.partida', '=', 'v.partida')
                    ->on('p.sucursal_cobol', '=', 'v.sucursal_cobol');
            })
            ->join('impuestos_cobol_fotografias as f', 'f.id', '=', 'p.fotografia_id')
            ->where('v.inmueble_id', $inmuebleId)
            ->select('v.tipo','v.partida','v.sucursal_cobol','f.codigo as fotografia',
                'p.cuenta_propietario_cobol','p.domicilio_fiscal','p.baja')
            ->orderBy('v.tipo')->orderBy('v.partida')->orderBy('f.id')->limit(500)->get();

        $novedades = DB::table('impuestos_cobol_vinculos as v')
            ->join('impuestos_cobol_novedades as n', function ($j): void {
                $j->on('n.tipo', '=', 'v.tipo')->on('n.partida', '=', 'v.partida')
                    ->on('n.sucursal_cobol', '=', 'v.sucursal_cobol');
            })
            ->join('impuestos_cobol_fotografias as f', 'f.id', '=', 'n.fotografia_id')
            ->where('v.inmueble_id', $inmuebleId)
            ->select('v.tipo','v.partida','v.sucursal_cobol','f.codigo as fotografia',
                'n.importe','n.cuota','n.fecha_vencimiento_cobol',
                'n.fecha_desde_cobol','n.fecha_hasta_cobol')
            ->orderBy('v.tipo')->orderBy('v.partida')->orderBy('f.id')->limit(500)->get();

        $distribuciones = DB::table('impuestos_cobol_vinculos as v')
            ->join('impuestos_cobol_distribuciones as d', function ($j): void {
                $j->on('d.tipo', '=', 'v.tipo')->on('d.partida', '=', 'v.partida')
                    ->on('d.sucursal_cobol', '=', 'v.sucursal_cobol');
            })
            ->join('impuestos_cobol_fotografias as f', 'f.id', '=', 'd.fotografia_id')
            ->where('v.inmueble_id', $inmuebleId)
            ->select('v.tipo','v.partida','v.sucursal_cobol','f.codigo as fotografia',
                'd.cuenta_inquilino_cobol','d.porcentaje_cobol','d.garantia_cobol')
            ->orderBy('v.tipo')->orderBy('v.partida')->orderBy('f.id')
            ->limit(500)->get();

        return compact('vinculos','fotografias','novedades','distribuciones');
    }

    /** Mostrar solo evidencias que correspondan a cuentas COBOL de esta ficha. */
    public function paraCuentas(iterable $cuentas, string $filtroRol = 'TODOS'): Collection
    {
        $prop = []; $inq = [];
        foreach ($cuentas as $cuenta) {
            $numero = trim((string)($cuenta->cuenta ?? ''));
            if ($numero === '') continue;
            $rol = strtoupper(trim((string)($cuenta->rol ?? '')));
            if ($rol === 'PROPIETARIO') $prop[$numero] = true;
            elseif ($rol === 'INQUILINO') $inq[$numero] = true;
        }

        $rows = collect();
        if ($prop !== [] && strtoupper($filtroRol) !== 'INQUILINO') {
            $filas = DB::table('impuestos_cobol_partidas as p')
                ->join('impuestos_cobol_vinculos as v', function ($j): void {
                    $j->on('v.tipo','=','p.tipo')->on('v.partida','=','p.partida')
                        ->on('v.sucursal_cobol','=','p.sucursal_cobol');
                })
                ->join('impuestos_cobol_fotografias as f','f.id','=','p.fotografia_id')
                ->join('inmuebles as i','i.id','=','v.inmueble_id')
                ->whereIn('p.cuenta_propietario_cobol',array_keys($prop))
                ->select('v.inmueble_id','i.domicilio','p.tipo','p.partida',
                    'p.sucursal_cobol','p.cuenta_propietario_cobol as cuenta',
                    'f.codigo as fotografia','p.baja')
                ->selectRaw("'PROPIETARIO' as rol")
                ->selectRaw('NULL as porcentaje_cobol')
                ->orderBy('i.domicilio')->orderBy('p.tipo')->limit(200)->get();
            $rows = $rows->concat($filas);
        }
        if ($inq !== [] && strtoupper($filtroRol) !== 'PROPIETARIO') {
            $filas = DB::table('impuestos_cobol_distribuciones as d')
                ->join('impuestos_cobol_vinculos as v',function ($j): void {
                    $j->on('v.tipo','=','d.tipo')->on('v.partida','=','d.partida')
                        ->on('v.sucursal_cobol','=','d.sucursal_cobol');
                })
                ->join('impuestos_cobol_fotografias as f','f.id','=','d.fotografia_id')
                ->join('inmuebles as i','i.id','=','v.inmueble_id')
                ->leftJoin('impuestos_cobol_partidas as p',function ($j): void {
                    $j->on('p.fotografia_id','=','d.fotografia_id')
                        ->on('p.tipo','=','d.tipo')->on('p.partida','=','d.partida')
                        ->on('p.sucursal_cobol','=','d.sucursal_cobol');
                })
                ->whereIn('d.cuenta_inquilino_cobol',array_keys($inq))
                ->select('v.inmueble_id','i.domicilio','d.tipo','d.partida',
                    'd.sucursal_cobol','d.cuenta_inquilino_cobol as cuenta',
                    'f.codigo as fotografia','p.baja','d.porcentaje_cobol')
                ->selectRaw("'INQUILINO' as rol")
                ->orderBy('i.domicilio')->orderBy('d.tipo')->limit(200)->get();
            $rows = $rows->concat($filas);
        }
        return $rows->unique(static fn(object $r): string => implode('|', [
            $r->rol,$r->inmueble_id,$r->tipo,$r->partida,$r->sucursal_cobol,
            $r->cuenta,$r->fotografia,
        ]))->values();
    }
}
