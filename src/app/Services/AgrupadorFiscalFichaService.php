<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Agrupación documental de presentación; nunca registra identidades físicas. */
final class AgrupadorFiscalFichaService
{
    public static function domicilio(string $texto): string
    {
        $s = strtoupper(Str::ascii(trim($texto)));
        // La puntuación entre letras no identifica una unidad. Los separadores
        // entre números se conservan: 03-01, 03/01 y 0301 no son equivalentes.
        $s = preg_replace('/(?<=[A-Z])\.(?=[A-Z])|(?<=[A-Z])\.(?=\s|$)/', ' ', $s) ?? $s;
        $s = preg_replace('/^1\s*(?:RO|ERO)\s*\.?\s*(?:DE\s+)?MAYO\b/', '1RO DE MAYO', $s) ?? $s;
        $s = preg_replace('/\b(?:UNID|UNIDAD)\b\.?/', 'UNIDAD', $s) ?? $s;
        $s = preg_replace('/\b(?:DTO|DPTO|DEPTO|DEPARTAMENTO)\b\.?/', 'DTO', $s) ?? $s;

        // Equivalencias documentales de departamentos internos.
        // No eliminar números, letras ni otras identificaciones de unidad.
        $s = preg_replace('/\bDTO\s+(?:INTERNO|INT)\b\.?/', 'INTERNO', $s) ?? $s;
        $s = preg_replace('/(?<=\d)\s+INT\.?$/', ' INTERNO', trim($s)) ?? $s;
        $s = preg_replace('/\b(?:STGO|STO|SANTIAGO)\s*\.?\s*DERQUI\b/', 'SANTIAGO DERQUI', $s) ?? $s;
        $s = preg_replace('/\bESQ\b\.?\s*/', 'ESQ ', $s) ?? $s;

        // Normalizar denominaciones completas de vías.
        $s = preg_replace('/^(?:AV|AVDA|AVENIDA)\b\.?\s*/', 'AVENIDA ', $s) ?? $s;
        $s = preg_replace('/^(?:BV|BVD|BOULEVARD)\b\.?\s*/', 'BOULEVARD ', $s) ?? $s;
        $s = preg_replace('/^(?:PJE|PASAJE)\b\.?\s*/', 'PASAJE ', $s) ?? $s;

        // Separadores documentales delante de pisos y departamentos.
        // No alterar guiones ni barras entre números.
        $s = preg_replace('/(?<=\d)\s*[-,]\s*(?=(?:P(?:ISO)?\s*\.?\s*\d|DTO|DPTO)\b|DTO\d)/', ' ', $s) ?? $s;

        // Pisos y departamentos después de la numeración del domicilio.
        $s = preg_replace('/(?<=\d)\s+P\s*\.?\s*(\d+)\b/', ' PISO $1', $s) ?? $s;

        // Separar DTO de su identificador, conservándolo íntegramente.
        $s = preg_replace('/\bDTO\s*\.?\s*(?=\d|[A-Z]\b)/', 'DTO ', $s) ?? $s;

        // Plantas: interpretar abreviaturas sólo después de una numeración.
        $s = preg_replace('/(?<=\d)\s+P\s*\.?\s*A(?:L(?:TA)?)?\.?(?=\s|$)/', ' PLANTA ALTA', $s) ?? $s;
        $s = preg_replace('/(?<=\d)\s+P\s*\.?\s*B(?:AJA)?\.?(?=\s|$)/', ' PLANTA BAJA', $s) ?? $s;

        // Referencias complementarias.
        $s = preg_replace('/\bFTE\.?$/', 'FRENTE', $s) ?? $s;
        $s = preg_replace('/\bCONTRAFR\.?$/', 'CONTRAFRENTE', $s) ?? $s;

        // Quitar únicamente separadores finales sin contenido.
        $s = preg_replace('/\s*-\s*$/', '', $s) ?? $s;

        $s = trim(preg_replace('/\s+/', ' ', $s) ?? $s);

        return self::equivalenciasVerificadas($s);
    }


    /**
     * Equivalencias documentales verificadas manualmente.
     * No implican identidad física ni modifican datos originales.
     */
    private static function equivalenciasVerificadas(string $dom): string
    {
        $dom = preg_replace(
            '/^REP(?: DE)? DIRIA 3718(?=\s|$)/',
            'REP DE SIRIA 3718',
            $dom
        ) ?? $dom;

        $dom = preg_replace(
            '/^R DE JANEIRO 1695(?=\s|$)/',
            'RIO DE JANEIRO 1695',
            $dom
        ) ?? $dom;

        return match ($dom) {
            '4 DE ENERO 2850 PISO 5 DTO 2 INT',
            '4 DE ENERO 2850 PISO 5 DTO 2 INTERNO'
                => '4 DE ENERO 2850 PISO 5 DTO 2',

            '9 DE JULIO 1574 D.2 PB',
            '9 DE JULIO 1574 D.2 PLANTA BAJA',
            '9 DE JULIO 1574 PB.2',
            '9 DE JULIO 1574 PLANTA BAJA DTO 2'
                => '9 DE JULIO 1574 PLANTA BAJA DTO 2',

            default => $dom,
        };
    }

    /** Si existe una sola unidad explícita con ese código, admite su forma abreviada. */
    public static function equivalencia(string $dom, array $unidades): string
    {
        if (!preg_match('/^(.+\s[0-9]+)\s+([0-9]{2}-[0-9]{2})$/', $dom, $m)) {
            return $dom;
        }
        $candidatas = array_keys($unidades[$m[1].' '.$m[2]] ?? []);
        return count($candidatas) === 1 ? $candidatas[0] : $dom;
    }

