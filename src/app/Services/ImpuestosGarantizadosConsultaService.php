<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ImpuestosGarantizadosConsultaService
{
    // GEI_IG_ACCESO_PRUEBA: exclusivamente usuario autorizado.
    private const USUARIO_PRUEBA = 'gcagnola';

    public function puedeConsultar(mixed $usuario): bool
    {
        return config('fiscal.impuestos_garantizados_autonomos', false)
            && $usuario instanceof \App\Models\Usuario
            && $usuario->activo
            && $usuario->nombre_usuario === self::USUARIO_PRUEBA
            && $usuario->perfil?->puedeVerModulo('ARCHIVO_CLIENTES');
    }

    private function consulta(): Builder
    {
        return DB::table('impuestos_garantizados_pdfs as pdf')
            ->join(
                'impuestos_garantizados as d',
                'd.id',
                '=',
                'pdf.impuesto_garantizado_id'
            )
            ->join(
                'impuestos_garantizados_procesos as p',
                'p.id',
                '=',
                'd.proceso_id'
            )
            ->join(
                'impuestos_garantizados_fotografias as f',
                'f.id',
                '=',
                'p.fotografia_id'
            )
            ->join(
                'sucursales as s',
                's.id',
                '=',
                'f.sucursal_id'
            )
            ->join(
                'impuestos_garantizados_numeraciones as n',
                function ($join) {
                    $join->on('n.numero', '=', 'd.numero_comprobante')
                        ->on('n.cuenta', '=', 'd.cuenta')
                        ->on('n.sucursal_id', '=', 'f.sucursal_id')
                        ->on('n.periodo', '=', 'f.periodo');
                }
            )
            ->where('p.estado', 'CALCULADO')
            ->where('d.estado_publicacion', 'NO_PUBLICADO')
            ->where('pdf.estado', 'SIMULACION_NO_PUBLICABLE')
            ->where(function ($q) {
                $q->where(function ($sf) {
                    $sf->where('s.codigo', 'SF')
                        ->where('d.cuenta', 'like', '1202%');
                })->orWhere(function ($st) {
                    $st->where('s.codigo', 'ST')
                        ->where('d.cuenta', 'like', '2202%');
                });
            })
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')
                    ->from('impuestos_garantizados_excepciones as e')
                    ->whereColumn('e.sucursal_id', 'f.sucursal_id')
                    ->whereColumn('e.periodo', 'f.periodo')
                    ->whereColumn('e.cuenta', 'd.cuenta')
                    ->where('e.accion', 'EXCLUIR_PUBLICACION')
                    ->whereNull('e.revocada_at');
            })
            ->select([
                'pdf.id as pdf_id',
                'pdf.ruta_privada',
                'pdf.sha256',
                'pdf.bytes',
                'pdf.hash_lote',
                'pdf.hash_manifest',
                'pdf.estado as estado_pdf',
                'd.id as documento_id',
                'd.cuenta',
                'd.propietario',
                'd.numero_comprobante',
                'd.numero_referencia_cobol',
                'd.total_impuestos',
                'd.total_propietario',
                'd.total_comision_impresa',
                'd.cantidad_items',
                'p.id as proceso_id',
                'p.version_motor',
                'f.periodo',
                'f.fecha_proceso',
                'f.origen',
                'f.estado_evidencia',
                's.codigo as sede',
            ]);
    }

    /**
     * Las cuentas deben proceder del maestro operativo autorizado.
     * Nunca se buscan documentos por nombre o CUIT.
     */
    public function porCuentas(
        array $cuentas,
        string $periodo
    ): Collection {
        $cuentas = array_values(array_unique(array_filter(
            $cuentas,
            static fn ($cuenta) =>
                preg_match(
                    '/^(1202|2202)[0-9]{7}$/D',
                    (string) $cuenta
                ) === 1
        )));

        if (
            $cuentas === [] ||
            preg_match(
                '/^(19|20)[0-9]{2}(0[1-9]|1[0-2])$/D',
                $periodo
            ) !== 1
        ) {
            return collect();
        }

        return $this->consulta()
            ->whereIn('d.cuenta', $cuentas)
            ->where('f.periodo', $periodo)
            ->orderBy('d.cuenta')
            ->orderByDesc('p.id')
            ->orderByDesc('pdf.id')
            ->get();
    }

    public function buscarPdf(int $id): ?object
    {
        return $this->consulta()
            ->where('pdf.id', $id)
            ->first();
    }

    public function rutaVerificada(object $doc): ?string
    {
        $nombre = sprintf(
            'IG-%s-%s-%08d.pdf',
            $doc->sede,
            $doc->periodo,
            $doc->numero_comprobante
        );

        if (
            preg_match(
                '/^[a-f0-9]{64}$/D',
                $doc->hash_lote
            ) !== 1
        ) {
            return null;
        }

        $relativa =
            'impuestos_garantizados/comprobantes/'.
            $doc->sede.'/'.$doc->periodo.'/'.
            $doc->proceso_id.'/'.$doc->hash_lote.'/'.$nombre;

        if ($doc->ruta_privada !== $relativa) {
            return null;
        }

        $base = realpath(storage_path(
            'app/private/impuestos_garantizados/comprobantes'
        ));

        $archivo = storage_path('app/private/'.$relativa);

        if (is_link($archivo)) {
            return null;
        }

        $ruta = realpath($archivo);

        if (
            !$base ||
            !$ruta ||
            !str_starts_with($ruta, $base.DIRECTORY_SEPARATOR) ||
            !is_file($ruta) ||
            !is_readable($ruta)
        ) {
            return null;
        }

        $manifest = dirname($ruta).'/manifest.json';

        if (
            !is_file($manifest) ||
            is_link($manifest) ||
            hash_file('sha256', $manifest) !== $doc->hash_manifest
        ) {
            return null;
        }

        if (
            (int) filesize($ruta) !== (int) $doc->bytes ||
            hash_file('sha256', $ruta) !== $doc->sha256
        ) {
            return null;
        }

        return $ruta;
    }
}
