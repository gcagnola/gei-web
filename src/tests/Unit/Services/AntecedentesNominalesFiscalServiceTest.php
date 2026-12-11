<?php

namespace Tests\Unit\Services;

use App\Services\AntecedentesNominalesFiscalService as Nominal;
use PHPUnit\Framework\TestCase;

final class AntecedentesNominalesFiscalServiceTest extends TestCase
{
    public function test_importe_y_fechas_de_registros_reales(): void
    {
        $r = Nominal::decodificar('SS          66310/1210600002301585101220260111202630112026  ');
        self::assertSame('66310/12',$r['partida']);
        self::assertSame('23015.85',$r['importe']);
        self::assertSame(6,$r['cuota']);
        self::assertSame('10122026',$r['fecha_vencimiento_cobol']);
        self::assertSame('01112026',$r['fecha_desde_cobol']);
        self::assertSame('30112026',$r['fecha_hasta_cobol']);
        self::assertArrayNotHasKey('cuenta_inquilino_cobol',$r);
        $r = Nominal::decodificar('II       102351/005110500000160000141020240109202431102024  ');
        self::assertSame('1600.00',$r['importe']);
    }

    public function test_rechaza_registro_truncado(): void
    {
        $this->expectException(\RuntimeException::class);
        Nominal::decodificar('SS');
    }
}
