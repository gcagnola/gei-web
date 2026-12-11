<?php

namespace Tests\Unit\Services;

use App\Services\HistorialPartidaFiscalService as Historial;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

final class HistorialPartidaFiscalServiceTest extends TestCase
{
    public function test_consolida_sin_sumar_y_preserva_variantes_y_corte(): void
    {
        $base = ['tipo'=>'II','partida'=>'102351/0051','sucursal_cobol'=>'1','cuota'=>5,'importe'=>'4088.00'];
        $n = (object)($base + ['fecha_desde_cobol'=>'01092026','fecha_hasta_cobol'=>'31102026','fecha_vencimiento_cobol'=>'10112026']);
        $vieja = (object)array_replace((array)$n,['importe'=>'1600.00','fecha_desde_cobol'=>'01092024','fecha_hasta_cobol'=>'31102024','fecha_vencimiento_cobol'=>'14102024']);
        $d = (object)($base + ['anio'=>2026,'periodo_liquidacion'=>'202610','cuenta_propietario_cobol'=>'12020841104','numero'=>1,'porcentaje_propietario'=>'0.00','importe_propietario'=>'0.00']);
        $d2 = (object)array_replace((array)$d,['importe'=>'4088.01']);
        $anterior = (object)array_replace((array)$d,['cuota'=>2,'periodo_liquidacion'=>'202604']);
        $otraSede = (object)array_replace((array)$d,['sucursal_cobol'=>'2','cuenta_propietario_cobol'=>'22020841104']);
        $h = Historial::consolidar(new Collection([$n,$n]),new Collection([$n,$vieja]),new Collection([$d,$d2,$d,$anterior,$otraSede]));
        self::assertCount(2,$h);
        $cuotas = $h->get(Historial::clave($n));
        self::assertCount(1,$cuotas);
        self::assertSame(2026,$cuotas->first()->anio);
        self::assertCount(2,$cuotas->first()->variantes);
        $v = $cuotas->first()->variantes->first();
        self::assertSame('4088.00',$v->importe);
        self::assertSame(['NOVPART','NOVPART histórico','DAILOC'],$v->fuentes->all());
        self::assertSame([['2026-09-01','2026-10-31','2026-11-10']],$v->periodos->all());
        self::assertSame(['202610'],$v->liquidaciones->all());
        self::assertCount(1,$v->distribuciones);
        $portal = Historial::consolidar(new Collection(),new Collection(),new Collection([$d]),false)->first()->first()->variantes->first();
        self::assertCount(0,$portal->distribuciones);
        self::assertCount(0,$portal->periodos); // No inventa vencimiento ni fechas.
    }

    public function test_anio_cobol_es_el_del_inicio_no_del_vencimiento(): void
    {
        $r = (object)['tipo'=>'TM','partida'=>'130200','sucursal_cobol'=>'1','cuota'=>12,'importe'=>'1.00','fecha_desde_cobol'=>'01122026','fecha_hasta_cobol'=>'31122026','fecha_vencimiento_cobol'=>'10012027'];
        $h = Historial::consolidar(new Collection([$r]),new Collection(),new Collection());
        self::assertSame(2026,$h->first()->first()->anio);
    }

    public function test_contrato_exige_cuenta_propietario_y_cobertura_no_ambigua(): void
    {
        $c = (object)['cuenta_propietario'=>'12020841104','fecha_inicio'=>'2018-11-01','fecha_fin'=>'2027-04-30','fecha_baja'=>null,'estado'=>'ACTIVO'];
        self::assertTrue(Historial::contratoCubre(new Collection([$c]),$c->cuenta_propietario,'2026-01-01','2026-10-31'));
        self::assertFalse(Historial::contratoCubre(new Collection([$c]),'12020841105','2026-01-01','2026-10-31'));
        self::assertFalse(Historial::contratoCubre(new Collection([$c,clone $c]),$c->cuenta_propietario,'2026-01-01','2026-10-31'));
        self::assertFalse(Historial::contratoCubre(new Collection([$c]),$c->cuenta_propietario,'2018-01-01','2026-10-31'));
        self::assertFalse(Historial::contratoCubre(new Collection([$c]),$c->cuenta_propietario,'2026-01-01','2027-05-01'));
    }
}
