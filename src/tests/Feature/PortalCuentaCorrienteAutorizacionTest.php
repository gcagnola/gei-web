<?php

namespace Tests\Feature;

use App\Http\Controllers\PortalCuentaCorrienteController;
use App\Models\Cliente;
use App\Models\ClienteCuenta;
use App\Models\PortalUsuario;
use App\Services\Portal\PortalCuentaCorrienteService;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Mockery;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

final class PortalCuentaCorrienteAutorizacionTest extends TestCase
{
    public function test_no_permite_cuenta_ajena(): void
    {
        $this->rechazar('PROPIETARIO|12020000099');
    }

    public function test_no_permite_cuenta_expresamente_inactiva(): void
    {
        $this->rechazar('PROPIETARIO|12020000002');
    }

    public function test_no_permite_cambiar_rol_de_la_cuenta(): void
    {
        $this->rechazar('INQUILINO|12020000001');
    }

    private function rechazar(string $seleccion): void
    {
        $cliente = new Cliente();
        $cliente->setRelation('cuentas', new Collection([
            new ClienteCuenta(['rol' => 'PROPIETARIO', 'cuenta' => '12020000001', 'activo' => null]),
            new ClienteCuenta(['rol' => 'PROPIETARIO', 'cuenta' => '12020000002', 'activo' => false]),
        ]));
        $usuario = new PortalUsuario();
        $usuario->setRelation('cliente', $cliente);
        $guard = Mockery::mock(StatefulGuard::class);
        $guard->shouldReceive('user')->once()->andReturn($usuario);
        Auth::shouldReceive('guard')->once()->with('portal')->andReturn($guard);
        $request = Request::create('/autogestion/cuenta-corriente', 'GET', ['seleccion' => $seleccion]);
        $this->expectException(NotFoundHttpException::class);
        (new PortalCuentaCorrienteController())->index($request, new PortalCuentaCorrienteService());
    }
}