    public function agrupar(Collection $partidas, array $decisiones = []): Collection
    {
        $items = [];
        $unidades = [];
        foreach ($partidas as $clave => $grupo) {
            $r = $grupo->first();
            $cuenta = $r->rol.'|'.$r->cuenta.'|'.$r->sucursal_cobol;
            $ids = $grupo->map(fn ($x) => $x->inmueble_canonico_id ?? $x->inmueble_id)->filter()->unique();
            // Para el inquilino la distribución IMPACAR identifica la cuenta
            // exacta: su domicilio de INQUILINO es el contexto de presentación,
            // no una afirmación de identidad física de la partida.
            // En el propietario se conserva el criterio documental de MAEPART.
            $doms = $grupo->map(function ($x) {
                if ($x->rol === 'INQUILINO'
                    && (string)($x->cuenta_inquilino_cobol ?? '') === (string)$x->cuenta
                    && trim((string)($x->domicilio_inquilino ?? '')) !== '') {
                    return $x->domicilio_inquilino;
                }
                return ($x->domicilio_fiscal ?? null) ?: ($x->domicilio_inquilino ?? null);
            })->filter()->map(fn ($d) => self::domicilio($d))->filter()->unique()->values();
            $id = $ids->count() === 1 ? $ids->first() : null;
            $dom = $doms->count() === 1 ? $doms->first() : null;
            $items[$clave] = [$r, $cuenta, $id, $dom, $ids->count() > 1, $doms];
            if (!$id && $ids->isEmpty() && $dom && preg_match('/^(.+\s[0-9]+)\s+UNIDAD\s+[0-9]+\s+([0-9]{2}-[0-9]{2})$/', $dom, $m)) {
                $unidades[$cuenta][$m[1].' '.$m[2]][$dom] = true;
            }
        }
        // Un domicilio documental exacto puede compartir una agrupación visual
        // con un inmueble ya vinculado, exclusivamente dentro de la misma
        // cuenta, rol y sede. No se cambia el vínculo de ninguna partida.
        $anclas = [];
        foreach ($items as $clave => [$r, $cuenta, $id, $dom, $conflicto, $doms]) {
            if (!$id || $conflicto || $doms->count() > 1) continue;
            $v = $partidas->get($clave)->first(fn ($x) => (string)($x->inmueble_canonico_id ?? $x->inmueble_id) === (string)$id);
            $titulo = $v->domicilio_canonico ?? $v->domicilio ?? '';
            $normalizado = self::domicilio($titulo);
            if ($normalizado === '' || ($dom && $dom !== $normalizado)) continue;
            $anclas[$cuenta][$normalizado][(string)$id] = $titulo;
        }
        $salida = collect();
        $titulos = [];
        foreach ($partidas as $clave => $grupo) {
            [$r, $cuenta, $id, $dom, $conflicto, $doms] = $items[$clave];
            $dom = $dom ? self::equivalencia($dom, $unidades[$cuenta] ?? []) : null;
            $decision = $decisiones[$clave] ?? null;
            if ($decision && !$id && !$conflicto) {
                // Una decisión documental nunca cambia la fila ni adquiere un vínculo.
                $key = json_encode(['manual', $cuenta, $decision['id'], $decision['decision'] === 'SEPARAR' ? $clave : null]);
                $titulo = $decision['decision'] === 'COMPARTIR' ? $decision['domicilio'].' · Impuestos compartidos'.(isset($decision['unidad'])?' · Unidad: '.$decision['unidad']:'') : ($decision['decision'] === 'UNIFICAR' ? $decision['domicilio'] : ($dom ?? ($doms->implode(' / ') ?: 'Sin domicilio único').' · '.$r->tipo.' '.$r->partida));
            } elseif ($id) {
                $key = json_encode(['id', (string)$r->sucursal_cobol, (string)$id]);
                $vinculada = $grupo->first(fn ($x) => (string)($x->inmueble_canonico_id ?? $x->inmueble_id) === (string)$id);
                $titulo = $vinculada->domicilio_canonico ?? $vinculada->domicilio ?? 'Inmueble vinculado';
            } elseif ($dom && !$conflicto) {
                $candidatas = $anclas[$cuenta][$dom] ?? [];
                if (count($candidatas) === 1) {
                    $id = array_key_first($candidatas);
                    $key = json_encode(['id', (string)$r->sucursal_cobol, (string)$id]);
                    $titulo = $candidatas[$id];
                } else {
                    $key = json_encode(['doc', $cuenta, $dom]);
                    $titulo = $dom;
                }
            } else {
                // No fusionar partidas sin domicilio o con antecedentes contradictorios.
                $key = json_encode(['partida', $clave]);
                $titulo = $doms->count() > 1
                    ? 'Domicilios documentales distintos · '.$r->tipo.' '.$r->partida.' · '.$doms->sort()->implode(' / ')
                    : 'Sin domicilio único · '.$r->tipo.' '.$r->partida;
            }
            if (!$salida->has($key)) {
                $salida->put($key, collect());
                $titulos[$key] = [$r->sucursal_cobol, $id, $titulo];
            }
            $salida->get($key)->put($clave, $grupo);
        }
        return $salida->mapWithKeys(fn ($grupo, $key) => [json_encode([...$titulos[$key], $key], JSON_UNESCAPED_UNICODE) => $grupo])
            ->sortBy(fn ($grupo, $key) => mb_strtoupper(json_decode($key, true)[2], 'UTF-8'), SORT_NATURAL);
    }
}
