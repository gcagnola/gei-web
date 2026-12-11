<?php

namespace App\Services;

use RuntimeException;

final class DepuradorFiscalCobolService
{
    public function depurar(array $data): array
    {
        $origen = $data['foto']['carpeta_origen'] ?? '';
        $prefijos = match ($origen) {
            'RESPALDO_FEDORA_SF' => ['1202', '1103'],
            'RESPALDO_FEDORA_ST' => ['2202', '2103'],
            default => throw new RuntimeException('Origen fiscal no autorizado: '.$origen),
        };
        $codigo = (string) ($data['foto']['codigo'] ?? '');
        if (!str_starts_with($codigo, substr($origen, -2).'_DIARIO_')
            && !preg_match('/^'.substr($origen, -2).'_HISTORICO_[a-f0-9]{16}$/D', $codigo)) {
            throw new RuntimeException('Código y origen fiscal inconsistentes.');
        }
        $clave = static fn(array $r): string => json_encode([(string)$r['tipo'], (string)$r['partida'], (string)$r['sucursal_cobol']], JSON_THROW_ON_ERROR);
        $claves = [];
        $descartados = [];
        foreach (['partidas' => ['cuenta_propietario_cobol', $prefijos[0]], 'distribuciones' => ['cuenta_inquilino_cobol', $prefijos[1]]] as $grupo => [$campo, $prefijo]) {
            $aceptados = [];
            foreach ($data[$grupo] as $r) {
                $cuenta = (string) ($r[$campo] ?? '');
                if (!preg_match('/^[0-9]{11}$/D', $cuenta)) {
                    throw new RuntimeException('Cuenta inválida en '.$grupo);
                }
                if (str_starts_with($cuenta, $prefijo)) {
                    $aceptados[] = $r;
                    $claves[$clave($r)] = true;
                }
            }
            $descartados[$grupo] = count($data[$grupo]) - count($aceptados);
            $data[$grupo] = $aceptados;
        }
        // NOVPART sin cuenta: aceptar solamente claves respaldadas en esta misma copia depurada.
        $novedades = array_values(array_filter($data['novedades'], static fn(array $r): bool => isset($claves[$clave($r)])));
        $descartados['novedades'] = count($data['novedades']) - count($novedades);
        $data['novedades'] = $novedades;
        foreach ($descartados as $grupo => $cantidad) {
            $data['foto']['cantidad_'.$grupo] = count($data[$grupo]);
        }
        // Los SHA originales identifican el lote fuente; no representan el subconjunto depurado.
        return [$data, $descartados];
    }
}
