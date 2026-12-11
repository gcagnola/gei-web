<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** NOVPART sin maestros contemporáneos: nunca determina responsabilidad, deuda o pago. */
final class AntecedentesNominalesFiscalService
{
    public const TABLA = 'impuestos_cobol_antecedentes_nominales';

    public static function decodificar(string $r): array
    {
        if (strlen($r) !== 60 || !ctype_digit(substr($r, 20, 38))) {
            throw new RuntimeException('Registro NOVPART inválido (longitud o campos numéricos).');
        }
        $tipo = trim(substr($r, 0, 2));
        $partida = trim(substr($r, 2, 18));
        if (!preg_match('/^[A-Z0-9]{1,2}$/D', $tipo) || $partida === '' || !preg_match('/^[ -~]+$/D', $partida)) {
            throw new RuntimeException('Clave fiscal NOVPART inválida.');
        }
        $centavos = substr($r, 23, 11);
        return [
            'tipo' => $tipo, 'partida' => $partida,
            'sucursal_cobol' => substr($r, 20, 1), 'cuota' => (int)substr($r, 21, 2),
            'importe' => ((string)(int)substr($centavos, 0, 9)).'.'.substr($centavos, 9, 2),
            'fecha_vencimiento_cobol' => substr($r, 34, 8),
            'fecha_desde_cobol' => substr($r, 42, 8), 'fecha_hasta_cobol' => substr($r, 50, 8),
            'registro_hex' => bin2hex($r),
        ];
    }

    public static function claveEvento(object $n): string
    {
        return json_encode([(int)$n->cuota, (string)$n->importe, (string)$n->fecha_vencimiento_cobol,
            (string)$n->fecha_desde_cobol, (string)$n->fecha_hasta_cobol], JSON_THROW_ON_ERROR);
    }

    /** Solo consulta claves previamente autorizadas en la ficha, nunca añade partidas. */
    public function paraPartidas(Collection $partidas): Collection
    {
        if ($partidas->isEmpty() || !Schema::hasTable(self::TABLA)) return collect();
        $claves = $partidas->filter(fn($p) => in_array((string)$p->sucursal_cobol, ['1','2'], true))
            ->unique(fn($p) => json_encode([$p->tipo,$p->partida,(string)$p->sucursal_cobol]));
        $resultado = collect();
        foreach ($claves->chunk(100) as $chunk) {
            $q = DB::table(self::TABLA)->where(function ($q) use ($chunk): void {
                foreach ($chunk as $p) {
                    $q->orWhere(fn($q) => $q->where('tipo',$p->tipo)->where('partida',$p->partida)
                        ->where('sucursal_cobol',(string)$p->sucursal_cobol)
                        ->where('sede_origen',(string)$p->sucursal_cobol === '1' ? 'SF' : 'ST'));
                }
            });
            $resultado = $resultado->concat($q->get());
        }
        return $resultado->sortByDesc(fn($n) => substr($n->fecha_vencimiento_cobol,4,4).substr($n->fecha_vencimiento_cobol,2,2).substr($n->fecha_vencimiento_cobol,0,2))->values();
    }
}
