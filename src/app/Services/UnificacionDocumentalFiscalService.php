<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Decisiones de presentación por cuenta exacta. No registra vínculos físicos. */
final class UnificacionDocumentalFiscalService
{
    public const TABLA = 'resoluciones_domicilios_fiscales';

    public static function clave(object $r): string
    {
        return implode('|', [$r->rol, $r->cuenta, trim($r->tipo), $r->partida, trim($r->sucursal_cobol)]);
    }

    public static function sede(string $rol, string $cuenta): ?string
    {
        if (!preg_match('/^[0-9]{11}$/D', $cuenta)) return null;
        return match ($rol.'|'.substr($cuenta, 0, 4)) {
            'PROPIETARIO|1202', 'INQUILINO|1103' => '1',
            'PROPIETARIO|2202', 'INQUILINO|2103' => '2',
            default => null,
        };
    }

    public function partidas(string $rol, string $cuenta): Collection
    {
        $sede = self::sede($rol, $cuenta);
        if (!$sede) return collect();
        return app(ImpuestosCobolFichaConsultaService::class)
            ->paraCuentas([(object)['rol'=>$rol, 'cuenta'=>$cuenta]], $rol)
            ->filter(fn($r) => (string)$r->sucursal_cobol === $sede)
            ->groupBy(fn($r) => self::clave($r));
    }

    public static function resumen(Collection $filas): array
    {
        $r = $filas->first();
        $originales = $filas->map(fn($x) => trim((string)(($x->domicilio_fiscal ?? null) ?: ($x->domicilio_inquilino ?? ''))))->filter()->unique()->sort()->values()->all();
        // La firma excluye identificadores de fotografías, importes y duplicados.
        // Un cambio de domicilio, cuenta asociada o referencia física exige revisión.
        $evidencia = $filas->map(fn($x) => json_encode([
            trim((string)($x->domicilio_fiscal ?? '')),
            trim((string)($x->domicilio_inquilino ?? '')),
            (string)($x->cuenta_inquilino_cobol ?? ''),
            (string)($x->cuenta_propietario_inquilino ?? ''),
            (string)($x->cuenta_propietario_fiscal ?? ''),
            (string)($x->inmueble_canonico_id ?? $x->inmueble_id ?? ''),
            (string)($x->vinculo_fiscal_global_id ?? ''),
        ], JSON_THROW_ON_ERROR))->unique()->sort()->values()->all();
        $ids = $filas->map(fn($x) => $x->inmueble_canonico_id ?? $x->inmueble_id ?? $x->vinculo_fiscal_global_id ?? null)->filter()->unique()->values()->all();
        return [
            'tipo'=>$r->tipo, 'partida'=>$r->partida, 'domicilios'=>$originales,
            'inmuebles'=>$ids, 'firma'=>hash('sha256', json_encode([self::clave($r),$evidencia], JSON_THROW_ON_ERROR)),
        ];
    }

    /** Repartos observados simultáneamente, nunca sumados entre fotografías. */
    public static function repartosCompartidos(Collection $filas): array
    {
        $salida = [];
        foreach ($filas->filter(fn($r)=>!empty($r->fotografia) && !empty($r->cuenta_inquilino_cobol))
            ->groupBy('fotografia') as $foto=>$grupo) {
            $unidades = [];
            $valido = true;
            foreach ($grupo as $r) {
                $cuenta = (string)$r->cuenta_inquilino_cobol;
                $dom = AgrupadorFiscalFichaService::domicilio((string)($r->domicilio_inquilino ?? ''));
                $p = $r->porcentaje_cobol ?? null;
                $sede = (string)$r->sucursal_cobol;
                if (!$dom || self::sede('INQUILINO',$cuenta)!==$sede || !is_numeric($p) || $p<=0 || $p>100) {
                    $valido=false; break;
                }
                $unidad = ['domicilio'=>$dom,'centesimas'=>(int)round((float)$p*100),'garantia'=>(string)($r->garantia_cobol??'')];
                if (isset($unidades[$cuenta]) && $unidades[$cuenta]!==$unidad) { $valido=false; break; }
                $unidades[$cuenta]=$unidad;
            }
            ksort($unidades);
            if ($valido && count($unidades)>=2 && count(array_unique(array_column($unidades,'domicilio')))>=2
                && array_sum(array_column($unidades,'centesimas'))===10000) $salida[(string)$foto]=$unidades;
        }
        ksort($salida);
        return $salida;
    }

