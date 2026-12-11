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

    public function paraInmueble(int $inmuebleId, array $sedes = ['1', '2']): array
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
            ->orderBy('v.tipo')->orderBy('v.partida')->orderBy('f.id')->get();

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
            ->orderBy('v.tipo')->orderBy('v.partida')->orderBy('f.id')->get();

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
            ->get();

        $sedes = array_values(array_intersect(['1','2'], array_map('strval',$sedes)));
        foreach (['vinculos','fotografias','novedades','distribuciones'] as $nombre) {
            $$nombre = $$nombre->filter(fn($r)=>in_array((string)$r->sucursal_cobol,$sedes,true))->values();
        }
        // Las partidas documentales no amplían la autorización de boletas/PDF
        // ni se convierten en vínculos físicos. Solo se presentan en lectura.
        foreach ($vinculos as $v) {
            $v->asociacion = 'FISICA';
        }
        $cuentas = $this->cuentasDocumentalesInmueble($inmuebleId, $sedes);
        $filas = $this->paraCuentas($cuentas)->filter(static function ($r) use ($sedes) {
            // MAEPART del propietario inequívoco o IMPACAR del inquilino exacto.
            // No expandir a otros inquilinos por compartir dueño o partida.
            return in_array($r->via_consulta, ['MAEPART', 'IMPACAR'], true)
                && in_array((string)$r->sucursal_cobol, $sedes, true)
                && self::cuentaEnSede((string)$r->cuenta, $r->rol, (string)$r->sucursal_cobol);
        });

        $datos = self::incorporarDocumentales(compact('vinculos','fotografias','novedades','distribuciones'), $filas);
        // Archivo nominal aislado: no se mezcla con NOVPART conciliable.
        $datos['nominales'] = app(AntecedentesNominalesFiscalService::class)->paraPartidas($datos['vinculos']);
        $datos['dailoc'] = app(AntecedentesDailocFiscalService::class)->paraPartidas($datos['vinculos']);
        return $datos;
    }

    private static function cuentaEnSede(string $cuenta, string $rol, string $sede): bool
    {
        $prefijo = match ($rol.'|'.$sede) {
            'PROPIETARIO|1' => '1202', 'PROPIETARIO|2' => '2202',
            'INQUILINO|1' => '1103', 'INQUILINO|2' => '2103', default => null,
        };
        return $prefijo !== null && preg_match('/^[0-9]{11}$/D', $cuenta) === 1
            && str_starts_with($cuenta, $prefijo)
            && !in_array($cuenta, ['12020010006', '22020010004'], true);
    }

    /** Una cuenta histórica que apunta a varios inmuebles no identifica uno. */
    private function cuentasDocumentalesInmueble(int $inmuebleId, array $sedes): Collection
    {
        $i = DB::table('inmuebles')->where('id', $inmuebleId)->first(['id','id_inmueble_canonico']);
        if (!$i) return collect();
        $canon = (int)($i->id_inmueble_canonico ?? $i->id);
        $ids = DB::table('inmuebles')->where('id', $canon)
            ->orWhere('id_inmueble_canonico', $canon)->pluck('id');

        // Todas las relaciones, incluidas las históricas: la unicidad no se
        // decide mirando solo el inmueble seleccionado ni la fecha de hoy.
        $contratos = DB::table('contratos_inmuebles as ci')
            ->join('contratos as c', 'c.id', '=', 'ci.contrato_id')
            ->join('inmuebles as i', 'i.id', '=', 'ci.inmueble_id');
        $origenes = DB::table('inmuebles_origenes as o')
            ->join('inmuebles as i', 'i.id', '=', 'o.inmueble_id')
            ->where('o.sistema_origen','COBOL')->where('o.entidad_origen','INQUILINO');
        $propietarios = DB::table('inmuebles_propietarios as ip')
            ->join('clientes_cuentas as cc','cc.id','=','ip.cliente_cuenta_id')
            ->join('inmuebles as i','i.id','=','ip.inmueble_id')->where('cc.rol','PROPIETARIO');
        $fuentes = [
            'INQUILINO' => [[$contratos,'c.cuenta_inquilino'],[$origenes,'o.clave_origen']],
            'PROPIETARIO' => [[$propietarios,'cc.cuenta'],[$contratos,'c.cuenta_propietario'],[$origenes,'o.cuenta_propietario']],
        ];
        $cuentas = collect();
        foreach ($fuentes as $rol => $consultas) {
            $candidatas = collect();
            foreach ($consultas as [$q,$campo]) {
                $candidatas = $candidatas->merge((clone $q)->whereIn('i.id',$ids)->pluck($campo));
            }
            $candidatas = $candidatas->filter(fn($c) => self::cuentaEnSede((string)$c,$rol,substr((string)$c,0,1))
                && in_array(substr((string)$c,0,1),$sedes,true))->unique()->values();
            if ($candidatas->isEmpty()) continue;
            $relaciones = collect();
            foreach ($consultas as [$q,$campo]) {
                $relaciones = $relaciones->concat((clone $q)->whereIn($campo,$candidatas)
                    ->selectRaw($campo.' as cuenta, COALESCE(i.id_inmueble_canonico,i.id) as canonico')->distinct()->get());
            }
            foreach (self::cuentasInequivocas($relaciones, $canon) as $cuenta) {
                $cuentas->push((object)['cuenta'=>$cuenta,'rol'=>$rol]);
            }
        }
        return $cuentas;
    }

    public static function cuentasInequivocas(Collection $relaciones, int $canon): Collection
    {
        return $relaciones->groupBy('cuenta')->filter(static function ($rs) use ($canon) {
            return $rs->pluck('canonico')->map(fn($id)=>(int)$id)->unique()->values()->all() === [$canon];
        })->keys()->map(fn($c)=>(string)$c)->values();
    }

    /** Mezcla solo evidencia de la cuenta exacta; conserva intactos los vínculos previos. */
    public static function incorporarDocumentales(array $datos, Collection $filas): array
    {
        $clave = static fn($r) => json_encode([(string)$r->tipo,(string)$r->partida,(string)$r->sucursal_cobol]);
        $fisicas = $datos['vinculos']->keyBy($clave);
        foreach ($filas->groupBy($clave) as $k => $rs) {
            if ($fisicas->has($k)) continue;
            $r = $rs->first();
            $datos['vinculos']->push((object)[
                'tipo'=>$r->tipo, 'partida'=>$r->partida, 'sucursal_cobol'=>$r->sucursal_cobol,
                'asociacion'=>'DOCUMENTAL',
            ]);
            // Las filas MAEPART/IMPACAR ya vienen de la consulta común y
            // NOVPART se cruza con la misma foto; no extrapolar a otras cuentas.
            foreach ($rs->filter(fn($x)=>$x->maestro_id !== null)->unique('maestro_id') as $x) {
                $datos['fotografias']->push((object)[
                    'tipo'=>$x->tipo,'partida'=>$x->partida,'sucursal_cobol'=>$x->sucursal_cobol,
                    'fotografia'=>$x->fotografia,'cuenta_propietario_cobol'=>$x->cuenta_propietario_fiscal,
                    'domicilio_fiscal'=>$x->domicilio_fiscal,'baja'=>$x->baja,
                ]);
            }
            foreach ($rs->filter(fn($x)=>$x->distribucion_id !== null)->unique('distribucion_id') as $x) {
                $datos['distribuciones']->push((object)[
                    'tipo'=>$x->tipo,'partida'=>$x->partida,'sucursal_cobol'=>$x->sucursal_cobol,
                    'fotografia'=>$x->fotografia,'cuenta_inquilino_cobol'=>$x->cuenta_inquilino_cobol,
                    'porcentaje_cobol'=>$x->porcentaje_cobol,'garantia_cobol'=>$x->garantia_cobol,
                ]);
            }
            foreach ($rs->filter(fn($x)=>$x->novedad_id !== null)->unique('novedad_id') as $x) {
                $datos['novedades']->push((object)[
                    'tipo'=>$x->tipo,'partida'=>$x->partida,'sucursal_cobol'=>$x->sucursal_cobol,
                    'fotografia'=>$x->fotografia,'importe'=>$x->importe,'cuota'=>$x->cuota,
                    'fecha_vencimiento_cobol'=>$x->fecha_vencimiento_cobol,
                    'fecha_desde_cobol'=>$x->fecha_desde_cobol,'fecha_hasta_cobol'=>$x->fecha_hasta_cobol,
                ]);
            }
        }
        return $datos;
    }

    /** Mostrar solo evidencias que correspondan a cuentas COBOL de esta ficha. */
    public function paraCuentas(iterable $cuentas, string $filtroRol = 'TODOS', ?array $prefijosVisibles = null): Collection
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
                ->leftJoin('impuestos_cobol_vinculos as v', function ($j): void {
                    $j->on('v.tipo','=','p.tipo')->on('v.partida','=','p.partida')
                        ->on('v.sucursal_cobol','=','p.sucursal_cobol');
                })
                ->join('impuestos_cobol_fotografias as f','f.id','=','p.fotografia_id')
                ->leftJoin('inmuebles as i','i.id','=','v.inmueble_id')
                ->leftJoin('inmuebles as ic','ic.id','=','i.id_inmueble_canonico')
                ->leftJoin('impuestos_cobol_novedades as n', function ($j): void {
                    $j->on('n.fotografia_id','=','p.fotografia_id')
                        ->on('n.tipo','=','p.tipo')
                        ->on('n.partida','=','p.partida')
                        ->on('n.sucursal_cobol','=','p.sucursal_cobol');
                })
                ->whereIn('p.cuenta_propietario_cobol',array_keys($prop))
                ->select('v.inmueble_id','i.domicilio','p.domicilio_fiscal','p.tipo','p.partida',
                    'p.sucursal_cobol','p.cuenta_propietario_cobol as cuenta',
                    'p.cuenta_propietario_cobol as cuenta_propietario_fiscal','v.inmueble_id as vinculo_fiscal_global_id',
                    'f.codigo as fotografia','p.baja')
                ->selectRaw('COALESCE(ic.id, i.id) as inmueble_canonico_id, COALESCE(ic.domicilio, i.domicilio) as domicilio_canonico')
                ->selectRaw("'PROPIETARIO' as rol")
                ->selectRaw('NULL as porcentaje_cobol')
                ->selectRaw('NULL as garantia_cobol')
                ->selectRaw('NULL as distribucion_id')
                ->selectRaw("'MAEPART' as via_consulta, NULL as cuenta_inquilino_cobol, NULL as nombre_inquilino,
                    NULL as domicilio_inquilino, NULL as estado_inquilino, NULL as fecha_juicio_inquilino,
                    NULL as cuenta_propietario_inquilino, NULL as maestro_otra_cuenta_id")
                ->addSelect('p.id as maestro_id',
                    'n.id as novedad_id',
                    'n.importe','n.cuota',
                    'n.fecha_vencimiento_cobol',
                    'n.fecha_desde_cobol',
                    'n.fecha_hasta_cobol')
                ->orderBy('i.domicilio')->orderBy('p.tipo')->get();
            $rows = $rows->concat($filas);
        }
        if ($prop !== [] && strtoupper($filtroRol) !== 'INQUILINO') {
            // CONIMP / GRABAR-ACARGOS: misma fotografía y clave fiscal.
            // No inferir inquilinos a partir del domicilio.
            $rows = $rows->concat($this->distribucionesFicha('MAEPART_IMPACAR', array_keys($prop), $prefijosVisibles));

            // CONIMP / CONTI-GRAB: inquilinos del propietario por cuenta
            // COBOL exacta, incluso bajas e impuestos ausentes en MAEPART.
            $rows = $rows->concat($this->distribucionesFicha('INQUILINO_IMPACAR', array_keys($prop), $prefijosVisibles));
        }
        if ($inq !== [] && strtoupper($filtroRol) !== 'PROPIETARIO') {
            $rows = $rows->concat($this->distribucionesFicha('IMPACAR', array_keys($inq)));
        }
        return $rows->unique(static fn(object $r): string => implode('|', [
            $r->rol,$r->inmueble_id,$r->tipo,$r->partida,$r->sucursal_cobol,
            $r->cuenta,$r->fotografia,$r->maestro_id,$r->distribucion_id,$r->novedad_id,
        ]))->values();
    }

    /**
     * Lecturas equivalentes a GIMB690. El origen INQUILINO es el maestro
     * importado disponible, no una reconstrucción de su vigencia en cada foto.
     * Nunca crea vínculos físicos ni atribuye un porcentaje al propietario.
     */
    private function distribucionesFicha(string $via, array $cuentas, ?array $prefijosVisibles = null): Collection
    {
        $q = DB::table('impuestos_cobol_distribuciones as d')
            ->leftJoin('impuestos_cobol_vinculos as v', function ($j): void {
                $j->on('v.tipo','=','d.tipo')->on('v.partida','=','d.partida')
                    ->on('v.sucursal_cobol','=','d.sucursal_cobol');
            })
            ->join('impuestos_cobol_fotografias as f','f.id','=','d.fotografia_id')
            ->leftJoin('inmuebles as i','i.id','=','v.inmueble_id')
            ->leftJoin('inmuebles as ic','ic.id','=','i.id_inmueble_canonico')
            ->leftJoin('impuestos_cobol_partidas as p', function ($j): void {
                $j->on('p.fotografia_id','=','d.fotografia_id')
                    ->on('p.tipo','=','d.tipo')->on('p.partida','=','d.partida')
                    ->on('p.sucursal_cobol','=','d.sucursal_cobol');
            })
            ->leftJoin('impuestos_cobol_novedades as n', function ($j): void {
                $j->on('n.fotografia_id','=','d.fotografia_id')
                    ->on('n.tipo','=','d.tipo')->on('n.partida','=','d.partida')
                    ->on('n.sucursal_cobol','=','d.sucursal_cobol');
            })
            // Las claves originales son únicas por sistema, entidad y cuenta.
            ->leftJoin('inmuebles_origenes as o', function ($j): void {
                $j->on('o.clave_origen','=','d.cuenta_inquilino_cobol')
                    ->where('o.sistema_origen','COBOL')->where('o.entidad_origen','INQUILINO');
            })
            ->leftJoin('clientes_origenes as co', function ($j): void {
                $j->on('co.clave_origen','=','d.cuenta_inquilino_cobol')
                    ->where('co.sistema_origen','COBOL')->where('co.entidad_origen','INQUILINO');
            })
            ->leftJoin('contratos as ct', function ($j): void {
                $j->on('ct.codigo_origen','=','d.cuenta_inquilino_cobol')
                    ->on('ct.cuenta_inquilino','=','d.cuenta_inquilino_cobol');
            })
            ->leftJoin('inmuebles as oi','oi.id','=','o.inmueble_id')
            ->select('d.tipo','d.partida','d.sucursal_cobol','f.codigo as fotografia',
                'd.cuenta_inquilino_cobol','d.porcentaje_cobol','d.garantia_cobol',
                'd.id as distribucion_id','n.id as novedad_id','n.importe','n.cuota',
                'n.fecha_vencimiento_cobol','n.fecha_desde_cobol','n.fecha_hasta_cobol',
                'o.direccion_finca as domicilio_inquilino','o.estado_origen as estado_inquilino',
                'ct.fecha_juicio as fecha_juicio_inquilino','o.cuenta_propietario as cuenta_propietario_inquilino',
                'p.cuenta_propietario_cobol as cuenta_propietario_fiscal','v.inmueble_id as vinculo_fiscal_global_id')
            ->selectRaw("NULLIF(TRIM(co.datos_origen->>'nombre'), '') as nombre_inquilino")
            ->selectRaw('? as via_consulta', [$via]);

        // Las cuentas adicionales de inquilinos deben respetar el filtro de
        // sucursal de la ficha, igual que el resto de sus relaciones.
        if ($prefijosVisibles !== null) {
            $q->whereIn(DB::raw('LEFT(d.cuenta_inquilino_cobol,4)'),
                array_values(array_intersect(['1103','2103'], $prefijosVisibles)));
        }

        if ($via === 'INQUILINO_IMPACAR') {
            $q->whereIn('o.cuenta_propietario', $cuentas)
                ->whereRaw("COALESCE(d.garantia_cobol, '') <> 'G'")
                // Si la misma relación ya salió por MAEPART para este dueño,
                // no duplicarla. Mantenerla para otro dueño si CONIMP lo indica.
                ->where(function ($w): void {
                    $w->whereNull('p.cuenta_propietario_cobol')
                        ->orWhereColumn('p.cuenta_propietario_cobol','<>','o.cuenta_propietario');
                })
                ->addSelect('o.cuenta_propietario as cuenta')
                ->selectRaw("'PROPIETARIO' as rol, NULL as maestro_id, NULL as baja, NULL as domicilio_fiscal")
                ->selectRaw('p.id as maestro_otra_cuenta_id');
        } else {
            $propietario = $via === 'MAEPART_IMPACAR';
            $campo = $propietario ? 'p.cuenta_propietario_cobol' : 'd.cuenta_inquilino_cobol';
            $q->whereIn($campo, $cuentas)->addSelect($campo.' as cuenta', 'p.id as maestro_id',
                'p.baja','p.domicilio_fiscal')
                ->selectRaw('? as rol, NULL as maestro_otra_cuenta_id', [$propietario ? 'PROPIETARIO' : 'INQUILINO']);
        }

        // Una clave fiscal no demuestra identidad física. En la vía documental
        // mostrar el vínculo ya registrado solo si coincide con el origen exacto.
        // Nunca sustituir el vínculo fiscal por el ID del inmueble del inquilino.
        if ($via === 'INQUILINO_IMPACAR') {
            $compatible = 'COALESCE(ic.id,i.id) = COALESCE(oi.id_inmueble_canonico,oi.id)';
            $q->selectRaw("CASE WHEN $compatible THEN v.inmueble_id END as inmueble_id,
                CASE WHEN $compatible THEN i.domicilio END as domicilio,
                CASE WHEN $compatible THEN COALESCE(ic.id,i.id) END as inmueble_canonico_id,
                CASE WHEN $compatible THEN COALESCE(ic.domicilio,i.domicilio) END as domicilio_canonico");
        } else {
            $q->addSelect('v.inmueble_id','i.domicilio')
                ->selectRaw('COALESCE(ic.id,i.id) as inmueble_canonico_id, COALESCE(ic.domicilio,i.domicilio) as domicilio_canonico');
        }

        return $q->orderBy('d.tipo')->orderBy('d.partida')->orderBy('d.id')->get();
    }

    /** Contexto documental del inmueble, no imputación al cliente. */
    public function serviciosParaCuentas(iterable $cuentas, Collection $registros, string $rol = 'TODOS'): array
    {
        $prop = []; $inq = [];
        foreach ($cuentas as $c) {
            if ($rol !== 'INQUILINO' && $c->rol === 'PROPIETARIO') $prop[] = $c->id;
            if ($rol !== 'PROPIETARIO' && $c->rol === 'INQUILINO') $inq[] = $c->cuenta;
        }
        $ids = DB::table('inmuebles_propietarios')->whereIn('cliente_cuenta_id', $prop)->pluck('inmueble_id');
        $ids = $ids->merge(DB::table('contratos_inmuebles as ci')
            ->join('contratos as c', 'c.id', '=', 'ci.contrato_id')
            ->whereIn('c.cuenta_inquilino', $inq)->pluck('ci.inmueble_id'))
            ->merge($registros->pluck('inmueble_id'))->filter()->unique();
        $canonicos = DB::table('inmuebles')->whereIn('id', $ids)
            ->selectRaw('COALESCE(id_inmueble_canonico,id) as canonico')->pluck('canonico');
        $ids = $ids->merge($canonicos)->unique();
        $clave = static fn($r) => json_encode([trim((string)$r->tipo), $r->partida, trim((string)$r->sucursal_cobol)]);
        $porClave = $registros->groupBy($clave);
        // Fiscal identity follows the exact COBOL accounts already authorized in this ficha.
        // Additional services from the physical property remain separately identified as context.
        $servicios = DB::table('inmuebles_servicios as s')
            ->leftJoin('prestadores_servicios as p', 'p.id', '=', 's.prestador_id')
            ->leftJoin('inmuebles as i', 'i.id', '=', 's.inmueble_id')
            ->where(function ($q) use ($ids, $porClave) {
                $q->where(fn($w) => $w->whereNull('s.tipo_cobol')->whereIn('s.inmueble_id', $ids));
                foreach ($porClave as $filas) {
                    $r = $filas->first();
                    $q->orWhere(fn($w) => $w->where('s.tipo_cobol', $r->tipo)
                        ->where('s.partida_cobol', $r->partida)->where('s.sucursal_cobol', $r->sucursal_cobol));
                }
            })
            ->select('s.*', 'i.domicilio', 's.tipo_cobol as tipo', 's.partida_cobol as partida')
            ->selectRaw("COALESCE(p.nombre, 'Prestador sin homologar') as prestador")
            ->orderBy('s.id')->get();
        foreach ($servicios as $s) {
            $filas = $porClave->get($clave($s), collect());
            $s->coincide_partida = $filas->isNotEmpty();
            if ($s->inmueble_id === null) {
                $domicilios = $filas->map(fn($r) => $r->domicilio_fiscal ?: ($r->domicilio_inquilino ?? null))->filter()->unique();
                $s->domicilio = $domicilios->count() === 1 ? $domicilios->first() : 'Sin domicilio fiscal único';
            }
        }
        $boletas = DB::table('servicios_boletas')->whereIn('inmueble_servicio_id', $servicios->pluck('id'))
            ->orderByDesc('periodo')->orderByDesc('id')->get()->groupBy('inmueble_servicio_id');
        return compact('servicios','boletas');
    }

}
