<?php

namespace App\Console\Commands;

use App\Services\ImpuestosGarantizadosFotografiaService;
use App\Services\ImpuestosGarantizadosMotorService;
use App\Services\ImpuestosGarantizadosPersistenciaService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ImpuestosGarantizadosCalcular extends Command
{
    protected $signature = 'impuestos-garantizados:calcular
        {fotografia : ID de la fotografia fiscal}
        {--proceso= : Reutilizar un proceso calculado}';

    protected $description =
        'Calcula y persiste impuestos garantizados sin publicar ni generar debitos';

    public function handle(
        ImpuestosGarantizadosFotografiaService $fotografias,
        ImpuestosGarantizadosMotorService $motor,
        ImpuestosGarantizadosPersistenciaService $persistencia
    ): int {
        if (!config('fiscal.impuestos_garantizados_autonomos', false)) {
            $this->error('Motor documental autonomo deshabilitado');
            return self::FAILURE;
        }

        $proceso = null;

        try {
            $argumento = (string) $this->argument('fotografia');

            if (!ctype_digit($argumento) || (int) $argumento < 1) {
                throw new RuntimeException(
                    'ID de fotografia invalido'
                );
            }

            $fotografiaId = (int) $argumento;

            $fotografia = DB::table(
                'impuestos_garantizados_fotografias'
            )->where('id', $fotografiaId)->first();

            if (!$fotografia) {
                throw new RuntimeException(
                    'Fotografia inexistente'
                );
            }

            $sede = DB::table('sucursales')
                ->where('id', $fotografia->sucursal_id)
                ->value('codigo');

            $verificacion = $fotografias->verificar(
                $fotografia
            );

            $this->info('===== FOTOGRAFIA FISCAL =====');

            $this->table(
                ['Campo', 'Valor'],
                [
                    ['ID', $fotografia->id],
                    ['Sucursal', $sede],
                    ['Periodo', $fotografia->periodo],
                    ['Fecha', $fotografia->fecha_proceso],
                    ['Origen', $fotografia->origen],
                    ['Evidencia', $fotografia->estado_evidencia],
                    ['Integridad', $verificacion['estado']],
                    ['Archivos', $verificacion['archivos_verificados']],
                ]
            );

            $opcion = $this->option('proceso');

            if ($opcion !== null) {

                if (!ctype_digit((string) $opcion)
                    || (int) $opcion < 1) {
                    throw new RuntimeException(
                        'ID de proceso invalido'
                    );
                }

                $proceso = DB::table(
                    'impuestos_garantizados_procesos'
                )
                    ->where('id', (int) $opcion)
                    ->where('fotografia_id', $fotografiaId)
                    ->where('estado', 'CALCULADO')
                    ->first();

                if (!$proceso) {
                    throw new RuntimeException(
                        'Proceso inexistente, incompatible o no calculado'
                    );
                }

                $this->info(
                    'Reutilizando proceso '.$proceso->id
                );

            } else {

                $this->info('Ejecutando motor autonomo...');

                $proceso = $motor->ejecutar(
                    $fotografiaId
                );
            }

            $resultado = DB::transaction(
                function () use (
                    $persistencia,
                    $proceso,
                    $fotografia
                ) {
                    $resumen = $persistencia->persistir(
                        $proceso->id
                    );

                    $excepciones = $this->aplicarExcepciones(
                        $proceso->id,
                        $fotografia
                    );

                    return [
                        ...$resumen,
                        'excepciones_aplicadas' => $excepciones,
                    ];
                }
            );

            $this->newLine();
            $this->info('===== RESULTADO =====');

            $filas = [];

            foreach ($resultado as $campo => $valor) {
                $filas[] = [
                    $campo,
                    (string) $valor
                ];
            }

            $this->table(['Campo', 'Valor'], $filas);

            $estados = DB::table(
                'impuestos_garantizados'
            )
                ->where('proceso_id', $proceso->id)
                ->selectRaw(
                    'estado_publicacion, count(*) AS cantidad'
                )
                ->groupBy('estado_publicacion')
                ->orderBy('estado_publicacion')
                ->get();

            $this->info('===== ESTADOS DE PUBLICACION =====');

            $this->table(
                ['Estado', 'Cantidad'],
                $estados->map(fn ($r) => [
                    $r->estado_publicacion,
                    $r->cantidad
                ])->all()
            );

            $this->newLine();

            $this->info(
                'CALCULO AUTONOMO FINALIZADO: OK'
            );

            $this->line(
                'No se generaron PDF, debitos ni publicaciones.'
            );

            return self::SUCCESS;

        } catch (Throwable $e) {

            $this->error($e->getMessage());

            if ($proceso !== null) {
                $this->warn(
                    'Proceso registrado: '.$proceso->id
                );

                $this->line(
                    'Si el estado es CALCULADO, puede reintentar '.
                    'con --proceso='.$proceso->id
                );
            }

            return self::FAILURE;
        }
    }

    private function aplicarExcepciones(
        int $procesoId,
        object $fotografia
    ): int {
        $excepciones = DB::table(
            'impuestos_garantizados_excepciones'
        )
            ->where(
                'sucursal_id',
                $fotografia->sucursal_id
            )
            ->where('periodo', $fotografia->periodo)
            ->where('accion', 'EXCLUIR_PUBLICACION')
            ->whereNull('revocada_at')
            ->get();

        $cantidad = 0;

        foreach ($excepciones as $excepcion) {

            $doc = DB::table(
                'impuestos_garantizados'
            )
                ->where('proceso_id', $procesoId)
                ->where('cuenta', $excepcion->cuenta)
                ->lockForUpdate()
                ->first();

            if (!$doc) {
                continue;
            }

            if (
                $doc->numero_referencia_cobol !== null &&
                $excepcion->numero_referencia_cobol !== null &&
                (int) $doc->numero_referencia_cobol !==
                (int) $excepcion->numero_referencia_cobol
            ) {
                throw new RuntimeException(
                    'Referencia COBOL incompatible: '.
                    $doc->cuenta
                );
            }

            if (!in_array(
                $doc->estado_publicacion,
                ['NO_PUBLICADO', 'EXCLUIDO'],
                true
            )) {
                throw new RuntimeException(
                    'Estado de publicacion incompatible'
                );
            }

            $referencia =
                $excepcion->numero_referencia_cobol
                ?? $doc->numero_referencia_cobol;

            if (
                $doc->estado_publicacion !== 'EXCLUIDO' ||
                $doc->numero_referencia_cobol != $referencia
            ) {
                DB::table('impuestos_garantizados')
                    ->where('id', $doc->id)
                    ->update([
                        'estado_publicacion' => 'EXCLUIDO',
                        'numero_referencia_cobol' => $referencia,
                        'updated_at' => now(),
                    ]);
            }

            $cantidad++;
        }

        return $cantidad;
    }
}
