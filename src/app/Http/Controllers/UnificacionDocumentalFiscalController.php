<?php

namespace App\Http\Controllers;

use App\Models\Usuario;
use App\Services\UnificacionDocumentalFiscalService as Documental;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class UnificacionDocumentalFiscalController extends Controller
{
    private function autorizar(Request $r): void
    {
        $u = $r->user();
        abort_unless($u instanceof Usuario && $u->activo
            && $u->perfil?->puedeVerModulo('ARCHIVO_INMUEBLES')
            && $u->perfil?->puedeVerModulo('ARCHIVO_CLIENTES')
            && Gate::allows('administrar-unificaciones')
            && count(array_intersect(['SF','ST'],array_map('strtoupper',$u->codigosSucursales())))===2,403);
    }

    private function cuentaValida(array $f): void
    {
        if (!Documental::sede($f['rol'],$f['cuenta'])) throw ValidationException::withMessages(['cuenta'=>'La cuenta completa no corresponde al rol o a una sede admitida.']);
    }

    /** Mismo cálculo de revisión para el listado, el detalle y la navegación. */
    private function revisionCuenta(string $rol, string $cuenta, string $actividad, $partidas, array $ocupadas, $estadosActividad, $estadoCuenta, $compartidas): array
    {
        $fotoActual = $cuenta === '' ? null : DB::table('impuestos_cobol_fotografias')->where('codigo','like',(Documental::sede($rol,$cuenta)==='1'?'SF':'ST').'_DIARIO_%')->orderByDesc('id')->value('codigo');
        $domiciliosReferencia = $cuenta === '' ? collect() : app(\App\Services\ReferenciasDomiciliosFiscalesService::class)->consultar($rol,$cuenta);
        $domsActivos = $domiciliosReferencia->where('activo',true)->pluck('domicilio')->map(fn($d)=>\App\Services\AgrupadorFiscalFichaService::domicilio($d))->filter()->unique();
        $estadoPartidas = $partidas->map(function($g) use($estadosActividad,$estadoCuenta,$fotoActual,$domsActivos) {
            $actual=$g->where('fotografia',$fotoActual);
            if (!$fotoActual) return 'desconocidos';
            if ($actual->isEmpty()) return 'historicos';
            $ctas=$actual->pluck('cuenta_inquilino_cobol')->filter()->unique();
            $doms=$actual->pluck('domicilio_fiscal')->filter()->map(fn($d)=>\App\Services\AgrupadorFiscalFichaService::domicilio($d));
            if ($ctas->contains(fn($c)=>$estadosActividad->get($c)==='activos') || $doms->intersect($domsActivos)->isNotEmpty()) return 'activos';
            if ($estadoCuenta==='historicos' && $ctas->every(fn($c)=>$estadosActividad->get($c)==='historicos')) return 'historicos';
            return 'desconocidos';
        });
        // Recalcular grupos sobre la actividad elegida, sin cambiar las firmas
        // de las partidas (la escritura sigue validando el historial completo).
        $universoRevision=$actividad==='todos'?$partidas:$partidas->filter(fn($g,$k)=>$estadoPartidas->get($k)===$actividad);
        $resumenRevision=$universoRevision->map(function($g) use($actividad,$fotoActual,$estadosActividad) {
            $r=Documental::resumen($g);
            if ($actividad==='activos') {
                $actual=$g->where('fotografia',$fotoActual)->filter(fn($x)=>!empty($x->domicilio_fiscal) || $estadosActividad->get($x->cuenta_inquilino_cobol??'')==='activos');
                if ($actual->isNotEmpty()) $r['domicilios']=Documental::resumen($actual)['domicilios'];
            }
            return $r;
        });
        $compartidas=$compartidas->filter(fn($ks)=>count(array_diff($ks,$universoRevision->keys()->all()))===0);
        $clavesCompartidas=$compartidas->flatten()->unique()->values()->all();
        $sugerencias=Documental::sugerencias($resumenRevision,$ocupadas)->reject(fn($ks)=>count(array_intersect($ks,$clavesCompartidas))>0);
        $revision=Documental::gruposRevision($resumenRevision,$ocupadas);
        foreach ($compartidas as $i=>$ks) $revision->put('Compartidas '.($i+1),$ks);
        $clavesRevision=$revision->flatten()->unique()->values()->all();
        return compact('fotoActual','domiciliosReferencia','estadoPartidas','universoRevision','resumenRevision','compartidas','clavesCompartidas','sugerencias','revision','clavesRevision');
    }

    private function candidatasReales($candidatas, string $actividad): \Illuminate\Support\Collection
    {
        $servicio = app(Documental::class);
        $actividadServicio = app(\App\Services\ActividadUnificadorFiscalService::class);
        $estados = $actividadServicio->consultar($candidatas->pluck('cuenta'))['estados'];
        return $candidatas->map(function($x) use($actividad,$servicio,$actividadServicio,$estados) {
            $rol=$x['rol']; $cuenta=$x['cuenta'];
            $estado=$estados->get($cuenta,'desconocidos');
            $partidas=$servicio->partidas($rol,$cuenta);
            $ocupadas=[];
            foreach ($servicio->historial($rol,$cuenta)->whereNull('revertido_at') as $d)
                foreach (json_decode($d->evidencia,true,512,JSON_THROW_ON_ERROR) as $k=>$e) $ocupadas[$k]=$d->id;
            foreach ($servicio->paraFicha($partidas) as $k=>$d) if ($d['decision']==='COMPARTIR') $ocupadas[$k]=$d['id'];
            $estadosCuenta=$actividadServicio->consultar($partidas->flatten(1)->pluck('cuenta_inquilino_cobol')->push($cuenta))['estados'];
            $compartidas=Documental::sugerenciasCompartidas($rol==='PROPIETARIO'?$actividadServicio->repartoActual($partidas):collect(),$ocupadas);
            $r=$this->revisionCuenta($rol,$cuenta,$actividad==='todos'?'todos':$estado,$partidas,$ocupadas,$estadosCuenta,$estado,$compartidas);
            if (!$r['clavesRevision']) return null;
            $pares=$r['revision']->map(function($ks,$rotulo) use($r) {
                $doms=collect($ks)->flatMap(fn($k)=>$r['resumenRevision'][$k]['domicilios'])->unique()->values();
                return [$doms->first()??$rotulo,$doms->slice(1)->implode(' / ') ?: $rotulo];
            })->values()->all();
            return array_merge($x,['actividad'=>$estado,'pares'=>$pares]);
        })->filter()->values();
    }

    public function index(Request $r)
    {
        $this->autorizar($r);
        $f = $r->validate(['rol'=>'nullable|in:AMBOS,PROPIETARIO,INQUILINO','buscar'=>'nullable|string|max:150','cuenta'=>'nullable|string|max:30','sede'=>'nullable|in:1,2','filtro'=>'nullable|in:pendientes,coincidentes,todas','actividad'=>'nullable|in:activos,historicos,desconocidos,todos']);
        $rol = $f['rol'] ?? 'AMBOS';
        $actividad = $f['actividad'] ?? 'activos';
        $actividadServicio = app(\App\Services\ActividadUnificadorFiscalService::class);
        $conteosActividad = [];
        $buscar = trim($f['buscar'] ?? '');
        $resultados = null;
        $nombresBusqueda = collect();
        $cuenta = str_replace(['/','-',' '],'',$f['cuenta'] ?? '');
        $servicio = app(Documental::class);
        $partidas = collect(); $historial = collect(); $candidatas = null; $nombre = ''; $propietarios = collect();
        if ($cuenta !== '') {
            $this->cuentaValida(compact('rol','cuenta'));
            $partidas = $servicio->partidas($rol,$cuenta);
            $historial = $servicio->historial($rol,$cuenta);
            $nombre = DB::table('clientes_cuentas')->where('rol',$rol)->where('cuenta',$cuenta)->selectRaw("datos_origen->>'nombre' as nombre")->pluck('nombre')->filter()->unique()->implode(' / ');
            $propietarios = $partidas->map(function($g) {
                return $g->pluck('cuenta_propietario_fiscal')->merge($g->pluck('cuenta_propietario_inquilino'))->filter()->unique()->sort()->values();
            });
        } elseif ($buscar !== '') {
            $resultados = $servicio->buscarCuentas($buscar,$rol,$f['sede'] ?? null);
            $nombresBusqueda = DB::table('clientes_cuentas as cc')->leftJoin('clientes as c','c.id','=','cc.cliente_id')
                ->whereIn('cc.cuenta',$resultados->getCollection()->pluck('cuenta'))
                ->selectRaw("cc.rol, cc.cuenta, coalesce(nullif(cc.datos_origen->>'nombre',''),c.nombre) as nombre")
                ->get()->groupBy(fn($x)=>$x->rol.'|'.$x->cuenta)->map(fn($g)=>$g->pluck('nombre')->filter()->unique()->implode(' / '));
        } else {
            $todas = $servicio->cuentasCandidatas($f['sede'] ?? null);
            if ($rol !== 'AMBOS') $todas = $todas->where('rol',$rol);
            $todas = $todas->values();
            $todas = $this->candidatasReales($todas,$actividad);
            $conteosActividad = $todas->countBy('actividad')->all();
            if ($actividad !== 'todos') $todas = $todas->where('actividad',$actividad)->values();
            $pagina = LengthAwarePaginator::resolveCurrentPage();
            $candidatas = new LengthAwarePaginator($todas->forPage($pagina,20)->values(),$todas->count(),20,$pagina,['path'=>$r->url(),'query'=>$r->query()]);
        }
        $nombresCandidatas = $candidatas === null ? collect() : DB::table('clientes_cuentas')->whereIn('rol',$rol === 'AMBOS' ? ['PROPIETARIO','INQUILINO'] : [$rol])->whereIn('cuenta',$candidatas->getCollection()->pluck('cuenta'))->selectRaw("cuenta, datos_origen->>'nombre' as nombre")->get()->groupBy('cuenta')->map(fn($g)=>$g->pluck('nombre')->filter()->unique()->implode(' / '));
        $resumenes = $partidas->map(fn($g)=>Documental::resumen($g));
        $ocupadas = [];
        foreach ($historial->whereNull('revertido_at') as $d) foreach (json_decode($d->evidencia,true,512,JSON_THROW_ON_ERROR) as $k=>$e) $ocupadas[$k]=$d->id;
        $vigentes = $historial->mapWithKeys(fn($d)=>[$d->id=>Documental::evaluar($d,$partidas)!==null]);
        $referencias = DB::table('clientes_cuentas as cc')->join('clientes as c','c.id','=','cc.cliente_id')
            ->whereIn('cc.cuenta', $propietarios->flatten()->merge($partidas->flatten()->pluck('cuenta_inquilino_cobol'))->push($cuenta)->filter()->unique()->values())
            ->selectRaw("cc.rol, cc.cuenta, cc.cliente_id, coalesce(nullif(cc.datos_origen->>'nombre',''),c.nombre) as nombre")
            ->get()->groupBy(fn($x)=>$x->rol.'|'.$x->cuenta);
        $reflejadas = $servicio->paraFicha($partidas);
        foreach ($reflejadas as $k=>$d) if ($d['decision']==='COMPARTIR') $ocupadas[$k]=$d['id'];
        $compartidas = Documental::sugerenciasCompartidas($rol==='PROPIETARIO'?$actividadServicio->repartoActual($partidas):collect(),$ocupadas);
        $filtro = $f['filtro'] ?? 'pendientes';
        $pendientes = $cuenta === '' ? collect() : $servicio->cuentasCandidatas(Documental::sede($rol,$cuenta))->where('rol',$rol)->values();
        $datosActividad = $actividadServicio->consultar($pendientes->pluck('cuenta')->merge($partidas->flatten(1)->pluck('cuenta_inquilino_cobol'))->push($cuenta));
        $estadosActividad = $datosActividad['estados']; $contratosActividad = $datosActividad['contratos'];
        $estadoCuenta = $estadosActividad->get($cuenta,'desconocidos');
        $pendientes = $this->candidatasReales($pendientes,$actividad);
        if ($cuenta !== '') $conteosActividad = $pendientes->countBy('actividad')->all();
        if ($actividad !== 'todos') $pendientes = $pendientes->where('actividad',$actividad)->values();
        extract($this->revisionCuenta($rol,$cuenta,$actividad,$partidas,$ocupadas,$estadosActividad,$estadoCuenta,$compartidas));
        $exactas=Documental::coincidenciasExactas($resumenRevision);
        $visibles=match($filtro) {
            'todas'=>$universoRevision,
            'coincidentes'=>$universoRevision->only($exactas),
            default=>$universoRevision->only($clavesRevision),
        };
        $visibles=$visibles->sortBy(fn($g,$k)=>implode(' / ',$resumenRevision[$k]['domicilios']));
        $sugerencias=$sugerencias->filter(fn($ks)=>count(array_diff($ks,$visibles->keys()->all()))===0);
        $compartidas=$compartidas->filter(fn($ks)=>count(array_diff($ks,$visibles->keys()->all()))===0);
        $observaciones=$partidas->map(fn($g)=>\App\Services\ActividadUnificadorFiscalService::observaciones($g,$estadosActividad,$fotoActual));
        $anterior = $pendientes->filter(fn($x)=>strcmp($x['cuenta'],$cuenta)<0)->last();
        $siguiente = $pendientes->first(fn($x)=>strcmp($x['cuenta'],$cuenta)>0);
        return view('vinculacion-fiscal.documental',compact('resumenRevision','actividad','conteosActividad','estadoCuenta','estadosActividad','contratosActividad','estadoPartidas','fotoActual','observaciones','reflejadas','compartidas','clavesCompartidas','filtro','visibles','revision','clavesRevision','exactas','domiciliosReferencia','rol','cuenta','nombre','partidas','historial','candidatas','resumenes','ocupadas','vigentes','propietarios','nombresCandidatas','buscar','resultados','nombresBusqueda','referencias','sugerencias','anterior','siguiente','pendientes'));
    }

    public function guardar(Request $r)
    {
        $this->autorizar($r);
        $f = $r->validate(['rol'=>'required|in:PROPIETARIO,INQUILINO','cuenta'=>'required|digits:11','decision'=>'required|in:UNIFICAR,SEPARAR,COMPARTIR,REVERTIR','motivo'=>'required|string|min:15|max:2000','confirmar'=>'accepted','continuar'=>'nullable|in:1','actividad'=>'nullable|in:activos,historicos,desconocidos,todos']);
        $this->cuentaValida($f);
        $servicio = app(Documental::class);
        if ($f['decision']==='REVERTIR') {
            $extra = $r->validate(['resolucion'=>'required|integer|min:1']);
            $servicio->revertir($f['rol'],$f['cuenta'],(int)$extra['resolucion'],(int)$r->user()->id,$f['motivo']);
        } else {
            $extra = $r->validate(['domicilio'=>'required_if:decision,UNIFICAR,COMPARTIR|nullable|string|max:220','seleccion'=>'required|array|min:'.($f['decision']==='COMPARTIR'?1:2).'|max:100','seleccion.*'=>'required|string|size:64|regex:/^[a-f0-9]+$/D','firmas_compartidas'=>'nullable|array|max:1000','firmas_compartidas.*'=>'required|string|size:64|regex:/^[a-f0-9]+$/D']);
            $servicio->guardar($f+$extra,(int)$r->user()->id);
        }
        $destino = $f['cuenta'];
        if (($f['continuar']??null)==='1' && $f['decision']!=='REVERTIR') {
            $otras = $servicio->cuentasCandidatas(Documental::sede($f['rol'],$f['cuenta']))->where('rol',$f['rol'])->filter(fn($x)=>strcmp($x['cuenta'],$f['cuenta'])>0);
            $otras=$this->candidatasReales($otras,$f['actividad']??'activos');
            if (($f['actividad']??'activos')!=='todos') $otras=$otras->where('actividad',$f['actividad']??'activos');
            $destino = $otras->first()['cuenta'] ?? $destino;
        }
        return redirect()->route('archivo.unificacion.impuestos.index',['modo'=>'documental','rol'=>$f['rol'],'cuenta'=>$destino,'actividad'=>$f['actividad']??'activos'])->with('status','Decisión documental registrada. Sin modificar partidas ni vínculos físicos.');
    }
}
