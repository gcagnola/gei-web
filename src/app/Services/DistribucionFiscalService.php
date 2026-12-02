<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Distribución documental confirmada. No genera débitos ni presume vigencia de IMPACAR. */
final class DistribucionFiscalService
{
    public function candidatos(object $s)
    {
        if (!$s->tipo_cobol || !in_array((string)$s->sucursal_cobol,['1','2'],true)) return collect();
        $resultado = collect();
        foreach (['PROPIETARIO'=>['partidas','cuenta_propietario_cobol'], 'INQUILINO'=>['distribuciones','cuenta_inquilino_cobol']] as $rol=>[$tabla,$campo]) {
            $q = DB::table('impuestos_cobol_'.$tabla.' as f')->join('clientes_cuentas as c',function ($j) use ($campo,$rol) {
                $j->on('c.cuenta','=','f.'.$campo)->where('c.rol',$rol);
            })->where('f.tipo',$s->tipo_cobol)->where('f.partida',$s->partida_cobol)->where('f.sucursal_cobol',$s->sucursal_cobol)
                ->where('c.cuenta','like',((string)$s->sucursal_cobol === '1' ? ($rol === 'PROPIETARIO' ? '1202' : '1103') : ($rol === 'PROPIETARIO' ? '2202' : '2103')).'%')
                ->select('c.id','c.cuenta','c.rol','f.fotografia_id');
            if ($rol === 'INQUILINO') $q->addSelect('f.porcentaje_cobol','f.garantia_cobol');
            else $q->addSelect('f.baja');
            $resultado = $resultado->concat($q->get());
        }
        return $resultado->groupBy('id')->map(fn($filas)=>(object)[
            'id'=>$filas->first()->id,'cuenta'=>$filas->first()->cuenta,'rol'=>$filas->first()->rol,
            'evidencias'=>$filas->values()->all(),
        ])->sortBy('cuenta');
    }

    /** Reparte centavos por mayor resto, con desempate estable por cuenta. */
    public static function repartir(int $total, array $puntos): array
    {
        if ($total <= 0 || !$puntos || array_sum($puntos) !== 10000 || min($puntos) <= 0 || max($puntos)>10000) {
            throw ValidationException::withMessages(['porcentajes'=>'Los porcentajes positivos deben sumar exactamente 100,00 %.']);
        }
        ksort($puntos,SORT_NUMERIC);
        $montos=[]; $restos=[];
        foreach ($puntos as $id=>$p) {
            $parte = ($total % 10000)*$p;
            $montos[$id] = intdiv($total,10000)*$p + intdiv($parte,10000);
            $restos[$id] = $parte % 10000;
        }
        arsort($restos,SORT_NUMERIC);
        $faltan = $total-array_sum($montos);
        foreach (array_keys($restos) as $id) { if ($faltan-- <= 0) break; $montos[$id]++; }
        if (min($montos)<=0) throw ValidationException::withMessages(['porcentajes'=>'Una distribución positiva resulta inferior a un centavo.']);
        return $montos;
    }

    public function confirmar(int $servicio,int $boleta,int $usuario,array $datos): void
    {
        DB::transaction(function () use ($servicio,$boleta,$usuario,$datos) {
            $b=DB::table('servicios_boletas')->where('id',$boleta)->where('inmueble_servicio_id',$servicio)->lockForUpdate()->first();
            abort_if(!$b,404);
            $s=DB::table('inmuebles_servicios')->where('id',$servicio)->lockForUpdate()->first();
            abort_if(!$s,404);
            if ($b->estado_gei !== 'SIN_DISTRIBUIR' || DB::table('servicios_boletas_distribuciones')->where('boleta_id',$boleta)->exists()) {
                throw ValidationException::withMessages(['porcentajes'=>'La boleta ya tiene una distribución. No se sobrescribirá.']);
            }
            $candidatos=$this->candidatos($s); $puntos=[];
            foreach ($datos['porcentajes'] as $id=>$valor) {
                if ($valor===null || $valor==='') continue;
                $p=PagosBoletasFiscalService::centavos((string)$valor);
                if ($p===0) continue;
                if (!$candidatos->has($id)) throw ValidationException::withMessages(['porcentajes'=>'Cuenta no respaldada por la clave fiscal.']);
                if ($candidatos->where('cuenta',$candidatos->get($id)->cuenta)->where('rol',$candidatos->get($id)->rol)->count() !== 1) throw ValidationException::withMessages(['porcentajes'=>'Cuenta ambigua en el maestro de clientes.']);
                $puntos[$id]=$p;
            }
            $montos=self::repartir(PagosBoletasFiscalService::centavos((string)$b->importe),$puntos);
            foreach ($montos as $id=>$importe) {
                $c=$candidatos->get($id);
                DB::table('servicios_boletas_distribuciones')->insert([
                    'boleta_id'=>$boleta,'rol'=>$c->rol,'cliente_cuenta_id'=>$id,
                    'porcentaje'=>PagosBoletasFiscalService::decimal($puntos[$id]),'importe'=>PagosBoletasFiscalService::decimal($importe),
                    'estado'=>'CONFIRMADO','evidencia_regla'=>json_encode(['origen'=>'CONFIRMACION_MANUAL','usuario_id'=>$usuario,'fundamento'=>$datos['fundamento'],'cuenta'=>$c->cuenta,'antecedentes'=>$c->evidencias],JSON_THROW_ON_ERROR),
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
            }
            DB::table('servicios_boletas')->where('id',$boleta)->update(['estado_gei'=>'DISTRIBUIDO','updated_at'=>now()]);
        });
    }
}
