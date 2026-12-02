<?php

namespace App\Http\Controllers;

use App\Models\Usuario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Inventario documental. No genera obligaciones, pagos ni movimientos. */
final class InventarioFiscalController extends Controller
{
    private const FUENTES = [
        'maepart' => 'impuestos_cobol_partidas',
        'impacar' => 'impuestos_cobol_distribuciones',
        'novpart' => 'impuestos_cobol_novedades',
    ];

    public function index(Request $request): View
    {
        $usuario = $request->user();
        // Primera publicación: inventario transversal únicamente para administración global.
        abort_unless($usuario instanceof Usuario && $usuario->activo
            && $usuario->perfil?->puedeVerModulo('ARCHIVO_INMUEBLES')
            && $usuario->perfil?->puedeVerModulo('ARCHIVO_CLIENTES')
            && Gate::allows('administrar-unificaciones')
            && count(array_intersect(['SF','ST'], array_map('strtoupper', $usuario->codigosSucursales()))) === 2, 403);
        $f = $request->validate([
            'buscar' => 'nullable|string|max:120', 'sede' => 'nullable|in:1,2',
            'tipo' => 'nullable|string|max:8', 'garantia' => 'nullable|in:G,N',
            'vinculo' => 'nullable|in:SI,NO', 'fuente' => 'nullable|in:maepart,impacar,novpart',
            'detalle' => 'nullable|in:1', 'partida' => 'nullable|string|max:100',
            'vista' => 'nullable|in:cobol,servicios,agenda',
            'estado_agenda' => 'nullable|in:PROXIMOS,VENCIDOS,PAGADOS,ANTERIORES_SIN_VERIFICAR,SIN_FECHA,PAGO_PARCIAL,NO_VERIFICADO',
            'servicio' => 'nullable|integer|min:1',
            'locadores' => 'nullable|in:SI,NO',
        ]);
        $clave = ['tipo','partida','sucursal_cobol'];
        $base = null;
        foreach (self::FUENTES as $tabla) {
            $q = DB::table($tabla)->select($clave);
            $base = $base === null ? $q : $base->union($q);
        }
        $inventario = DB::query()->fromSub($base, 'k')->leftJoin('impuestos_cobol_vinculos as v', function ($j) {
            $j->on('v.tipo','=','k.tipo')->on('v.partida','=','k.partida')->on('v.sucursal_cobol','=','k.sucursal_cobol');
        });
        $resumen = ['claves' => (clone $inventario)->count(), 'vinculadas' => (clone $inventario)->whereNotNull('v.id')->count()];
        foreach (self::FUENTES as $nombre => $tabla) $resumen[$nombre] = DB::table($tabla)->count();
        $resumen += \App\Services\CoberturaFiscalCobolService::resumen($resumen['claves']);
        $resumen['sin_vinculo'] = $resumen['claves'] - $resumen['vinculadas'];
        $resumen['servicios'] = DB::table('inmuebles_servicios')->count();
        $resumen['servicios_fiscales'] = DB::table('inmuebles_servicios')->whereNotNull('tipo_cobol')->count();
        $resumen['boletas'] = DB::table('servicios_boletas')->count();
        $tipos = DB::query()->fromSub(clone $base,'t')->distinct()->orderBy('tipo')->pluck('tipo');
        if (empty($f['vista'])) $f['vista'] = (!empty($f['detalle']) || !empty($f['fuente']) || !empty($f['garantia']) || !empty($f['vinculo']) || !empty($f['locadores'])) ? 'cobol' : 'agenda';
        if ($f['vista'] === 'agenda') {
            $servicioAgenda = app(\App\Services\AgendaFiscalService::class);
            $hoy = now()->toDateString();
            $q = $servicioAgenda->consulta();
            if (!empty($f['sede'])) $q->where('a.sucursal_cobol',$f['sede']);
            if (!empty($f['tipo'])) $q->where('a.tipo_cobol',$f['tipo']);
            if (!empty($f['buscar'])) {
                $texto = trim($f['buscar']); $patron = '%'.$texto.'%';
                $cuenta = preg_replace('/\D/','',$texto);
                $q->where(function ($w) use ($patron,$cuenta) {
                    $w->where('a.identificador_externo','ilike',$patron)->orWhere('a.nombre','ilike',$patron)->orWhere('a.domicilio','ilike',$patron);
                    foreach (['impuestos_cobol_partidas'=>'cuenta_propietario_cobol','impuestos_cobol_distribuciones'=>'cuenta_inquilino_cobol'] as $tabla=>$campo) {
                        $w->orWhereExists(function($x) use ($tabla,$campo,$patron,$cuenta) {
                            $x->selectRaw('1')->from($tabla.' as fp')->whereColumn('fp.tipo','a.tipo_cobol')->whereColumn('fp.partida','a.partida_cobol')->whereColumn('fp.sucursal_cobol','a.sucursal_cobol')
                                ->where(function($y) use ($tabla,$campo,$patron,$cuenta) {
                                    $y->where('fp.'.$campo,'ilike',strlen($cuenta)===11 ? $cuenta : $patron);
                                    if ($tabla==='impuestos_cobol_partidas') $y->orWhere('fp.domicilio_fiscal','ilike',$patron);
                                });
                        });
                    }
                });
            }
            match ($f['estado_agenda'] ?? '') {
                'PROXIMOS' => $q->where('estado','<>','PAGADO')->where('vencimiento','>=',$hoy),
                'VENCIDOS' => $q->whereIn('estado',['PENDIENTE','PAGO_PARCIAL'])->where('vencimiento','<',$hoy),
                'PAGADOS' => $q->where('estado','PAGADO'),
                'ANTERIORES_SIN_VERIFICAR' => $q->whereNotIn('estado',['PAGADO','PENDIENTE','PAGO_PARCIAL'])->where('vencimiento','<',$hoy),
                'SIN_FECHA' => $q->where('estado','<>','PAGADO')->whereNull('vencimiento'),
                'PAGO_PARCIAL' => $q->where('estado','PAGO_PARCIAL'),
                'NO_VERIFICADO' => $q->where('estado','NO_VERIFICADO'),
                default => null,
            };
            $agenda = $servicioAgenda->ordenar($q,$hoy)->paginate(50)->withQueryString();
            return view('inventario-fiscal.agenda',compact('f','resumen','tipos','agenda','hoy'));
        }

        $correlacion = static function ($q, string $alias) {
            foreach (['tipo','partida','sucursal_cobol'] as $campo) $q->whereColumn("$alias.$campo", "k.$campo");
        };
        $buscar = trim($f['buscar'] ?? '');
        $patron = '%'.$buscar.'%';
        $cuenta = preg_replace('/\D/', '', $buscar);
        $cuenta = strlen($cuenta) === 11 ? $cuenta : $buscar;
        $clientes = static fn() => DB::table('clientes_cuentas as cc')->join('clientes as o','o.id','=','cc.cliente_id')
            ->join('clientes as c', 'c.id','=',DB::raw('COALESCE(o.id_cliente_canonico,o.id)'));
        $filas = null; $datos = []; $personas = collect(); $servicios = null; $boletas = collect(); $serviciosDetalle = collect();
        if (($f['vista'] ?? '') === 'servicios') {
            $q = DB::table('inmuebles_servicios as s')->leftJoin('prestadores_servicios as p','p.id','=','s.prestador_id')
                ->leftJoin('inmuebles as i','i.id','=','s.inmueble_id')
                ->leftJoin('catalogo_impuestos as cat','cat.codigo_cobol','=','s.tipo_cobol')
                ->select('s.*','i.domicilio','s.tipo_cobol as tipo')->selectRaw("COALESCE(p.nombre, 'Prestador sin homologar') as prestador")
                ->selectSub(DB::table('servicios_boletas as b')->selectRaw('count(*)')->whereColumn('b.inmueble_servicio_id','s.id'),'cantidad_boletas')
                ->selectSub(DB::table('impuestos_cobol_partidas as fp')->selectRaw("string_agg(DISTINCT NULLIF(fp.domicilio_fiscal,''), ' / ' ORDER BY NULLIF(fp.domicilio_fiscal,''))")
                    ->whereColumn('fp.tipo','s.tipo_cobol')->whereColumn('fp.partida','s.partida_cobol')->whereColumn('fp.sucursal_cobol','s.sucursal_cobol'),'domicilios_fiscales');
            if (!empty($f['sede'])) $q->where('s.sucursal_cobol',$f['sede']);
            if (!empty($f['tipo'])) $q->where('s.tipo_cobol',$f['tipo']);
            if ($buscar !== '') $q->where(function ($w) use ($patron,$cuenta) {
                $w->where('s.identificador_externo','ilike',$patron)->orWhere('p.nombre','ilike',$patron)
                    ->orWhere('cat.nombre','ilike',$patron)->orWhere('i.domicilio','ilike',$patron);
                foreach (['impuestos_cobol_partidas'=>'cuenta_propietario_cobol','impuestos_cobol_distribuciones'=>'cuenta_inquilino_cobol'] as $tabla=>$campo) {
                    $w->orWhereExists(function ($x) use ($tabla,$campo,$cuenta,$patron) {
                        $x->selectRaw('1')->from($tabla.' as fp')->whereColumn('fp.tipo','s.tipo_cobol')
                            ->whereColumn('fp.partida','s.partida_cobol')->whereColumn('fp.sucursal_cobol','s.sucursal_cobol')
                            ->where(function ($y) use ($tabla,$campo,$cuenta,$patron) {
                                $y->where('fp.'.$campo,'ilike','%'.$cuenta.'%');
                                if ($tabla === 'impuestos_cobol_partidas') $y->orWhere('fp.domicilio_fiscal','ilike',$patron);
                            });
                    });
                }
            });
            if (!empty($f['servicio'])) $q->where('s.id',$f['servicio']);
            $servicios = $q->orderByRaw('COALESCE(cat.nombre,p.nombre,s.tipo_cobol)')->orderBy('s.identificador_externo')->orderBy('s.sucursal_cobol')->orderBy('s.id')->paginate(25)->withQueryString();
            $boletas = DB::table('servicios_boletas')->whereIn('inmueble_servicio_id',$servicios->getCollection()->pluck('id'))->orderBy('id')->get()->groupBy('inmueble_servicio_id');
        } else {
            if (!empty($f['sede'])) $inventario->where('k.sucursal_cobol',$f['sede']);
            if (!empty($f['tipo'])) $inventario->where('k.tipo',$f['tipo']);
            if (!empty($f['vinculo'])) $f['vinculo']==='SI' ? $inventario->whereNotNull('v.id') : $inventario->whereNull('v.id');
            if (!empty($f['fuente'])) $inventario->whereExists(function ($q) use ($f,$correlacion) { $q->selectRaw('1')->from(self::FUENTES[$f['fuente']].' as x'); $correlacion($q,'x'); });
            if (!empty($f['garantia'])) $inventario->whereExists(function ($q) use ($f,$correlacion) { $q->selectRaw('1')->from(self::FUENTES['impacar'].' as x')->where('x.garantia_cobol',$f['garantia']); $correlacion($q,'x'); });
            if (!empty($f['locadores'])) {
                $condicion = function ($q) use ($correlacion) {
                    $q->selectRaw('1')->from(self::FUENTES['maepart'].' as x')
                        ->whereIn('x.cuenta_propietario_cobol', ['12020010006','22020010004']);
                    $correlacion($q,'x');
                };
                if ($f['locadores'] === 'SI') $inventario->whereExists($condicion);
                else $inventario->whereNotExists($condicion);
            }
            if ($buscar !== '') $inventario->where(function ($w) use ($patron,$cuenta,$correlacion,$clientes) {
                $w->where('k.partida','ilike',$patron);
                foreach (['maepart'=>'cuenta_propietario_cobol','impacar'=>'cuenta_inquilino_cobol'] as $fuente=>$campo) {
                    $w->orWhereExists(function ($q) use ($fuente,$campo,$patron,$cuenta,$correlacion,$clientes) {
                        $q->selectRaw('1')->from(self::FUENTES[$fuente].' as x'); $correlacion($q,'x');
                        $q->where(function ($a) use ($fuente,$campo,$patron,$cuenta,$clientes) {
                            $a->where("x.$campo",'ilike','%'.$cuenta.'%');
                            if ($fuente==='maepart') $a->orWhere('x.domicilio_fiscal','ilike',$patron);
                            $a->orWhereExists($clientes()->selectRaw('1')->whereColumn('cc.cuenta',"x.$campo")
                                ->where('cc.rol',$fuente==='maepart'?'PROPIETARIO':'INQUILINO')->where('c.nombre','ilike',$patron));
                        });
                    });
                }
            });
            if (!empty($f['detalle'])) {
                abort_unless(isset($f['tipo'],$f['partida'],$f['sede']),404);
                $inventario->where('k.partida',$f['partida']);
            }
            $filas = $inventario->leftJoin('catalogo_impuestos as cat','cat.codigo_cobol','=','k.tipo')->select('k.*','v.id as vinculo_id','v.inmueble_id','v.metodo','v.estado as estado_vinculo')
                ->selectSub(DB::table(self::FUENTES['maepart'].' as p')->selectRaw('MIN(p.cuenta_propietario_cobol)')->whereColumn('p.tipo','k.tipo')->whereColumn('p.partida','k.partida')->whereColumn('p.sucursal_cobol','k.sucursal_cobol'),'cuenta_orden')
                ->selectSub(DB::table(self::FUENTES['maepart'].' as p')->selectRaw('MIN(p.domicilio_fiscal)')->whereColumn('p.tipo','k.tipo')->whereColumn('p.partida','k.partida')->whereColumn('p.sucursal_cobol','k.sucursal_cobol'),'domicilio_orden')
                ->orderBy('cuenta_orden')->orderBy('domicilio_orden')->orderBy('k.sucursal_cobol')->orderByRaw('COALESCE(cat.nombre,k.tipo)')->orderBy('k.partida')->paginate(25)->withQueryString();
            $key = static fn($r) => json_encode([$r->tipo,$r->partida,(string)$r->sucursal_cobol]);
            foreach (self::FUENTES as $nombre=>$tabla) {
                $q = DB::table($tabla.' as x')->join('impuestos_cobol_fotografias as f','f.id','=','x.fotografia_id')->select('x.*','f.codigo as fotografia');
                $q->where(function ($w) use ($filas) {
                    $w->whereRaw('1=0');
                    foreach ($filas as $r) $w->orWhere(fn($a) => $a->where('x.tipo',$r->tipo)->where('x.partida',$r->partida)->where('x.sucursal_cobol',$r->sucursal_cobol));
                });
                $datos[$nombre] = $q->orderBy('x.fotografia_id')->orderBy('x.id')->get()->groupBy($key);
            }
            $serviciosDetalle = DB::table('inmuebles_servicios as s')
                ->leftJoin('prestadores_servicios as p','p.id','=','s.prestador_id')
                ->where(function ($q) use ($filas) {
                    $q->whereRaw('1=0');
                    foreach ($filas as $r) $q->orWhere(fn($w) => $w->where('s.tipo_cobol',$r->tipo)->where('s.partida_cobol',$r->partida)->where('s.sucursal_cobol',$r->sucursal_cobol));
                })
                ->select('s.*','s.tipo_cobol as tipo','s.partida_cobol as partida')
                ->selectRaw("COALESCE(p.nombre, 'Prestador sin homologar') as prestador")
                ->orderBy('s.id')->get()->groupBy($key);
            $boletas = DB::table('servicios_boletas')->whereIn('inmueble_servicio_id',$serviciosDetalle->flatten(1)->pluck('id'))
                ->orderBy('id')->get()->groupBy('inmueble_servicio_id');
            $cuentas = $datos['maepart']->flatten(1)->pluck('cuenta_propietario_cobol')->merge($datos['impacar']->flatten(1)->pluck('cuenta_inquilino_cobol'))->filter()->unique();
            $personas = $clientes()->whereIn('cc.cuenta',$cuentas)->select('cc.cuenta','cc.rol','c.id','c.nombre')->distinct()->get()->groupBy(fn($r)=>$r->rol.'|'.$r->cuenta);
        }
        $pagosPorBoleta = DB::table('servicios_boletas_pagos')->whereIn('boleta_id',$boletas->flatten(1)->pluck('id'))->orderBy('fecha_pago')->orderBy('id')->get()->groupBy('boleta_id');
        return view('inventario-fiscal.index',compact('pagosPorBoleta','f','resumen','tipos','filas','datos','personas','servicios','boletas','serviciosDetalle'));
    }
}
