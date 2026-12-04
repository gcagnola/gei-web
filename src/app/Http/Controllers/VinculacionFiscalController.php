<?php

namespace App\Http\Controllers;

use App\Models\Usuario;
use App\Services\NormalizadorDomicilioFiscal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class VinculacionFiscalController extends Controller
{
    private const FUENTES = ['impuestos_cobol_partidas','impuestos_cobol_distribuciones','impuestos_cobol_novedades'];

    private function autorizar(Request $r): void
    {
        $u = $r->user();
        abort_unless($u instanceof Usuario && $u->activo
            && $u->perfil?->puedeVerModulo('ARCHIVO_INMUEBLES')
            && $u->perfil?->puedeVerModulo('ARCHIVO_CLIENTES')
            && Gate::allows('administrar-unificaciones')
            && count(array_intersect(['SF','ST'],array_map('strtoupper',$u->codigosSucursales())))===2,403);
    }

    private function clave(Request $r): array
    {
        return $r->validate(['tipo'=>'required|string|max:8','partida'=>'required|string|max:100','sucursal_cobol'=>'required|in:1,2']);
    }

    private function base()
    {
        $base = null;
        foreach (self::FUENTES as $t) {
            $q = DB::table($t)->select('tipo','partida','sucursal_cobol');
            $base = $base===null ? $q : $base->union($q);
        }
        return DB::query()->fromSub($base,'k')->leftJoin('impuestos_cobol_vinculos as v',fn($j)=>$j->on('v.tipo','=','k.tipo')->on('v.partida','=','k.partida')->on('v.sucursal_cobol','=','k.sucursal_cobol'));
    }

    private function normalizar(string $s): string
    {
        $s = strtoupper(\Illuminate\Support\Str::ascii($s));
        $s = preg_replace('/[^A-Z0-9]+/', ' ', $s);
        $s = preg_replace('/(?<=[A-Z])(?=[0-9])|(?<=[0-9])(?=[A-Z])/', ' ', $s);
        $s = preg_replace('/\b(GOB|GDOR|GOBERNADOR)\b/', 'GOBERNADOR', $s);
        $s = preg_replace('/\b(DTO|DPTO|DEPTO|DEPARTAMENTO)\b/', 'DTO', $s);
        $s = preg_replace('/\b(INT|INTERNO)\b/', 'INTERNO', $s);
        return trim(preg_replace('/ +/', ' ', $s));
    }

    private function llave(array $k): string
    {
        return json_encode([(string)$k['tipo'],(string)$k['partida'],(string)$k['sucursal_cobol']], JSON_THROW_ON_ERROR);
    }

    // Carga global en memoria: evita miles de consultas por partida.
    private function contexto(): array
    {
        $fuentes = [];
        foreach (self::FUENTES as $t) {
            $fuentes[$t] = DB::table($t)->orderBy('id')->get()->groupBy(fn($x)=>$this->llave((array)$x));
        }
        $inmuebles = DB::table('inmuebles')->get(['id','domicilio','estado','id_inmueble_canonico'])->keyBy('id');
        $prop = []; $inq = []; $domiciliosOrigen = [];
        foreach (DB::table('inmuebles_origenes')->get(['cuenta_propietario','inmueble_id','direccion_finca','sistema_origen','entidad_origen','clave_origen','id']) as $x) {
            $prop[$x->cuenta_propietario][] = $x->inmueble_id;
            $i = $inmuebles->get($x->inmueble_id);
            if (!$i || $x->sistema_origen !== 'COBOL' || $x->entidad_origen !== 'INQUILINO') continue;
            $canon = $inmuebles->get($i->id_inmueble_canonico ?? $i->id);
            if (!$canon || $canon->id_inmueble_canonico !== null) continue;
            $dom = NormalizadorDomicilioFiscal::identidadFiscal((string)$x->direccion_finca);
            if ($dom !== '') $domiciliosOrigen[(int)$canon->id][$dom][] = $x;
        }
        foreach (DB::table('inmuebles_propietarios as ip')->join('clientes_cuentas as cc','cc.id','=','ip.cliente_cuenta_id')->where('cc.rol','PROPIETARIO')->get(['cc.cuenta','ip.inmueble_id']) as $x) $prop[$x->cuenta][] = $x->inmueble_id;
        foreach (DB::table('contratos as c')->join('contratos_inmuebles as ci','ci.contrato_id','=','c.id')->get(['c.cuenta_inquilino','ci.inmueble_id']) as $x) $inq[$x->cuenta_inquilino][] = $x->inmueble_id;
        $vinculos = DB::table('impuestos_cobol_vinculos')->get()->keyBy(fn($x)=>$this->llave((array)$x));
        $conflictos = DB::table('inmuebles_conflictos')->where('estado','PENDIENTE')->pluck('inmueble_id')->map(fn($id)=>(int)$id)->flip();
        $nombres = DB::table('clientes_cuentas as cc')->join('clientes as c','c.id','=','cc.cliente_id')->join('clientes as canon',DB::raw('COALESCE(c.id_cliente_canonico,c.id)'),'=','canon.id')->get(['cc.cuenta','canon.nombre'])->pluck('nombre','cuenta');
        // Evidencia independiente: sólo decisiones MANUALES previas, nunca una
        // nueva inferencia automática ni una coincidencia parcial de cuentas.
        $anclas = [];
        foreach ($vinculos as $key => $v) {
            if ($v->estado !== 'CORROBORADO') continue;
            $m = $fuentes[self::FUENTES[0]]->get($key,collect());
            $d = $fuentes[self::FUENTES[1]]->get($key,collect());
            $firma = $this->firmaFiscal($m,$d,(string)$v->sucursal_cobol);
            if ($firma === null) continue;
            $anclas[$firma][] = $v;
        }
        $cuentasFiscales = DB::table('clientes_cuentas')->get(['cuenta','rol'])->groupBy('rol')->map(fn($rows)=>$rows->pluck('cuenta')->flip());
        return compact('cuentasFiscales','fuentes','inmuebles','prop','inq','vinculos','conflictos','nombres','domiciliosOrigen','anclas');
    }

    private function firmaFiscal($mae, $dist, string $sede): ?string
    {
        $p = $mae->pluck('cuenta_propietario_cobol')->unique()->sort()->values();
        $q = $dist->pluck('cuenta_inquilino_cobol')->unique()->sort()->values();
        $dom = $mae->pluck('domicilio_fiscal')->map(fn($x)=>NormalizadorDomicilioFiscal::identidadFiscal((string)$x))->unique()->values();
        if ($p->isEmpty() || $q->isEmpty() || $dom->count() !== 1 || $dom->first() === '') return null;
        if ($p->contains(fn($x)=>!preg_match('/^[0-9]{11}$/D',(string)$x)) || $q->contains(fn($x)=>!preg_match('/^[0-9]{11}$/D',(string)$x))) return null;
        return json_encode([$sede,$p->all(),$q->all(),$dom->first()],JSON_THROW_ON_ERROR);
    }

    private function antecedentes(array $k, ?array $ctx = null): array
    {
        $ctx ??= $this->contexto();
        $key = $this->llave($k);
        [$mae,$dist,$nov] = array_map(fn($t)=>$ctx['fuentes'][$t]->get($key,collect()),self::FUENTES);
        abort_if($mae->isEmpty() && $dist->isEmpty() && $nov->isEmpty(),404);
        $prop = $mae->pluck('cuenta_propietario_cobol')->filter()->unique();
        $inq = $dist->pluck('cuenta_inquilino_cobol')->filter()->unique();
        $varios = $prop->intersect(['12020010006','22020010004'])->isNotEmpty();
        $grupos = []; $todos = collect(); $inconsistente = false;
        foreach (['PROPIETARIO'=>$prop,'INQUILINO'=>$inq] as $rol=>$cuentas) {
            foreach ($cuentas as $cuenta) {
                if (in_array($cuenta,['12020010006','22020010004'],true)) continue;
                $prefijo = $rol==='PROPIETARIO' ? ['1'=>'1202','2'=>'2202'] : ['1'=>'1103','2'=>'2103'];
                if (!isset($prefijo[$k['sucursal_cobol']]) || !preg_match('/^[0-9]{11}$/D',$cuenta) || !str_starts_with($cuenta,$prefijo[$k['sucursal_cobol']])) $inconsistente = true;
                $ids = $ctx[$rol==='PROPIETARIO'?'prop':'inq'][$cuenta]??[];
                $canon = collect($ids)->map(fn($id)=>$ctx['inmuebles']->get($id))->filter()->map(fn($i)=>(int)($i->id_inmueble_canonico??$i->id))->unique();
                $grupos[] = ['rol'=>$rol,'ids'=>$canon]; $todos = $todos->merge($canon);
            }
        }
        $domicilios = $mae->pluck('domicilio_fiscal')->map(fn($d)=>$this->normalizar((string)$d))->filter()->unique();
        $candidatos = $todos->unique()->map(fn($id)=>$ctx['inmuebles']->get($id))->filter(fn($i)=>$i && $i->id_inmueble_canonico===null)->map(function($i) use ($grupos,$domicilios,$ctx) {
            $i = clone $i;
            $i->prop = 0; $i->inq = 0;
            foreach ($grupos as $g) if ($g['ids']->contains((int)$i->id)) { if ($g['rol']==='PROPIETARIO') $i->prop++; else $i->inq++; }
            $i->dom = $domicilios->count()===1 && $domicilios->contains($this->normalizar($i->domicilio));
            $i->conflicto = $ctx['conflictos']->has((int)$i->id);
            $i->prioridad = ($i->prop && $i->inq ? 4 : ($i->prop ? 2 : 1)) + ($i->dom ? 1 : 0);
            $i->motivo = 'Propietarios: '.$i->prop.'; inquilinos: '.$i->inq.'; domicilio: '.($i->dom?'exacto normalizado':'no coincide exactamente').($i->conflicto?'; conflicto pendiente':'');
            return $i;
        })->sortBy([['prioridad','desc'],['domicilio','asc']])->values();
        $vinculo = $ctx['vinculos']->get($key);
        $comunes = $candidatos->filter(fn($i)=>$grupos && $i->prop+$i->inq===count($grupos));
        $sugerido = null; $prioritario = null;
        if (!$varios && !$inconsistente && $grupos && $comunes->isNotEmpty()) {
            $exactos = $comunes->filter(fn($i)=>$i->dom);
            if ($exactos->count()===1 && !$exactos->first()->conflicto) $sugerido = (int)$exactos->first()->id;
            elseif ($domicilios->isEmpty() && $comunes->count()===1 && $candidatos->count()===1 && !$comunes->first()->conflicto) $sugerido = (int)$comunes->first()->id;
            // V2: todas las cuentas deben corroborar el mismo candidato; no se
            // acepta una coincidencia parcial de las uniones de propietario/inquilino.
            // Las variantes de escritura no deben ocultar diferencias de unidad.
            if (!$sugerido && $comunes->count() === 1) {
                $i = $comunes->first();
                $domFiscal = $mae->pluck('domicilio_fiscal')->map(
                    fn($d) => NormalizadorDomicilioFiscal::identidadFiscal((string)$d)
                )->filter()->unique();
                $domInmueble = NormalizadorDomicilioFiscal::identidadFiscal((string)$i->domicilio);
                $otrosInquilinos = collect($grupos)->filter(fn($g) => $g['rol'] === 'INQUILINO')
                    ->flatMap(fn($g) => $g['ids'])->unique()->count() > 1;
                if (!$i->conflicto && !$otrosInquilinos && $domFiscal->count() === 1
                    && $domInmueble !== '' && $domFiscal->contains($domInmueble)) {
                    $sugerido = (int)$i->id;
                    $i->motivo .= '; V2: todas las cuentas corroboran y domicilio equivalente';
                }
            }
            // V3: corroborar con antecedentes literales del mismo inmueble o
            // con una decisión fiscal manual independiente. No relajar números,
            // unidades ni la intersección individual de todas las cuentas.
            if (!$sugerido && $comunes->count() === 1) {
                $i = $comunes->first();
                $dom = $mae->pluck('domicilio_fiscal')->map(fn($x)=>NormalizadorDomicilioFiscal::identidadFiscal((string)$x))->unique()->values();
                $otrosInquilinos = collect($grupos)->filter(fn($g)=>$g['rol']==='INQUILINO')->flatMap(fn($g)=>$g['ids'])->unique()->count() > 1;
                if (!$i->conflicto && $i->prop && $i->inq && !$otrosInquilinos && $dom->count()===1 && $dom->first()!=='') {
                    $texto = $dom->first();
                    $origenes = collect($ctx['domiciliosOrigen'][(int)$i->id][$texto]??[])
                        ->filter(fn($x)=>$prop->contains($x->cuenta_propietario) && $inq->contains($x->clave_origen));
                    $alternativo = $candidatos->contains(fn($x)=>(int)$x->id!==(int)$i->id && (
                        NormalizadorDomicilioFiscal::identidadFiscal((string)$x->domicilio)===$texto
                        || isset($ctx['domiciliosOrigen'][(int)$x->id][$texto])
                    ));
                    $firma = $this->firmaFiscal($mae,$dist,(string)$k['sucursal_cobol']);
                    $anclas = collect($firma===null ? [] : ($ctx['anclas'][$firma]??[]));
                    $otraAncla = $anclas->contains(fn($v)=>(int)$v->inmueble_id!==(int)$i->id);
                    $manuales = $anclas->filter(fn($v)=>$v->metodo==='MANUAL' && (int)$v->inmueble_id===(int)$i->id && $this->llave((array)$v)!==$key);
                    if (!$alternativo && !$otraAncla && ($origenes->isNotEmpty() || $manuales->isNotEmpty())) {
                        $sugerido = (int)$i->id;
                        $i->motivo .= '; V3: antecedente corroborado; origenes COBOL IDs '.implode(',',$origenes->pluck('id')->sort()->all()).'; vinculos manuales IDs '.implode(',',$manuales->pluck('id')->sort()->all());
                    }
                }
            }
            // La asociación fiscal por cuenta existe independientemente de este
            // vínculo físico auxiliar. Una diferencia de escritura de calle no
            // exige igualdad literal, pero no ignoramos numeración ni unidad.
            if (!$vinculo && !$sugerido && $comunes->count() === 1) {
                $i = $comunes->first();
                $idsInq = collect($grupos)->filter(fn($g)=>$g['rol']==='INQUILINO')
                    ->flatMap(fn($g)=>$g['ids'])->unique();
                $domFiscal = $mae->pluck('domicilio_fiscal')->filter(fn($x)=>trim((string)$x)!=='')->unique();
                $alternativo = $candidatos->contains(fn($x)=>(int)$x->id!==(int)$i->id &&
                    $domFiscal->contains(fn($d)=>NormalizadorDomicilioFiscal::identidadFiscal((string)$d)===NormalizadorDomicilioFiscal::identidadFiscal((string)$x->domicilio)));
                if (!$i->conflicto && !$alternativo && $idsInq->count() <= 1
                    && ($i->prop && $i->inq || $candidatos->count() === 1)
                    && $domFiscal->every(fn($d)=>$this->domicilioCompatiblePorCuenta((string)$d,(string)$i->domicilio))) {
                    $sugerido = (int)$i->id;
                    $i->motivo .= '; cuenta COBOL: intersección individual única; sin contradicción de numeración/unidad detectada';
                }
            }
            // Las contradicciones físicas quedan pendientes, sin afectar la consulta fiscal.
            if (!$sugerido && $comunes->count()===1 && $comunes->first()->prop && $comunes->first()->inq && !$comunes->first()->conflicto) $prioritario = (int)$comunes->first()->id;
        }
        // La cobertura fiscal es independiente de la asociación física.
        $referencias = $mae->pluck('cuenta_propietario_cobol')->map(fn($c)=>['PROPIETARIO',$c])
            ->concat($dist->pluck('cuenta_inquilino_cobol')->map(fn($c)=>['INQUILINO',$c]));
        $faltantes = $referencias->filter(fn($r)=>!preg_match('/^[0-9]{11}$/D',(string)$r[1])
            || !$ctx['cuentasFiscales']->get($r[0],collect())->has($r[1] ?? ''));
        $estadoFiscal = $referencias->isEmpty() ? 'Sin cuenta en origen' : ($faltantes->isNotEmpty() ? 'Cuenta no identificada' : 'Asociada por cuenta COBOL');
        $clasificacion = $vinculo ? 'Vinculada' : ($varios ? 'Locadores varios' : ($inconsistente ? 'Sucursal inconsistente' : ($sugerido ? 'Candidato sugerido' : 'Sin vínculo físico')));

        $nombres = $ctx['nombres']->only($prop->merge($inq)->unique()->all());
        return compact('mae','dist','nov','candidatos','vinculo','sugerido','prioritario','clasificacion','nombres','inconsistente','estadoFiscal');
    }

    /** Protección auxiliar de identidad física, no una regla del COBOL fiscal. */
    private function domicilioCompatiblePorCuenta(string $fiscal, string $inmueble): bool
    {
        $a = NormalizadorDomicilioFiscal::identidadFiscal($fiscal);
        $b = NormalizadorDomicilioFiscal::identidadFiscal($inmueble);
        if ($a === '' || $b === '') return false;
        if ($a === $b) return true;
        // Primer número de altura de al menos tres dígitos; fechas de calles
        // como 9 DE JULIO quedan en el prefijo. Casos sin altura: revisión.
        $patron = '/^(.+?)\s+([0-9]{3,})\b(.*)$/D';
        if (!preg_match($patron,$a,$x) || !preg_match($patron,$b,$y)) return false;
        // No equiparar pisos, departamentos, cocheras, rangos ni unidades.
        if ($x[2] !== $y[2] || trim($x[3]) !== trim($y[3])) return false;
        // Evitar unir calles distintas con la misma altura: debe existir al
        // menos una palabra significativa común, sin exigir el nombre literal.
        $palabras = static fn($s) => array_values(array_diff(
            array_filter(explode(' ',trim($s)),fn($t)=>strlen($t)>=4 && !ctype_digit($t)),
            ['AVENIDA','GOBERNADOR','CALLE','PASAJE','GENERAL','DOCTOR','MONSENOR']
        ));
        return count(array_intersect($palabras($x[1]),$palabras($y[1]))) > 0;
    }

    private function panorama(array $ctx): array
    {
        $claves = $this->base()->whereNull('v.id')->select('k.*')->get();
        $conteo = []; $grupos = [];
        foreach ($claves as $fila) {
            $k = ['tipo'=>$fila->tipo,'partida'=>$fila->partida,'sucursal_cobol'=>(string)$fila->sucursal_cobol];
            $d = $this->antecedentes($k,$ctx);
            $conteo[$d['clasificacion']] = ($conteo[$d['clasificacion']]??0)+1;
            if ($d['sugerido'] && !$d['vinculo']) {
                $id = $d['sugerido'];
                $grupos[$id]['inmueble'] = $d['candidatos']->firstWhere('id',$id);
                $grupos[$id]['claves'][] = $k;
            }
        }
        ksort($grupos); ksort($conteo);
        return compact('conteo','grupos');
    }

    public function index(Request $r)
    {
        $this->autorizar($r);
        if ($r->query('modo') === 'documental') return app(\App\Http\Controllers\UnificacionDocumentalFiscalController::class)->index($r);
        $buscar = $r->validate(['buscar'=>'nullable|string|max:100','pendientes'=>'nullable|in:0,1,2,3','sede'=>'nullable|in:1,2','tipo_filtro'=>'nullable|string|max:8']);
        $totales = ['total'=>$this->base()->count(),'pendientes'=>$this->base()->whereNull('v.id')->count()];
        $totales += \App\Services\CoberturaFiscalCobolService::resumen($totales['total']);
        $ctx = $this->contexto();
        $panorama = $this->panorama($ctx);
        $sugeridas = collect($panorama['grupos'])->flatMap(fn($g) => $g['claves'])->keyBy(fn($k) => $this->llave($k));
        $totales['sugeridas'] = $sugeridas->count();
        $buscar['pendientes'] = $buscar['pendientes'] ?? '3';
        $q = $this->base();
        if ($buscar['pendientes']==='1') $q->whereNull('v.id');
        if (($buscar['pendientes']??'1')==='2') $q->whereNotNull('v.id');
        if (!empty($buscar['sede'])) $q->where('k.sucursal_cobol',$buscar['sede']);
        if (!empty($buscar['tipo_filtro'])) $q->where('k.tipo',$buscar['tipo_filtro']);
        if (!empty($buscar['buscar'])) {
            $texto = '%'.$buscar['buscar'].'%';
            $limpia = str_replace(['/','-',' '],'',$buscar['buscar']);
            $cuenta = ctype_digit($limpia) ? '%'.$limpia.'%' : '%'.$buscar['buscar'].'%';
            $q->where(function($w) use ($texto,$cuenta) {
                $w->where('k.partida','ilike',$texto);
                foreach (['impuestos_cobol_partidas'=>'cuenta_propietario_cobol','impuestos_cobol_distribuciones'=>'cuenta_inquilino_cobol'] as $tabla=>$campo) {
                    $w->orWhereExists(function($sub) use ($tabla,$campo,$texto,$cuenta) {
                        $sub->selectRaw('1')->from($tabla.' as x')->whereColumn('x.tipo','k.tipo')->whereColumn('x.partida','k.partida')->whereColumn('x.sucursal_cobol','k.sucursal_cobol')->where(function($f) use ($tabla,$campo,$texto,$cuenta) {
                            $f->where('x.'.$campo,'ilike',$cuenta)->orWhereExists(fn($n)=>$n->selectRaw('1')->from('clientes_cuentas as cc')->join('clientes as c','c.id','=','cc.cliente_id')->join('clientes as canon',DB::raw('COALESCE(c.id_cliente_canonico,c.id)'),'=','canon.id')->whereColumn('cc.cuenta','x.'.$campo)->where('canon.nombre','ilike',$texto));
                            if ($tabla==='impuestos_cobol_partidas') $f->orWhere('x.domicilio_fiscal','ilike',$texto);
                        });
                    });
                }
            });
        }
        $consulta = $q->select('k.*','v.inmueble_id')->selectSub(DB::table('impuestos_cobol_partidas as p')->selectRaw('MIN(p.cuenta_propietario_cobol)')->whereColumn('p.tipo','k.tipo')->whereColumn('p.partida','k.partida')->whereColumn('p.sucursal_cobol','k.sucursal_cobol'),'propietario')->orderBy('propietario')->orderBy('k.sucursal_cobol')->orderBy('k.tipo')->orderBy('k.partida');
        if ($buscar['pendientes'] === '3') {
            // Filtrar antes de paginar, no solamente las sugerencias de la página actual.
            $coincidentes = $consulta->get()->filter(fn($fila) => $sugeridas->has($this->llave((array)$fila)))->values();
            $pagina = max(1, (int)$r->input('page', 1));
            $filas = new \Illuminate\Pagination\LengthAwarePaginator($coincidentes->forPage($pagina, 30)->values(), $coincidentes->count(), 30, $pagina, ['path'=>$r->url(),'query'=>$r->query()]);
        } else {
            $filas = $consulta->paginate(30)->withQueryString();
        }
        $detalles = [];
        foreach ($filas as $fila) $detalles[] = $this->antecedentes(['tipo'=>$fila->tipo,'partida'=>$fila->partida,'sucursal_cobol'=>$fila->sucursal_cobol],$ctx);
        $global = $r->boolean('global') ? $panorama : null;
        $gruposGlobal = null;
        if ($global !== null) {
            $pagina = max(1,(int)$r->input('pagina_grupos',1));
            $gruposGlobal = new \Illuminate\Pagination\LengthAwarePaginator(array_slice(array_values($global['grupos']),($pagina-1)*20,20),count($global['grupos']),20,$pagina,['path'=>$r->url(),'pageName'=>'pagina_grupos','query'=>$r->query()]);
        }
        return view('vinculacion-fiscal.index',compact('filas','buscar','totales','detalles','global','gruposGlobal'));
    }

    public function guardar(Request $r)
    {
        $this->autorizar($r);
        if ($r->input('modo') === 'documental') return app(\App\Http\Controllers\UnificacionDocumentalFiscalController::class)->guardar($r);
        if ($r->boolean('masivo')) return $this->guardarMasivo($r);
        $f = $r->validate(['inmueble_id'=>'required|integer|min:1','motivo'=>'required|string|min:15|max:2000','confirmar'=>'accepted','lote'=>'nullable|array|min:1|max:30','lote.*'=>'required|string|max:200']);
        $claves = [];
        if (!empty($f['lote'])) {
            foreach ($f['lote'] as $raw) {
                $k = json_decode($raw,true);
                if (!is_array($k)) throw ValidationException::withMessages(['lote'=>'Clave inválida.']);
                $k = \Illuminate\Support\Facades\Validator::make($k,['tipo'=>'required|string|max:8','partida'=>'required|string|max:100','sucursal_cobol'=>'required|in:1,2'])->validate();
                $k['sucursal_cobol'] = (string)$k['sucursal_cobol']; $claves[json_encode($k)] = $k;
            }
        } else { $k = $this->clave($r); $k['sucursal_cobol'] = (string)$k['sucursal_cobol']; $claves[json_encode($k)] = $k; }
        ksort($claves);
        DB::transaction(function () use ($r,$claves,$f) {
            $id = (int)$f['inmueble_id'];
            foreach ($claves as $k) DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',[json_encode($k)]);
            $i = DB::table('inmuebles')->where('id',$id)->lockForUpdate()->first();
            if (!$i || $i->id_inmueble_canonico!==null) throw ValidationException::withMessages(['inmueble_id'=>'Inmueble canónico inválido.']);
            $ctx = $this->contexto();
            foreach ($claves as $k) {
                $d = $this->antecedentes($k,$ctx);
                if ($d['vinculo'] || $d['inconsistente'] || !$d['candidatos']->contains(fn($x)=>(int)$x->id===$id) || (!empty($f['lote']) && $d['sugerido']!==$id)) throw ValidationException::withMessages(['partida'=>'No se guardó el lote: revisar '.$k['partida'].' y su candidato.']);
                DB::table('impuestos_cobol_vinculos')->insert($k+[
                    'inmueble_id'=>$id,'estado'=>'CORROBORADO','metodo'=>'MANUAL',
                    'evidencia'=>json_encode(['usuario_id'=>$r->user()->id,'fecha'=>now()->toIso8601String(),'motivo'=>$f['motivo'],'maepart_ids'=>$d['mae']->pluck('id'),'impacar_ids'=>$d['dist']->pluck('id'),'novpart_ids'=>$d['nov']->pluck('id')],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
            }
        });
        return redirect()->route('archivo.unificacion.impuestos.index',['pendientes'=>'1','buscar'=>$r->input('retorno_buscar','')])->with('status',count($claves).' vínculos registrados. Sin movimientos ni boletas.');
    }
    private function guardarMasivo(Request $r)
    {
        $f = $r->validate(['motivo'=>'required|string|min:15|max:2000','confirmar'=>'accepted','seleccion'=>'required|array|min:1|max:100','seleccion.*'=>'required|string|max:250']);
        $items = [];
        foreach ($f['seleccion'] as $raw) {
            $x = json_decode($raw,true);
            if (!is_array($x)) throw ValidationException::withMessages(['seleccion'=>'Selección inválida.']);
            $x = \Illuminate\Support\Facades\Validator::make($x,['tipo'=>'required|string|max:8','partida'=>'required|string|max:100','sucursal_cobol'=>'required|in:1,2','inmueble_id'=>'required|integer|min:1'])->validate();
            $k = ['tipo'=>$x['tipo'],'partida'=>$x['partida'],'sucursal_cobol'=>(string)$x['sucursal_cobol']];
            $key = $this->llave($k);
            if (isset($items[$key]) && $items[$key]['id'] !== (int)$x['inmueble_id']) throw ValidationException::withMessages(['seleccion'=>'La misma partida tiene dos destinos.']);
            $items[$key] = ['k'=>$k,'id'=>(int)$x['inmueble_id']];
        }
        ksort($items);
        DB::transaction(function() use ($items,$f,$r) {
            foreach ($items as $item) DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',[json_encode($item['k'])]);
            $ids = collect($items)->pluck('id')->unique()->sort()->values();
            $inmuebles = DB::table('inmuebles')->whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $ctx = $this->contexto();
            foreach ($items as $item) {
                $k = $item['k']; $id = $item['id']; $i = $inmuebles->get($id);
                $d = $this->antecedentes($k,$ctx);
                if (!$i || $i->id_inmueble_canonico!==null || $d['vinculo'] || $d['inconsistente'] || $d['sugerido']!==$id) throw ValidationException::withMessages(['seleccion'=>'Lote revertido: cambió el candidato de '.$k['partida'].'.']);
                DB::table('impuestos_cobol_vinculos')->insert($k+[
                    'inmueble_id'=>$id,'estado'=>'CORROBORADO','metodo'=>'MANUAL',
                    'evidencia'=>json_encode(['usuario_id'=>$r->user()->id,'fecha'=>now()->toIso8601String(),'motivo'=>$f['motivo'],'modalidad'=>'LOTE_CONFIRMADO','maepart_ids'=>$d['mae']->pluck('id'),'impacar_ids'=>$d['dist']->pluck('id'),'novpart_ids'=>$d['nov']->pluck('id')],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
            }
        });
        return redirect()->route('archivo.unificacion.impuestos.index',['global'=>1])->with('status',count($items).' vínculos registrados. Sin movimientos ni boletas.');
    }

    /** Uso exclusivo desde Artisan. No modifica vínculos existentes. */
    public function planIncremental(): array
    {
        abort_unless(app()->runningInConsole(), 403);
        $ctx = $this->contexto();

        $plan = []; $conteo = []; $alertas = []; $coberturaFiscal = [];
        foreach ($this->base()->select('k.*')->get() as $fila) {
            $k = ['tipo'=>$fila->tipo,'partida'=>$fila->partida,'sucursal_cobol'=>(string)$fila->sucursal_cobol];
            $d = $this->antecedentes($k,$ctx);
            $coberturaFiscal[$d['estadoFiscal']] = ($coberturaFiscal[$d['estadoFiscal']]??0)+1;
            $sede = ['1'=>'SF','2'=>'ST'][$k['sucursal_cobol']] ?? null;

            $prefijos = [
                '1103' => 'SF',
                '1202' => 'SF',
                '2103' => 'ST',
                '2202' => 'ST',
            ];

            $cuentas = $d['mae']->pluck('cuenta_propietario_cobol')
                ->concat($d['dist']->pluck('cuenta_inquilino_cobol'))
                ->unique();

            $sedesCuentas = $cuentas->map(
                fn($cuenta) => $prefijos[substr(trim((string)$cuenta),0,4)] ?? null
            )->unique();

            $sedeValida = $sede !== null
                && $cuentas->isNotEmpty()
                && $sedesCuentas->count() === 1
                && $sedesCuentas->first() === $sede;
            $id = $d['sugerido'];
            $estado = $d['clasificacion'];
            if ($d['vinculo']) {
                $actual = (int)$d['vinculo']->inmueble_id;
                if ($d['inconsistente'] || ($id && $id !== $actual) || !$sedeValida || ($d['candidatos']->isNotEmpty() && !$d['candidatos']->contains(fn($i)=>(int)$i->id===$actual))) {
                    $alertas[] = $k + ['inmueble_actual'=>$actual,'sugerido'=>$id];
                }
            } elseif ($id) {
                $i = $d['candidatos']->firstWhere('id',$id);
                if (!$sedeValida || !$i || trim($k['partida'])==='' || $d['mae']->contains(fn($x)=>!preg_match('/^[0-9]{11}$/D',(string)$x->cuenta_propietario_cobol)) || $d['dist']->contains(fn($x)=>!preg_match('/^[0-9]{11}$/D',(string)$x->cuenta_inquilino_cobol))) {

                    $motivos = [];

                    if (!$sede)
                        $motivos[] = 'SUCURSAL_COBOL_INVALIDA';

                    if (!$sedeValida)
                        $motivos[] = 'PREFIJOS_COBOL_INCONSISTENTES';

                    if (!$i)
                        $motivos[] = 'INMUEBLE_NO_ENCONTRADO';

                    if (trim($k['partida']) === '')
                        $motivos[] = 'PARTIDA_VACIA';



                    if ($d['mae']->contains(fn($x)=>!preg_match('/^[0-9]{11}$/D',(string)$x->cuenta_propietario_cobol)))
                        $motivos[] = 'CUENTA_PROPIETARIO_INVALIDA';

                    if ($d['dist']->contains(fn($x)=>!preg_match('/^[0-9]{11}$/D',(string)$x->cuenta_inquilino_cobol)))
                        $motivos[] = 'CUENTA_INQUILINO_INVALIDA';

                    $estado = 'Retenido: ' . implode(' + ', $motivos);

                } else {
                    $estado = 'Automatico elegible';
                    $plan[$this->llave($k)] = $k + ['inmueble_id'=>$id,'domicilio_inmueble'=>$i->domicilio,'domicilios_fiscales'=>$d['mae']->pluck('domicilio_fiscal')->unique()->values()->all(),'propietarios'=>$d['mae']->pluck('cuenta_propietario_cobol')->unique()->values()->all(),'inquilinos'=>$d['dist']->pluck('cuenta_inquilino_cobol')->unique()->values()->all(),'motivo'=>$i->motivo,'maepart_ids'=>$d['mae']->pluck('id')->all(),'impacar_ids'=>$d['dist']->pluck('id')->all(),'novpart_ids'=>$d['nov']->pluck('id')->all()];
                }
            }
            $conteo[$estado] = ($conteo[$estado]??0)+1;
        }
        ksort($plan); ksort($conteo);
        return ['plan'=>array_values($plan),'conteo'=>$conteo,'coberturaFiscal'=>$coberturaFiscal,'alertas'=>$alertas,'huella'=>hash('sha256',json_encode(array_values($plan),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))];
    }

}
