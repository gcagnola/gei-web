<?php

namespace App\Services;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ImpuestosGarantizadosFotografiaService
{
    public const ARCHIVOS = [
        'MAEPART.TXT',
        'NOVPART.TXT',
        'IMPACAR.TXT',
        'INQUILINO.TXT',
        'PROPIETAR.TXT',
        'INQREDONDE',
        'INQIVA',
        'TABLACOD',
    ];

    private const BASE = 'impuestos_garantizados/fotografias';

    private function json(array $datos): string
    {
        return json_encode(
            $datos,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_THROW_ON_ERROR
        );
    }

    public function registrar(
        string $sede,
        string $fecha,
        string $directorio,
        string $origen = 'RECONSTRUIDA',
        array $procedencia = []
    ): object {
        if (!in_array($sede, ['SF', 'ST'], true)) {
            throw new RuntimeException('Sucursal invalida');
        }

        $dia = DateTimeImmutable::createFromFormat('!Y-m-d', $fecha);

        if (!$dia || $dia->format('Y-m-d') !== $fecha) {
            throw new RuntimeException('Fecha invalida');
        }

        if (!in_array(
            $origen,
            ['ORIGINAL', 'RECONSTRUIDA', 'SINTETICA'],
            true
        )) {
            throw new RuntimeException('Origen invalido');
        }

        $periodo = $dia->format('Ym');

        $sucursal = DB::table('sucursales')
            ->where('codigo', $sede)
            ->first();

        if (!$sucursal) {
            throw new RuntimeException('Sucursal inexistente');
        }

        $manifest = [
            'version' => 1,
            'sucursal' => $sede,
            'periodo' => $periodo,
            'fecha_proceso' => $fecha,
            'origen' => $origen,
            'estado_evidencia' => 'NO_CERTIFICADA',
            'procedencia' => $procedencia,
            'archivos' => [],
        ];

        foreach (self::ARCHIVOS as $nombre) {
            $ruta = $directorio.'/'.$nombre;

            if (
                !is_file($ruta) ||
                is_link($ruta) ||
                !is_readable($ruta)
            ) {
                throw new RuntimeException(
                    'Archivo ausente o inaccesible: '.$nombre
                );
            }

            $hash = hash_file('sha256', $ruta);
            $bytes = filesize($ruta);

            if ($hash === false || $bytes === false) {
                throw new RuntimeException(
                    'No se pudo identificar '.$nombre
                );
            }

            $manifest['archivos'][$nombre] = [
                'bytes' => $bytes,
                'sha256' => $hash,
            ];
        }

        $json = $this->json($manifest);
        $hashManifest = hash('sha256', $json);

        $relativa = self::BASE.'/'.$sede.'/'.$periodo.'/'.$hashManifest;

        $destino = storage_path('app/private/'.$relativa);
        $padre = dirname($destino);

        if (
            !is_dir($padre) &&
            !mkdir($padre, 0750, true) &&
            !is_dir($padre)
        ) {
            throw new RuntimeException(
                'No se pudo crear almacenamiento fiscal'
            );
        }

        $lock = fopen($padre.'/.registro.lock', 'c');

        if ($lock === false) {
            throw new RuntimeException(
                'No se pudo abrir bloqueo fiscal'
            );
        }

        $temporal = null;

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException(
                    'No se pudo obtener bloqueo fiscal'
                );
            }

            $existente = DB::table(
                'impuestos_garantizados_fotografias'
            )
                ->where('sucursal_id', $sucursal->id)
                ->where('fecha_proceso', $fecha)
                ->where('hash_manifest', $hashManifest)
                ->first();

            if ($existente) {
                $this->verificar($existente);

                return $existente;
            }

