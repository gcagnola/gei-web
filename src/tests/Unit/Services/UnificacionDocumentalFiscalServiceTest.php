<?php

namespace Tests\Unit\Services;

use App\Services\AgrupadorFiscalFichaService;
use App\Services\UnificacionDocumentalFiscalService as Doc;
use PHPUnit\Framework\TestCase;

final class UnificacionDocumentalFiscalServiceTest extends TestCase
{
    private function fila(string $tipo,string $partida,string $dom,string $cuenta='21030304909',string $sede='2'): object
    {
        return (object)['rol'=>'INQUILINO','cuenta'=>$cuenta,'sucursal_cobol'=>$sede,'tipo'=>$tipo,'partida'=>$partida,'domicilio_fiscal'=>$dom,'domicilio_inquilino'=>'AV LUJAN 2947 PA CONTRAFRENTE','cuenta_inquilino_cobol'=>$cuenta,'cuenta_propietario_inquilino'=>'22020021302','inmueble_id'=>null,'inmueble_canonico_id'=>null];
    }

    private function decision($partidas,string $accion='UNIFICAR'): object
    {
        return (object)['id'=>7,'rol'=>'INQUILINO','cuenta'=>'21030304909','sucursal_cobol'=>'2','decision'=>$accion,'domicilio'=>'AV LUJAN 2947 PLANTA ALTA DTO 1','revertido_at'=>null,'evidencia'=>json_encode($partidas->map(fn($g)=>Doc::resumen($g))->all())];
    }

    public function test_sede_y_rol_de_cuenta_completa(): void
    {
        self::assertSame('2',Doc::sede('INQUILINO','21030304909'));
        self::assertSame('1',Doc::sede('PROPIETARIO','12020495408'));
        self::assertNull(Doc::sede('PROPIETARIO','21030304909'));
        self::assertNull(Doc::sede('INQUILINO','2103030490'));
    }

    public function test_decision_unifica_solo_presentacion_y_preserva_filas(): void
    {
        $a=$this->fila('II','143043/0001','AV.LUJAN 2947 P.A.DPTO.1');
        $b=$this->fila('SS','9374','AV.LUJAN 2947 P.AL.DPTO.1');
        $p=collect([$a,$b])->groupBy(fn($x)=>Doc::clave($x));
        $mapa=Doc::evaluar($this->decision($p),$p);
        self::assertCount(2,$mapa);
        $g=(new AgrupadorFiscalFichaService())->agrupar($p,$mapa);
        self::assertCount(1,$g);
        self::assertCount(2,$g->first());
        self::assertNull(json_decode($g->keys()->first(),true)[1]);
        self::assertSame('AV LUJAN 2947 PLANTA ALTA DTO 1',json_decode($g->keys()->first(),true)[2]);
        self::assertSame('AV.LUJAN 2947 P.A.DPTO.1',$a->domicilio_fiscal);
        self::assertNull($a->inmueble_id);
    }

    public function test_separar_prevalece_sobre_normalizacion_automatica(): void
    {
        $a=$this->fila('II','1','AV LUJAN 2947 PA DTO 1');
        $b=$this->fila('SS','2','AV LUJAN 2947 PA DTO 1');
        $p=collect([$a,$b])->groupBy(fn($x)=>Doc::clave($x));
        $agrupador=new AgrupadorFiscalFichaService();
        self::assertCount(1,$agrupador->agrupar($p));
        self::assertCount(2,$agrupador->agrupar($p,Doc::evaluar($this->decision($p,'SEPARAR'),$p)));
    }

    public function test_firma_estable_ante_fotos_repetidas_y_bloqueo_de_evidencia_nueva(): void
    {
        $a=$this->fila('II','1','DOMICILIO 1');
        $b=$this->fila('SS','2','DOMICILIO 2');
        $p=collect([$a,$b])->groupBy(fn($x)=>Doc::clave($x));
        $d=$this->decision($p);
        $c=clone $a; $c->fotografia='NUEVA'; $c->importe=999;
        $p[Doc::clave($a)]->push($c);
        self::assertNotNull(Doc::evaluar($d,$p));
        $c->domicilio_fiscal='DOMICILIO 3';
        self::assertNull(Doc::evaluar($d,$p));
        $c->domicilio_fiscal=$a->domicilio_fiscal;
        $c->inmueble_id=99;
        self::assertNull(Doc::evaluar($d,$p));
        $c->inmueble_id=null; $c->vinculo_fiscal_global_id=99;
        self::assertNull(Doc::evaluar($d,$p));
    }

    public function test_no_aplica_si_falta_partida_o_cuenta_no_corresponde_o_se_revirtio(): void
    {
        $p=collect([$this->fila('II','1','A 1'),$this->fila('SS','2','A 2')])->groupBy(fn($x)=>Doc::clave($x));
        $d=$this->decision($p);
        self::assertNull(Doc::evaluar($d,$p->take(1)));
        $d->cuenta='21030304908';
        self::assertNull(Doc::evaluar($d,$p));
        $d->cuenta='21030304909'; $d->revertido_at='2026-12-04';
        self::assertNull(Doc::evaluar($d,$p));
    }
    public function test_sugerencias_solo_partidas_disponibles_y_domicilio_inequivoco(): void
    {
        $a=$this->fila('II','1','AV.LUJAN 2947 P.A.DPTO.1');
        $b=$this->fila('SS','2','AV.LUJAN 2947 P.AL.DPTO.1');
        $c=$this->fila('TM','3','AV.LUJAN 2947 P.A.DPTO.1');
        $c->inmueble_id=99;
        $d=$this->fila('II','4','AV.LUJAN 2947 P.A.DPTO.2');
        $p=collect([$a,$b,$c,$d])->groupBy(fn($x)=>Doc::clave($x))->map(fn($g)=>Doc::resumen($g));
        $s=Doc::sugerencias($p,[]);
        self::assertCount(1,$s);
        self::assertSame([Doc::clave($a),Doc::clave($b)],$s->first());
        self::assertCount(0,Doc::sugerencias($p,[Doc::clave($a)=>7]));
    }

