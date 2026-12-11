<?php

namespace App\Services;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ImpuestosGarantizadosPersistenciaService
{
    private const DOCUMENTOS = 'impuestos_garantizados';

    private const ITEMS = 'impuestos_garantizados_items';

    private function json(array $datos): string
    {
        return json_encode(
            $datos,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_THROW_ON_ERROR
        );
    }

    private function fecha(?string $valor): ?string
    {
        if ($valor === null || $valor === '00000000') {
            return null;
        }

        $fecha = DateTimeImmutable::createFromFormat(
            '!dmY',
            $valor
        );

        if (!$fecha || $fecha->format('dmY') !== $valor) {
            throw new RuntimeException(
                'Fecha fiscal invalida: '.$valor
            );
        }

        return $fecha->format('Y-m-d');
    }

    private function centavos(string $valor): int
    {
        if (!preg_match(
            '/^([0-9]{1,16})\.([0-9]{2})$/D',
            $valor,
            $m
        )) {
            throw new RuntimeException(
                'Importe invalido: '.$valor
            );
        }

        return (int) $m[1] * 100 + (int) $m[2];
    }

    private function resumen(int $procesoId): array
    {
        $resultado = DB::table(self::DOCUMENTOS)
            ->where('proceso_id', $procesoId)
            ->selectRaw('
                count(*) AS documentos,
                coalesce(sum(cantidad_items), 0) AS renglones,
                coalesce(sum(total_impuestos), 0) AS total_impuestos,
                coalesce(sum(total_propietario), 0) AS total_propietario,
                coalesce(sum(total_comision_impresa), 0)
                    AS total_comision_impresa
            ')
            ->first();

        $items = DB::table(self::ITEMS.' as i')
            ->join(
                self::DOCUMENTOS.' as d',
                'd.id',
                '=',
                'i.impuesto_garantizado_id'
            )
            ->where('d.proceso_id', $procesoId)
            ->count();

        return [
            'documentos' => (int) $resultado->documentos,
            'renglones' => (int) $resultado->renglones,
            'items_reales' => $items,
            'total_impuestos' =>
                (string) $resultado->total_impuestos,
            'total_propietario' =>
                (string) $resultado->total_propietario,
            'total_comision_impresa' =>
                (string) $resultado->total_comision_impresa,
        ];
    }

    private function controlar(
        object $proceso,
        array $resumen
    ): void {
        foreach ([
            'documentos',
            'renglones',
            'total_impuestos',
            'total_propietario',
            'total_comision_impresa',
        ] as $campo) {
            if (
                (string) $proceso->$campo
                !== (string) $resumen[$campo]
            ) {
                throw new RuntimeException(
                    'Diferencia de persistencia: '.$campo
                );
            }
        }

        if (
            $resumen['items_reales']
            !== $resumen['renglones']
        ) {
            throw new RuntimeException(
                'Cantidad de renglones inconsistente'
            );
        }
    }

    public function persistir(int $procesoId): array
    {
        return DB::transaction(function () use ($procesoId) {

            $proceso = DB::table(
                'impuestos_garantizados_procesos'
            )
                ->where('id', $procesoId)
                ->lockForUpdate()
                ->first();

            if (!$proceso || $proceso->estado !== 'CALCULADO') {
                throw new RuntimeException(
                    'Proceso inexistente o no calculado'
                );
            }

            $fotografia = DB::table(
                'impuestos_garantizados_fotografias'
            )
                ->where('id', $proceso->fotografia_id)
                ->first();

            if (!$fotografia) {
                throw new RuntimeException(
                    'Fotografia inexistente'
                );
            }

            $sede = DB::table('sucursales')
                ->where('id', $fotografia->sucursal_id)
                ->value('codigo');

            $esperada =
                'impuestos_garantizados/resultados/'.
                $sede.'/'.$fotografia->periodo.'/'.
                $procesoId.'/resultado.json';

            if ($proceso->resultado_ruta !== $esperada) {
                throw new RuntimeException(
                    'Ruta del resultado incompatible'
                );
            }

            $ruta = storage_path(
                'app/private/'.$esperada
            );

            if (!is_file($ruta) || is_link($ruta)) {
                throw new RuntimeException(
                    'Archivo de resultado inexistente'
                );
            }

            $contenido = file_get_contents($ruta);

            if (
                $contenido === false ||
                hash('sha256', $contenido)
                    !== $proceso->resultado_hash
            ) {
                throw new RuntimeException(
                    'Resultado alterado'
                );
            }

            $resultado = json_decode(
                $contenido,
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (
                $resultado['estado']
                    !== 'SIMULACION_NO_PUBLICABLE' ||
                $resultado['sucursal'] !== $sede ||
                $resultado['periodo'] !== $fotografia->periodo ||
                $resultado['fecha_proceso']
                    !== $fotografia->fecha_proceso ||
                $resultado['version_motor']
                    !== $proceso->version_motor
            ) {
                throw new RuntimeException(
                    'Identidad incompatible del resultado'
                );
            }

            $existentes = DB::table(self::DOCUMENTOS)
                ->where('proceso_id', $procesoId)
                ->count();

            if ($existentes > 0) {
                $resumen = $this->resumen($procesoId);
                $this->controlar($proceso, $resumen);

                return [
                    'estado' => 'YA_PERSISTIDO',
                    'proceso_id' => $procesoId,
                    ...$resumen,
                ];
            }

            $prefijo = match ($sede) {
                'SF' => '1202',
                'ST' => '2202',
                default => throw new RuntimeException(
                    'Sucursal invalida'
                ),
            };

            $documentos = $resultado['documentos'];

            foreach ($documentos as $doc) {

                $cuenta = $doc['cuenta'];

                if (
                    !preg_match('/^[0-9]{11}$/D', $cuenta) ||
                    !str_starts_with($cuenta, $prefijo)
                ) {
                    throw new RuntimeException(
                        'Cuenta incompatible: '.$cuenta
                    );
                }

                $items = $doc['items'];

                $comisiones = [];

                foreach (
                    $doc['comisiones_por_partida'] ?? []
                    as $detalle
                ) {
                    $clave = $detalle['clave_cobol'];

                    if (isset($comisiones[$clave])) {
                        throw new RuntimeException(
                            'Comision por partida duplicada'
                        );
                    }

                    $comisiones[$clave] = $detalle['conceptos'];
                }

                $totales = [
                    'total_impuestos' => 0,
                    'total_propietario' => 0,
                    'comision_neta' => 0,
                    'total_comision_iva' => 0,
                ];

                foreach ($items as $item) {

                    $totales['total_impuestos'] +=
                        $this->centavos($item['importe']);

                    $totales['total_propietario'] +=
                        $this->centavos(
                            $item['importe_propietario']
                        );

                    $totales['comision_neta'] +=
                        $this->centavos($item['comision_neta']);

                    $totales['total_comision_iva'] +=
                        $this->centavos(
                            $item['comision_impresa']
                        );
                }

                foreach ($totales as $campo => $importe) {
                    if (
                        $importe !==
                        $this->centavos($doc[$campo])
                    ) {
                        throw new RuntimeException(
                            'Diferencia en sumatoria: '.
                            $cuenta.' '.$campo
                        );
                    }
                }

                $origen = $doc;
                unset(
                    $origen['items'],
                    $origen['comisiones_por_partida'],
                    $origen['simulacion_contable']
                );

                $origen['resultado_hash'] =
                    $proceso->resultado_hash;

                $documentoId = DB::table(self::DOCUMENTOS)
                    ->insertGetId([
                        'proceso_id' => $procesoId,
                        'cuenta' => $cuenta,
                        'propietario' => $doc['propietario'],

                        'numero_comprobante' => null,
                        'numero_referencia_cobol' => null,

                        'tipo_iva' => $doc['tipo_iva'],
                        'tasa_comision' => $doc['comision_tasa'],

                        'cuenta_especial_sin_debito' =>
                            $doc['cuenta_especial_sin_debito'],

                        'total_impuestos' =>
                            $doc['total_impuestos'],

                        'total_propietario' =>
                            $doc['total_propietario'],

                        'comision_neta' =>
                            $doc['comision_neta'],

                        'total_comision_impresa' =>
                            $doc['total_comision_iva'],

                        'cantidad_items' => count($items),

                        'simulacion_contable' => $this->json(
                            $doc['simulacion_contable']
                        ),

                        'estado_publicacion' => 'NO_PUBLICADO',

                        'datos_origen' => $this->json($origen),

                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                foreach ($items as $orden => $item) {

                    $clave = $item['clave_cobol'];

                    if (
                        strlen($clave) !== 21 ||
                        !array_key_exists($clave, $comisiones)
                    ) {
                        throw new RuntimeException(
                            'Partida sin trazabilidad: '.$clave
                        );
                    }

                    $periodoFiscal = explode(
                        '/',
                        $item['periodo'],
                        2
                    );

                    if (
                        count($periodoFiscal) !== 2 ||
                        !preg_match(
                            '/^[0-9]{2}$/D',
                            $periodoFiscal[0]
                        ) ||
                        !preg_match(
                            '/^[0-9]{4}$/D',
                            $periodoFiscal[1]
                        )
                    ) {
                        throw new RuntimeException(
                            'Periodo fiscal incompatible'
                        );
                    }

                    DB::table(self::ITEMS)->insert([
                        'impuesto_garantizado_id' =>
                            $documentoId,

                        'orden' => $orden + 1,

                        'clave_fiscal' => $clave,
                        'tipo_impuesto' => substr($clave, 0, 2),
                        'concepto' => $item['tipo'],
                        'partida' => $item['partida'],
                        'inmueble' => $item['inmueble'],

                        'cuota' => $periodoFiscal[0],

                        'anio_fiscal' =>
                            (int) $periodoFiscal[1] ?: null,

                        'fecha_desde' => $this->fecha(
                            $item['desde_origen']
                        ),

                        'fecha_hasta' => $this->fecha(
                            $item['hasta_origen']
                        ),

                        'fecha_vencimiento' => $this->fecha(
                            $item['vencimiento_origen'] ?? null
                        ),

                        'importe_nominal' => $item['importe'],

                        'porcentaje_propietario' =>
                            $item['porcentaje_propietario'],

                        'importe_propietario' =>
                            $item['importe_propietario'],

                        'comision_neta' =>
                            $item['comision_neta'],

                        'iva_comision' =>
                            $item['iva_comision'],

                        'comision_impresa' =>
                            $item['comision_impresa'],

                        'distribuciones' => $this->json(
                            $item['distribuciones']
                        ),

                        'comisiones_por_concepto' => $this->json(
                            $comisiones[$clave]
                        ),

                        'datos_origen' => $this->json($item),

                        'created_at' => now(),
                    ]);
                }
            }

            $resumen = $this->resumen($procesoId);
            $this->controlar($proceso, $resumen);

            return [
                'estado' => 'PERSISTIDO',
                'proceso_id' => $procesoId,
                ...$resumen,
            ];
        });
    }
}