    /** Las partidas seleccionadas deben compartir el mismo conjunto de unidades en una fotografía. */
    public static function repartoComun(Collection $partidas): ?array
    {
        $comunes = null;
        foreach ($partidas as $clave=>$filas) {
            $r = $filas->first();
            if (!$r || $r->rol!=='PROPIETARIO' || self::resumen($filas)['inmuebles']) return null;
            $fotos = self::repartosCompartidos($filas);
            $identidades = [];
            foreach ($fotos as $foto=>$unidades) {
                $identidades[$foto] = array_map(fn($u)=>$u['domicilio'],$unidades);
            }
            if ($comunes===null) $comunes=$identidades;
            else $comunes=array_filter($comunes,fn($u,$foto)=>isset($identidades[$foto]) && $identidades[$foto]===$u,ARRAY_FILTER_USE_BOTH);
        }
        if (!$comunes) return null;
        // Selección determinista; no atribuye vigencia contractual.
        $foto=array_key_last($comunes);
        return ['fotografia'=>$foto,'unidades'=>$comunes[$foto]];
    }

    public static function firmaCompartida(Collection $filas): string
    {
        // Incluye las distribuciones de cada fotografía como conjuntos, sin IDs
        // de fotografía. Una copia idéntica no invalida una decisión anterior.
        $observaciones=[];
        foreach ($filas->filter(fn($r)=>!empty($r->cuenta_inquilino_cobol))->groupBy('fotografia') as $g) {
            $items=$g->map(fn($r)=>json_encode([(string)$r->cuenta_inquilino_cobol,
                (string)($r->domicilio_inquilino??''),(string)($r->porcentaje_cobol??''),
                (string)($r->garantia_cobol??'')],JSON_THROW_ON_ERROR))->unique()->sort()->values()->all();
            $observaciones[]=json_encode($items,JSON_THROW_ON_ERROR);
        }
        $observaciones=array_values(array_unique($observaciones)); sort($observaciones);
        return hash('sha256',json_encode([self::resumen($filas)['firma'],$observaciones],JSON_THROW_ON_ERROR));
    }

    public static function sugerenciasCompartidas(Collection $partidas, array $ocupadas): Collection
    {
        $grupos=collect();
        foreach ($partidas as $k=>$g) {
            if (isset($ocupadas[$k]) || $g->first()->rol!=='PROPIETARIO' || self::resumen($g)['inmuebles']) continue;
            foreach (self::repartosCompartidos($g) as $foto=>$unidades) {
                $id=json_encode([$foto,array_map(fn($u)=>$u['domicilio'],$unidades)],JSON_THROW_ON_ERROR);
                $grupos->put($id,array_values(array_unique(array_merge($grupos->get($id,[]),[$k]))));
            }
        }
        return $grupos->unique(fn($ks)=>json_encode($ks))->values();
    }

    public static function sugerencias(Collection $resumenes, array $ocupadas): Collection
    {
        $grupos = collect();
        foreach ($resumenes as $clave=>$e) {
            if ($e['inmuebles'] || isset($ocupadas[$clave])) continue;
            $doms = collect($e['domicilios'])->map(fn($d)=>AgrupadorFiscalFichaService::domicilio($d))->filter()->unique()->values();
            if ($doms->count() !== 1) continue;
            $dom = $doms->first();
            $grupos->put($dom, array_merge($grupos->get($dom,[]),[$clave]));
        }
        return $grupos->filter(function($claves) use ($resumenes) {
            return count($claves)>=2 && collect($claves)
                ->flatMap(fn($k)=>$resumenes[$k]['domicilios'])->unique()->count()>1;
        })->sortKeys();
    }

