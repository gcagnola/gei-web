<?php

namespace Tests\Unit\Services;

use App\Services\ActividadUnificadorFiscalService as Actividad;
use PHPUnit\Framework\TestCase;

final class ActividadUnificadorFiscalServiceTest extends TestCase
{
    private function contrato(bool $activo,string $hasta): object
    {
        return (object)['activo'=>$activo,'estado'=>$activo?'ACTIVO':'BAJA','vigencia_desde'=>'2023-01-01','vigencia_hasta'=>$hasta,'fecha_inicio'=>'2023-01-01','fecha_fin'=>$hasta,'fecha_baja'=>null];
    }

    public function test_distingue_contrato_vigente_historico_y_desconocido(): void
    {
        $hoy='2026-12-04';
        self::assertSame('activos',Actividad::estadoInquilino([true],collect([$this->contrato(true,'2027-01-01')]),$hoy));
        self::assertSame('historicos',Actividad::estadoInquilino([false],collect([$this->contrato(false,'2025-11-30')]),$hoy));
        self::assertSame('desconocidos',Actividad::estadoInquilino([true],collect([$this->contrato(true,'2025-11-30')]),$hoy));
        self::assertSame('desconocidos',Actividad::estadoInquilino([true,false],collect([$this->contrato(true,'2027-01-01')]),$hoy));
        self::assertSame('desconocidos',Actividad::estadoInquilino([false],collect(),$hoy));
    }

    public function test_total_de_guzzonatto_no_es_reparto_vigente(): void
    {
        $filas=collect(); $estados=collect();
        foreach ([14,19.33,16.67,19.33,14,19.33,19.33,19.33] as $i=>$p) {
            $cta='1103'.str_pad((string)$i,7,'0',STR_PAD_LEFT);
            $estados->put($cta,'historicos');
            $filas->push((object)['fotografia'=>'SF_TEST','cuenta_inquilino_cobol'=>$cta,'porcentaje_cobol'=>$p]);
        }
        $r=Actividad::observaciones($filas,$estados,'SF_TEST');
        self::assertEquals(141.32,$r['total']); self::assertNull($r['activo']); self::assertSame(0,$r['cantidad_activos']);
    }

    public function test_no_suma_fotos_ni_repeticiones_y_admite_porcentajes_distintos(): void
    {
        $a=(object)['fotografia'=>'ACTUAL','cuenta_inquilino_cobol'=>'A','porcentaje_cobol'=>35];
        $b=(object)['fotografia'=>'ACTUAL','cuenta_inquilino_cobol'=>'B','porcentaje_cobol'=>65];
        $c=(object)['fotografia'=>'ACTUAL','cuenta_inquilino_cobol'=>'C','porcentaje_cobol'=>25];
        $d=clone $a; $d->fotografia='ANTERIOR'; $d->porcentaje_cobol=80;
        $r=Actividad::observaciones(collect([$a,clone $a,$b,$c,$d]),collect(['A'=>'activos','B'=>'activos','C'=>'historicos']),'ACTUAL');
        self::assertEquals(125,$r['total']); self::assertEquals(100,$r['activo']);
        $r=Actividad::observaciones(collect([$a,$b,$c]),collect(['A'=>'activos','B'=>'activos']),'ACTUAL');
        self::assertNull($r['activo']); self::assertTrue($r['incierto']);
    }
}
