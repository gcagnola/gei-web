<?php

namespace Tests\Unit\Services;

use App\Services\AgrupadorFiscalFichaService;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

final class AgrupadorFiscalFichaServiceTest extends TestCase
{
    private function fila(string $tipo, string $partida, string $dom, ?int $id = null, string $cuenta = '11032461302', string $sede = '1'): object
    {
        return (object) [
            'rol'=>'INQUILINO', 'cuenta'=>$cuenta, 'sucursal_cobol'=>$sede,
            'tipo'=>$tipo, 'partida'=>$partida, 'domicilio_fiscal'=>null,
            'domicilio_inquilino'=>$dom, 'inmueble_id'=>$id,
            'inmueble_canonico_id'=>$id, 'domicilio_canonico'=>$id ? $dom : null,
            'domicilio'=>$id ? $dom : null,
        ];
    }

    private function agrupar(array $grupos): Collection
    {
        return (new AgrupadorFiscalFichaService())->agrupar(collect($grupos)->map(fn($g)=>collect($g)));
    }

    public function test_domicilio_documental_unico_comparte_grupo_sin_adquirir_vinculo(): void
    {
        $ii = $this->fila('II','97389/0004','3 DE FEBRERO 3777');
        $ss = $this->fila('SS','15560/10','3 DE FEBRERO 3777',8939);
        $tm = $this->fila('TM','61462','3 DE FEBRERO 3777',8939);
        $g = $this->agrupar(['II'=>[$ii],'SS'=>[$ss],'TM'=>[$tm]]);
        self::assertCount(1,$g);
        self::assertCount(3,$g->first());
        self::assertNull($g->first()->get('II')->first()->inmueble_id);
        self::assertSame('3 DE FEBRERO 3777',json_decode($g->keys()->first(),true)[2]);
    }

    public function test_domicilios_documentales_distintos_conservan_todos_los_antecedentes(): void
    {
        $ii1 = $this->fila('II','97389/0004','3 DE FEBRERO 3751');
        $ii2 = $this->fila('II','97389/0004','3 DE FEBRERO 3777');
        $ss = $this->fila('SS','15560/10','3 DE FEBRERO 3777',8939);
        $g = $this->agrupar(['II'=>[$ii1,$ii2],'SS'=>[$ss]]);
        self::assertCount(2,$g);
        $k = $g->keys()->first(fn($k)=>str_contains($k,'Domicilios documentales distintos'));
        self::assertNotNull($k);
        self::assertStringContainsString('3751',$k);
        self::assertStringContainsString('3777',$k);
        self::assertCount(2,$g->get($k)->get('II'));
    }

    public function test_no_mezcla_cuentas_ni_sedes_y_no_elige_entre_dos_inmuebles(): void
    {
        $dom = '3 DE FEBRERO 3777';
        $ii = $this->fila('II','1',$dom);
        $ss = $this->fila('SS','2',$dom,8939);
        $tm = $this->fila('TM','3',$dom,8940);
        $otra = $this->fila('II','4',$dom,null,'11030000101');
        $st = $this->fila('II','5',$dom,null,'11032461302','2');
        $g = $this->agrupar(['II'=>[$ii],'SS'=>[$ss],'TM'=>[$tm],'OTRA'=>[$otra],'ST'=>[$st]]);
        self::assertCount(5,$g);
        self::assertTrue($g->every(fn($partidas)=>$partidas->count()===1));
    }

    public function test_normaliza_variantes_de_departamento_interno(): void
    {
        foreach ([
            'ESPORA 539 DPTO. INTERNO',
            'ESPORA 539 DTO INTERNO',
            'ESPORA 539 DEPTO INTERNO',
            'ESPORA 539 DEPARTAMENTO INTERNO',
            'ESPORA 539 INT.',
            'ESPORA 539 INTERNO',
            '  Espora 539  Dpto.  Interno  ',
        ] as $dom) {
            self::assertSame(
                'ESPORA 539 INTERNO',
                AgrupadorFiscalFichaService::domicilio($dom),
                $dom
            );
        }
    }

    public function test_agrupa_partidas_de_espora_sin_crear_vinculo_fisico(): void
    {
        $cuenta = '12020934802';

        $ss1 = $this->fila('SS','41996/00','ESPORA 539 DPTO. INTERNO',null,$cuenta);
        $ss2 = $this->fila('SS','41996/00','ESPORA 539 INTERNO',null,$cuenta);

        $tm1 = $this->fila('TM','75457','ESPORA 539 DTO INTERNO',null,$cuenta);
        $tm2 = $this->fila('TM','75457','ESPORA 539 INTERNO',null,$cuenta);

        $ii = $this->fila('II','118612/0004','ESPORA 740',null,$cuenta);
        $ii->domicilio_fiscal = 'ESPORA 740';
        $ii->domicilio_inquilino = 'ESPORA 539 INTERNO';

        foreach ([$ss1,$ss2,$tm1,$tm2,$ii] as $fila) {
            $fila->rol = 'PROPIETARIO';
        }

        $g = $this->agrupar([
            'SS'=>[$ss1,$ss2],
            'TM'=>[$tm1,$tm2],
            'II'=>[$ii],
        ]);

        self::assertCount(2,$g);

        $clave = $g->keys()->first(
            fn($k)=>json_decode($k,true)[2] === 'ESPORA 539 INTERNO'
        );

        self::assertNotNull($clave);
        self::assertNull(json_decode($clave,true)[1]);
        self::assertCount(2,$g->get($clave));
        self::assertCount(2,$g->get($clave)->get('SS'));
        self::assertCount(2,$g->get($clave)->get('TM'));

        self::assertSame('ESPORA 539 DPTO. INTERNO',$ss1->domicilio_inquilino);
        self::assertNull($ss1->inmueble_id);
        self::assertNull($tm1->inmueble_id);
    }

    public function test_normalizacion_preserva_diferencias_de_unidad(): void
    {
        foreach ([
            ['ESPORA 539','ESPORA 740'],
            ['ESPORA 539','ESPORA 539 INTERNO'],
            ['ESPORA 539 DTO 1','ESPORA 539 DTO 2'],
            ['ESPORA 539 INTERNO A','ESPORA 539 INTERNO B'],
            ['ESPORA 539 UNIDAD 03-01','ESPORA 539 UNIDAD 03/01'],
        ] as [$a,$b]) {
            self::assertNotSame(
                AgrupadorFiscalFichaService::domicilio($a),
                AgrupadorFiscalFichaService::domicilio($b)
            );
        }
    }

    public function test_domicilios_internos_no_mezclan_cuentas_ni_sucursales(): void
    {
        $a = $this->fila('SS','1','ESPORA 539 DTO INTERNO');
        $b = $this->fila('TM','2','ESPORA 539 INTERNO',null,'11030000101');
        $c = $this->fila('II','3','ESPORA 539 INTERNO',null,'11032461302','2');

        $g = $this->agrupar([
            'SS'=>[$a],
            'TM'=>[$b],
            'II'=>[$c],
        ]);

        self::assertCount(3,$g);
    }

}
