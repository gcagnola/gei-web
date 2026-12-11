<?php

namespace Tests\Unit\Services;

use App\Services\VencimientosFiscalesCuentaService as Servicio;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

final class VencimientosFiscalesCuentaServiceTest extends TestCase
{
    public function test_fecha_fiscal_estricta(): void
    {
        self::assertSame('2026-12-10', Servicio::fecha('10122026'));
        self::assertNull(Servicio::fecha('31112026'));
        self::assertNull(Servicio::fecha('00000000'));
        self::assertNull(Servicio::fecha(null));
    }

    public function test_maestro_inquilino_aplica_reglas_de_gimb98(): void
    {
        $m = (object)['estado'=>'ACTIVO','indice_ajuste'=>'001','fecha_inicio'=>'2026-12-15'];
        self::assertTrue(Servicio::aplicaMaestro($m));
        self::assertFalse(Servicio::aplicaMaestro(null));
        self::assertFalse(Servicio::aplicaMaestro((object)array_replace((array)$m,['estado'=>'BAJA'])));
        self::assertFalse(Servicio::aplicaMaestro((object)array_replace((array)$m,['indice_ajuste'=>'999'])));
    }

    public function test_novedad_historica_no_desaparece_con_foto_actual_sin_novedad(): void
    {
        $actual = (object)['cuenta'=>'11032316203','tipo'=>'TM','partida'=>'130200',
            'sucursal_cobol'=>'1','distribucion_id'=>39005,'novedad_id'=>null,
            'cuenta_propietario_fiscal'=>'12020841104','porcentaje_cobol'=>'100.00'];
        $n = (object)['cuenta'=>$actual->cuenta,'tipo'=>'TM','partida'=>'130200',
            'sucursal_cobol'=>'1','foto_id'=>6,'novedad_id'=>768,'cuota'=>12,
            'fecha_desde_cobol'=>'01122026','fecha_hasta_cobol'=>'31122026',
            'fecha_vencimiento_cobol'=>'10122026','importe'=>'8635.50',
            'maestro_historico_id'=>1,'baja_historica'=>false,'distribucion_historica_id'=>2,
            'propietario_historico'=>'12020841104','porcentaje_historico'=>'100.00','garantia_historica'=>'G'];
        $f = fn($ns)=>Servicio::recuperar(new Collection([$actual]),new Collection($ns));
        self::assertCount(1,$f([$n]));
        self::assertSame(768,$f([$n])->first()->novedad_id);
        self::assertSame('8635.50',$f([$n])->first()->importe);
        self::assertNull($actual->novedad_id);
        $revision = (object)array_replace((array)$n,['foto_id'=>8,'novedad_id'=>900,'importe'=>'9000.00']);
        self::assertCount(1,$f([$n,$revision]));
        self::assertSame('9000.00',$f([$n,$revision])->first()->importe);
        self::assertCount(0,$f([$n,(object)array_replace((array)$revision,['cuenta'=>null])]));
        self::assertSame('50.00',$f([$n,(object)array_replace((array)$revision,['porcentaje_historico'=>'50.00'])])->first()->porcentaje_cobol);
        self::assertCount(1,$f([$n,(object)array_replace((array)$revision,['propietario_historico'=>'12020841105'])]));
        self::assertCount(0,$f([$n,$revision,(object)array_replace((array)$revision,['distribucion_historica_id'=>99])]));
        self::assertSame('N',$f([$n,(object)array_replace((array)$revision,['garantia_historica'=>'N'])])->first()->garantia_cobol);
        self::assertCount(0,$f([$n,(object)array_replace((array)$revision,['baja_historica'=>true])]));
        self::assertCount(0,$f([(object)array_replace((array)$n,['sucursal_cobol'=>'2'])]));
    }
}
