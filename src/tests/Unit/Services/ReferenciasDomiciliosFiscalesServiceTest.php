<?php
namespace Tests\Unit\Services;
use App\Services\ReferenciasDomiciliosFiscalesService as Referencias;
use PHPUnit\Framework\TestCase;
final class ReferenciasDomiciliosFiscalesServiceTest extends TestCase
{
    public function test_vigencia_no_confunde_bajas_futuras_ni_vencidas(): void
    {
        $hoy='2026-12-04';
        self::assertTrue(Referencias::vigente(true,'2026-01-01',$hoy,$hoy));
        self::assertTrue(Referencias::vigente(true,null,null,$hoy));
        self::assertFalse(Referencias::vigente(false,null,null,$hoy));
        self::assertFalse(Referencias::vigente(true,'2026-12-05',null,$hoy));
        self::assertFalse(Referencias::vigente(true,null,'2026-12-03',$hoy));
    }
}
