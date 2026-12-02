<?php
namespace Tests\Unit\Services;

use App\Services\AgendaFiscalService;
use App\Services\HistorialFiscalCuentaService;
use App\Services\PagosBoletasFiscalService;
use PHPUnit\Framework\TestCase;

final class AgendaFiscalServiceTest extends TestCase
{
    public function test_estados_no_confunden_vencimiento_con_deuda(): void
    {
        $hoy = '2026-12-02';
        self::assertSame('PROXIMOS', AgendaFiscalService::grupo('2026-12-02','NO_VERIFICADO',$hoy));
        self::assertSame('ANTERIORES_SIN_VERIFICAR', AgendaFiscalService::grupo('2026-12-01','NO_VERIFICADO',$hoy));
        self::assertSame('VENCIDOS', AgendaFiscalService::grupo('2026-12-01','PAGO_PARCIAL',$hoy));
        self::assertSame('PAGADOS', AgendaFiscalService::grupo('2026-12-30','PAGADO',$hoy));
        self::assertSame('SIN_FECHA', AgendaFiscalService::grupo(null,'PENDIENTE',$hoy));
    }

    public function test_clasificacion_con_descripciones_originales(): void
    {
        foreach (['A.SANTAF. 5 BIM','AGUAS SANTAF.','SERV.SANIT.'] as $d) self::assertSame('SS',HistorialFiscalCuentaService::tipo($d));
        foreach (['IMP.INMOBIL.','API 5 CUOTA'] as $d) self::assertSame('II',HistorialFiscalCuentaService::tipo($d));
        foreach (['T.MUNICIPAL','TASA MUN.'] as $d) self::assertSame('TM',HistorialFiscalCuentaService::tipo($d));
        self::assertSame('OTRO',HistorialFiscalCuentaService::tipo('DIF. SELLADO'));
    }

    public function test_importes_en_centavos_sin_redondeo_flotante(): void
    {
        self::assertSame(767600,PagosBoletasFiscalService::centavos('7676.00'));
        self::assertSame(1,PagosBoletasFiscalService::centavos('0.01'));
        self::assertSame('0.30',PagosBoletasFiscalService::decimal(PagosBoletasFiscalService::centavos('0.10')+PagosBoletasFiscalService::centavos('0.20')));
    }
}
