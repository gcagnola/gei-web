<?php

namespace Tests\Unit\Services;

use App\Services\Portal\PortalImpuestosService;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

final class PortalImpuestosServiceTest extends TestCase
{
    public function test_no_recupera_distribuciones_historicas_ni_de_otras_sedes_o_roles(): void
    {
        $base = ['sucursal_cobol'=>'1','fotografia'=>'SF_DIARIO_actual','rol'=>'INQUILINO',
            'distribucion_id'=>1,'cuenta'=>'11032388409','cuenta_inquilino_cobol'=>'11032388409',
            'baja'=>false,'estado_inquilino'=>'ACTIVO'];
        $filas = new Collection(array_map(fn($c)=>(object)array_replace($base,$c), [
            [], ['fotografia'=>'SF_DIARIO_anterior'], ['sucursal_cobol'=>'2','fotografia'=>'ST_DIARIO_actual'],
            ['rol'=>'PROPIETARIO'], ['baja'=>true], ['estado_inquilino'=>'BAJA'],
            ['cuenta_inquilino_cobol'=>'11032422707'], ['distribucion_id'=>null],
        ]));
        $actual = PortalImpuestosService::actuales($filas,['1'=>'SF_DIARIO_actual','2'=>'ST_DIARIO_actual']);
        self::assertCount(1,$actual);
        self::assertSame($filas->first(),$actual->first());
        self::assertCount(0,PortalImpuestosService::actuales($filas,[]));
    }

    public function test_clave_fiscal_distingue_cuenta_sede_y_tipo(): void
    {
        $k = PortalImpuestosService::clave('11032388409','TM','201863','1');
        self::assertNotSame($k,PortalImpuestosService::clave('11032422707','TM','201863','1'));
        self::assertNotSame($k,PortalImpuestosService::clave('11032388409','II','201863','1'));
        self::assertNotSame($k,PortalImpuestosService::clave('11032388409','TM','201863','2'));
    }
}
