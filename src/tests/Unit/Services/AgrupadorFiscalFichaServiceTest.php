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


    public function test_equivalencias_documentales_reales_sf_st(): void
    {
        $casos = [
            ['4 DE ENERO 2850 P.1 DPTO.1',
             '4 DE ENERO 2850 P.1 DTO.1'],

            ['9 DE JULIO 3058 P.A.',
             '9 DE JULIO 3058 PA'],

            ['CDA BUSTAMANTE 2215 P.1-DTO.5',
             'CDA BUSTAMANTE 2215-P.1-DTO.5'],

            ['CDA BUSTAMANTE 2215 P.1- DTO.5',
             'CDA BUSTAMANTE 2215 P.1 DTO.5'],

            ['GDOR VERA 3364 P.A. DTO.3',
             'GDOR VERA 3364 PA DTO.3'],

            ['GRAL PAZ 4350 P.6 DTO.49',
             'GRAL PAZ 4350 P.6-DTO 49'],

            ['SAN MARTIN 3080 P.1 DTO.1',
             'SAN MARTIN 3080 P.1, DTO.1'],

            ['AV.LUJAN 2947 P.A.DPTO.1',
             'AV.LUJAN 2947 P.AL.DPTO.1'],

            ['AV.LUJAN 2947 P.A.DPTO.1',
             'AVENIDA LUJAN 2947 PLANTA ALTA DTO 1'],

            ['IRIONDO 1978 DPTO. E PB.',
             'IRIONDO 1978 DPTO.E PB.'],

            ['AVDA BLAS PARERA 8175/77',
             'AVENIDA BLAS PARERA 8175/77'],

            ['4 DE ENERO 1875 DTO.1-',
             '4 DE ENERO 1875 DTO.1'],
        ];

        foreach ($casos as [$a,$b]) {
            self::assertSame(
                AgrupadorFiscalFichaService::domicilio($a),
                AgrupadorFiscalFichaService::domicilio($b),
                $a.' / '.$b
            );
        }
    }

    public function test_no_fusiona_domicilios_con_diferencias_reales(): void
    {
        $casos = [
            ['SAN MARTIN 2116 UNIDAD 5',
             'SAN MARTIN 2118 UNIDAD 5'],

            ['AMENABAR 2814 PISO 2',
             'AMENABAR 2814 PISO 3'],









            ['STO.TOME MANZ.1819 PARC.11-1',
             'STO.TOME MANZ.1819 PARC.11-2'],

            ['AV LUJAN 2947 PA CONTRAFRENTE',
             'AV LUJAN 2947 PA DTO.1'],

            ['AV LUJAN 2947 PA DTO.1',
             'AV LUJAN 2947 PB DTO.1'],

            ['AV LUJAN 2947 PA DTO.1',
             'AV LUJAN 2947 PA DTO.2'],
        ];

        foreach ($casos as [$a,$b]) {
            self::assertNotSame(
                AgrupadorFiscalFichaService::domicilio($a),
                AgrupadorFiscalFichaService::domicilio($b),
                $a.' / '.$b
            );
        }
    }

    public function test_agrupa_tres_partidas_de_maidana_y_calvo(): void
    {
        $cuenta = '21030304909';

        $ii = $this->fila('II','143043/0001',
            'AV.LUJAN 2947 P.A.DPTO.1',null,$cuenta,'2');

        $ss = $this->fila('SS','9374',
            'AV.LUJAN 2947 P.AL.DPTO.1',null,$cuenta,'2');

        $tm = $this->fila('TM','52455',
            'AV.LUJAN 2947 P.A.DPTO.1',null,$cuenta,'2');

        $g = $this->agrupar([
            'II'=>[$ii],
            'SS'=>[$ss],
            'TM'=>[$tm],
        ]);

        self::assertCount(1,$g);
        self::assertCount(3,$g->first());
        self::assertSame(
            'AVENIDA LUJAN 2947 PLANTA ALTA DTO 1',
            json_decode($g->keys()->first(),true)[2]
        );
        self::assertNull(json_decode($g->keys()->first(),true)[1]);
        self::assertNull($ii->inmueble_id);
        self::assertNull($ss->inmueble_id);
        self::assertNull($tm->inmueble_id);
    }


    public function test_equivalencias_confirmadas_manualmente(): void
    {
        $casos = [
            ['4 DE ENERO 2850 P.5 DPTO.2 INT.',
             '4 DE ENERO 2850 P.5 DTO.2'],

            ['REP DE DIRIA 3718 P.2 DTO.6',
             'REP DE SIRIA 3718 P.2 DTO.6'],

            ['9 DE JULIO 1574 D.2 PB',
             '9 DE JULIO 1574 PB.2'],

            ['R. DE JANEIRO 1695',
             'RIO DE JANEIRO 1695 P.A.'],

            ['R. DE JANEIRO 1695 P.ALTA',
             'RIO DE JANEIRO 1695 P.A.'],
        ];

        // El cuarto caso sin planta no debe equipararse
        // automáticamente con una unidad de planta alta.
        $casos[3][1] = 'RIO DE JANEIRO 1695';

        foreach ($casos as [$a,$b]) {
            self::assertSame(
                AgrupadorFiscalFichaService::domicilio($a),
                AgrupadorFiscalFichaService::domicilio($b),
                $a.' / '.$b
            );
        }
    }

    public function test_equivalencias_manuales_no_se_generalizan(): void
    {
        foreach ([
            ['OTRA CALLE 100 DTO.2 INT.',
             'OTRA CALLE 100 DTO.2'],

            ['RIO DE JANEIRO 1695',
             'RIO DE JANEIRO 1695 P.A.'],

            ['REP DE SIRIA 3718 P.2 DTO.6',
             'REP DE SIRIA 3718 P.2 DTO.7'],

            ['9 DE JULIO 1574 D.2 PB',
             '9 DE JULIO 1574 D.3 PB'],
        ] as [$a,$b]) {
            self::assertNotSame(
                AgrupadorFiscalFichaService::domicilio($a),
                AgrupadorFiscalFichaService::domicilio($b)
            );
        }
    }


    public function test_cuenta_inquilino_exacta_prioriza_su_domicilio_sin_unificar_partidas_fisicamente(): void
    {
        $grupos = [];
        foreach ([
            ['SS','66310/12'], ['SS','66310/13'], ['II','102351/0051'],
            ['II','102351/0052'], ['TM','130200'], ['TM','130201'],
        ] as [$tipo,$partida]) {
            $r = $this->fila($tipo,$partida,'AV.FREYRE 2349 COCH.1 2 Y 3',null,'11032316203');
            $r->cuenta_inquilino_cobol = $r->cuenta;
            $r->domicilio_fiscal = 'AVDA FREYRE 2353';
            $grupos[$partida] = [$r];
        }
        foreach ([['SS','66310/01'],['II','102351/0035'],['TM','130189']] as [$tipo,$partida]) {
            $r = $this->fila($tipo,$partida,'AVDA FREYRE 2353',9711,'11032290510');
            $r->cuenta_inquilino_cobol = $r->cuenta;
            $r->domicilio_fiscal = 'AVDA FREYRE 2353';
            $grupos[$partida] = [$r];
        }
        $g = $this->agrupar($grupos);
        self::assertCount(2,$g);
        $cocheras = $g->keys()->first(fn($k)=>str_contains($k,'2349'));
        $local = $g->keys()->first(fn($k)=>str_contains($k,'2353'));
        self::assertNotNull($cocheras);
        self::assertNotNull($local);
        self::assertCount(6,$g->get($cocheras));
        self::assertCount(3,$g->get($local));
        self::assertNull(json_decode($cocheras,true)[1]);
        self::assertSame(9711,json_decode($local,true)[1]);
        foreach ($g->get($cocheras) as $filas) {
            self::assertNull($filas->first()->inmueble_id);
            self::assertSame('AVDA FREYRE 2353',$filas->first()->domicilio_fiscal);
        }
    }

    public function test_no_prioriza_domicilio_de_otro_inquilino_ni_cambia_criterio_propietario(): void
    {
        $r = $this->fila('TM','1','CALLE 200',null,'11032316203');
        $r->cuenta_inquilino_cobol = '11032290510';
        $r->domicilio_fiscal = 'CALLE 100';
        $p = clone $r;
        $p->rol = 'PROPIETARIO';
        $p->cuenta = '12020841104';
        $g = $this->agrupar(['INQ'=>[$r],'PROP'=>[$p]]);
        self::assertCount(2,$g);
        foreach ($g->keys() as $k) self::assertSame('CALLE 100',json_decode($k,true)[2]);
    }

}
