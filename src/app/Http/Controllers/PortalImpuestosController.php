<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Services\Portal\PortalImpuestosService;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class PortalImpuestosController extends Controller
{
    private function inquilino(): Cliente
    {
        $usuario = Auth::guard('portal')->user();
        $cliente = $usuario?->cliente;
        abort_unless($cliente && $cliente->roles->contains('codigo','INQUILINO'), 404);
        return $cliente;
    }

    public function index(PortalImpuestosService $service): View
    {
        return view('portal.documentos.impuestos-servicios', $service->consultar($this->inquilino()));
    }

    public function ver(int $boleta, PortalImpuestosService $service): BinaryFileResponse
    {
        $fila = $service->documento($this->inquilino(), $boleta);
        abort_if(!$fila, 404);
        $ruta = PortalImpuestosService::rutaPdf($fila);
        abort_if($ruta === null, 404);
        $hash = hash_file('sha256',$ruta);
        abort_unless(is_string($hash) && hash_equals((string)$fila->sha256_pdf,$hash), 404);
        return response()->file($ruta, ['Content-Type'=>'application/pdf','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }
}
