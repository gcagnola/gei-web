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
        return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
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

    public function agrupar(Collection $partidas): Collection
    {
        $items = [];
        $unidades = [];
        foreach ($partidas as $clave => $grupo) {
            $r = $grupo->first();
            $cuenta = $r->rol.'|'.$r->cuenta.'|'.$r->sucursal_cobol;
            $ids = $grupo->map(fn ($x) => $x->inmueble_canonico_id ?? $x->inmueble_id)->filter()->unique();
            $doms = $grupo->map(fn ($x) => ($x->domicilio_fiscal ?? null) ?: ($x->domicilio_inquilino ?? null))
                ->filter()->map(fn ($d) => self::domicilio($d))->filter()->unique()->values();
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
            if ($id) {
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
