<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

/** Evidencia documental de responsabilidad por cuenta, sin publicar vínculos ni deudas. */
final class VencimientosFiscalesCuentaService
{
    public static function fecha(?string $valor): ?string
    {
        $s = trim((string) $valor);
        if (!preg_match('/^(\d{2})(\d{2})(\d{4})$/D', $s, $m)
            || !checkdate((int) $m[2], (int) $m[1], (int) $m[3])) return null;
        return $m[3].'-'.$m[2].'-'.$m[1];
    }

    private static function identidad(object $r): string
    {
        return json_encode([(string)$r->tipo, (string)$r->partida, (string)$r->sucursal_cobol,
            (string)$r->cuota, (string)$r->fecha_desde_cobol, (string)$r->fecha_hasta_cobol], JSON_THROW_ON_ERROR);
    }

    private static function claveCuenta(object $r): string
    {
        return json_encode([(string)$r->cuenta, (string)$r->tipo,
            (string)$r->partida, (string)$r->sucursal_cobol], JSON_THROW_ON_ERROR);
    }

    /** La última revisión de cada cuota/período se elige antes de filtrar por cuenta. */
    public static function recuperar(Collection $actuales, Collection $historicas): Collection
    {
        $porCuenta = $actuales->groupBy(fn($r)=>self::claveCuenta($r));
        return $historicas->groupBy(fn($r)=>self::identidad($r))
            ->flatMap(function ($g) use ($porCuenta) {
                $ultima = $g->max('foto_id');
                $revision = $g->filter(fn($n)=>(int)$n->foto_id === (int)$ultima);
                if ($revision->pluck('novedad_id')->unique()->count() !== 1) return collect();
                return $revision
                    ->filter(fn($n)=>$n->cuenta !== null && $n->maestro_historico_id !== null
                        && $n->baja_historica === false && $n->distribucion_historica_id !== null)
                    ->groupBy(fn($n)=>self::claveCuenta($n))
                    ->map(function ($historicas) use ($porCuenta) {
                        if ($historicas->pluck('distribucion_historica_id')->unique()->count() !== 1
                            || $historicas->pluck('maestro_historico_id')->unique()->count() !== 1) return null;
                        $n = $historicas->first();
                        $actual = $porCuenta->get(self::claveCuenta($n), collect());
                        if ($actual->pluck('distribucion_id')->unique()->count() !== 1) return null;
                        $evento = clone $actual->first();
                        foreach (['novedad_id','cuota','importe','fecha_desde_cobol',
                            'fecha_hasta_cobol','fecha_vencimiento_cobol'] as $campo) {
                            $evento->$campo = $n->$campo;
                        }
                        // La obligación conserva la distribución de su fotografía,
                        // aunque el porcentaje vigente hoy haya cambiado.
                        $evento->porcentaje_cobol = $n->porcentaje_historico;
                        $evento->garantia_cobol = $n->garantia_historica;
                        return $evento;
                    })->filter()->values();
            })->values();
    }

