<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Indicadores documentales; no modifica asociaciones ni genera movimientos. */
final class CoberturaFiscalCobolService
{
    public static function resumen(int $total): array
    {
        $referencias = null;
        foreach (['impuestos_cobol_partidas' => ['cuenta_propietario_cobol', 'PROPIETARIO'],
                  'impuestos_cobol_distribuciones' => ['cuenta_inquilino_cobol', 'INQUILINO']] as $tabla => [$campo, $rol]) {
            $q = DB::table($tabla)->select('tipo', 'partida', 'sucursal_cobol')
                ->selectRaw($campo.' as cuenta, ? as rol', [$rol]);
            $referencias = $referencias === null ? $q : $referencias->unionAll($q);
        }
        $porClave = DB::query()->fromSub($referencias, 'r')
            ->select('r.tipo', 'r.partida', 'r.sucursal_cobol')
            ->selectRaw("bool_or(r.cuenta IS NULL OR r.cuenta !~ '^[0-9]{11}$' OR NOT EXISTS (SELECT 1 FROM clientes_cuentas cc WHERE cc.cuenta = r.cuenta AND cc.rol = r.rol)) as faltante")
            ->groupBy('r.tipo', 'r.partida', 'r.sucursal_cobol');
        $conteo = DB::query()->fromSub($porClave, 'c')
            ->selectRaw('count(*) as referenciadas, count(*) filter (where faltante) as no_identificadas')->first();
        return [
            'asociadas' => (int)$conteo->referenciadas - (int)$conteo->no_identificadas,
            'no_identificadas' => (int)$conteo->no_identificadas,
            'sin_cuenta' => $total - (int)$conteo->referenciadas,
        ];
    }
}
