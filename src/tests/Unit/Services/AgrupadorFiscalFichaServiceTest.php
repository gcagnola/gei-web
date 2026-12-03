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
}
