<?php

namespace Tests\Unit\Services;

use App\Services\Portal\PortalHistorialFiscalPresenter as Presenter;
use PHPUnit\Framework\TestCase;

final class PortalHistorialFiscalPresenterTest extends TestCase
{
    private function variante(string $importe, array $fuentes, array $liquidaciones = [], array $periodos = []): object
    {
        return (object)compact('importe','fuentes','liquidaciones','periodos');
    }

    public function test_elige_liquidacion_mas_reciente_si_difiere_un_centavo(): void
    {
        $a = $this->variante('14240.39',['DAILOC'],['202607']);
        $b = $this->variante('14240.38',['DAILOC'],['202606']);
        self::assertSame(['importe'=>'14240.39','vencimiento'=>null], Presenter::cuota((object)['variantes'=>[$b,$a]]));
    }

    public function test_prioriza_original_para_diferencia_de_un_centavo(): void
    {
        $a = $this->variante('18358.80',['NOVPART','DAILOC'],['202610'],[['2026-10-01','2026-10-31','2026-11-10']]);
        $b = $this->variante('18358.81',['DAILOC'],['202611']);
        self::assertSame(['importe'=>'18358.80','vencimiento'=>'2026-11-10'], Presenter::cuota((object)['variantes'=>[$a,$b]]));
    }

    public function test_no_resuelve_importes_distintos_sin_evidencia(): void
    {
        $a = $this->variante('100.00',['DAILOC'],['202606']);
        $b = $this->variante('100.01',['DAILOC'],['202606']);
        $c = $this->variante('105.00',['DAILOC'],['202607']);
        foreach ([[$a,$b],[$a,$c]] as $variantes) {
            self::assertSame(['importe'=>null,'vencimiento'=>null], Presenter::cuota((object)compact('variantes')));
        }
    }

    public function test_no_inventa_vencimiento_ni_resuelve_fechas_contradictorias(): void
    {
        $a = $this->variante('4088.00',['DAILOC'],['202610']);
        self::assertSame(['importe'=>'4088.00','vencimiento'=>null], Presenter::cuota((object)['variantes'=>[$a]]));
        $b = $this->variante('4088.00',['NOVPART'],[],[['2026-09-01','2026-10-31','2026-11-10'],['2026-09-01','2026-10-31','2026-11-12']]);
        self::assertSame(['importe'=>'4088.00','vencimiento'=>null], Presenter::cuota((object)['variantes'=>[$b]]));
    }
}
