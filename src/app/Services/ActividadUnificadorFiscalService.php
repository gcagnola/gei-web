<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Clasificación de consulta, no atribución de obligaciones fiscales. */
final class ActividadUnificadorFiscalService
{
    public static function estadoInquilino(array $estados, Collection $contratos, string $hoy): string
    {
        $estados = array_values(array_unique(array_map(fn($x)=>match($x){true=>'T',false=>'F',default=>'?'},$estados)));
        $vigentes = $contratos->filter(fn($c)=>$c->activo === true && $c->estado === 'ACTIVO'
            && $c->vigencia_desde && $c->vigencia_hasta && $c->vigencia_desde <= $hoy && $c->vigencia_hasta >= $hoy
            && $c->fecha_inicio && $c->fecha_fin && $c->fecha_inicio <= $hoy && $c->fecha_fin >= $hoy
            && (!$c->fecha_baja || $c->fecha_baja > $hoy));
        if ($estados === ['T'] && $vigentes->isNotEmpty()) return 'activos';
        if ($estados === ['F'] && $contratos->isNotEmpty() && $contratos->every(fn($c)=>$c->vigencia_hasta && $c->vigencia_hasta < $hoy && $c->activo === false)) return 'historicos';
        return 'desconocidos';
    }

    public function consultar(Collection $cuentas): array
    {
        $cuentas=$cuentas->filter()->unique()->values();
        if ($cuentas->isEmpty()) return ['estados'=>collect(),'contratos'=>collect()];
        $hoy=now()->toDateString();
        $contratos=DB::table('contratos_inquilinos as ci')->join('clientes_cuentas as cc','cc.id','=','ci.cliente_cuenta_id')
            ->join('contratos as c','c.id','=','ci.contrato_id')
            ->where('cc.rol','INQUILINO')->whereColumn('cc.cuenta','c.cuenta_inquilino')
            ->where(fn($q)=>$q->whereIn('cc.cuenta',$cuentas)->orWhereIn('c.cuenta_propietario',$cuentas))
            ->select('cc.cuenta','cc.sucursal_id','c.cuenta_propietario','ci.contrato_id','ci.activo','ci.vigencia_desde','ci.vigencia_hasta','c.estado','c.fecha_inicio','c.fecha_fin','c.fecha_baja')->get();
        $sedes=DB::table('sucursales')->whereIn('codigo',['SF','ST'])->pluck('codigo','id');
        $compatible=fn($r)=>($s=UnificacionDocumentalFiscalService::sede('INQUILINO',$r->cuenta))!==null && ($r->sucursal_id===null || $sedes->get($r->sucursal_id)===($s==='1'?'SF':'ST'));
        $contratos=$contratos->filter($compatible);
        $maestro=DB::table('clientes_cuentas')->where('rol','INQUILINO')->whereIn('cuenta',$cuentas->merge($contratos->pluck('cuenta'))->unique()->values())->get(['cuenta','activo','sucursal_id'])->filter($compatible)->groupBy('cuenta');
        $porCuenta=$contratos->groupBy('cuenta');
        $estados=collect();
        foreach ($maestro as $cta=>$filas) $estados->put($cta,self::estadoInquilino($filas->pluck('activo')->all(),$porCuenta->get($cta,collect()),$hoy));
        $prop=DB::table('inmuebles_propietarios as ip')->join('clientes_cuentas as cc','cc.id','=','ip.cliente_cuenta_id')->join('inmuebles as i','i.id','=','ip.inmueble_id')->leftJoin('sucursales as s','s.id','=','i.sucursal_id')
            ->where('cc.rol','PROPIETARIO')->whereIn('cc.cuenta',$cuentas)->select('cc.cuenta','cc.sucursal_id','i.estado','s.codigo','i.sucursal_id as sede_inmueble','ip.activo','ip.vigencia_desde','ip.vigencia_hasta')->get()->groupBy('cuenta');
        foreach ($cuentas as $cta) {
            $s=UnificacionDocumentalFiscalService::sede('PROPIETARIO',$cta);
            if (!$s) continue;
            $codigo=$s==='1'?'SF':'ST';
            $p=$prop->get($cta,collect());
            $validas=$p->filter(fn($r)=>($r->codigo===$codigo || $r->sede_inmueble===null) && ($r->sucursal_id===null || $sedes->get($r->sucursal_id)===$codigo));
            $cs=$contratos->where('cuenta_propietario',$cta)->filter(fn($r)=>UnificacionDocumentalFiscalService::sede('INQUILINO',$r->cuenta)===$s);
            $activo=$validas->contains(fn($r)=>$r->estado==='ACTIVO' && $r->activo===true && (!$r->vigencia_desde || $r->vigencia_desde<=$hoy) && (!$r->vigencia_hasta || $r->vigencia_hasta>=$hoy))
                || $cs->contains(fn($r)=>$estados->get($r->cuenta)==='activos' && self::estadoInquilino([true],collect([$r]),$hoy)==='activos');
            $historico=$p->count()===$validas->count() && ($validas->isNotEmpty() || $cs->isNotEmpty()) && $validas->every(fn($r)=>$r->estado==='INACTIVO') && $cs->every(fn($r)=>$estados->get($r->cuenta)==='historicos');
            $estados->put($cta,$activo?'activos':($historico?'historicos':'desconocidos'));
        }
        return ['estados'=>$estados,'contratos'=>$porCuenta];
    }

