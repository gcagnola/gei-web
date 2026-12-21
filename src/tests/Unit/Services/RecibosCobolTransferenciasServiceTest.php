<?php

namespace Tests\Unit\Services;

use App\Services\Portal\RecibosCobolTransferenciasService as Servicio;
use PHPUnit\Framework\TestCase;

final class RecibosCobolTransferenciasServiceTest extends TestCase
{
    private function recibo(?string $numero, string $fecha): object
    {
        return (object) ['numero_recibo' => $numero, 'fecha_documento' => $fecha];
    }

    public function test_fecha_exacta_prevalece_sobre_candidatos_de_otros_dias(): void
    {
        self::assertSame(
            ['numero' => '741660', 'fecha' => '2026-12-18', 'exacta' => true],
            Servicio::seleccionar([$this->recibo('741660', '2026-12-18'), $this->recibo('741661', '2026-12-19')], '2026-12-18')
        );
    }

    public function test_reimpresiones_del_mismo_recibo_no_son_ambiguas(): void
    {
        $fila = $this->recibo('741660', '2026-12-18');
        self::assertSame(
            ['numero' => '741660', 'fecha' => '2026-12-18', 'exacta' => true],
            Servicio::seleccionar([$fila, $fila], '2026-12-18')
        );
    }

    public function test_fecha_distinta_muestra_solo_posible_coincidencia(): void
    {
        self::assertSame(
            ['numero' => '741660', 'fecha' => '2026-12-18', 'exacta' => false],
            Servicio::seleccionar([$this->recibo('741660', '2026-12-18')], '2026-12-17')
        );
    }

    public function test_dos_recibos_distintos_no_muestran_numero(): void
    {
        foreach (['2026-12-18', '2026-12-17'] as $fecha) {
            self::assertNull(Servicio::seleccionar([
                $this->recibo('741660', '2026-12-18'),
                $this->recibo('741663', '2026-12-18'),
            ], $fecha));
        }
    }

    public function test_numero_desconocido_no_permite_rescatar_otra_fecha(): void
    {
        self::assertNull(Servicio::seleccionar([
            $this->recibo(null, '2026-12-18'),
            $this->recibo('741660', '2026-12-19'),
        ], '2026-12-18'));
    }

    public function test_ruta_pdf_debe_corresponder_a_la_impresion_privada(): void
    {
        self::assertTrue(Servicio::rutaDocumentalValida('cobol/impresiones/pdf/2026/12/ejemplo.raw.pdf', 'ejemplo.raw.raw'));
        self::assertTrue(Servicio::rutaDocumentalValida('cobol/impresiones/pdf/2026/12/ejemplo.pdf', 'ejemplo.raw'));
        self::assertFalse(Servicio::rutaDocumentalValida(null, 'ejemplo.raw'));
        self::assertFalse(Servicio::rutaDocumentalValida('cobol/impresiones/pdf/2026/12/otro.pdf', 'ejemplo.raw'));
        self::assertFalse(Servicio::rutaDocumentalValida('cobol/impresiones/pdf/2026/12/../ejemplo.pdf', 'ejemplo.raw'));
        self::assertFalse(Servicio::rutaDocumentalValida('autogestion/transferencias/1/ejemplo.pdf', 'ejemplo.raw'));
    }

    public function test_sin_recibos_no_muestra_numero(): void
    {
        self::assertNull(Servicio::seleccionar([], '2026-12-18'));
    }
}
