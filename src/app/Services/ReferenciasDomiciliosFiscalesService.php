<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Referencias de consulta: no establece vínculos fiscales ni modifica el maestro. */
final class ReferenciasDomiciliosFiscalesService
{
    public static function vigente(bool $activo, ?string $desde, ?string $hasta, string $hoy): bool
    {
        return $activo && ($desde === null || $desde <= $hoy) && ($hasta === null || $hasta >= $hoy);
    }

    public function consultar(string $rol, string $cuenta): Collection
    {
        $sede = UnificacionDocumentalFiscalService::sede($rol, $cuenta);
        if (!$sede) return collect();
        $codigo = $sede === '1' ? 'SF' : 'ST';
        $prefijoProp = $sede === '1' ? '1202' : '2202';
        $prefijoInq = $sede === '1' ? '1103' : '2103';
        $hoy = now()->toDateString();
        $sedeId = DB::table('sucursales')->where('codigo',$codigo)->value('id');
        if ($sedeId === null) return collect();
        // La cuenta exacta y su prefijo acreditan la sede si no hay una sede explícita contradictoria.
        $cuentasCompatibles = DB::table('clientes_cuentas')->where('rol',$rol)->where('cuenta',$cuenta);
        if ((clone $cuentasCompatibles)->whereNotNull('sucursal_id')->where('sucursal_id','<>',$sedeId)->exists()) return collect();
        $filas = collect();
        if ($rol === 'PROPIETARIO') {
            $prop = DB::table('inmuebles_propietarios as ip')
                ->join('clientes_cuentas as cc','cc.id','=','ip.cliente_cuenta_id')
                ->join('inmuebles as i','i.id','=','ip.inmueble_id')
                ->leftJoin('sucursales as s','s.id','=','i.sucursal_id')
                ->where('cc.rol',$rol)->where('cc.cuenta',$cuenta)
                ->where(fn($q)=>$q->whereNull('cc.sucursal_id')->orWhere('cc.sucursal_id',$sedeId))
                ->where(fn($q)=>$q->whereNull('i.sucursal_id')->orWhere('i.sucursal_id',$sedeId))
                ->select('i.id as inmueble_id','i.domicilio','i.estado','ip.activo','ip.vigencia_desde','ip.vigencia_hasta')->get();
            foreach ($prop as $p) {
                $filas->push((object)['inmueble_id'=>$p->inmueble_id,'domicilio'=>$p->domicilio,
                    'activo'=>$p->estado === 'ACTIVO' && self::vigente((bool)$p->activo,$p->vigencia_desde,$p->vigencia_hasta,$hoy),
                    'fuente'=>'Titularidad del inmueble','contrato_id'=>null,'cuenta_inquilino'=>null,
                    'nombre_inquilino'=>null,'desde'=>$p->vigencia_desde,'hasta'=>$p->vigencia_hasta]);
            }
        }
        $contratos = DB::table('contratos as c')
            ->join('contratos_inmuebles as ci','ci.contrato_id','=','c.id')
            ->join('inmuebles as i','i.id','=','ci.inmueble_id')
            ->leftJoin('sucursales as s','s.id','=','i.sucursal_id')
            ->where(fn($q)=>$q->whereNull('i.sucursal_id')->orWhere('i.sucursal_id',$sedeId))
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('clientes_cuentas as cx')
                ->where('cx.rol','INQUILINO')->whereColumn('cx.cuenta','c.cuenta_inquilino')
                ->whereNotNull('cx.sucursal_id')->where('cx.sucursal_id','<>',$sedeId))
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('clientes_cuentas as cx')
                ->where('cx.rol','PROPIETARIO')->whereColumn('cx.cuenta','c.cuenta_propietario')
                ->whereNotNull('cx.sucursal_id')->where('cx.sucursal_id','<>',$sedeId))
            ->where('c.cuenta_propietario','like',$prefijoProp.'%')
            ->where('c.cuenta_inquilino','like',$prefijoInq.'%')
            ->where($rol === 'PROPIETARIO' ? 'c.cuenta_propietario' : 'c.cuenta_inquilino',$cuenta)
            ->select('c.id as contrato_id','c.cuenta_inquilino','c.estado as estado_contrato','c.fecha_inicio','c.fecha_fin','c.fecha_baja',
                'ci.activo','ci.vigencia_desde','ci.vigencia_hasta','i.id as inmueble_id','i.domicilio','i.estado as estado_inmueble')->get();
        $nombres = DB::table('clientes_cuentas as cc')->where('cc.rol','INQUILINO')
            ->whereIn('cc.cuenta',$contratos->pluck('cuenta_inquilino')->unique()->values())
            ->selectRaw("cc.cuenta, cc.datos_origen->>'nombre' as nombre")->get()->groupBy('cuenta')
            ->map(fn($g)=>$g->pluck('nombre')->filter()->unique()->implode(' / '));
        foreach ($contratos as $c) {
            $activo = $c->estado_inmueble === 'ACTIVO' && $c->estado_contrato === 'ACTIVO'
                && $c->fecha_inicio !== null && $c->fecha_fin !== null
                && ($c->fecha_baja === null || $c->fecha_baja > $hoy)
                && self::vigente(true,$c->fecha_inicio,$c->fecha_fin,$hoy)
                && self::vigente((bool)$c->activo,$c->vigencia_desde,$c->vigencia_hasta,$hoy);
            $filas->push((object)['inmueble_id'=>$c->inmueble_id,'domicilio'=>$c->domicilio,'activo'=>$activo,
                'fuente'=>'Contrato del maestro','contrato_id'=>$c->contrato_id,'cuenta_inquilino'=>$c->cuenta_inquilino,
                'nombre_inquilino'=>$nombres->get($c->cuenta_inquilino),'desde'=>$c->fecha_inicio,'hasta'=>$c->fecha_fin]);
        }
        return $filas->unique(fn($x)=>json_encode([$x->inmueble_id,$x->contrato_id,$x->activo,$x->desde,$x->hasta]))
            ->sortBy([['activo','desc'],['contrato_id','desc'],['domicilio','asc']])->values();
    }
}
