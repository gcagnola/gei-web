<?php
namespace Tests\Unit\Services;

use App\Services\DistribucionFiscalService;
use PHPUnit\Framework\TestCase;

final class DistribucionFiscalServiceTest extends TestCase
{
    public function test_reparto_exacto_y_desempate_estable(): void
    {
        self::assertSame([1=>34,2=>33,3=>33], DistribucionFiscalService::repartir(100,[3=>3333,2=>3333,1=>3334]));
        self::assertSame([1=>51,2=>50], DistribucionFiscalService::repartir(101,[2=>5000,1=>5000]));
        self::assertSame([1=>767600], DistribucionFiscalService::repartir(767600,[1=>10000]));
        self::assertSame(999999999999999,array_sum(DistribucionFiscalService::repartir(999999999999999,[1=>3333,2=>6667])));
    }
}