    public function test_formato_cuenta_visible(): void
    {
        self::assertSame('2103/03049/09',Doc::cuentaVisible('21030304909'));
        self::assertSame('2202/00213/02',Doc::cuentaVisible('22020021302'));
    }
    public function test_domicilios_identicos_no_son_propuestas(): void
    {
        $p=collect([$this->fila('TM','4902110','AUSTRIA 1173 A.DEL SAUCE'),$this->fila('TM','4902120','AUSTRIA 1173 A.DEL SAUCE')])->groupBy(fn($x)=>Doc::clave($x))->map(fn($g)=>Doc::resumen($g));
        self::assertCount(0,Doc::sugerencias($p,[]));
        self::assertCount(0,Doc::gruposRevision($p,[]));
        self::assertCount(2,Doc::coincidenciasExactas($p));
    }

    public function test_variantes_reales_siguen_disponibles_para_revision(): void
    {
        $p=collect([$this->fila('II','1','AV.LUJAN 2947 P.A.DPTO.1'),$this->fila('SS','2','AV.LUJAN 2947 P.AL.DPTO.1'),$this->fila('TM','3','AV.LUJAN 2947 P.A.DPTO.1')])->groupBy(fn($x)=>Doc::clave($x))->map(fn($g)=>Doc::resumen($g));
        self::assertCount(1,Doc::sugerencias($p,[]));
        self::assertCount(3,Doc::gruposRevision($p,[])->flatten()->unique());
        self::assertCount(0,Doc::gruposRevision($p,array_fill_keys($p->keys()->all(),1)));
    }
    private function compartida(string $tipo,string $partida,string $foto='ST_TEST'): array
    {
        $a=$this->fila($tipo,$partida,'AV.7 DE MARZO 1598 INT.PB.','22020026309');
        $a->rol='PROPIETARIO'; $a->cuenta_inquilino_cobol='21030194905';
        $a->domicilio_inquilino='AV.7 DE MARZO 1598 INT.PB.';
        $a->porcentaje_cobol='50.00'; $a->garantia_cobol='N'; $a->fotografia=$foto;
        $b=clone $a; $b->cuenta_inquilino_cobol='21030195009';
        $b->domicilio_inquilino='AV.7 DE MARZO 1598 INT.P.ALTA';
        return [$a,$b];
    }

    public function test_partidas_compartidas_conservan_unidades_y_no_duplican_impuestos(): void
    {
        $p=collect(array_merge($this->compartida('SS','2189'),$this->compartida('TM','24560')))->groupBy(fn($r)=>Doc::clave($r));
        $reparto=Doc::repartoComun($p);
        self::assertCount(2,$reparto['unidades']);
        self::assertCount(1,Doc::sugerenciasCompartidas($p,[]));
        $e=$p->map(function($g) use($reparto){return Doc::resumen($g)+['firma_compartida'=>Doc::firmaCompartida($g),'unidades'=>$reparto['unidades']];});
        $d=(object)['id'=>8,'rol'=>'PROPIETARIO','cuenta'=>'22020026309','sucursal_cobol'=>'2','decision'=>'COMPARTIR','domicilio'=>'AVENIDA 7 DE MARZO 1598','revertido_at'=>null,'evidencia'=>json_encode($e->all())];
        $mapa=Doc::evaluar($d,$p);
        self::assertCount(2,$mapa);
        $g=(new AgrupadorFiscalFichaService())->agrupar($p,$mapa);
        self::assertCount(1,$g);
        self::assertCount(2,$g->first());
        self::assertStringContainsString('Impuestos compartidos',json_decode($g->keys()->first(),true)[2]);
        self::assertNull(json_decode($g->keys()->first(),true)[1]);
        $p->first()->first()->porcentaje_cobol='40.00';
        self::assertNull(Doc::evaluar($d,$p));
    }

    public function test_no_suma_porcentajes_de_fotografias_distintas(): void
    {
        [$a,$b]=$this->compartida('SS','2189');
        $b->fotografia='OTRA';
        self::assertSame([],Doc::repartosCompartidos(collect([$a,$b])));
        $b->fotografia=$a->fotografia;
        self::assertCount(1,Doc::repartosCompartidos(collect([$a,$b,clone $a])));
        $b->domicilio_inquilino=$a->domicilio_inquilino;
        self::assertSame([],Doc::repartosCompartidos(collect([$a,$b])));
    }

    public function test_firma_compartida_ignora_copia_identica_pero_no_cambio_de_reparto(): void
    {
        [$a,$b]=$this->compartida('SS','2189');
        $p=collect([$a,$b]); $firma=Doc::firmaCompartida($p);
        $c=clone $a; $d=clone $b; $c->fotografia=$d->fotografia='NUEVA';
        $p->push($c,$d);
        self::assertSame($firma,Doc::firmaCompartida($p));
        $c->porcentaje_cobol='25.00';
        self::assertNotSame($firma,Doc::firmaCompartida($p));
    }
}
