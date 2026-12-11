<?php

namespace Tests\Feature;

use App\Services\ImpuestosGarantizadosPreparacionService;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class ImpuestosGarantizadosBanderaTest extends TestCase
{
    public function test_comandos_documentales_bloqueados_con_bandera_apagada(): void
    {
        config(['fiscal.impuestos_garantizados_autonomos' => false]);
        foreach ([
            'impuestos-garantizados:calcular' => ['fotografia' => 1],
            'impuestos-garantizados:numerar' => ['proceso' => 1],
            'impuestos-garantizados:pdf' => ['proceso' => 1],
            'impuestos-garantizados:registrar-pdf' => ['proceso' => 1, 'lote' => str_repeat('a', 64)],
            'impuestos-garantizados:registrar-reconstruccion' => ['periodo' => '202612', 'lote' => str_repeat('a', 64)],
        ] as $comando => $argumentos) {
            self::assertSame(1, Artisan::call($comando, $argumentos));
            self::assertStringContainsString('Motor documental autonomo deshabilitado', Artisan::output());
        }
    }

    public function test_preparacion_persistente_bloqueada_antes_de_consultar_bd(): void
    {
        config(['fiscal.impuestos_garantizados_autonomos' => false]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Motor documental autonomo deshabilitado');
        app(ImpuestosGarantizadosPreparacionService::class)->preparar(1, '2026-12-10', '202611', 1, [], true);
    }
}
