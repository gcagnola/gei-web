<?php

namespace Tests\Unit\Services;

use App\Services\ImpuestosGarantizadosListadoService;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class ImpuestosGarantizadosListadoServiceTest extends TestCase
{
    private function fila(array $cambios = []): object
    {
        return (object) array_replace([
            'id' => 3353, 'periodo' => '202611', 'sede' => 'SF',
            'cuenta' => '12020755605', 'cuenta_impresa' => '1202/07556/05',
            'propietario' => 'Prueba', 'numero_interno' => 25252,
            'total_final' => '-32341.78',
        ], $cambios);
    }

    private function preparar(array $cambios = [], bool $pdf = true): void
    {
        Storage::fake('liquidaciones');
        $disco = Storage::disk('liquidaciones');
        $base = '2026/11/impuestos_garantizados/';
        $disco->put($base.'detalles.jsonl', json_encode(array_replace([
            'cuenta' => '12020755605', 'periodo_aaaamm' => '202611',
            'sede' => 'SF', 'numero' => 2, 'propietario' => 'Prueba',
            'total_impuestos' => '50000.00', 'total_propietario' => '48825.66',
        ], $cambios))."\n");
        if ($pdf) {
            $disco->put($base.'pdf/Prueba I0000-00000002.pdf', '%PDF-1.4');
        }
    }

    public function test_dos_liquidaciones_generan_un_documento_con_datos_dailoc(): void
    {
        $this->preparar();
        $filas = collect([$this->fila(), $this->fila(['id' => 3352, 'numero_interno' => 25251])]);
        $resultado = app(ImpuestosGarantizadosListadoService::class)->desdeLiquidaciones($filas);
        $this->assertCount(1, $resultado);
        $this->assertSame(3353, $resultado->first()->id);
        $this->assertSame(2, $resultado->first()->numero_impuestos);
        $this->assertSame('48825.66', $resultado->first()->total_propietario_impuestos);
        $this->assertSame('-32341.78', $filas->first()->total_final);
        $this->assertSame(25252, $filas->first()->numero_interno);
    }

    public function test_pdf_historico_sin_total_verificado_no_usa_total_de_liquidacion(): void
    {
        $this->preparar(['total_propietario' => null]);
        $resultado = app(ImpuestosGarantizadosListadoService::class)->desdeLiquidaciones(collect([$this->fila()]));
        $this->assertCount(1, $resultado);
        $this->assertSame(2, $resultado->first()->numero_impuestos);
        $this->assertNull($resultado->first()->total_propietario_impuestos);
    }

    public function test_no_muestra_documentos_sin_pdf(): void
    {
        $this->preparar([], false);
        $this->assertTrue(app(ImpuestosGarantizadosListadoService::class)->desdeLiquidaciones(collect([$this->fila()]))->isEmpty());
    }

    public function test_cuenta_impresa_o_sede_distinta_no_se_utiliza(): void
    {
        $this->preparar();
        $filas = collect([
            $this->fila(['cuenta_impresa' => '1202/07557/05']),
            $this->fila(['sede' => 'ST']),
        ]);
        $this->assertTrue(app(ImpuestosGarantizadosListadoService::class)->desdeLiquidaciones($filas)->isEmpty());
    }

    public function test_no_agrega_cuentas_que_no_proceden_de_la_consulta_autorizada(): void
    {
        $this->preparar();
        $this->assertTrue(app(ImpuestosGarantizadosListadoService::class)->desdeLiquidaciones(collect())->isEmpty());
    }
}
