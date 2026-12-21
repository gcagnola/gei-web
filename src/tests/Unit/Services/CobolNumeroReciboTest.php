<?php

namespace Tests\Unit\Services;

use App\Services\CobolImpresionParser;
use PHPUnit\Framework\TestCase;

final class CobolNumeroReciboTest extends TestCase
{
    private function raw(string $primero, string $segundo, string $cuit = ''): string
    {
        // Cabeceras sintéticas con la estructura de las impresiones reales.
        return "C6\n     18/12/2026 p9      18/12/2026 p9\n\n"
            ."CLIENTE PRUEBA     1103/12345/01     CLIENTE PRUEBA     1103/12345/01\n"
            ."DOMICILIO          15/12/2026       DOMICILIO          15/12/2026\n"
            ."Consumidor Final    {$cuit}      {$primero}     01         Consumidor Final     {$cuit}      {$segundo}     01\n\n"
            ."PESOS CIEN MIL     PESOS CIEN MIL\n"
            ."D E B I T O S      D E B I T O S\n"
            ."01 A CUENTA ALQUILERES     100000,00\n"
            ."         031798 18/12      031798 18/12\n"
            ."         100000,00         100000,00\n";
    }

    public function test_extrae_correlativo_de_cabecera_y_no_movimiento(): void
    {
        $datos = (new CobolImpresionParser())->parsear($this->raw('741660', '741660', '20.12345678.9'));
        self::assertSame('741660', $datos['numero_recibo']);
        self::assertSame('1103/12345/01', $datos['cuenta']);
        self::assertSame('2026-12-18', $datos['fecha_documento']);
        self::assertSame('100000.00', $datos['importe_total']);
        self::assertSame('RECIBO_LIQUIDACION', $datos['tipo_documento']);
    }

    public function test_sin_cuit_y_con_ceros_iniciales(): void
    {
        self::assertSame('000123', (new CobolImpresionParser())->parsear($this->raw('000123', '000123'))['numero_recibo']);
    }

    public function test_copias_con_numeros_distintos_no_asignan_recibo(): void
    {
        self::assertNull((new CobolImpresionParser())->parsear($this->raw('741660', '741663'))['numero_recibo']);
        self::assertNull((new CobolImpresionParser())->parsear($this->raw('741660', '******'))['numero_recibo']);
    }

    public function test_distintas_cuentas_en_la_cabecera_no_asignan_recibo(): void
    {
        $raw = str_replace('     CLIENTE PRUEBA     1103/12345/01', '     CLIENTE PRUEBA     1103/54321/01', $this->raw('741660', '741660'));
        self::assertNull((new CobolImpresionParser())->parsear($raw)['numero_recibo']);
    }

    public function test_sin_numero_en_cabecera_no_toma_el_detalle(): void
    {
        self::assertNull((new CobolImpresionParser())->parsear($this->raw('******', '******'))['numero_recibo']);
        self::assertNull((new CobolImpresionParser())->parsear('LIQUIDACION DE DEUDA')['numero_recibo']);
    }
}
