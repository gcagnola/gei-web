<?php

namespace App\Services;

use Illuminate\Support\Str;

final class NormalizadorDomicilioFiscal
{
    public static function normalizar(string $texto): string
    {
        $s = strtoupper(Str::ascii(trim($texto)));

        $s = preg_replace('/[^A-Z0-9]+/', ' ', $s) ?? $s;

        $reglas = [
            '/\b(GOB|GDOR|GOBERNADOR)\b/' => 'GOBERNADOR',
            '/\b(DTO|DPTO|DEPTO|DEPARTAMENTO)\b/' => 'DTO',
            '/\b(INT|INTERNO)\b/' => 'INTERNO',
            '/\b(P|PISO)\b/' => 'P',
        ];

        foreach ($reglas as $patron => $reemplazo) {
            $s = preg_replace($patron, $reemplazo, $s) ?? $s;
        }

        return preg_replace('/[^A-Z0-9]/', '', $s) ?? '';
    }
    /** Comparación conservadora: conserva numeración y unidad funcional. */
    public static function identidadFiscal(string $texto): string
    {
        $s = strtoupper(Str::ascii(trim($texto)));
        $s = preg_replace('/[^A-Z0-9]+/', ' ', $s) ?? $s;
        $s = preg_replace('/(?<=[A-Z])(?=[0-9])|(?<=[0-9])(?=[A-Z])/', ' ', $s) ?? $s;
        $reglas = [
            '/\b(GOB|GDOR|GOBERNADOR)\b/' => 'GOBERNADOR',
            '/\b(DTO|DPTO|DEPTO|DEPARTAMENTO)\b/' => 'DTO',
            '/\b(INT|INTERNO)\b/' => 'INTERNO',
            '/\b(AV|AVDA|AVENIDA)\b/' => 'AVENIDA',
            '/\b(PISO|P)\b/' => 'P',
            '/\b(OF|OFIC|OFICINA)\b/' => 'OFICINA',
            '/\b(MON|MONOBLOCK)\b/' => 'M',
            '/\b(D)\s+([0-9]+)\b/' => 'DTO $2',
            '/\b(P\s*B(?:AJA)?\s+Y\s+P\s*A(?:LTA)?|PLANTA BAJA Y PLANTA ALTA|ALTOS Y BAJOS|BAJOS Y ALTOS)\b/' => 'PB Y PA',
            '/\b(P\s*ALTA|P A|PLANTA ALTA|ALTOS)\b/' => 'PA',
            '/\b(P\s*BAJA|P B|PLANTA BAJA|BAJOS)\b/' => 'PB',
            '/^H IRIGOYEN\b/' => 'HIPOLITO IRIGOYEN',
            '/^HIPOLITO YRIGOYEN\b/' => 'HIPOLITO IRIGOYEN',
            '/^SALV CAPUTTO\b/' => 'SALV CAPUTO',
            '/^SALVADOR CAPUTO\b/' => 'SALV CAPUTO',
            '/^J DIAZ DE SOLIS\b/' => 'JUAN DIAZ DE SOLIS',
            '/^J D DE SOLIS\b/' => 'JUAN DIAZ DE SOLIS',
            '/^DGO SILVA\b/' => 'DOMINGO SILVA',
        ];
        foreach ($reglas as $patron => $reemplazo) {
            $s = preg_replace($patron, $reemplazo, $s) ?? $s;
        }
        return trim(preg_replace('/ +/', ' ', $s) ?? $s);
    }
}
