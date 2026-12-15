<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/** Presentación de PDF COBOL existentes, nunca de liquidaciones mensuales. */
final class ImpuestosGarantizadosListadoService
{
    public function __construct(
        private readonly ImpuestosGarantizadosPdfService $pdf,
        private readonly ImpuestosGarantizadosComparacionService $comparacion,
    ) {}

    /** Recibe únicamente liquidaciones previamente autorizadas por el llamador. */
    public function desdeLiquidaciones(Collection $liquidaciones): Collection
    {
        $resultado = collect();
        $disco = Storage::disk('liquidaciones');

        foreach ($liquidaciones->groupBy('periodo') as $periodo => $filas) {
            $periodo = (string) $periodo;
            if (! preg_match('/^(19|20)[0-9]{2}(0[1-9]|1[0-2])$/D', $periodo)) {
                continue;
            }

            $validas = $filas->filter(static function ($fila): bool {
                $cuenta = (string) $fila->cuenta;
                $sede = match (substr($cuenta, 0, 4)) {
                    '1202' => 'SF', '2202' => 'ST', default => null,
                };
                return preg_match('/^(1202|2202)[0-9]{7}$/D', $cuenta) === 1
                    && trim((string) $fila->sede) === $sede
                    && preg_replace('/\D+/', '', (string) ($fila->cuenta_impresa ?: $cuenta)) === $cuenta;
            });

            if ($validas->isEmpty()) {
                continue;
            }

            $detalles = $this->comparacion->dailocPorCuentas(
                $validas->pluck('cuenta')->map(static fn ($c) => (string) $c)->unique()->values()->all(),
                $periodo
            );

            // El resolvedor existente exige una única referencia y PDF por cuenta.
            // La liquidación sólo proporciona el ID para el enlace ya autorizado.
            foreach ($validas->unique('cuenta') as $fila) {
                $cuenta = (string) $fila->cuenta;
                $ruta = $this->pdf->rutaPdfParaLiquidacion($periodo, null, $cuenta);
                if ($ruta === null || ! $disco->exists($ruta)
                    || ! preg_match('/ I0000-([0-9]{8})\.pdf$/iD', basename($ruta), $m)) {
                    continue;
                }

                $detalle = $detalles->get($cuenta);
                if ($detalle !== null && $detalle->ruta !== $ruta) {
                    $detalle = null;
                }

                $resultado->push((object) [
                    'id' => $fila->id,
                    'periodo' => $periodo,
                    'cuenta' => $cuenta,
                    'cuenta_impresa' => substr($cuenta, 0, 4).'/'.substr($cuenta, 4, 5).'/'.substr($cuenta, 9, 2),
                    'propietario' => $detalle?->propietario ?: $fila->propietario,
                    'numero_impuestos' => (int) $m[1],
                    'total_propietario_impuestos' => $detalle?->total_propietario,
                    'impuestos_pdf_disponible' => true,
                ]);
            }
        }

        return $resultado->values();
    }
}
