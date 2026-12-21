<?php

namespace App\Services\Portal;

use App\Models\CobolImpresion;
use App\Models\TransferenciaInformada;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class RecibosCobolTransferenciasService
{
    public const DIAS_POSIBLE_COINCIDENCIA = 7;

    /**
     * Solo consulta. No confirma pagos, ni vincula ni actualiza registros.
     * La cuenta se toma exclusivamente de la transferencia ya autorizada.
     *
     * @return array{numero: string, fecha: string, exacta: bool, pdf_disponible: bool}|null
     */
    public function consultar(TransferenciaInformada $transferencia): ?array
    {
        $resultado = $this->resolver($transferencia);

        if ($resultado === null) {
            return null;
        }

        return $resultado['recibo'] + ['pdf_disponible' => $resultado['pdf'] !== null];
    }

    /**
     * Vuelve a resolver la coincidencia con datos actuales. Nunca recibe el
     * ID ni la ruta de una impresión desde el navegador.
     *
     * @return array{numero: string, ruta: string}|null
     */
    public function pdf(TransferenciaInformada $transferencia): ?array
    {
        return $this->resolver($transferencia)['pdf'] ?? null;
    }

    private function resolver(TransferenciaInformada $transferencia): ?array
    {
        $cuenta = $transferencia->clienteCuenta;
        if (! $cuenta
            || (int) $cuenta->cliente_id !== (int) $transferencia->cliente_id
            || $cuenta->rol !== 'INQUILINO'
            || ! in_array($transferencia->estado, [
                TransferenciaInformada::ESTADO_PENDIENTE,
                TransferenciaInformada::ESTADO_VERIFICADA,
            ], true)
            || ! $transferencia->fecha_transferencia
            || $transferencia->importe === null) {
            return null;
        }

        $normalizada = str_replace('/', '', trim((string) $cuenta->cuenta));
        if (! preg_match('/^(1103|2103)[0-9]{7}$/D', $normalizada)) {
            return null;
        }

        $impresa = substr($normalizada, 0, 4).'/'.substr($normalizada, 4, 5).'/'.substr($normalizada, 9, 2);
        $origen = str_starts_with($normalizada, '1103') ? 'gei-c-central' : 'gei-stotome';
        $fecha = $transferencia->fecha_transferencia;

        $impresiones = CobolImpresion::query()
            ->where('origen', $origen)
            ->where('tipo_documento', 'RECIBO_LIQUIDACION')
            ->where('estado', 'PARSEADO')
            ->whereIn('cuenta', [$normalizada, $impresa])
            ->where('importe_total', (string) $transferencia->importe)
            ->whereBetween('fecha_documento', [
                $fecha->copy()->subDays(self::DIAS_POSIBLE_COINCIDENCIA)->toDateString(),
                $fecha->copy()->addDays(self::DIAS_POSIBLE_COINCIDENCIA)->toDateString(),
            ])
            ->orderByDesc('id')
            ->get(['id', 'origen', 'cuenta', 'sha256', 'archivo_origen', 'numero_recibo', 'fecha_documento', 'pdf_path']);

        $recibo = self::seleccionar($impresiones, $fecha->toDateString());

        if ($recibo === null) {
            return null;
        }

        // Para abrir el documento con datos personales exigimos además
        // que la cuenta COBOL no corresponda a clientes canónicos distintos.
        $titulares = DB::table('clientes_cuentas as cc')
            ->join('clientes as c', 'c.id', '=', 'cc.cliente_id')
            ->where('cc.rol', 'INQUILINO')
            ->whereIn('cc.cuenta', [$normalizada, $impresa])
            ->selectRaw('COALESCE(c.id_cliente_canonico, c.id) AS cliente_id')
            ->distinct()->pluck('cliente_id');

        if ($titulares->count() !== 1 || (int) $titulares->first() !== (int) $transferencia->cliente_id) {
            return ['recibo' => $recibo, 'pdf' => null];
        }

        $pdf = null;
        foreach ($impresiones as $impresion) {
            // Nunca usar un PDF de otro candidato, aunque tenga el mismo importe.
            if ($impresion->numero_recibo !== $recibo['numero']
                || $impresion->fecha_documento?->toDateString() !== $recibo['fecha']) {
                continue;
            }

            $ruta = $this->rutaPdf($impresion);
            if ($ruta !== null) {
                $pdf = ['numero' => $recibo['numero'], 'ruta' => $ruta];
                break;
            }
        }

        return ['recibo' => $recibo, 'pdf' => $pdf];
    }

    /**
     * Solo PDFs de impresiones generados en el almacenamiento privado
     * habitual. Si la ruta es compartida con un RAW diferente, no servirla.
     */
    private function rutaPdf(CobolImpresion $impresion): ?string
    {
        $ruta = $impresion->pdf_path;
        if (! self::rutaDocumentalValida($ruta, (string) $impresion->archivo_origen)) {
            return null;
        }

        $disk = Storage::disk('local');
        $base = realpath($disk->path('cobol/impresiones/pdf'));
        $absoluta = realpath($disk->path($ruta));

        if ($base === false || $absoluta === false
            || ! str_starts_with($absoluta, $base.DIRECTORY_SEPARATOR)
            || ! is_file($absoluta) || ! is_readable($absoluta)
            || @file_get_contents($absoluta, false, null, 0, 5) !== '%PDF-') {
            return null;
        }

        $compartida = CobolImpresion::query()
            ->where('pdf_path', $ruta)
            ->where('id', '<>', $impresion->id)
            ->where(function ($query) use ($impresion): void {
                $query->where('sha256', '<>', $impresion->sha256)
                    ->orWhere('origen', '<>', $impresion->origen)
                    ->orWhereNull('cuenta')
                    ->orWhere('cuenta', '<>', $impresion->cuenta);
            })
            ->exists();

        return $compartida ? null : $absoluta;
    }

    public static function rutaDocumentalValida(?string $ruta, string $archivoOrigen): bool
    {
        return $ruta !== null
            && preg_match('~\Acobol/impresiones/pdf/[0-9]{4}/(?:0[1-9]|1[0-2])/[A-Za-z0-9._-]+\.pdf\z~D', $ruta) === 1
            && basename($ruta) === pathinfo($archivoOrigen, PATHINFO_FILENAME).'.pdf';
    }

    /**
     * Prioriza la fecha exacta. Si existen recibos en esa fecha pero
     * son ambiguos o no se conoce su número, no rescata otros días.
     * Las reimpresiones del mismo número y fecha no cuentan como otro recibo.
     *
     * @return array{numero: string, fecha: string, exacta: bool}|null
     */
    public static function seleccionar(iterable $impresiones, string $fechaInformada): ?array
    {
        $filas = [];
        foreach ($impresiones as $impresion) {
            $fecha = $impresion->fecha_documento;
            $fecha = $fecha instanceof DateTimeInterface ? $fecha->format('Y-m-d') : (string) $fecha;
            $filas[] = [
                'numero' => (string) $impresion->numero_recibo,
                'fecha' => $fecha,
            ];
        }

        $exactas = array_values(array_filter($filas, static fn (array $fila): bool => $fila['fecha'] === $fechaInformada));
        $candidatas = $exactas ?: $filas;
        $identidades = [];

        foreach ($candidatas as $fila) {
            if (! preg_match('/^[0-9]{6}$/D', $fila['numero'])) {
                // Un recibo sin número podría ser otro pago: no presumir.
                return null;
            }
            $identidades[$fila['fecha'].'|'.$fila['numero']] = $fila;
        }

        if (count($identidades) !== 1) {
            return null;
        }

        return reset($identidades) + ['exacta' => $exactas !== []];
    }
}
