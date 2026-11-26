<?php

namespace App\Http\Controllers;

use App\Models\Usuario;
use App\Services\ComprobantesArcaService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ComprobanteArcaController extends Controller
{
    public function ver(
        Request $request,
        string $periodo,
        string $archivo,
        ComprobantesArcaService $service,
    ): BinaryFileResponse {
        $usuario = $request->user();

        abort_unless(
            $usuario instanceof Usuario
                && $usuario->activo
                && (
                    $usuario->perfil?->puedeVerModulo('ARCHIVO_CLIENTES')
                    || $usuario->perfil?->puedeVerModulo('PROPIETARIOS_LIQUIDACIONES')
                ),
            403
        );

        abort_unless(
            preg_match(
                '/^(FA|CA|FB|CB)-[0-9]{4}-[0-9]{8}-([0-9]{11})\.pdf$/iD',
                $archivo,
                $partes
            ) === 1,
            404
        );

        abort_unless(
            preg_match('/^(19|20)[0-9]{2}(0[1-9]|1[0-2])$/D', $periodo) === 1,
            404
        );

        $cuenta = $partes[2];

        $sede = match (substr($cuenta, 0, 4)) {
            '1103', '1202' => 'SF',
            '2103', '2202' => 'ST',
            default => null,
        };

        abort_unless(
            $sede !== null
                && in_array($sede, $usuario->codigosSucursales(), true),
            403
        );

        $moduloAutorizado = match (substr($cuenta, 0, 4)) {
            '1103', '2103' =>
                $usuario->perfil?->puedeVerModulo('ARCHIVO_CLIENTES'),
            '1202', '2202' =>
                $usuario->perfil?->puedeVerModulo('ARCHIVO_CLIENTES')
                || $usuario->perfil?->puedeVerModulo('PROPIETARIOS_LIQUIDACIONES'),
            default => false,
        };

        abort_unless($moduloAutorizado, 403);

        $fila = $service->paraCuentaPeriodo($cuenta, $periodo)
            ->first(static fn (object $f): bool =>
                (string) ($f->cuenta_cobol ?? '') === $cuenta
                && (string) ($f->nombre_archivo ?? '') === $archivo
                && (bool) ($f->pdf_disponible ?? false)
                && ! empty($f->ruta_fisica)
            );

        abort_if($fila === null, 404);

        $ruta = realpath((string) $fila->ruta_fisica);

        abort_if(
            $ruta === false || ! is_file($ruta) || ! is_readable($ruta),
            404
        );

        return response()->file($ruta, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$archivo.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
