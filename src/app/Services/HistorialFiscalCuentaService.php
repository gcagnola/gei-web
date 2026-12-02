<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Evidencia de cuenta corriente; nunca convierte movimientos en boletas. */
final class HistorialFiscalCuentaService
{
    public static function tipo(?string $descripcion): string
    {
        $d = $descripcion ?? '';
        return match (true) {
            preg_match('/AGUAS? *SANT|A[.]SANTAF|SERV[.]? *SANIT/i', $d) === 1 => 'SS',
            preg_match('/T[. -]*MUN|TASA *MUN/i', $d) === 1 => 'TM',
            preg_match('/IMP[. ]*INM|API/i', $d) === 1 => 'II',
            default => 'OTRO',
        };
    }

    public function paraCuentas(iterable $cuentas, string $rol = 'TODOS'): Collection
    {
        $autorizadas = collect($cuentas)->filter(fn($c) => in_array($c->rol, ['PROPIETARIO','INQUILINO'], true)
            && ($rol === 'TODOS' || $rol === $c->rol));
        $inq = $autorizadas->where('rol','INQUILINO')->pluck('cuenta')->unique();
        $prop = $autorizadas->where('rol','PROPIETARIO')->pluck('cuenta')->unique();
        $candidatas = DB::table('impuestos_cobol_distribuciones')->whereIn('cuenta_inquilino_cobol', $inq)
            ->select('cuenta_inquilino_cobol','tipo','partida','sucursal_cobol')->distinct()->get()
            ->groupBy(fn($r) => $r->cuenta_inquilino_cobol.'|'.$r->tipo);
        $filas = DB::table('cuentas_corrientes_movimientos')->where(function ($q) use ($inq,$prop) {
            $q->where(fn($w) => $w->where('dominio','INQUILINO')->where('codigo','03')->whereIn('cuenta',$inq))
                ->orWhere(fn($w) => $w->where('dominio','PROPIETARIO')->where('codigo','31')->whereIn('cuenta',$prop));
        })->select('id','dominio','cuenta','codigo','descripcion','numero','fecha','fecha_vencimiento','importe','debe','haber','importe_abonado','afecta_saldo')
            ->orderByRaw('fecha_vencimiento DESC NULLS LAST')->orderByDesc('id')->get();
        foreach ($filas as $m) {
            $m->tipo = $m->dominio === 'INQUILINO' ? self::tipo($m->descripcion) : 'AGRUPADO';
            $m->candidatas = $m->dominio === 'INQUILINO' && $m->tipo !== 'OTRO'
                ? $candidatas->get($m->cuenta.'|'.$m->tipo, collect()) : collect();
        }
        return $filas->groupBy(fn($m) => $m->dominio.'|'.$m->cuenta.'|'.$m->tipo);
    }
}
