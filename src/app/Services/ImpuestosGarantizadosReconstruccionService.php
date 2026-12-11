<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ImpuestosGarantizadosReconstruccionService
{
    private function consulta(): Builder
    {
        return DB::table(
            'impuestos_garantizados_reconstrucciones as r'
        )
            ->join('sucursales as s', 's.id', '=', 'r.sucursal_id')
            ->where('s.codigo', 'ST')
            ->where('r.cuenta', 'like', '2202%')
            ->where('r.estado', 'RECONSTRUCCION_NO_PUBLICABLE')
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')
                    ->from('impuestos_garantizados_excepciones as e')
                    ->whereColumn('e.sucursal_id', 'r.sucursal_id')
                    ->whereColumn('e.periodo', 'r.periodo')
                    ->whereColumn('e.cuenta', 'r.cuenta')
                    ->where('e.accion', 'EXCLUIR_PUBLICACION')
                    ->whereNull('e.revocada_at');
            })
            ->select('r.*');
    }

    public function porCuentas(
        array $cuentas,
        string $periodo
    ): Collection {

        if ($cuentas === []) {
            return collect();
        }

        return $this->consulta()
            ->whereIn('r.cuenta', $cuentas)
            ->where('r.periodo', $periodo)
            ->orderBy('r.cuenta')
            ->orderByDesc('r.id')
            ->get();
    }

    public function buscar(int $id): ?object
    {
        return $this->consulta()
            ->where('r.id', $id)
            ->first();
    }

    public function rutaVerificada(object $doc): ?string
    {
        if (
            !preg_match('/^2202[0-9]{7}$/D', $doc->cuenta)
            || !preg_match('/^[a-f0-9]{64}$/D', $doc->hash_lote)
            || !preg_match(
                '/^(19|20)[0-9]{2}(0[1-9]|1[0-2])$/D',
                $doc->periodo
            )
        ) {
            return null;
        }

        $nombre = sprintf(
            'RH-ST-%s-%s.pdf',
            $doc->periodo,
            $doc->cuenta
        );

        $relativa =
            'impuestos_garantizados/reconstrucciones/ST/'.
            $doc->periodo.'/'.$doc->hash_lote.'/'.$nombre;

        if ($relativa !== $doc->ruta_privada) {
            return null;
        }

        $base = realpath(storage_path(
            'app/private/impuestos_garantizados/reconstrucciones'
        ));

        $archivo = storage_path('app/private/'.$relativa);

        if (is_link($archivo)) {
            return null;
        }

        $ruta = realpath($archivo);

        if (
            !$base || !$ruta ||
            !str_starts_with($ruta, $base.DIRECTORY_SEPARATOR) ||
            !is_file($ruta) || !is_readable($ruta)
        ) {
            return null;
        }

        $manifest = dirname($ruta).'/manifest.json';

        if (
            !is_file($manifest) ||
            is_link($manifest) ||
            hash_file('sha256', $manifest) !== $doc->hash_manifest ||
            (int) filesize($ruta) !== (int) $doc->bytes ||
            hash_file('sha256', $ruta) !== $doc->sha256
        ) {
            return null;
        }

        return $ruta;
    }
}
