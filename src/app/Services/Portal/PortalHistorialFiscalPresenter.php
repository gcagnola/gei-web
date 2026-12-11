<?php

namespace App\Services\Portal;

/** Simplifica únicamente la visualización; no modifica ninguna evidencia fiscal. */
final class PortalHistorialFiscalPresenter
{
    public static function cuota(object $cuota): array
    {
        $variantes = [];
        foreach ($cuota->variantes as $v) {
            $variantes[] = $v;
        }
        $resultado = ['importe'=>null, 'vencimiento'=>null];
        if (!$variantes) return $resultado;
        if (count($variantes) === 1) {
            $elegida = $variantes[0];
        } else {
            $centavos = array_map(static fn($v) => (int)round((float)$v->importe * 100), $variantes);
            if (max($centavos) - min($centavos) > 1) return $resultado;
            $originales = array_values(array_filter($variantes, static function ($v) {
                foreach ($v->fuentes as $fuente) {
                    if ($fuente === 'NOVPART' || $fuente === 'NOVPART histórico') return true;
                }
                return false;
            }));
            if (count($originales) > 1) return $resultado;
            if (count($originales) === 1) {
                $elegida = $originales[0];
            } else {
                $ultima = '';
                $candidatas = [];
                foreach ($variantes as $v) {
                    $periodo = '';
                    foreach ($v->liquidaciones as $p) {
                        if ((string)$p > $periodo) $periodo = (string)$p;
                    }
                    if ($periodo === '') continue;
                    if ($periodo > $ultima) {
                        $ultima = $periodo;
                        $candidatas = [$v];
                    } elseif ($periodo === $ultima) {
                        $candidatas[] = $v;
                    }
                }
                if (count($candidatas) !== 1) return $resultado;
                $elegida = $candidatas[0];
            }
        }
        $resultado['importe'] = (string)$elegida->importe;
        $fechas = [];
        foreach ($elegida->periodos as $p) {
            if (!empty($p[2])) $fechas[$p[2]] = true;
        }
        if (count($fechas) === 1) $resultado['vencimiento'] = array_key_first($fechas);
        return $resultado;
    }
}