    /** Las coincidencias exactas no requieren una decisión documental. */
    public static function gruposRevision(Collection $resumenes, array $ocupadas): Collection
    {
        $disponibles = $resumenes->reject(fn($e,$k)=>$e['inmuebles'] || isset($ocupadas[$k]));
        $grupos = self::sugerencias($resumenes,$ocupadas);
        $claves = $disponibles->keys()->values();
        foreach ($claves as $i=>$a) foreach ($claves as $j=>$b) {
            if ($j <= $i) continue;
            foreach ($disponibles[$a]['domicilios'] as $da) foreach ($disponibles[$b]['domicilios'] as $db) {
                if ($da === $db) continue;
                $na = AgrupadorFiscalFichaService::domicilio($da);
                $nb = AgrupadorFiscalFichaService::domicilio($db);
                if (!$na || !$nb || ($na !== $nb && levenshtein($na,$nb)/max(strlen($na),strlen($nb),1)>0.20)) continue;
                if ($na === $nb && $grupos->has($na)) continue;
                // Sólo candidatos de revisión, nunca grupos preseleccionados.
                $rotulo = 'Revisar: '.$da.' / '.$db;
                $grupos->put($rotulo,array_values(array_unique(array_merge($grupos->get($rotulo,[]),[$a,$b]))));
            }
        }
        return $grupos;
    }

    public static function coincidenciasExactas(Collection $resumenes): array
    {
        $grupos = $resumenes->filter(fn($e)=>count($e['domicilios'])===1)
            ->groupBy(fn($e)=>$e['domicilios'][0],true);
        return $grupos->filter(fn($g)=>$g->count()>1)->flatMap(fn($g)=>$g->keys())->values()->all();
    }

    public static function cuentaVisible(string $cuenta): string
    {
        return preg_match('/^[0-9]{11}$/D',$cuenta) ? substr($cuenta,0,4).'/'.substr($cuenta,4,5).'/'.substr($cuenta,9,2) : $cuenta;
    }

    private function universoFiscal(): \Illuminate\Database\Query\Builder
    {
        $p = DB::table('impuestos_cobol_partidas')->selectRaw("'PROPIETARIO' as rol, cuenta_propietario_cobol as cuenta, sucursal_cobol, domicilio_fiscal as domicilio, domicilio_fiscal as domicilio_alternativo, tipo, partida");
        $d = DB::table('impuestos_cobol_distribuciones as d')
            ->leftJoin('impuestos_cobol_partidas as p', fn($j) => $j->on('p.fotografia_id','=','d.fotografia_id')->on('p.tipo','=','d.tipo')->on('p.partida','=','d.partida')->on('p.sucursal_cobol','=','d.sucursal_cobol'))
            ->leftJoin('inmuebles_origenes as o', fn($j) => $j->on('o.clave_origen','=','d.cuenta_inquilino_cobol')->where('o.sistema_origen','COBOL')->where('o.entidad_origen','INQUILINO'))
            ->selectRaw("'INQUILINO' as rol, d.cuenta_inquilino_cobol as cuenta, d.sucursal_cobol, COALESCE(NULLIF(TRIM(p.domicilio_fiscal),''),o.direccion_finca) as domicilio, o.direccion_finca as domicilio_alternativo, d.tipo, d.partida");
        $pExtra = clone $d;
        // Same documentary fallback for owners as the account consultation.
        $pExtra->select([])->selectRaw("'PROPIETARIO' as rol, o.cuenta_propietario as cuenta, d.sucursal_cobol, o.direccion_finca as domicilio, p.domicilio_fiscal as domicilio_alternativo, d.tipo, d.partida")
            ->whereNotNull('o.cuenta_propietario')->where('d.garantia_cobol','<>','G')
            ->where(fn($w)=>$w->whereNull('p.cuenta_propietario_cobol')->orWhereColumn('p.cuenta_propietario_cobol','<>','o.cuenta_propietario'));
        return DB::query()->fromSub($p->union($d)->union($pExtra),'x');
    }

