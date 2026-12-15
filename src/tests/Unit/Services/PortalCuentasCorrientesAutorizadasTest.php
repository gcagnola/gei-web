<?php

namespace Tests\Unit\Services;

use App\Models\Cliente;
use App\Models\ClienteCuenta;
use App\Services\Portal\PortalCuentasCorrientesAutorizadas;
use Illuminate\Database\Eloquent\Collection;
use Tests\TestCase;

final class PortalCuentasCorrientesAutorizadasTest extends TestCase
{
    public function test_propietarios_con_estado_no_informado_sin_habilitar_bajas(): void
    {
        $cliente = new Cliente();
        $cliente->setRelation('cuentas', new Collection([
            new ClienteCuenta(['rol' => 'PROPIETARIO', 'cuenta' => '12020000001', 'activo' => null]),
            new ClienteCuenta(['rol' => 'PROPIETARIO', 'cuenta' => '22020000001', 'activo' => true]),
            new ClienteCuenta(['rol' => 'PROPIETARIO', 'cuenta' => '12020000002', 'activo' => false]),
        ]));
        self::assertSame([
            ['cuenta' => '22020000001', 'rol' => 'PROPIETARIO'],
            ['cuenta' => '12020000001', 'rol' => 'PROPIETARIO'],
        ], PortalCuentasCorrientesAutorizadas::desdeCliente($cliente)->all());
    }

    public function test_cliente_mixto_conserva_cuenta_activa_como_primera_opcion(): void
    {
        $cliente = new Cliente();
        $cliente->setRelation('cuentas', new Collection([
            new ClienteCuenta(['rol' => 'PROPIETARIO', 'cuenta' => '12020000001', 'activo' => null]),
            new ClienteCuenta(['rol' => 'INQUILINO', 'cuenta' => '11030000001', 'activo' => true]),
        ]));
        self::assertSame([
            ['cuenta' => '11030000001', 'rol' => 'INQUILINO'],
            ['cuenta' => '12020000001', 'rol' => 'PROPIETARIO'],
        ], PortalCuentasCorrientesAutorizadas::desdeCliente($cliente)->all());
    }

    public function test_inquilinos_y_filtros_anteriores_sin_cambios(): void
    {
        $cliente = new Cliente();
        $cliente->setRelation('cuentas', new Collection([
            new ClienteCuenta(['rol' => 'INQUILINO', 'cuenta' => '1103/00000/01', 'activo' => true]),
            new ClienteCuenta(['rol' => 'INQUILINO', 'cuenta' => '11030000001', 'activo' => true]),
            new ClienteCuenta(['rol' => 'INQUILINO', 'cuenta' => '21030000001', 'activo' => null]),
            new ClienteCuenta(['rol' => 'INQUILINO', 'cuenta' => '21030000002', 'activo' => false]),
            new ClienteCuenta(['rol' => 'GARANTE', 'cuenta' => '11030000003', 'activo' => true]),
            new ClienteCuenta(['rol' => 'PROPIETARIO', 'cuenta' => '123', 'activo' => null]),
        ]));
        self::assertSame([
            ['cuenta' => '11030000001', 'rol' => 'INQUILINO'],
        ], PortalCuentasCorrientesAutorizadas::desdeCliente($cliente)->all());
    }
}
