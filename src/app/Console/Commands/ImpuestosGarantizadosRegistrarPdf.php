<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ImpuestosGarantizadosRegistrarPdf extends Command
{
    protected $signature = 'impuestos-garantizados:registrar-pdf
        {proceso : ID del proceso}
        {lote : SHA-256 identificador del lote PDF}';

    protected $description =
        'Registra PDF autonomos verificando integridad e identidad';

    public function handle(): int
    {
        if (!config('fiscal.impuestos_garantizados_autonomos', false)) {
            $this->error('Motor documental autonomo deshabilitado');
            return self::FAILURE;
        }

        try {

            $id = (string) $this->argument('proceso');
            $lote = (string) $this->argument('lote');

            if (
                !ctype_digit($id) ||
                (int) $id < 1 ||
                !preg_match('/^[0-9a-f]{64}$/D', $lote)
            ) {
                throw new RuntimeException(
                    'Identificadores invalidos'
                );
            }

            $resultado = DB::transaction(
                function () use ($id, $lote) {

                    $p = DB::table(
                        'impuestos_garantizados_procesos'
                    )
                        ->where('id', $id)
                        ->lockForUpdate()
                        ->first();

                    if (!$p || $p->estado !== 'CALCULADO') {
                        throw new RuntimeException(
                            'Proceso no calculado'
                        );
                    }

                    $f = DB::table(
                        'impuestos_garantizados_fotografias'
                    )->where('id', $p->fotografia_id)->first();

                    if (!$f) {
                        throw new RuntimeException(
                            'Fotografia inexistente'
                        );
                    }

                    $sede = DB::table('sucursales')
                        ->where('id', $f->sucursal_id)
                        ->value('codigo');

                    if (!in_array($sede, ['SF', 'ST'], true)) {
                        throw new RuntimeException(
                            'Sucursal incompatible'
                        );
                    }

                    $relativa =
                        'impuestos_garantizados/comprobantes/'.
                        $sede.'/'.$f->periodo.'/'.$id.'/'.$lote;

                    $directorio = storage_path(
                        'app/private/'.$relativa
                    );

                    $rutaManifest = $directorio.'/manifest.json';

                    if (
                        !is_file($rutaManifest) ||
                        is_link($rutaManifest)
                    ) {
                        throw new RuntimeException(
                            'Manifiesto inexistente o incompatible'
                        );
                    }

                    $contenido = file_get_contents($rutaManifest);

                    if ($contenido === false) {
                        throw new RuntimeException(
                            'No se pudo leer el manifiesto'
                        );
                    }

                    $hashManifest = hash('sha256', $contenido);

                    $manifest = json_decode(
                        $contenido,
                        true,
                        512,
                        JSON_THROW_ON_ERROR
                    );

                    $identidad = $manifest['identidad'];

                    if (
                        $identidad['sucursal'] !== $sede ||
                        $identidad['periodo'] !== $f->periodo ||
                        (int) $identidad['proceso_id'] !== (int) $id ||
                        $identidad['publicable'] !== false ||
                        $identidad['resultado_motor_sha256']
                            !== $p->resultado_hash ||
                        $manifest['estado']
                            !== 'SIMULACION_NO_PUBLICABLE'
                    ) {
                        throw new RuntimeException(
                            'Identidad del lote incompatible'
                        );
                    }

                    $resultadoMotor = storage_path(
                        'app/private/'.$p->resultado_ruta
                    );

                    if (
                        !is_file($resultadoMotor) ||
                        hash_file('sha256', $resultadoMotor)
                            !== $p->resultado_hash
                    ) {
                        throw new RuntimeException(
                            'Resultado del motor alterado'
                        );
                    }

                    $documentos = DB::table(
                        'impuestos_garantizados'
                    )
                        ->where('proceso_id', $id)
                        ->lockForUpdate()
                        ->get();

                    if (
                        $documentos->count() !==
                        (int) $p->documentos
                    ) {
                        throw new RuntimeException(
                            'Documentos incompletos'
                        );
                    }

                    $excepciones = DB::table(
                        'impuestos_garantizados_excepciones'
                    )
                        ->where('sucursal_id', $f->sucursal_id)
                        ->where('periodo', $f->periodo)
                        ->where('accion', 'EXCLUIR_PUBLICACION')
                        ->whereNull('revocada_at')
                        ->pluck('cuenta')
                        ->all();

                    $esperados = [];
                    $excluidos = [];

                    foreach ($documentos as $doc) {

                        if (
                            $doc->estado_publicacion === 'EXCLUIDO' ||
                            in_array(
                                $doc->cuenta,
                                $excepciones,
                                true
                            )
                        ) {
                            $excluidos[] = $doc->cuenta;
                            continue;
                        }

                        if (
                            $doc->estado_publicacion !== 'NO_PUBLICADO' ||
                            $doc->numero_comprobante === null
                        ) {
                            throw new RuntimeException(
                                'Documento incompatible'
                            );
                        }

                        $numeroValido = DB::table(
                            'impuestos_garantizados_numeraciones'
                        )
                            ->where('numero', $doc->numero_comprobante)
                            ->where('cuenta', $doc->cuenta)
                            ->where('sucursal_id', $f->sucursal_id)
                            ->where('periodo', $f->periodo)
                            ->exists();

                        if (!$numeroValido) {
                            throw new RuntimeException(
                                'Numeracion incompatible'
                            );
                        }

                        $esperados[$doc->cuenta] = $doc;
                    }

                    $excluidosManifest = $manifest['excluidos'];

                    sort($excluidos);
                    sort($excluidosManifest);

                    if ($excluidos !== $excluidosManifest) {
                        throw new RuntimeException(
                            'Exclusiones incompatibles'
                        );
                    }

                    if (
                        count($manifest['pdf']) !==
                        count($esperados)
                    ) {
                        throw new RuntimeException(
                            'Cantidad de PDF incompatible'
                        );
                    }

                    $nuevos = 0;
                    $existentes = 0;
                    $controlados = [];

                    foreach ($manifest['pdf'] as $pdf) {

                        $cuenta = $pdf['cuenta'];

                        if (
                            !isset($esperados[$cuenta]) ||
                            isset($controlados[$cuenta])
                        ) {
                            throw new RuntimeException(
                                'Cuenta duplicada o no autorizada: '.
                                $cuenta
                            );
                        }

                        $doc = $esperados[$cuenta];

                        $nombre = sprintf(
                            'IG-%s-%s-%08d.pdf',
                            $sede,
                            $f->periodo,
                            $doc->numero_comprobante
                        );

                        if ($pdf['archivo'] !== $nombre) {
                            throw new RuntimeException(
                                'Nombre de PDF incompatible'
                            );
                        }

                        if (
                            (int) $pdf['items'] !==
                            (int) $doc->cantidad_items
                        ) {
                            throw new RuntimeException(
                                'Cantidad de renglones incompatible'
                            );
                        }

                        foreach ([
                            'total_impuestos',
                            'total_propietario',
                            'total_comision_impresa',
                        ] as $campo) {
                            if (
                                (string) $pdf[$campo] !==
                                (string) $doc->$campo
                            ) {
                                throw new RuntimeException(
                                    'Importe incompatible: '.
                                    $cuenta.' '.$campo
                                );
                            }
                        }

                        $ruta = $directorio.'/'.$nombre;

                        if (!is_file($ruta) || is_link($ruta)) {
                            throw new RuntimeException(
                                'PDF inexistente: '.$nombre
                            );
                        }

                        $hash = hash_file('sha256', $ruta);
                        $bytes = filesize($ruta);

                        if (
                            $hash !== $pdf['sha256'] ||
                            $bytes === false ||
                            $bytes < 1 ||
                            file_get_contents(
                                $ruta,
                                false,
                                null,
                                0,
                                5
                            ) !== '%PDF-'
                        ) {
                            throw new RuntimeException(
                                'PDF alterado: '.$nombre
                            );
                        }

                        $datos = [
                            'impuesto_garantizado_id' => $doc->id,
                            'ruta_privada' => $relativa.'/'.$nombre,
                            'sha256' => $hash,
                            'bytes' => $bytes,
                            'hash_lote' => $lote,
                            'hash_manifest' => $hashManifest,
                            'estado' => 'SIMULACION_NO_PUBLICABLE',
                        ];

                        $tabla = 'impuestos_garantizados_pdfs';

                        $previo = DB::table($tabla)
                            ->where(
                                'impuesto_garantizado_id',
                                $doc->id
                            )
                            ->where('hash_lote', $lote)
                            ->first();

                        if ($previo) {

                            foreach ($datos as $campo => $valor) {
                                if (
                                    (string) $previo->$campo !==
                                    (string) $valor
                                ) {
                                    throw new RuntimeException(
                                        'Registro previo incompatible'
                                    );
                                }
                            }

                            $existentes++;

                        } else {

                            DB::table($tabla)->insert([
                                ...$datos,
                                'created_at' => now(),
                            ]);

                            $nuevos++;
                        }

                        $controlados[$cuenta] = $nombre;
                    }

                    $archivos = array_map(
                        'basename',
                        glob($directorio.'/*.pdf') ?: []
                    );

                    $nombresEsperados = array_values($controlados);

                    sort($archivos);
                    sort($nombresEsperados);

                    if ($archivos !== $nombresEsperados) {
                        throw new RuntimeException(
                            'Archivos inesperados en el lote'
                        );
                    }

                    return [
                        'proceso_id' => $id,
                        'sucursal' => $sede,
                        'periodo' => $f->periodo,
                        'pdf_verificados' => count($controlados),
                        'registros_nuevos' => $nuevos,
                        'registros_existentes' => $existentes,
                        'excluidos' => count($excluidos),
                        'publicados' => 0,
                        'sha256_manifest' => $hashManifest,
                    ];
                }
            );

            $filas = [];

            foreach ($resultado as $campo => $valor) {
                $filas[] = [$campo, (string) $valor];
            }

            $this->table(['Campo', 'Valor'], $filas);

            $this->info('REGISTRO DOCUMENTAL: OK');

            return self::SUCCESS;

        } catch (Throwable $e) {

            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
