<?php

namespace Tests\Feature;

use App\Http\Middleware\VerificarFuncionalidadPortal;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class PortalBanderasImpuestosTransferenciasTest extends TestCase
{
    public function test_rutas_de_modulos_respetan_su_bandera(): void
    {
        $modulos = [
            'impuestos' => ['impuestos-servicios.index', 'impuestos-servicios.ver'],
            'transferencias' => ['transferencias.index', 'transferencias.create', 'transferencias.store', 'transferencias.archivo', 'transferencias.recibo.pdf'],
        ];
        foreach ($modulos as $modulo => $nombres) {
            foreach ($nombres as $nombre) {
                $ruta = app('router')->getRoutes()->getByName('portal.'.$nombre);
                self::assertNotNull($ruta);
                self::assertContains(VerificarFuncionalidadPortal::class.':'.$modulo, $ruta->gatherMiddleware());
            }
        }
        $recibo = app('router')->getRoutes()->getByName('portal.transferencias.recibo.pdf');
        self::assertContains(\App\Http\Middleware\AutenticarPortal::class, $recibo->gatherMiddleware());
        self::assertNotContains(VerificarFuncionalidadPortal::class.':recibos', $recibo->gatherMiddleware());

        foreach (['comprobantes-arca.index', 'comprobantes-arca.ver', 'comprobantes-arca.factura',
            'impuestos-garantizados.index', 'impuestos-garantizados.ver'] as $nombre) {
            $ruta = app('router')->getRoutes()->getByName('portal.'.$nombre);
            self::assertNotNull($ruta);
            foreach (['impuestos', 'transferencias', 'comprobantes'] as $modulo) {
                self::assertNotContains(VerificarFuncionalidadPortal::class.':'.$modulo, $ruta->gatherMiddleware());
            }
        }
    }

    public function test_banderas_independientes(): void
    {
        $middleware = new VerificarFuncionalidadPortal();
        $request = Request::create('/autogestion');
        foreach ([false, true] as $impuestos) {
            foreach ([false, true] as $transferencias) {
                $modulos = ['impuestos' => $impuestos, 'transferencias' => $transferencias];
                foreach ($modulos as $modulo => $habilitado) {
                    config(['portal.funcionalidades.'.$modulo => $habilitado]);
                }
                foreach ($modulos as $modulo => $habilitado) {
                    try {
                        $respuesta = $middleware->handle($request, static fn ($request) => response('permitido'), $modulo);
                        self::assertTrue($habilitado);
                        self::assertSame(200, $respuesta->getStatusCode());
                    } catch (HttpExceptionInterface $e) {
                        self::assertFalse($habilitado);
                        self::assertSame(404, $e->getStatusCode());
                    }
                }
            }
        }
    }
}