    /** NOVPART histórico: no interpretar ausencia posterior como pago o anulación. */
    private function novedadesHistoricas(Collection $actuales): Collection
    {
        $fotos = DB::table('impuestos_cobol_fotografias')
            ->whereIn('codigo', $actuales->pluck('fotografia')->unique()->all())->pluck('id','codigo');
        $limites = $actuales->groupBy('sucursal_cobol')->map(function ($g) use ($fotos) {
            $ids = $g->pluck('fotografia')->unique()->map(fn($codigo)=>$fotos->get($codigo));
            return $ids->count() === 1 ? $ids->first() : null;
        });
        $cuentas = $actuales->pluck('cuenta')->unique()->all();
        // LEFT JOIN conserva incluso una revisión que ya no asigna esta cuenta,
        // evitando rescatar una versión anterior de la misma obligación.
        $q = DB::table('impuestos_cobol_novedades as n')
            ->join('impuestos_cobol_fotografias as f','f.id','=','n.fotografia_id')
            ->leftJoin('impuestos_cobol_partidas as p', function ($j) {
                $j->on('p.fotografia_id','=','n.fotografia_id')->on('p.tipo','=','n.tipo')
                    ->on('p.partida','=','n.partida')->on('p.sucursal_cobol','=','n.sucursal_cobol');
            })
            ->leftJoin('impuestos_cobol_distribuciones as d', function ($j) use ($cuentas) {
                $j->on('d.fotografia_id','=','n.fotografia_id')->on('d.tipo','=','n.tipo')
                    ->on('d.partida','=','n.partida')->on('d.sucursal_cobol','=','n.sucursal_cobol')
                    ->whereIn('d.cuenta_inquilino_cobol',$cuentas);
            })
            ->whereIn('n.partida',$actuales->pluck('partida')->unique()->all())
            ->where(function ($q) use ($limites) {
                $q->whereRaw('1 = 0');
                foreach (['1'=>'SF','2'=>'ST'] as $sede=>$codigo) {
                    $limite = $limites->get($sede);
                    if ($limite === null) continue;
                    $q->orWhere(fn($w)=>$w->where('n.sucursal_cobol',(string)$sede)
                        ->where('f.codigo','like',$codigo.'_DIARIO_%')->where('f.id','<=',$limite));
                }
            });
        return $q->get(['n.id as novedad_id','n.fotografia_id as foto_id','n.tipo','n.partida',
            'n.sucursal_cobol','n.cuota','n.importe','n.fecha_desde_cobol','n.fecha_hasta_cobol',
            'n.fecha_vencimiento_cobol','p.id as maestro_historico_id','p.baja as baja_historica',
            'p.cuenta_propietario_cobol as propietario_historico','d.id as distribucion_historica_id',
            'd.cuenta_inquilino_cobol as cuenta','d.porcentaje_cobol as porcentaje_historico',
            'd.garantia_cobol as garantia_historica']);
    }

    /** INQUILINO importado: GIMB98 no exige cobertura completa del contrato. */
    public static function aplicaMaestro(?object $m): bool
    {
        return $m !== null && $m->estado === 'ACTIVO' && (string)$m->indice_ajuste !== '999';
    }

    /** Último FACTOR conocido de una ejecución del motor con parámetros COBOL. */
    public function factores(string $hoy): array
    {
        // INQREDONDE verificado en SF y ST el 21/11/2026: FACTOR=000001.
        // SHA256 de ambos: ef705369a33b48756924f5aff9d1f12b1826c97486dc815cad00ab25cc9fdbae.
        // Último valor documentado mientras no haya un registro posterior.
        $factores = $hoy >= '2026-11-21' ? ['1'=>'1', '2'=>'1'] : [];
        if (!Schema::hasTable('impuestos_garantizados_procesos')
            || !Schema::hasTable('impuestos_garantizados_fotografias')) {
            return $factores;
        }

        $filas = DB::table('impuestos_garantizados_procesos as p')
            ->join('impuestos_garantizados_fotografias as f','f.id','=','p.fotografia_id')
            ->join('sucursales as s','s.id','=','f.sucursal_id')
            ->where('p.estado','CALCULADO')->where('p.modo_parametros','ARCHIVOS_COBOL')
            ->whereDate('f.fecha_proceso','<=',$hoy)
            ->whereRaw("p.parametros_calculo->>'factor' IS NOT NULL")
            ->select('s.codigo','f.fecha_proceso')
            ->selectRaw("p.parametros_calculo->>'factor' as factor")
            ->orderByDesc('f.fecha_proceso')->get()->groupBy('codigo');
        foreach (['1'=>'SF','2'=>'ST'] as $sede=>$codigo) {
            $g = $filas->get($codigo,collect());
            if ($g->isEmpty()) continue;
            if (isset($factores[$sede]) && $g->first()->fecha_proceso < '2026-11-21') continue;
            // Si la evidencia más reciente es contradictoria no usar un valor anterior.
            unset($factores[$sede]);
            $valores = $g->where('fecha_proceso',$g->first()->fecha_proceso)->pluck('factor')->unique();
            if ($valores->count() === 1 && is_numeric($valores->first()) && $valores->first() > 0) {
                $factores[$sede] = (string)$valores->first();
            }
        }
        return $factores;
    }