    /** Subconjunto actual comprobable. Si falta una cuenta o hay evidencia
     * contradictoria no se autoriza una nueva decisión compartida. */
    public function repartoActual(Collection $partidas): Collection
    {
        if ($partidas->isEmpty()) return collect();
        $filas=$partidas->flatten(1);
        $sede=(string)$filas->first()->sucursal_cobol;
        $foto=DB::table('impuestos_cobol_fotografias')->where('codigo','like',($sede==='1'?'SF':'ST').'_DIARIO_%')->orderByDesc('id')->first(['id','codigo']);
        if (!$foto) return collect();
        $datos=$this->consultar($filas->pluck('cuenta_inquilino_cobol'));
        $estados=$datos['estados']; $contratos=$datos['contratos']; $hoy=now()->toDateString();
        $salida=collect();
        foreach ($partidas as $k=>$g) {
            $r=$g->first();
            $actual=$g->where('fotografia',$foto->codigo)->filter(fn($x)=>!empty($x->cuenta_inquilino_cobol));
            $raw=DB::table('impuestos_cobol_distribuciones')->where('fotografia_id',$foto->id)->where('tipo',$r->tipo)->where('partida',$r->partida)->where('sucursal_cobol',$sede)->pluck('cuenta_inquilino_cobol')->unique()->sort()->values()->all();
            $ctas=$actual->pluck('cuenta_inquilino_cobol')->unique()->sort()->values()->all();
            if (!$ctas || $ctas!==$raw || collect($ctas)->contains(fn($c)=>!in_array($estados->get($c),['activos','historicos'],true))) continue;
            $activas=$actual->filter(fn($x)=>$estados->get($x->cuenta_inquilino_cobol)==='activos');
            if ($r->rol!=='PROPIETARIO' || $activas->contains(fn($x)=>self::estadoInquilino([true],$contratos->get($x->cuenta_inquilino_cobol,collect())->where('cuenta_propietario',$r->cuenta),$hoy)!=='activos')) continue;
            if (UnificacionDocumentalFiscalService::repartosCompartidos($activas)!==[]) $salida->put($k,$activas);
        }
        return $salida;
    }

    public static function observaciones(Collection $filas, Collection $estados, ?string $foto): array
    {
        $inq=$filas->filter(fn($r)=>!empty($r->cuenta_inquilino_cobol));
        $actual=$inq->where('fotografia',$foto)->groupBy('cuenta_inquilino_cobol');
        $total=0; $activo=0; $n=0; $incierto=false; $valido=true;
        foreach ($actual as $cta=>$g) {
            $ps=$g->pluck('porcentaje_cobol')->unique()->values();
            if ($ps->count()!==1 || !is_numeric($ps->first()) || $ps->first()<0 || $ps->first()>100) { $valido=false; continue; }
            $p=(int)round((float)$ps->first()*100); $total+=$p;
            $estado=$estados->get($cta,'desconocidos');
            if ($estado==='activos') { $activo+=$p; $n++; }
            if ($estado==='desconocidos') $incierto=true;
        }
        return ['total'=>$valido && $actual->isNotEmpty()?$total/100:null,'activo'=>$valido && !$incierto && $n>0?$activo/100:null,'cantidad_activos'=>$n,'incierto'=>$incierto || !$valido];
    }
}
