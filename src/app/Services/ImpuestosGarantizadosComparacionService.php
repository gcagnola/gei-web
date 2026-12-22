<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

final class ImpuestosGarantizadosComparacionService
{
    public function __construct(
        private readonly ImpuestosGarantizadosPdfService $dailoc,
        private readonly ImpuestosGarantizadosConsultaService $autonomo
    ) {}

    public function dailocPorCuentas(
        array $cuentas,
        string $periodo
    ): Collection {
        if (
            preg_match('/^(19|20)[0-9]{2}(0[1-9]|1[0-2])$/D', $periodo) !== 1
        ) {
            return collect();
        }

        $disco = Storage::disk('liquidaciones');

        $base = sprintf(
            '%s/%s/impuestos_garantizados',
            substr($periodo, 0, 4),
            substr($periodo, 4, 2)
        );

        $lineas = [];

        foreach ([$base.'/detalles.jsonl', $base.'/ST/detalles.jsonl'] as $archivo) {
            if ($disco->exists($archivo)) {
                array_push($lineas, ...(preg_split('/\R/u', $disco->get($archivo)) ?: []));
            }
        }

        $indice = [];

        foreach ($lineas as $linea) {

            $d = json_decode($linea, true);

            if (!is_array($d)) {
                continue;
            }

            $cuenta = preg_replace(
                '/\D+/',
                '',
                (string) ($d['cuenta'] ?? '')
            );

            $sede = match (substr($cuenta, 0, 4)) {
                '1202' => 'SF',
                '2202' => 'ST',
                default => null,
            };

            if (
                !$sede ||
                !in_array($cuenta, $cuentas, true) ||
                ($d['sede'] ?? null) !== $sede ||
                ($d['periodo_aaaamm'] ?? null) !== $periodo
            ) {
                continue;
            }

            $indice[$cuenta][] = $d;
        }

        $resultado = collect();

        foreach ($indice as $cuenta => $detalles) {

            if (count($detalles) !== 1) {
                continue;
            }

            $cuenta = (string) $cuenta;
            $d = $detalles[0];

            $ruta = $this->dailoc->rutaPdfParaLiquidacion(
                $periodo,
                null,
                $cuenta
            );

            if (
                !$ruta ||
                !$disco->exists($ruta) ||
                !preg_match(
                    '/ I0000-([0-9]{8})\.pdf$/i',
                    basename($ruta),
                    $m
                ) ||
                (int) $m[1] !== (int) ($d['numero'] ?? 0)
            ) {
                continue;
            }

            $resultado->put($cuenta, (object) [
                'cuenta' => $cuenta,
                'periodo' => $periodo,
                'sede' => $d['sede'],
                'numero' => $d['numero'],
                'propietario' => $d['propietario'] ?? '',
                'total_impuestos' => $d['total_impuestos'] ?? null,
                'total_propietario' => $d['total_propietario'] ?? null,
                'total_comision' => $d['total_comision_iva'] ?? null,
                'ruta' => $ruta,
            ]);
        }

        return $resultado;
    }

    public function comparar(
        array $cuentas,
        string $periodo,
        Collection $liquidaciones
    ): Collection {

        $dailoc = $this->dailocPorCuentas($cuentas, $periodo);

        $autonomos = $this->autonomo
            ->porCuentas($cuentas, $periodo)
            ->groupBy('cuenta');

        $reconstrucciones = app(
            ImpuestosGarantizadosReconstruccionService::class
        )->porCuentas($cuentas, $periodo)->groupBy('cuenta');

        $resultado = collect();

        foreach (array_unique($cuentas) as $cuenta) {

            $cuenta = (string) $cuenta;

            $original = $dailoc->get($cuenta);

            $simulados = $autonomos->get($cuenta, collect());

            $historicos = $reconstrucciones->get(
                $cuenta, collect()
            );

            $sede = match (substr($cuenta, 0, 4)) {
                '1202' => 'SF',
                '2202' => 'ST',
                default => null,
            };

            if (!$sede) {
                continue;
            }

            $filas = $liquidaciones->filter(
                static fn ($liq) =>
                    (string) $liq->cuenta === $cuenta
                    && (string) $liq->periodo === $periodo
                    && trim((string) $liq->sede) === $sede
            );

            // Conservar acceso habitual si un periodo anterior
            // no dispone del detalle JSONL verificable.
            $alternativa = $filas->first(
                static fn ($liq) =>
                    ($liq->impuestos_pdf_disponible ?? false)
                    && preg_replace(
                        '/\D+/',
                        '',
                        (string) ($liq->cuenta_impresa ?: $liq->cuenta)
                    ) === $cuenta
            );

            if (
                !$original &&
                $simulados->isEmpty() &&
                $historicos->isEmpty() &&
                $filas->isEmpty()
            ) {
                continue;
            }

            $resultado->push((object) [
                'cuenta' => $cuenta,
                'periodo' => $periodo,
                'propietario' =>
                    $original?->propietario
                    ?? $simulados->first()?->propietario
                    ?? $historicos->first()?->propietario
                    ?? $filas->first()?->propietario,
                'dailoc' => $original,
                'liquidacion_alternativa' => $alternativa,
                'autonomos' => $simulados,
                'reconstrucciones' => $historicos,
            ]);
        }

        return $resultado->sortBy('cuenta')->values();
    }
}
