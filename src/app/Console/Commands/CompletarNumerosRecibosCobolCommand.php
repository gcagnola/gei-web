<?php

namespace App\Console\Commands;

use App\Models\CobolImpresion;
use App\Services\CobolImpresionParser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

class CompletarNumerosRecibosCobolCommand extends Command
{
    protected $signature = 'cobol:completar-numeros-recibos
        {--aplicar : Guardar los números de recibo identificados}
        {--completar-importes-faltantes : Recuperar además importes NULL desde RAW validados}';

    protected $description = 'Recupera números de recibos COBOL y opcionalmente importes documentales faltantes, sin sobrescribir datos existentes';

    public function handle(CobolImpresionParser $parser): int
    {
        $aplicar = (bool) $this->option('aplicar');
        $completarImportes = (bool) $this->option('completar-importes-faltantes');
        $totales = [
            'revisados' => 0, 'identificados' => 0, 'guardados' => 0,
            'importes_faltantes_identificados' => 0, 'importes_completados' => 0,
            'raw_faltantes' => 0, 'sin_validar' => 0,
        ];

        CobolImpresion::query()
            ->where('tipo_documento', 'RECIBO_LIQUIDACION')
            ->where('estado', 'PARSEADO')
            ->whereNull('numero_recibo')
            ->chunkById(100, function ($impresiones) use ($parser, $aplicar, $completarImportes, &$totales): void {
                foreach ($impresiones as $impresion) {
                    $totales['revisados']++;

                    try {
                        $disk = Storage::disk('local');
                        if (! $disk->exists($impresion->archivo_raw)) {
                            $totales['raw_faltantes']++;
                            continue;
                        }
                        $contenido = $disk->get($impresion->archivo_raw);
                    } catch (Throwable) {
                        $totales['raw_faltantes']++;
                        continue;
                    }

                    if (! is_string($contenido) || ! hash_equals($impresion->sha256, hash('sha256', $contenido))) {
                        $totales['sin_validar']++;
                        continue;
                    }

                    $datos = $parser->parsear($contenido);
                    $importe = $datos['importe_total'];
                    $importe = is_string($importe) ? ltrim($importe, '0') : null;
                    $importeRegistrado = $impresion->importe_total !== null
                        ? ltrim((string) $impresion->importe_total, '0') : null;

                    $importeRaw = $datos['importe_total'];
                    $recuperarImporte = $completarImportes
                        && $impresion->importe_total === null
                        && is_string($importeRaw)
                        && preg_match('/^\d{1,13}\.\d{2}$/D', $importeRaw) === 1
                        && trim(str_replace('.', '', $importeRaw), '0') !== ''
                        && $datos['fecha_documento'] !== null;

                    if ($datos['tipo_documento'] !== 'RECIBO_LIQUIDACION'
                        || ! $datos['numero_recibo']
                        || $datos['cuenta'] !== $impresion->cuenta
                        || $datos['fecha_documento'] !== $impresion->fecha_documento?->toDateString()
                        || $importe === null || ($importe !== $importeRegistrado && ! $recuperarImporte)) {
                        $totales['sin_validar']++;
                        continue;
                    }

                    $totales['identificados']++;

                    if ($recuperarImporte) {
                        $totales['importes_faltantes_identificados']++;
                    }

                    if ($aplicar) {
                        $cambios = ['numero_recibo' => $datos['numero_recibo']];
                        if ($recuperarImporte) {
                            $cambios['importe_total'] = $importeRaw;
                        }

                        // Si el registro cambió durante el procesamiento,
                        // no escribir sobre sus nuevos valores.
                        $afectadas = CobolImpresion::query()
                            ->whereKey($impresion->id)
                            ->where('sha256', $impresion->sha256)
                            ->where('tipo_documento', 'RECIBO_LIQUIDACION')
                            ->where('estado', 'PARSEADO')
                            ->where('cuenta', $impresion->cuenta)
                            ->where('fecha_documento', $impresion->fecha_documento?->toDateString())
                            ->whereNull('numero_recibo')
                            ->where('importe_total', $impresion->importe_total)
                            ->toBase()
                            ->update($cambios);

                        $totales['guardados'] += $afectadas;
                        if ($recuperarImporte) {
                            $totales['importes_completados'] += $afectadas;
                        }
                    }
                }
            });

        $this->info($aplicar ? 'REGISTRO DOCUMENTAL' : 'SIMULACION (sin escrituras)');
        $this->table(['Control', 'Cantidad'], collect($totales)->map(
            static fn (int $cantidad, string $control): array => [$control, $cantidad]
        )->values()->all());

        return self::SUCCESS;
    }
}
