<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Proyección nominal: una cuota puede tener varias evidencias, nunca se suman. */
final class HistorialPartidaFiscalService
{
    public const DESDE = '2026-06-01';
    public const PERIODO_DESDE = '202606';

    public static function clave(object $r): string
    {
        return json_encode([trim((string)$r->tipo), trim((string)$r->partida), trim((string)$r->sucursal_cobol)], JSON_THROW_ON_ERROR);
    }

    public static function fecha(?string $s): ?string
    {
        $s = trim((string)$s);
        if (!preg_match('/^(\d{2})(\d{2})(\d{4})$/D', $s, $m) || !checkdate((int)$m[2], (int)$m[1], (int)$m[3])) return null;
        return "$m[3]-$m[2]-$m[1]";
    }

    public static function novpartVisible(object $r): bool
    {
        return (self::fecha($r->fecha_hasta_cobol ?? null) ?? '') >= self::DESDE
            || (self::fecha($r->fecha_vencimiento_cobol ?? null) ?? '') >= self::DESDE;
    }

    public static function dailocVisible(object $r): bool
    {
        return (string)$r->periodo_liquidacion >= self::PERIODO_DESDE;
    }

    /** Sólo claves ya autorizadas; no descubre partidas ni publica vínculos. */
    public function paraPartidas(Collection $partidas, Collection $novedades): Collection
    {
        $claves = $partidas->unique(fn($r)=>self::clave($r))->keyBy(fn($r)=>self::clave($r));
        $nominales = app(AntecedentesNominalesFiscalService::class)->paraPartidas($claves->values());
        $dailoc = app(AntecedentesDailocFiscalService::class)->paraPartidas($claves->values());
        return self::consolidar($novedades->filter(fn($r)=>$claves->has(self::clave($r))), $nominales, $dailoc);
    }

    /** Cada cuota/año reúne variantes monetarias, fechas y evidencias de emisión. */
    public static function consolidar(Collection $nov, Collection $nominal, Collection $dailoc, bool $detalleDailoc = true): Collection
    {
        $filas = collect();
        foreach (['NOVPART'=>$nov, 'NOVPART histórico'=>$nominal] as $fuente=>$rs) {
            foreach ($rs as $r) {
                if ($r->importe === null || !self::novpartVisible($r)) continue;
                $desde = self::fecha($r->fecha_desde_cobol);
                // GIMB98: MOVE NFECHDES TO RFECHAW; MOVE FWP2 TO LANIO.
                if ($desde === null) continue;
                $filas->push((object)['clave'=>self::clave($r), 'cuota'=>(int)$r->cuota,
                    'anio'=>(int)substr($desde,0,4), 'importe'=>number_format((float)$r->importe,2,'.',''),
                    'fuente'=>$fuente, 'desde'=>$desde, 'hasta'=>self::fecha($r->fecha_hasta_cobol),
                    'vencimiento'=>self::fecha($r->fecha_vencimiento_cobol), 'liquidacion'=>null, 'distribucion'=>null]);
            }
        }
        foreach ($dailoc as $r) {
            if (!self::dailocVisible($r)) continue;
            $filas->push((object)['clave'=>self::clave($r), 'cuota'=>(int)$r->cuota, 'anio'=>(int)$r->anio,
                'importe'=>number_format((float)$r->importe,2,'.',''), 'fuente'=>'DAILOC',
                'desde'=>null,'hasta'=>null,'vencimiento'=>null,'liquidacion'=>(string)$r->periodo_liquidacion,
                'distribucion'=>$detalleDailoc ? (object)['cuenta'=>(string)$r->cuenta_propietario_cobol,
                    'periodo'=>(string)$r->periodo_liquidacion,'numero'=>(string)$r->numero,
                    'porcentaje'=>(string)$r->porcentaje_propietario,'importe'=>(string)$r->importe_propietario] : null]);
        }
        return $filas->groupBy('clave')->map(fn($partida)=>$partida
            ->groupBy(fn($r)=>sprintf('%04d%02d',$r->anio,$r->cuota))->sortKeysDesc()->map(function ($rs) {
                return (object)['cuota'=>$rs->first()->cuota,'anio'=>$rs->first()->anio,
                    'variantes'=>$rs->groupBy('importe')->map(function ($g) {
                        return (object)['importe'=>$g->first()->importe,'fuentes'=>$g->pluck('fuente')->unique()->values(),
                            'periodos'=>$g->filter(fn($r)=>$r->desde !== null)->map(fn($r)=>[$r->desde,$r->hasta,$r->vencimiento])->unique(fn($p)=>json_encode($p))->values(),
                            'liquidaciones'=>$g->pluck('liquidacion')->filter()->unique()->sortDesc()->values(),
                            'distribuciones'=>$g->pluck('distribucion')->filter()->unique(fn($d)=>json_encode($d))->values()];
                    })->values()];
            })->values());
    }