            if (!is_dir($destino)) {
                $temporal = $padre.'/.tmp-'.Str::uuid();

                if (!mkdir($temporal, 0750)) {
                    throw new RuntimeException(
                        'No se pudo crear directorio temporal'
                    );
                }

                foreach (self::ARCHIVOS as $nombre) {
                    $entrada = $directorio.'/'.$nombre;
                    $salida = $temporal.'/'.$nombre;

                    if (!copy($entrada, $salida)) {
                        throw new RuntimeException(
                            'Error copiando '.$nombre
                        );
                    }

                    chmod($salida, 0440);

                    if (
                        hash_file('sha256', $salida)
                        !== $manifest['archivos'][$nombre]['sha256']
                    ) {
                        throw new RuntimeException(
                            'Archivo alterado durante copia: '.$nombre
                        );
                    }
                }

                if (
                    file_put_contents(
                        $temporal.'/manifest.json',
                        $json
                    ) === false
                ) {
                    throw new RuntimeException(
                        'Error escribiendo manifiesto'
                    );
                }

                chmod($temporal.'/manifest.json', 0440);

                if (!rename($temporal, $destino)) {
                    throw new RuntimeException(
                        'No se pudo consolidar fotografia'
                    );
                }

                $temporal = null;

                chmod($destino, 0550);
            }

            $this->verificarDirectorio(
                $destino,
                $hashManifest
            );

            return DB::transaction(function () use (
                $sucursal,
                $periodo,
                $fecha,
                $origen,
                $relativa,
                $hashManifest,
                $json
            ) {
                $id = DB::table(
                    'impuestos_garantizados_fotografias'
                )->insertGetId([
                    'sucursal_id' => $sucursal->id,
                    'periodo' => $periodo,
                    'fecha_proceso' => $fecha,
                    'origen' => $origen,
                    'estado_evidencia' => 'NO_CERTIFICADA',
                    'capturada_at' => null,
                    'ruta_privada' => $relativa,
                    'hash_manifest' => $hashManifest,
                    'manifest' => $json,
                    'created_at' => now(),
                ]);

                return DB::table(
                    'impuestos_garantizados_fotografias'
                )->where('id', $id)->first();
            });
        } finally {
            if ($temporal !== null && is_dir($temporal)) {
                foreach (glob($temporal.'/*') ?: [] as $archivo) {
                    unlink($archivo);
                }

                rmdir($temporal);
            }

            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function verificarDirectorio(
        string $directorio,
        string $hashManifest
    ): array {
        $rutaManifest = $directorio.'/manifest.json';

        if (
            !is_file($rutaManifest) ||
            is_link($rutaManifest)
        ) {
            throw new RuntimeException(
                'Manifiesto fiscal inexistente'
            );
        }

        $json = file_get_contents($rutaManifest);

        if (
            $json === false ||
            hash('sha256', $json) !== $hashManifest
        ) {
            throw new RuntimeException(
                'Manifiesto fiscal alterado'
            );
        }

        $manifest = json_decode(
            $json,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        foreach (self::ARCHIVOS as $nombre) {
            $ruta = $directorio.'/'.$nombre;
            $esperado = $manifest['archivos'][$nombre] ?? null;

            if (
                !$esperado ||
                !is_file($ruta) ||
                is_link($ruta) ||
                filesize($ruta) !== $esperado['bytes'] ||
                hash_file('sha256', $ruta) !== $esperado['sha256']
            ) {
                throw new RuntimeException(
                    'Integridad fiscal incorrecta: '.$nombre
                );
            }
        }

        return $manifest;
    }

    public function verificar(object $fotografia): array
    {
        if (
            !preg_match(
                '#^impuestos_garantizados/fotografias/'
                .'(SF|ST)/[0-9]{6}/[0-9a-f]{64}$#D',
                $fotografia->ruta_privada
            )
        ) {
            throw new RuntimeException(
                'Ruta fiscal invalida'
            );
        }

        $directorio = storage_path(
            'app/private/'.$fotografia->ruta_privada
        );

        $manifest = $this->verificarDirectorio(
            $directorio,
            $fotografia->hash_manifest
        );

        return [
            'estado' => 'INTEGRIDAD_OK',
            'fotografia_id' => $fotografia->id,
            'archivos_verificados' => count(self::ARCHIVOS),
            'hash_manifest' => $fotografia->hash_manifest,
            'manifest' => $manifest,
        ];
    }
}
