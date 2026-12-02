<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Registro documental de pagos al prestador, nunca movimientos de caja o cuenta corriente. */
final class PagosBoletasFiscalService
{
    public static function centavos(string $valor): int
    {
        if (!preg_match('/^(\d{1,13})(?:\.(\d{1,2}))?$/D', $valor, $m)) {
            throw ValidationException::withMessages(['importe'=>'Importe inválido.']);
        }
        return (int)$m[1]*100 + (int)str_pad($m[2] ?? '',2,'0');
    }

    public static function decimal(int $centavos): string
    {
        return intdiv($centavos,100).'.'.str_pad((string)($centavos % 100),2,'0',STR_PAD_LEFT);
    }

    private function boleta(int $servicio, int $boleta): object
    {
        $b = DB::table('servicios_boletas')->where('id',$boleta)->where('inmueble_servicio_id',$servicio)->lockForUpdate()->first();
        abort_if($b === null,404);
        return $b;
    }

    private function total(int $boleta): int
    {
        return self::centavos((string)DB::table('servicios_boletas_pagos')->where('boleta_id',$boleta)->whereNull('anulado_at')->sum('importe'));
    }

    private function actualizarEstado(object $b, int $pagado, int $usuario, string $evidencia): void
    {
        $estado = $pagado === 0 ? 'NO_VERIFICADO' : ($pagado === self::centavos((string)$b->importe) ? 'PAGADO' : 'PAGO_PARCIAL');
        DB::table('servicios_boletas')->where('id',$b->id)->update([
            'estado_prestador'=>$estado,'verificacion_prestador'=>$evidencia,'verificado_prestador_at'=>now(),
            'verificado_prestador_por'=>$usuario,'updated_at'=>now(),
        ]);
    }

    public function registrar(int $servicio, int $boleta, int $usuario, array $datos): void
    {
        DB::transaction(function () use ($servicio,$boleta,$usuario,$datos) {
            $b = $this->boleta($servicio,$boleta);
            $referencia = trim($datos['referencia']);
            $importe = self::centavos((string)$datos['importe']);
            $existente = DB::table('servicios_boletas_pagos')->where('boleta_id',$boleta)->where('referencia',$referencia)->first();
            if ($existente) {
                if ($existente->anulado_at === null && (string)$existente->fecha_pago === $datos['fecha_pago'] && self::centavos((string)$existente->importe) === $importe) return;
                throw ValidationException::withMessages(['referencia'=>'Referencia ya utilizada; consultar el historial.']);
            }
            $total = $this->total($boleta);
            if (!in_array($b->estado_prestador,['NO_VERIFICADO','PENDIENTE','PAGO_PARCIAL'],true)) {
                throw ValidationException::withMessages(['importe'=>'El estado previo no admite registrar otro pago.']);
            }
            if ($importe <= 0 || $total + $importe > self::centavos((string)$b->importe)) {
                throw ValidationException::withMessages(['importe'=>'El pago supera el saldo nominal registrado o no es positivo.']);
            }
            DB::table('servicios_boletas_pagos')->insert([
                'boleta_id'=>$boleta,'fecha_pago'=>$datos['fecha_pago'],'importe'=>self::decimal($importe),
                'referencia'=>$referencia,'observaciones'=>$datos['observaciones'] ?? null,
                'registrado_por_usuario_id'=>$usuario,'created_at'=>now(),'updated_at'=>now(),
            ]);
            $this->actualizarEstado($b,$total+$importe,$usuario,'Pago documentado: '.$referencia);
        });
    }

    public function confirmarPendiente(int $servicio, int $boleta, int $usuario, string $evidencia): void
    {
        DB::transaction(function () use ($servicio,$boleta,$usuario,$evidencia) {
            $b = $this->boleta($servicio,$boleta);
            if ($this->total($boleta) !== 0 || self::centavos((string)$b->importe) <= 0 || !in_array($b->estado_prestador,['NO_VERIFICADO','PENDIENTE'],true)) {
                throw ValidationException::withMessages(['evidencia'=>'La boleta tiene pagos o un estado incompatible.']);
            }
            DB::table('servicios_boletas')->where('id',$boleta)->update([
                'estado_prestador'=>'PENDIENTE','verificacion_prestador'=>$evidencia,'verificado_prestador_at'=>now(),
                'verificado_prestador_por'=>$usuario,'updated_at'=>now(),
            ]);
        });
    }

    public function anular(int $servicio, int $boleta, int $pago, int $usuario, string $motivo): void
    {
        DB::transaction(function () use ($servicio,$boleta,$pago,$usuario,$motivo) {
            $b = $this->boleta($servicio,$boleta);
            $p = DB::table('servicios_boletas_pagos')->where('id',$pago)->where('boleta_id',$boleta)->lockForUpdate()->first();
            abort_if($p === null,404);
            if ($p->anulado_at !== null) return;
            DB::table('servicios_boletas_pagos')->where('id',$pago)->update([
                'anulado_at'=>now(),'anulado_por_usuario_id'=>$usuario,'motivo_anulacion'=>$motivo,'updated_at'=>now(),
            ]);
            $this->actualizarEstado($b,$this->total($boleta),$usuario,'Registro de pago anulado: '.$p->referencia.' — '.$motivo);
        });
    }
}