    /** Portal: nunca mostrar cuentas ajenas, documentos ni distribución no acreditada.
     * NOVPART debe tener IMPACAR exacto y contrato compatible; DAILOC sólo del
     * propietario de ese contrato. Sin período de boleta en DAILOC, se exige
     * cobertura contractual conservadora desde enero del año de cuota.
     */
    public function paraPortal(Collection $actuales, Collection $historicas): Collection
    {
        if ($actuales->isEmpty()) return collect();
        $contratos = DB::table('contratos')->whereIn('cuenta_inquilino',$actuales->pluck('cuenta')->unique())
            ->get(['cuenta_inquilino','cuenta_propietario','fecha_inicio','fecha_fin','fecha_baja','estado'])->groupBy('cuenta_inquilino');
        $dailoc = app(AntecedentesDailocFiscalService::class)->paraPartidas($actuales)->groupBy(fn($r)=>self::clave($r));
        $hist = $historicas->filter(fn($r)=>$r->novedad_id && $r->distribucion_id && $r->rol === 'INQUILINO' && $r->cuenta === $r->cuenta_inquilino_cobol)
            ->groupBy(fn($r)=>self::claveCuenta($r));
        return $actuales->groupBy(fn($r)=>self::claveCuenta($r))->map(function ($g,$k) use ($contratos,$dailoc,$hist) {
            $r = $g->first();
            $owners = $g->pluck('cuenta_propietario_fiscal')->unique();
            if ($owners->count() !== 1 || !preg_match('/^[12]202\d{7}$/D',(string)$owners->first()) || substr((string)$owners->first(),0,1) !== (string)$r->sucursal_cobol || $g->pluck('distribucion_id')->unique()->count() !== 1) return collect();
            $owner = (string)$owners->first();
            $cs = $contratos->get($r->cuenta,collect());
            $nov = $hist->get($k,collect())->filter(fn($n)=>$n->cuenta_propietario_fiscal === $owner && $n->baja === false
                && self::contratoCubre($cs,$owner,self::fecha($n->fecha_desde_cobol),self::fecha($n->fecha_hasta_cobol)));
            $d = $dailoc->get(self::clave($r),collect())->filter(function ($n) use ($cs,$owner) {
                $p = (string)$n->periodo_liquidacion;
                if ($n->cuenta_propietario_cobol !== $owner || !preg_match('/^\d{4}(0[1-9]|1[0-2])$/D',$p)) return false;
                $fin = date('Y-m-t', strtotime(substr($p,0,4).'-'.substr($p,4,2).'-01'));
                return self::contratoCubre($cs,$owner,sprintf('%04d-01-01',$n->anio),$fin);
            });
            // Un NOVPART suelto no acredita a qué contrato correspondía.
            return self::consolidar($nov,collect(),$d,false)->get(self::clave($r),collect());
        });
    }

    public static function claveCuenta(object $r): string
    {
        return json_encode([(string)$r->cuenta,trim((string)$r->tipo),trim((string)$r->partida),trim((string)$r->sucursal_cobol)], JSON_THROW_ON_ERROR);
    }

    public static function contratoCubre(Collection $cs, string $owner, ?string $desde, ?string $hasta): bool
    {
        if (!$desde || !$hasta || $desde > $hasta) return false;
        $solapan = $cs->filter(fn($c)=>$c->fecha_inicio && $c->fecha_inicio <= $hasta
            && (!$c->fecha_fin || $c->fecha_fin >= $desde) && (!$c->fecha_baja || $c->fecha_baja >= $desde));
        if ($solapan->count() !== 1) return false;
        $c = $solapan->first();
        return $c->cuenta_propietario === $owner && $c->fecha_inicio <= $desde
            && (!$c->fecha_fin || $c->fecha_fin >= $hasta) && (!$c->fecha_baja || $c->fecha_baja >= $hasta)
            && $c->estado === 'ACTIVO';
    }
}
