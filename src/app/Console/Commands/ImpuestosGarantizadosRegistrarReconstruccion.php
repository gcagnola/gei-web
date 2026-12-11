<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ImpuestosGarantizadosRegistrarReconstruccion extends Command
{
    protected $signature =
        'impuestos-garantizados:registrar-reconstruccion
        {periodo}
        {lote}';

    protected $description =
        'Registra comprobantes historicos reconstruidos no publicables';

    public function handle(): int
    {
        if (!config('fiscal.impuestos_garantizados_autonomos', false)) {
            $this->error('Motor documental autonomo deshabilitado');
            return self::FAILURE;
        }

        $periodo = (string) $this->argument('periodo');
        $lote = (string) $this->argument('lote');

        if (
            !preg_match('/^(19|20)[0-9]{2}(0[1-9]|1[0-2])$/D', $periodo)
            || !preg_match('/^[a-f0-9]{64}$/D', $lote)
        ) {
            throw new RuntimeException('Periodo o lote invalido');
        }

        $relativa =
            'impuestos_garantizados/reconstrucciones/ST/'.
            $periodo.'/'.$lote;

        $dir = storage_path('app/private/'.$relativa);

        $archivo = $dir.'/manifest.json';
        $entrada = $dir.'/reconstruccion.json';

        foreach ([$archivo, $entrada] as $ruta) {
            if (!is_file($ruta) || is_link($ruta)) {
                throw new RuntimeException('Fuente inexistente o invalida');
            }
        }

        $manifest = json_decode(
            file_get_contents($archivo),
            true, 512, JSON_THROW_ON_ERROR
        );

        $datos = json_decode(
            file_get_contents($entrada),
            true, 512, JSON_THROW_ON_ERROR
        );

        $identidad = $manifest['identidad'];

        if (
            $manifest['estado'] !== 'RECONSTRUCCION_NO_PUBLICABLE'
            || $datos['estado'] !== 'RECONSTRUCCION_NO_PUBLICABLE'
            || $identidad['sucursal'] !== 'ST'
            || $identidad['periodo'] !== $periodo
            || $datos['sucursal'] !== 'ST'
            || $datos['periodo'] !== $periodo
            || hash_file('sha256', $entrada) !== $identidad['entrada_sha256']
        ) {
            throw new RuntimeException('Identidad incompatible');
        }

        ksort($identidad);

        $partes = [];

        foreach ($identidad as $k => $v) {
            $partes[] = json_encode($k).': '.json_encode($v);
        }

        if (hash('sha256', '{'.implode(', ', $partes).'}') !== $lote) {
            throw new RuntimeException('Hash de lote incompatible');
        }

        if (($datos['modalidad'] ?? null) === 'PARCIAL') {

            $evidencia = $dir.'/CTACTEPRO-lote.txt';

            $meta = $manifest['evidencia_contable'] ?? [];

            if (
                !is_file($evidencia)
                || is_link($evidencia)
                || ($meta['archivo'] ?? null) !== 'CTACTEPRO-lote.txt'
                || hash_file('sha256', $evidencia) !== ($meta['sha256'] ?? null)
                || ($meta['movimientos'] ?? null) !== $datos['cantidad_movimientos']
                || ($meta['correlativo_desde'] ?? null) !== $datos['correlativo_desde']
                || ($meta['correlativo_hasta'] ?? null) !== $datos['correlativo_hasta']
            ) {
                throw new RuntimeException('Evidencia contable incompatible');
            }

            $huellas = [];

            foreach ($datos['fuentes'] as $ruta => $digest) {
                if (basename($ruta) === "CTACTEPRO-ST-{$periodo}.txt") {
                    $huellas[] = $digest;
                }
            }

            if ($huellas !== [$meta['sha256']]) {
                throw new RuntimeException('Huella de evidencia incompatible');
            }
        }

        $hashManifest = hash_file('sha256', $archivo);

        $documentos = collect($datos['documentos'])->keyBy('cuenta');

        if (
            $documentos->count() !== count($datos['documentos'])
            || $documentos->count() !== count($manifest['pdf'])
        ) {
            throw new RuntimeException('Cantidad de documentos incompatible');
        }

        $sucursal = DB::table('sucursales')
            ->where('codigo', 'ST')
            ->first();

        if (!$sucursal) {
            throw new RuntimeException('Sucursal inexistente');
        }

        DB::transaction(function () use (
            $periodo, $lote, $relativa, $dir,
            $manifest, $datos, $documentos,
            $hashManifest, $sucursal
        ) {
            DB::statement(
                'LOCK TABLE impuestos_garantizados_reconstrucciones
                 IN SHARE ROW EXCLUSIVE MODE'
            );

            $insertados = 0;
            $existentes = 0;
            $procesados = [];

            foreach ($manifest['pdf'] as $pdf) {

                $cuenta = $pdf['cuenta'];
                $d = $documentos->get($cuenta);
                $nombre = "RH-ST-{$periodo}-{$cuenta}.pdf";
                $ruta = $dir.'/'.$nombre;

                if (
                    !preg_match('/^2202[0-9]{7}$/D', $cuenta)
                    || !$d
                    || isset($procesados[$cuenta])
                    || $d['sede'] !== 'ST'
                    || $d['periodo'] !== $periodo
                    || $d['publicable'] !== false
                    || $pdf['archivo'] !== $nombre
                    || $pdf['items'] !== count($d['items'])
                    || $pdf['propietario'] !== $d['propietario']
                    || $pdf['total_impuestos'] !== $d['total_impuestos']
                    || $pdf['total_propietario'] !== $d['total_propietario_reconstruido']
                    || $pdf['comision_contabilizada'] !== $d['codigo22']
                    || !is_file($ruta)
                    || is_link($ruta)
                    || filesize($ruta) !== $pdf['bytes']
                    || hash_file('sha256', $ruta) !== $pdf['sha256']
                    || file_get_contents($ruta, false, null, 0, 5) !== '%PDF-'
                ) {
                    throw new RuntimeException(
                        'Documento incompatible: '.$cuenta
                    );
                }

                $modalidad = $d['modalidad'] ?? 'DETALLADA';

                if (
                    !in_array($modalidad, ['DETALLADA', 'PARCIAL'], true)
                    || ($pdf['modalidad'] ?? 'DETALLADA') !== $modalidad
                    || (
                        $modalidad === 'PARCIAL'
                        && (
                            $d['total_impuestos'] !== null
                            || count($d['items']) !== 0
                            || ($datos['modalidad'] ?? null) !== 'PARCIAL'
                        )
                    )
                    || (
                        $modalidad === 'DETALLADA'
                        && (
                            $d['total_impuestos'] === null
                            || count($d['items']) === 0
                        )
                    )
                ) {
                    throw new RuntimeException('Modalidad incompatible');
                }

                $procesados[$cuenta] = true;

                $existente = DB::table(
                    'impuestos_garantizados_reconstrucciones'
                )
                    ->where('sucursal_id', $sucursal->id)
                    ->where('periodo', $periodo)
                    ->where('cuenta', $cuenta)
                    ->first();

                if ($existente) {

                    if (
                        $existente->sha256 !== $pdf['sha256']
                        || $existente->hash_lote !== $lote
                        || $existente->hash_manifest !== $hashManifest
                        || $existente->ruta_privada !== $relativa.'/'.$nombre
                    ) {
                        throw new RuntimeException(
                            'Ya existe otro comprobante: '.$cuenta
                        );
                    }

                    $existentes++;
                    continue;
                }

                DB::table(
                    'impuestos_garantizados_reconstrucciones'
                )->insert([
                    'sucursal_id' => $sucursal->id,
                    'periodo' => $periodo,
                    'cuenta' => $cuenta,
                    'propietario' => $d['propietario'],
                    'fecha_proceso' => $d['fecha_proceso'],
                    'fecha_corte' => $d['fecha_corte'],
                    'fecha_liquidacion' => $d['fecha_liquidacion'],
                    'modalidad' => $modalidad,
                    'cantidad_items' => count($d['items']),
                    'total_impuestos' => $d['total_impuestos'],
                    'total_propietario' => $d['total_propietario_reconstruido'],
                    'comision_contabilizada' => $d['codigo22'],
                    'percepcion_contabilizada' => $d['codigo27'],
                    'ruta_privada' => $relativa.'/'.$nombre,
                    'sha256' => $pdf['sha256'],
                    'bytes' => $pdf['bytes'],
                    'hash_lote' => $lote,
                    'hash_manifest' => $hashManifest,
                    'estado' => 'RECONSTRUCCION_NO_PUBLICABLE',
                    'datos_origen' => json_encode([
                        'documento' => $d,
                        'fuentes' => $datos['fuentes'],
                        'identidad_lote' => $manifest['identidad'],
                        'parametros_reconstruccion' =>
                            $datos['parametros_reconstruccion'] ?? null,
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'created_at' => now(),
                ]);

                $insertados++;
            }

            $this->info(
                "$periodo | INSERTADOS: $insertados | EXISTENTES: $existentes"
            );
        });

        return self::SUCCESS;
    }
}
