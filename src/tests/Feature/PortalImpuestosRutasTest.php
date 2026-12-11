<?php

namespace Tests\Feature;

use App\Http\Middleware\AutenticarPortal;
use Tests\TestCase;

final class PortalImpuestosRutasTest extends TestCase
{
    public function test_ambas_rutas_exigen_autenticacion_del_portal(): void
    {
        foreach (['portal.impuestos-servicios.index','portal.impuestos-servicios.ver'] as $nombre) {
            $ruta = app('router')->getRoutes()->getByName($nombre);
            self::assertNotNull($ruta);
            self::assertContains(AutenticarPortal::class,$ruta->gatherMiddleware());
        }
    }
}
