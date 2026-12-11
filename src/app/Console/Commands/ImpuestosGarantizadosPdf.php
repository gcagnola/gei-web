<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use RuntimeException;
use Throwable;

class ImpuestosGarantizadosPdf extends Command
{
    protected $signature = 'impuestos-garantizados:pdf
        {proceso : ID del proceso numerado}';

    protected $description =
        'Genera PDF autonomos privados sin publicarlos';

    public function handle(): int
    {
        if (!config('fiscal.impuestos_garantizados_autonomos', false)) {
            $this->error('Motor documental autonomo deshabilitado');
            return self::FAILURE;
        }

        $temporal = null;

        try {

            $id = (string) $this->argument('proceso');

            if (!ctype_digit($id) || (int) $id < 1) {
                throw new RuntimeException('Proceso invalido');
            }

            $datos = DB::transaction(function () use ($id) {

                $p = DB::table('impuestos_garantizados_procesos')
                    ->where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if (!$p || $p->estado !== 'CALCULADO') {
                    throw new RuntimeException('Proceso no calculado');
                }

                $f = DB::table(
                    'impuestos_garantizados_fotografias'
                )->where('id', $p->fotografia_id)->first();

                $sede = DB::table('sucursales')
                    ->where('id', $f->sucursal_id)
                    ->value('codigo');

                $docs = DB::table('impuestos_garantizados')
                    ->where('proceso_id', $id)
                    ->orderBy('numero_comprobante')
                    ->orderBy('cuenta')
                    ->get();

                if ($docs->count() !== (int) $p->documentos) {
                    throw new RuntimeException(
                        'Proceso incompleto'
                    );
                }

                $excepciones = DB::table(
                    'impuestos_garantizados_excepciones'
                )
                    ->where('sucursal_id', $f->sucursal_id)
                    ->where('periodo', $f->periodo)
                    ->whereNull('revocada_at')
                    ->pluck('cuenta')
                    ->all();

                $salida = [];
                $excluidos = [];

                foreach ($docs as $doc) {

                    if (
                        $doc->estado_publicacion === 'EXCLUIDO' ||
                        in_array($doc->cuenta, $excepciones, true)
                    ) {
                        $excluidos[] = $doc->cuenta;
                        continue;
                    }

                    if (
                        $doc->estado_publicacion !== 'NO_PUBLICADO' ||
                        $doc->numero_comprobante === null
                    ) {
                        throw new RuntimeException(
                            'Documento no autorizado: '.$doc->cuenta
                        );
                    }

                    $numero = DB::table(
                        'impuestos_garantizados_numeraciones'
                    )
                        ->where('numero', $doc->numero_comprobante)
                        ->where('sucursal_id', $f->sucursal_id)
                        ->where('periodo', $f->periodo)
                        ->where('cuenta', $doc->cuenta)
                        ->exists();

                    if (!$numero) {
                        throw new RuntimeException(
                            'Numeracion incompatible'
                        );
                    }

                    $items = DB::table(
                        'impuestos_garantizados_items'
                    )
                        ->where('impuesto_garantizado_id', $doc->id)
                        ->orderBy('orden')
                        ->get();

                    if (
                        $items->count()
                        !== (int) $doc->cantidad_items
                    ) {
                        throw new RuntimeException(
                            'Items incompletos'
                        );
                    }

                    $salida[] = [
                        'cuenta' => $doc->cuenta,
                        'numero' => $doc->numero_comprobante,
                        'propietario' => $doc->propietario,
                        'estado' => $doc->estado_publicacion,
                        'total_impuestos' => $doc->total_impuestos,
                        'total_propietario' => $doc->total_propietario,
                        'total_comision_impresa' =>
                            $doc->total_comision_impresa,
                        'items' => $items->map(fn ($i) => [
                            'clave_cobol' => $i->clave_fiscal,
                            'inmueble' => $i->inmueble,
                            'tipo' => $i->concepto,
                            'periodo' => sprintf(
                                '%s/%04d',
                                $i->cuota,
                                $i->anio_fiscal
                            ),
                            'partida' => $i->partida,
                            'importe' => $i->importe_nominal,
                            'porcentaje_propietario' =>
                                $i->porcentaje_propietario,
                            'importe_propietario' =>
                                $i->importe_propietario,
                        ])->all()
                    ];
                }

                return [
                    'proceso_id' => (int) $id,
                    'sucursal' => $sede,
                    'periodo' => $f->periodo,
                    'resultado_ruta' => $p->resultado_ruta,
                    'resultado_hash' => $p->resultado_hash,
                    'documentos' => $salida,
                    'excluidos' => $excluidos,
                ];
            });

            $python = (string) config(
                'gei.impuestos_garantizados.python',
                config('gei.liquidaciones_propietarios.python')
            );

            $temporal = tempnam(sys_get_temp_dir(), 'gei-ig-pdf-');

            if ($temporal === false) {
                throw new RuntimeException('Error archivo temporal');
            }

            $contenido = json_encode(
                $datos,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES |
                JSON_THROW_ON_ERROR
            );

            if (
                file_put_contents($temporal, $contenido)
                !== strlen($contenido)
            ) {
                throw new RuntimeException('Escritura incompleta');
            }

            $salida = storage_path(
                'app/private/impuestos_garantizados/comprobantes/'.
                $datos['sucursal'].'/'.
                $datos['periodo'].'/'.
                $id
            );

            $process = new Process([
                $python,
                base_path(
                    'python/impuestos_garantizados/generar_autonomo.py'
                ),
                '--entrada', $temporal,
                '--resultado-motor', storage_path(
                    'app/private/'.$datos['resultado_ruta']
                ),
                '--salida', $salida,
            ], base_path());

            $process->setTimeout(1800);
            $process->mustRun();

            $this->line($process->getOutput());
            $this->info('PDF AUTONOMOS: OK');

            return self::SUCCESS;

        } catch (Throwable $e) {

            $this->error($e->getMessage());

            return self::FAILURE;

        } finally {

            if (is_string($temporal) && is_file($temporal)) {
                unlink($temporal);
            }
        }
    }
}