    /** NOVPART histórico + IMPACAR original + maestro INQUILINO importado.
     * El inmueble, las unificaciones y V7 no determinan el cargo económico.
     * No se crean movimientos, boletas ni pagos.
     */
    public function complementar(Collection $filas, string $hoy): Collection
    {
        $actuales = $filas->filter(fn($r) => $r->maestro_id && $r->baja === false
            && $r->rol === 'INQUILINO' && $r->cuenta === $r->cuenta_inquilino_cobol
            && $r->estado_inquilino === 'ACTIVO' && $r->distribucion_id);
        if ($actuales->isEmpty()) return collect();
        $candidatas = self::recuperar($actuales, $this->novedadesHistoricas($actuales));
        if ($candidatas->isEmpty()) return collect();

        // El vínculo de origen es el registro de INQUILINO migrado, no una
        // búsqueda de contratos por domicilio ni por fechas de vigencia.
        $maestros = DB::table('contratos_origenes as o')
            ->join('contratos as c','c.id','=','o.contrato_id')
            ->where('o.sistema_origen','COBOL')->where('o.entidad_origen','INQUILINO')
            ->whereIn('o.clave_origen',$candidatas->pluck('cuenta')->unique()->all())
            ->whereColumn('o.clave_origen','c.cuenta_inquilino')
            ->get(['o.clave_origen','c.fecha_inicio','c.estado','c.indice_ajuste'])
            ->groupBy('clave_origen');
        $eventos = $candidatas->map(function($r) use ($maestros,$hoy) {
            $desde = self::fecha($r->fecha_desde_cobol); $hasta = self::fecha($r->fecha_hasta_cobol);
            $vto = self::fecha($r->fecha_vencimiento_cobol);
            if (!$desde || !$hasta || !$vto || $desde > $hasta || $vto < $hoy) return null;
            $ms = $maestros->get($r->cuenta,collect());
            $m = $ms->count() === 1 ? $ms->first() : null;
            if (!self::aplicaMaestro($m)) return null;
            $pct = (string)$r->porcentaje_cobol;
            if (!is_numeric($pct) || (float)$pct <= 0 || (float)$pct > 100) return null;
            return (object)[
                'id'=>(int)$r->novedad_id,'cuenta_inquilino_contrato'=>$r->cuenta,
                'tipo'=>$r->tipo,'partida'=>$r->partida,'sucursal_cobol'=>$r->sucursal_cobol,
                'cuota'=>$r->cuota,'periodo_desde'=>$desde,'periodo_hasta'=>$hasta,'vencimiento'=>$vto,
                'importe_nominal'=>$r->importe,'porcentaje_inquilino_foto'=>$pct,
                'garantia'=>$r->garantia_cobol,'inicio'=>$m->fecha_inicio,
                'importe_calculado'=>null,
            ];
        })->filter()->values();
        if ($eventos->isEmpty()) return $eventos;
        $factores = $this->factores($hoy);
        $carga = $eventos->map(fn($e)=>[
            'importe'=>(string)$e->importe_nominal,'porcentaje'=>$e->porcentaje_inquilino_foto,
            'desde'=>self::fechaInversa($e->periodo_desde),'hasta'=>self::fechaInversa($e->periodo_hasta),
            'inicio'=>self::fechaInversa($e->inicio),'factor'=>$factores[(string)$e->sucursal_cobol] ?? null,
        ])->all();
        $p = new Process([(string)config('gei.impuestos_garantizados.python'),
            base_path('python/impuestos_garantizados/consulta_importes.py')],base_path());
        $p->setInput(json_encode($carga,JSON_THROW_ON_ERROR));
        $p->setTimeout(15);
        $p->mustRun();
        $importes = json_decode($p->getOutput(),true,512,JSON_THROW_ON_ERROR);
        if (!is_array($importes) || count($importes) !== $eventos->count()) {
            throw new \RuntimeException('Respuesta incorrecta del motor fiscal');
        }
        foreach ($eventos as $k=>$e) $e->importe_calculado = $importes[$k];
        // Un inicio posterior al período no genera un cargo. Los importes no
        // calculables siguen como información de vencimiento, nunca deuda.
        return $eventos->filter(fn($e)=>$e->inicio === null || $e->inicio <= $e->periodo_hasta)
            ->filter(fn($e)=>$e->importe_calculado === null || (float)$e->importe_calculado > 0)->values();
    }

    private static function fechaInversa(?string $fecha): ?string
    {
        if ($fecha === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$fecha,$m)) return null;
        return $m[3].$m[2].$m[1];
    }
}
