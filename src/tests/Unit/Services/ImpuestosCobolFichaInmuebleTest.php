<?php

namespace Tests\Unit\Services;

use App\Services\ImpuestosCobolFichaConsultaService as Servicio;
use PHPUnit\Framework\TestCase;

final class ImpuestosCobolFichaInmuebleTest extends TestCase
{
    public function test_cuenta_compartida_entre_inmuebles_no_se_asigna_por_propietario(): void
    {
        $relaciones = collect([
            (object)['cuenta'=>'12020841104','canonico'=>4429],
            (object)['cuenta'=>'12020841104','canonico'=>9711],
            (object)['cuenta'=>'11032316203','canonico'=>4429],
            (object)['cuenta'=>'11032316203','canonico'=>4429],
            (object)['cuenta'=>'11032290510','canonico'=>9711],
        ]);
        self::assertSame(['11032316203'], Servicio::cuentasInequivocas($relaciones,4429)->all());
        self::assertSame(['11032290510'], Servicio::cuentasInequivocas($relaciones,9711)->all());
    }

    public function test_incorpora_novedad_historica_sin_duplicar_partida_ni_vinculo_fisico(): void
    {
        $fisica = (object)['tipo'=>'TM','partida'=>'130189','sucursal_cobol'=>'1','asociacion'=>'FISICA'];
        $base = ['vinculos'=>collect([$fisica]), 'fotografias'=>collect(),
            'distribuciones'=>collect(), 'novedades'=>collect()];
        $original = (object)[
            'tipo'=>'TM','partida'=>'130200','sucursal_cobol'=>'1',
            'fotografia'=>'SF_DIARIO_ANTERIOR','maestro_id'=>1,'distribucion_id'=>2,'novedad_id'=>768,
            'cuenta_propietario_fiscal'=>'12020841104','domicilio_fiscal'=>'FREYRE 2353','baja'=>false,
            'cuenta_inquilino_cobol'=>'11032316203','porcentaje_cobol'=>'100.00','garantia_cobol'=>'G',
            'importe'=>'8635.50','cuota'=>12,'fecha_vencimiento_cobol'=>'10122026',
            'fecha_desde_cobol'=>'01122026','fecha_hasta_cobol'=>'31122026',
        ];
        $actual = clone $original;
        $actual->fotografia = 'SF_DIARIO_ACTUAL';
        $actual->maestro_id = 3; $actual->distribucion_id = 4; $actual->novedad_id = null;
        $yaVinculada = clone $original; $yaVinculada->partida = '130189';
        $resultado = Servicio::incorporarDocumentales($base,collect([$original,clone $original,$actual,$yaVinculada]));
        self::assertSame(['130189','130200'],$resultado['vinculos']->pluck('partida')->all());
        self::assertSame(['FISICA','DOCUMENTAL'],$resultado['vinculos']->pluck('asociacion')->all());
        self::assertCount(2,$resultado['fotografias']);
        self::assertCount(2,$resultado['distribuciones']);
        self::assertCount(1,$resultado['novedades']);
        self::assertSame('8635.50',$resultado['novedades']->first()->importe);
        self::assertSame('11032316203',$resultado['distribuciones']->first()->cuenta_inquilino_cobol);
    }
}