    /** Busca en todo el universo fiscal, no solamente en las propuestas. */
    public function buscarCuentas(string $texto, string $rol, ?string $sede = null): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $texto = trim($texto);
        $q = $this->universoFiscal()->whereRaw("x.cuenta ~ '^[0-9]{11}$'")
            ->whereRaw("((x.rol = 'PROPIETARIO' AND ((x.sucursal_cobol = '1' AND left(x.cuenta,4) = '1202') OR (x.sucursal_cobol = '2' AND left(x.cuenta,4) = '2202'))) OR (x.rol = 'INQUILINO' AND ((x.sucursal_cobol = '1' AND left(x.cuenta,4) = '1103') OR (x.sucursal_cobol = '2' AND left(x.cuenta,4) = '2103'))))");
        if ($rol !== 'AMBOS') $q->where('x.rol',$rol);
        if ($sede) $q->where('x.sucursal_cobol',$sede);
        // Buscar texto literal; no interpretar % o _ como comodines.
        $compacto = preg_replace('/[\/\s-]+/', '', $texto);
        $q->where(function($w) use ($texto,$compacto) {
            foreach (['x.domicilio','x.domicilio_alternativo','x.partida',"concat(x.tipo,' ',x.partida)"] as $campo) {
                $w->orWhereRaw("strpos(lower(coalesce($campo,'')),lower(?)) > 0",[$texto]);
            }
            if ($compacto !== '' && ctype_digit($compacto)) {
                $w->orWhereRaw('strpos(x.cuenta,?) > 0',[$compacto]);
            }
            $w->orWhereExists(function($c) use ($texto) {
                $c->selectRaw('1')->from('clientes_cuentas as cc')
                    ->leftJoin('clientes as cli','cli.id','=','cc.cliente_id')
                    ->whereColumn('cc.cuenta','x.cuenta')->whereColumn('cc.rol','x.rol')
                    ->where(function($n) use ($texto) {
                        $n->whereRaw("strpos(lower(coalesce(cc.datos_origen->>'nombre','')),lower(?)) > 0",[$texto])
                          ->orWhereRaw("strpos(lower(coalesce(cli.nombre,'')),lower(?)) > 0",[$texto])
                          ->orWhereRaw("strpos(lower(coalesce(cc.datos_origen->>'domicilio','')),lower(?)) > 0",[$texto]);
                    });
            });
        });
        return $q->select('x.rol','x.cuenta','x.sucursal_cobol as sede')
            ->selectRaw("min(nullif(trim(x.domicilio),'')) as domicilio, count(distinct (x.tipo,x.partida)) as coincidencias")
            ->groupBy('x.rol','x.cuenta','x.sucursal_cobol')->orderBy('x.sucursal_cobol')->orderBy('x.cuenta')->orderBy('x.rol')
            ->paginate(25)->withQueryString();
    }

    /** Propuestas amplias: una cuenta con más de una escritura. No se infiere identidad. */
    public function cuentasCandidatas(?string $sede = null): Collection
    {
        $q = $this->universoFiscal()->whereNotNull('domicilio')->whereRaw("TRIM(domicilio) <> ''");
        if ($sede) $q->where('sucursal_cobol',$sede);
        $q->whereNotExists(function($v) {
            $v->selectRaw('1')->from('impuestos_cobol_vinculos as v')
                ->whereColumn('v.tipo','x.tipo')->whereColumn('v.partida','x.partida')->whereColumn('v.sucursal_cobol','x.sucursal_cobol');
        });
        $ocupadas = [];
        foreach (DB::table(self::TABLA)->whereNull('revertido_at')->get(['evidencia']) as $d) {
            foreach (json_decode($d->evidencia,true,512,JSON_THROW_ON_ERROR) as $clave=>$e) $ocupadas[$clave]=true;
        }
        return $q->get()->filter(fn($r)=>!isset($ocupadas[self::clave($r)]))->groupBy(fn($r) => $r->rol.'|'.$r->cuenta.'|'.$r->sucursal_cobol)
            ->map(function($g) {
                $r = $g->first();
                $porDom = $g->groupBy(fn($x)=>trim($x->domicilio))->map(fn($filas)=>$filas->map(fn($x)=>self::clave($x))->unique()->values());
                $doms = $porDom->keys()->sort()->values();
                // Sugerir variantes que normalizan igual o tienen similitud textual.
                // Nunca usar esta comparación para guardar o vincular automáticamente.
                $pares = [];
                $normalizados = $doms->map(fn($x)=>AgrupadorFiscalFichaService::domicilio($x));
                foreach ($doms as $i=>$a) foreach ($doms as $j=>$b) {
                    if ($j <= $i || $porDom[$a]->merge($porDom[$b])->unique()->count()<2) continue;
                    $na = $normalizados[$i]; $nb = $normalizados[$j];
                    $longitud = max(strlen($na),strlen($nb),1);
                    if ($na === $nb || levenshtein($na,$nb) / $longitud <= 0.20) $pares[] = [$a,$b];
                    if (count($pares) >= 100) break 2;
                }
                return ['rol'=>$r->rol,'cuenta'=>$r->cuenta,'sede'=>(string)$r->sucursal_cobol,'pares'=>$pares];
            })->filter(fn($x) => self::sede($x['rol'],$x['cuenta']) === $x['sede'] && count($x['pares']) > 0)
            ->sortBy([['sede','asc'],['rol','desc'],['cuenta','asc']])->values();
    }

    public function historial(string $rol, string $cuenta): Collection
    {
        return DB::table(self::TABLA)->where('rol',$rol)->where('cuenta',$cuenta)->where('sucursal_cobol',self::sede($rol,$cuenta))->orderByDesc('id')->get();
    }

    /** Sólo las decisiones completas, vigentes y sin nuevo vínculo físico se aplican. */
    public static function evaluar(object $decision, Collection $partidas): ?array
    {
        $e = json_decode($decision->evidencia,true,512,JSON_THROW_ON_ERROR);
        if ($decision->revertido_at !== null || !is_array($e) || count($e) < ($decision->decision==='COMPARTIR'?1:2) || !in_array($decision->decision,['UNIFICAR','SEPARAR','COMPARTIR'],true)) return null;
        if (in_array($decision->decision,['UNIFICAR','COMPARTIR'],true) && trim((string)$decision->domicilio) === '') return null;
        $mapa = [];
        if ($decision->decision==='COMPARTIR') {
            $seleccion=$partidas->only(array_keys($e));
            $actual=collect($e)->every(fn($x)=>($x['criterio_compartido']??null)==='CONTRATOS_VIGENTES');
            if ($actual) {
                $seleccion=app(ActividadUnificadorFiscalService::class)->repartoActual($seleccion);
                if ($seleccion->count()!==count($e)) return null;
            }
            $reparto=self::repartoComun($seleccion);
            if (!$reparto) return null;
            if ($actual) foreach ($e as $k=>$previa) {
                if (($previa['unidades']??null)!=$reparto['unidades'] || ($previa['reparto_observado']??null)!=(self::repartosCompartidos($seleccion[$k])[$reparto['fotografia']]??null)) return null;
            }
        }
        foreach ($e as $clave=>$anterior) {
            $filas = $partidas->get($clave);
            if (!$filas || $filas->isEmpty()) return null;
            $r = $filas->first();
            if ($r->rol !== $decision->rol || (string)$r->cuenta !== $decision->cuenta || (string)$r->sucursal_cobol !== $decision->sucursal_cobol) return null;
            $actual = self::resumen($filas);
            if ($actual['inmuebles'] || !hash_equals($anterior['firma'],$actual['firma'])) return null;
            if ($decision->decision==='COMPARTIR' && (!isset($anterior['firma_compartida'],$anterior['unidades']) || !hash_equals($anterior['firma_compartida'],self::firmaCompartida($filas)))) return null;
            $mapa[$clave] = ['id'=>(int)$decision->id,'decision'=>$decision->decision,'domicilio'=>$decision->domicilio];
        }
        return $mapa;
    }

    public function paraFicha(Collection $partidas): array
    {
        if ($partidas->isEmpty() || !Schema::hasTable(self::TABLA)) return [];
        $cuentas = $partidas->map(fn($g)=>(string)$g->first()->cuenta)->unique()->values();
        $mapa = [];
        foreach (DB::table(self::TABLA)->whereIn('cuenta',$cuentas)->whereNull('revertido_at')->get() as $d) {
            $aplicar = self::evaluar($d,$partidas);
            if ($aplicar !== null) $mapa += $aplicar;
        }
        // Una decisión compartida se administra por propietario. Sólo se
        // refleja en las cuentas inquilinas expresamente documentadas.
        $inquilinos=$partidas->filter(fn($g)=>$g->first()->rol==='INQUILINO');
        $propietarios=$inquilinos->flatten(1)->flatMap(fn($r)=>[$r->cuenta_propietario_fiscal??null,$r->cuenta_propietario_inquilino??null])->filter()->unique();
        if ($propietarios->isEmpty()) return $mapa;
        $candidatos=[]; $cache=[];
        foreach (DB::table(self::TABLA)->where('decision','COMPARTIR')->where('rol','PROPIETARIO')->whereIn('cuenta',$propietarios)->whereNull('revertido_at')->get() as $d) {
            $origen=$cache[$d->cuenta]??= $this->partidas('PROPIETARIO',$d->cuenta);
            if (self::evaluar($d,$origen)===null) continue;
            foreach (json_decode($d->evidencia,true,512,JSON_THROW_ON_ERROR) as $e) foreach ($inquilinos as $clave=>$g) {
                $r=$g->first(); $unidad=$e['unidades'][$r->cuenta]??null;
                if (!$unidad || $r->tipo!==$e['tipo'] || $r->partida!==$e['partida'] || (string)$r->sucursal_cobol!==$d->sucursal_cobol || self::resumen($g)['inmuebles']) continue;
                $relacion=$g->contains(fn($x)=>(($x->cuenta_propietario_fiscal??null)===$d->cuenta || ($x->cuenta_propietario_inquilino??null)===$d->cuenta)
                    && AgrupadorFiscalFichaService::domicilio((string)($x->domicilio_inquilino??''))===$unidad);
                if ($relacion) $candidatos[$clave][$d->id]=['id'=>(int)$d->id,'decision'=>'COMPARTIR','domicilio'=>$d->domicilio,'unidad'=>$unidad,'cuenta_propietario'=>$d->cuenta];
            }
        }
        foreach ($candidatos as $clave=>$opciones) if (count($opciones)===1 && !isset($mapa[$clave])) $mapa[$clave]=reset($opciones);
        return $mapa;
    }

    private function bloquear(string $rol, string $cuenta): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',['domicilio-fiscal|'.$rol.'|'.$cuenta]);
    }

    public function guardar(array $f, int $usuario): void
    {
        DB::transaction(function() use ($f,$usuario) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',['domicilio-fiscal-decisiones']);
            $this->bloquear($f['rol'],$f['cuenta']);
            $partidas = $this->partidas($f['rol'],$f['cuenta']);
            if (count($f['seleccion']) < ($f['decision']==='COMPARTIR'?1:2) || (in_array($f['decision'],['UNIFICAR','COMPARTIR'],true) && trim((string)($f['domicilio']??''))==='')) throw ValidationException::withMessages(['seleccion'=>'Seleccione las partidas requeridas e indique el domicilio común cuando corresponda.']);
            $evidencia = [];
            foreach ($f['seleccion'] as $clave=>$firma) {
                $g = $partidas->get($clave);
                if (!$g) throw ValidationException::withMessages(['seleccion'=>'Partida fuera de la cuenta o inexistente.']);
                $e = self::resumen($g);
                if ($e['inmuebles'] || !hash_equals($e['firma'],$firma)) throw ValidationException::withMessages(['seleccion'=>'La partida cambió o tiene vínculo físico. Recargue y revise.']);
                $evidencia[$clave] = $e;
            }
            $seleccionadas=$partidas->only(array_keys($evidencia));
            if ($f['decision']==='COMPARTIR') {
                $actuales=app(ActividadUnificadorFiscalService::class)->repartoActual($seleccionadas);
                $reparto=$actuales->count()===$seleccionadas->count()?self::repartoComun($actuales):null;
                if (!$reparto) throw ValidationException::withMessages(['seleccion'=>'Seleccione partidas del propietario con las mismas unidades y reparto comprobable del 100% entre contratos vigentes en la última fotografía.']);
                foreach ($evidencia as $clave=>&$e) {
                    $e['firma_compartida']=self::firmaCompartida($seleccionadas[$clave]);
                    if (!hash_equals($e['firma_compartida'],$f['firmas_compartidas'][$clave]??'')) throw ValidationException::withMessages(['seleccion'=>'Cambió el reparto de IMPACAR. Recargue y revise.']);
                    $e['unidades']=$reparto['unidades'];
                    $e['fotografia_compartida']=$reparto['fotografia'];
                    $e['criterio_compartido']='CONTRATOS_VIGENTES';
                    $e['reparto_observado']=self::repartosCompartidos($actuales[$clave])[$reparto['fotografia']];
                }
                unset($e);
            } elseif ($f['decision']==='UNIFICAR' && ($seleccionadas->contains(fn($g)=>self::repartosCompartidos($g)!==[]) || app(ActividadUnificadorFiscalService::class)->repartoActual($seleccionadas)->isNotEmpty())) {
                throw ValidationException::withMessages(['seleccion'=>'Hay unidades distintas con reparto compartido. Revise la opción Impuestos compartidos desde el propietario.']);
            }
            foreach ($this->historial($f['rol'],$f['cuenta'])->whereNull('revertido_at') as $d) {
                if (array_intersect_key($evidencia,json_decode($d->evidencia,true,512,JSON_THROW_ON_ERROR))) throw ValidationException::withMessages(['seleccion'=>'Existe una decisión vigente para alguna partida. Reviértala primero.']);
            }
            // No solapar una decisión compartida con decisiones locales de las
            // unidades participantes ni con otra decisión compartida del servicio.
            foreach (DB::table(self::TABLA)->whereNull('revertido_at')->get() as $d) {
                foreach (json_decode($d->evidencia,true,512,JSON_THROW_ON_ERROR) as $previa) foreach ($evidencia as $nueva) {
                    if ($d->sucursal_cobol!==self::sede($f['rol'],$f['cuenta']) || $previa['tipo']!==$nueva['tipo'] || $previa['partida']!==$nueva['partida']) continue;
                    if (($f['decision']==='COMPARTIR' && ($d->decision==='COMPARTIR' || ($d->rol==='INQUILINO' && isset($nueva['unidades'][$d->cuenta]))))
                        || ($d->decision==='COMPARTIR' && ($f['rol']==='PROPIETARIO' || isset($previa['unidades'][$f['cuenta']])))) {
                        throw ValidationException::withMessages(['seleccion'=>'La partida tiene otra decisión documental relacionada. Revise o revierta esa decisión primero.']);
                    }
                }
            }
            DB::table(self::TABLA)->insert([
                'rol'=>$f['rol'],'cuenta'=>$f['cuenta'],'sucursal_cobol'=>self::sede($f['rol'],$f['cuenta']),
                'decision'=>$f['decision'],'domicilio'=>in_array($f['decision'],['UNIFICAR','COMPARTIR'],true)?trim($f['domicilio']):null,
                'evidencia'=>json_encode($evidencia,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'motivo'=>$f['motivo'],'usuario_id'=>$usuario,'created_at'=>now(),'updated_at'=>now(),
            ]);
        });
    }

    public function revertir(string $rol,string $cuenta,int $id,int $usuario,string $motivo): void
    {
        DB::transaction(function() use($rol,$cuenta,$id,$usuario,$motivo) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',['domicilio-fiscal-decisiones']);
            $this->bloquear($rol,$cuenta);
            $n = DB::table(self::TABLA)->where('id',$id)->where('rol',$rol)->where('cuenta',$cuenta)->where('sucursal_cobol',self::sede($rol,$cuenta))->whereNull('revertido_at')->update(['revertido_at'=>now(),'usuario_reversion_id'=>$usuario,'motivo_reversion'=>$motivo,'updated_at'=>now()]);
            if ($n !== 1) throw ValidationException::withMessages(['decision'=>'La decisión no está vigente o no pertenece a la cuenta.']);
        });
    }
}
