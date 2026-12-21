<?php

namespace Tests\Feature;

use App\Http\Controllers\PortalTransferenciaController;
use App\Models\TransferenciaInformada;
use App\Services\Portal\RecibosCobolTransferenciasService;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Support\Facades\Auth;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class PortalTransferenciaReciboPdfAutorizacionTest extends TestCase
{
    public function test_no_permite_descargar_el_recibo_de_una_transferencia_ajena(): void
    {
        $guard = Mockery::mock(Guard::class);
        $guard->shouldReceive('user')->once()->andReturn(new GenericUser(['id' => 1, 'cliente_id' => 10]));
        Auth::shouldReceive('guard')->with('portal')->once()->andReturn($guard);

        $transferencia = new TransferenciaInformada(['cliente_id' => 11]);

        try {
            // Debe rechazar antes de consultar impresiones o tocar el disco.
            (new PortalTransferenciaController())->reciboPdf($transferencia, new RecibosCobolTransferenciasService());
            self::fail('La transferencia pertenece a otro cliente');
        } catch (HttpExceptionInterface $e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }

    public function test_no_permite_acceder_sin_usuario_de_portal(): void
    {
        $guard = Mockery::mock(Guard::class);
        $guard->shouldReceive('user')->once()->andReturn(null);
        Auth::shouldReceive('guard')->with('portal')->once()->andReturn($guard);

        try {
            (new PortalTransferenciaController())->reciboPdf(
                new TransferenciaInformada(['cliente_id' => 11]),
                new RecibosCobolTransferenciasService()
            );
            self::fail('No hay usuario autenticado');
        } catch (HttpExceptionInterface $e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }
}
