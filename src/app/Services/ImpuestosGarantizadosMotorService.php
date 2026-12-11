<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class ImpuestosGarantizadosMotorService
{
    private const VERSION = '0.3.0';

    public function __construct(
        private ImpuestosGarantizadosFotografiaService $fotografias
    ) {}

    private function json(array $datos): string
    {
        return json_encode(
            $datos,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_THROW_ON_ERROR
        );
    }

    private function huellasMotor(): array
    {
        $archivos = [
            'motor_gimb98.py',
            'parametros_cobol.py',
            'contabilidad_gimb98.py',
        ];

        $huellas = [];

        foreach ($archivos as $nombre) {
            $ruta = base_path(
                'python/impuestos_garantizados/'.$nombre
            );

            if (!is_file($ruta)) {
                throw new RuntimeException(
                    'Falta modulo del motor: '.$nombre
                );
            }

            $hash = hash_file('sha256', $ruta);

            if ($hash === false) {
                throw new RuntimeException(
                    'Error calculando huella: '.$nombre
                );
            }

            $huellas[$nombre] = $hash;
        }

        return $huellas;
    }

    private function centavos(string $importe): int
    {
        if (!preg_match(
            '/^([0-9]{1,16})\.([0-9]{2})$/D',
            $importe,
            $m
        )) {
            throw new RuntimeException(
                'Importe monetario invalido: '.$importe
            );
        }

        return (int) $m[1] * 100 + (int) $m[2];
    }

    private function dinero(int $centavos): string
    {
        return intdiv($centavos, 100).'.'.
            str_pad(
                (string) ($centavos % 100),
                2,
                '0',
                STR_PAD_LEFT
            );
    }

    public function ejecutar(int $fotografiaId): object
    {
        $fotografia = DB::table(
            'impuestos_garantizados_fotografias'
        )->where('id', $fotografiaId)->first();

        if (!$fotografia) {
            throw new RuntimeException(
                'Fotografia fiscal inexistente'
            );
        }

        $verificacion = $this->fotografias->verificar(
            $fotografia
        );

        $manifest = $verificacion['manifest'];
        $sede = $manifest['sucursal'];

        $sedeRegistrada = DB::table('sucursales')
            ->where('id', $fotografia->sucursal_id)
            ->value('codigo');

        if (
            $sede !== $sedeRegistrada ||
            $manifest['periodo'] !== $fotografia->periodo ||
            $manifest['fecha_proceso'] !==
                $fotografia->fecha_proceso
        ) {
            throw new RuntimeException(
                'Identidad de fotografia inconsistente'
            );
        }

        $directorio = storage_path(
            'app/private/'.$fotografia->ruta_privada
        );

        $huellas = $this->huellasMotor();

        $hashMotor = hash(
            'sha256',
            $this->json($huellas)
        );

        $python = (string) config(
            'gei.impuestos_garantizados.python',
            config('gei.liquidaciones_propietarios.python')
        );

        if (!is_file($python) || !is_executable($python)) {
            throw new RuntimeException(
                'Runtime Python no disponible'
            );
        }

        $tabla = 'impuestos_garantizados_procesos';

        $id = DB::table($tabla)->insertGetId([
            'fotografia_id' => $fotografiaId,
            'version_motor' => self::VERSION,
            'hash_motor' => $hashMotor,
            'estado' => 'EJECUTANDO',
            'modo_parametros' => 'ARCHIVOS_COBOL',
            'parametros_calculo' => '{}',
            'iniciado_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $temporal = null;

        try {
            $temporal = sys_get_temp_dir().
                '/gei-ig-'.Str::uuid();

            if (!mkdir($temporal, 0700)) {
                throw new RuntimeException(
                    'No se pudo crear directorio temporal'
                );
            }

            $salida = $temporal.'/resultado.json';

            $process = new Process([
                $python,
                base_path(
                    'python/impuestos_garantizados/motor_gimb98.py'
                ),
                '--directorio', $directorio,
                '--maestros', $directorio,
                '--parametros-cobol', $directorio,
                '--periodo', $fotografia->periodo,
                '--fecha', $fotografia->fecha_proceso,
                '--sucursal', $sede,
                '--salida', $salida,
            ], base_path());

            $process->setTimeout(
                (int) config(
                    'gei.impuestos_garantizados.timeout',
                    1800
                )
            );

            $process->mustRun();

            if (!is_file($salida)) {
                throw new RuntimeException(
                    'El motor no genero resultado'
                );
            }

            $contenido = file_get_contents($salida);

            $resultado = json_decode(
                $contenido,
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (
                $resultado['estado'] !==
                    'SIMULACION_NO_PUBLICABLE' ||
                $resultado['version_motor'] !== self::VERSION ||
                $resultado['sucursal'] !== $sede ||
                $resultado['periodo'] !== $fotografia->periodo ||
                $resultado['fecha_proceso'] !==
                    $fotografia->fecha_proceso ||
                $resultado['modo_parametros'] !==
                    'ARCHIVOS_COBOL'
            ) {
                throw new RuntimeException(
                    'Identidad del resultado incompatible'
                );
            }

            if (
                !empty($resultado['errores']) ||
                !empty($resultado['cuentas_bloqueadas'])
            ) {
                throw new RuntimeException(
                    'El motor devolvio errores o cuentas bloqueadas'
                );
            }

            foreach (
                $manifest['archivos'] as $nombre => $esperado
            ) {
                $clave = str_replace('.TXT', '', $nombre);

                $real = $resultado[
                    'huellas_archivos'
                ][$clave] ?? null;

                if (
                    !$real ||
                    $real['sha256'] !== $esperado['sha256'] ||
                    $real['bytes'] !== $esperado['bytes']
                ) {
                    throw new RuntimeException(
                        'Entrada del motor incompatible: '.$nombre
                    );
                }
            }

            // Verificar nuevamente despues de la ejecucion.
            $this->fotografias->verificar($fotografia);

            if ($huellas !== $this->huellasMotor()) {
                throw new RuntimeException(
                    'El motor fue modificado durante el calculo'
                );
            }

            $documentos = $resultado['documentos'];

            $renglones = 0;
            $impuestos = 0;
            $propietarios = 0;
            $comisiones = 0;
            $cuentas = [];

            $prefijo = $sede === 'SF' ? '1202' : '2202';

            foreach ($documentos as $doc) {
                $cuenta = $doc['cuenta'];

                if (
                    !preg_match('/^[0-9]{11}$/D', $cuenta) ||
                    !str_starts_with($cuenta, $prefijo) ||
                    isset($cuentas[$cuenta])
                ) {
                    throw new RuntimeException(
                        'Cuenta de resultado incompatible: '.$cuenta
                    );
                }

                $cuentas[$cuenta] = true;

                $renglones += count($doc['items']);

                $impuestos += $this->centavos(
                    $doc['total_impuestos']
                );

                $propietarios += $this->centavos(
                    $doc['total_propietario']
                );

                $comisiones += $this->centavos(
                    $doc['total_comision_iva']
                );
            }

            $relativa =
                'impuestos_garantizados/resultados/'.
                $sede.'/'.$fotografia->periodo.'/'.
                $id.'/resultado.json';

            $destino = storage_path(
                'app/private/'.$relativa
            );

            if (!mkdir(dirname($destino), 0750, true)) {
                throw new RuntimeException(
                    'No se pudo crear directorio de resultado'
                );
            }

            $f = fopen($destino, 'xb');

            if ($f === false) {
                throw new RuntimeException(
                    'No se pudo guardar resultado'
                );
            }

            try {
                if (
                    fwrite($f, $contenido) !== strlen($contenido)
                ) {
                    throw new RuntimeException(
                        'Escritura incompleta del resultado'
                    );
                }
            } finally {
                fclose($f);
            }

            chmod($destino, 0440);

            $hashResultado = hash('sha256', $contenido);

            if (
                hash_file('sha256', $destino)
                !== $hashResultado
            ) {
                throw new RuntimeException(
                    'Integridad incorrecta del resultado'
                );
            }

            DB::table($tabla)->where('id', $id)->update([
                'estado' => 'CALCULADO',
                'parametros_calculo' => $this->json(
                    $resultado['parametros_calculo']
                ),
                'documentos' => count($documentos),
                'renglones' => $renglones,
                'total_impuestos' => $this->dinero($impuestos),
                'total_propietario' => $this->dinero(
                    $propietarios
                ),
                'total_comision_impresa' => $this->dinero(
                    $comisiones
                ),
                'resultado_ruta' => $relativa,
                'resultado_hash' => $hashResultado,
                'resumen' => $this->json([
                    'huellas_motor' => $huellas,
                    'hash_manifest' =>
                        $fotografia->hash_manifest,
                    'estado_evidencia' =>
                        $fotografia->estado_evidencia,
                    'estado_motor' => $resultado['estado'],
                    'avisos' => $resultado['avisos'],
                    'omitidas' => $resultado['omitidas'],
                    'publicable' => false,
                ]),
                'finalizado_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table($tabla)
                ->where('id', $id)
                ->first();

        } catch (Throwable $e) {

            DB::table($tabla)->where('id', $id)->update([
                'estado' => 'ERROR',
                'mensaje_error' => $e->getMessage(),
                'finalizado_at' => now(),
                'updated_at' => now(),
            ]);

            throw $e;

        } finally {

            if ($temporal !== null && is_dir($temporal)) {
                if (is_file($temporal.'/resultado.json')) {
                    unlink($temporal.'/resultado.json');
                }

                rmdir($temporal);
            }
        }
    }
}
