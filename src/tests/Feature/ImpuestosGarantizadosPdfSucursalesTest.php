<?php

namespace Tests\Feature;

use App\Services\ImpuestosGarantizadosPdfService;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class ImpuestosGarantizadosPdfSucursalesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
        Storage::fake('liquidaciones');
    }

    private function preparar(string $sede, string $cuenta, int $numero, string $periodo = '202612'): string
    {
        $base = substr($periodo, 0, 4).'/'.substr($periodo, 4, 2).'/impuestos_garantizados';
        if ($sede === 'ST') {
            $base .= '/ST';
        }
        $disco = Storage::disk('liquidaciones');
        $disco->put($base.'/detalles.jsonl', json_encode([
            'sede' => $sede, 'cuenta' => $cuenta, 'numero' => $numero,
        ], JSON_THROW_ON_ERROR)."\n");
        $ruta = $base.'/pdf/'.sprintf('Prueba %s I0000-%08d.pdf', $sede, $numero);
        $disco->put($ruta, '%PDF-1.4');
        return $ruta;
    }

    public function test_mismo_numero_en_sedes_distintas_resuelve_su_propio_pdf(): void
    {
        $sf = $this->preparar('SF', '120200001/01', 42);
        $st = $this->preparar('ST', '120200002/01', 42);
        $service = new ImpuestosGarantizadosPdfService;

        $this->assertSame($sf, $service->rutaPdfParaLiquidacion('202612', null, '120200001/01'));
        $this->assertSame($st, $service->rutaPdfParaLiquidacion('202612', null, '120200002/01'));
        $this->assertEqualsCanonicalizing(['12020000101', '12020000201'], $service->cuentasPeriodo('202612'));
    }

    public function test_cuenta_ambigua_no_devuelve_documento(): void
    {
        $this->preparar('SF', '120200001/01', 42);
        $this->preparar('ST', '120200001/01', 42);

        $this->assertNull((new ImpuestosGarantizadosPdfService)
            ->rutaPdfParaLiquidacion('202612', null, '120200001/01'));
    }

    public function test_periodo_historico_y_ruta_original_sf(): void
    {
        $sf = $this->preparar('SF', '120200001/01', 42, '202611');
        $service = new ImpuestosGarantizadosPdfService;

        $this->assertSame($sf, $service->rutaPdfParaLiquidacion('202611', null, '120200001/01'));
        $this->assertSame(
            $sf,
            $service->rutaPdfParaLiquidacion('202611', null, '120200001/01')
        );
    }

    public function test_manifiesto_vacio_no_habilita_pdf_excluido(): void
    {
        $this->preparar('ST', '120200002/01', 42);
        Storage::disk('liquidaciones')->put('2026/12/impuestos_garantizados/ST/detalles.jsonl', '');
        Storage::put('liquidaciones/periodos/202612/liquidaciones/dailoc.ST.txt',
            '120200002/01 ***42'."\n");

        $this->assertNull((new ImpuestosGarantizadosPdfService)
            ->rutaPdfParaLiquidacion('202612', null, '120200002/01'));
    }
}
