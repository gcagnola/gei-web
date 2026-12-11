<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class ImpuestosGarantizadosNumeracionService
{
    public function numerar(int $procesoId): array
    {
        return DB::transaction(function () use ($procesoId) {

            $proceso = DB::table('impuestos_garantizados_procesos')
                ->where('id', $procesoId)
                ->lockForUpdate()
                ->first();

            if (!$proceso || $proceso->estado !== 'CALCULADO') {
                throw new RuntimeException(
                    'Proceso inexistente o no calculado'
                );
            }

            $fotografia = DB::table('impuestos_garantizados_fotografias')
                ->where('id', $proceso->fotografia_id)
                ->first();

            if (!$fotografia) {
                throw new RuntimeException('Fotografia inexistente');
            }

            $sede = DB::table('sucursales')
                ->where('id', $fotografia->sucursal_id)
                ->value('codigo');

            $prefijo = match ($sede) {
                'SF' => '1202',
                'ST' => '2202',
                default => throw new RuntimeException('Sucursal invalida'),
            };

            $documentos = DB::table('impuestos_garantizados')
                ->where('proceso_id', $procesoId)
                ->orderBy('cuenta')
                ->lockForUpdate()
                ->get();

            if (
                $documentos->count() !== (int) $proceso->documentos ||
                (int) $documentos->sum('cantidad_items')
                    !== (int) $proceso->renglones
            ) {
                throw new RuntimeException(
                    'Proceso no persistido completamente'
                );
            }

            $excepciones = DB::table('impuestos_garantizados_excepciones')
                ->where('sucursal_id', $fotografia->sucursal_id)
                ->where('periodo', $fotografia->periodo)
                ->where('accion', 'EXCLUIR_PUBLICACION')
                ->whereNull('revocada_at')
                ->pluck('cuenta')
                ->all();

            $nuevos = 0;
            $reutilizados = 0;
            $excluidos = 0;
            $asignados = 0;

            $tabla = 'impuestos_garantizados_numeraciones';

            foreach ($documentos as $doc) {

                if (!str_starts_with($doc->cuenta, $prefijo)) {
                    throw new RuntimeException(
                        'Cuenta incompatible: '.$doc->cuenta
                    );
                }

                if (
                    $doc->estado_publicacion === 'EXCLUIDO' ||
                    in_array($doc->cuenta, $excepciones, true)
                ) {
                    $excluidos++;
                    continue;
                }

                if ($doc->estado_publicacion !== 'NO_PUBLICADO') {
                    throw new RuntimeException(
                        'Estado de publicacion incompatible'
                    );
                }

                $identidad = [
                    'sucursal_id' => $fotografia->sucursal_id,
                    'periodo' => $fotografia->periodo,
                    'cuenta' => $doc->cuenta,
                ];

                $existente = DB::table($tabla)
                    ->where($identidad)
                    ->first();

                if (!$existente) {

                    if ($doc->numero_comprobante !== null) {
                        throw new RuntimeException(
                            'Numeracion previa inconsistente'
                        );
                    }

                    $insertados = DB::table($tabla)
                        ->insertOrIgnore([
                            ...$identidad,
                            'created_at' => now(),
                        ]);

                    $existente = DB::table($tabla)
                        ->where($identidad)
                        ->first();

                    if (!$existente) {
                        throw new RuntimeException(
                            'Error registrando numeracion'
                        );
                    }

                    if ($insertados === 1) {
                        $nuevos++;
                    } else {
                        $reutilizados++;
                    }

                } else {
                    $reutilizados++;
                }

                $numero = (int) $existente->numero;

                if (
                    $doc->numero_comprobante !== null &&
                    (int) $doc->numero_comprobante !== $numero
                ) {
                    throw new RuntimeException(
                        'Intento de modificar numeracion existente'
                    );
                }

                if ($doc->numero_comprobante === null) {
                    DB::table('impuestos_garantizados')
                        ->where('id', $doc->id)
                        ->update([
                            'numero_comprobante' => $numero,
                            'updated_at' => now(),
                        ]);
                }

                $asignados++;
            }

            return [
                'proceso_id' => $procesoId,
                'sucursal' => $sede,
                'periodo' => $fotografia->periodo,
                'documentos' => $documentos->count(),
                'numerados' => $asignados,
                'numeros_nuevos' => $nuevos,
                'numeros_reutilizados' => $reutilizados,
                'excluidos' => $excluidos,
                'publicados' => 0,
            ];
        });
    }
}
