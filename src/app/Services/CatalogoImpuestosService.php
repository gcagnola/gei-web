<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

final class CatalogoImpuestosService
{
    private ?\Illuminate\Support\Collection $catalogo = null;
    private function filas(): \Illuminate\Support\Collection
    {
        return $this->catalogo ??= DB::table('catalogo_impuestos')->get()->keyBy('codigo_cobol');
    }
    public function nombre(?string $codigo, string $alternativo = ''): string
    {
        $codigo = trim((string) $codigo);
        return $codigo === '' ? $alternativo : ($this->filas()->get($codigo)?->nombre ?? ('Tipo COBOL '.$codigo));
    }
    public function sigla(string $codigo): string
    {
        return $this->filas()->get($codigo)?->sigla ?? $codigo;
    }
    public function ordenar(?string $codigo, string $partida = '', string $alternativo = ''): string
    {
        return mb_strtoupper($this->nombre($codigo,$alternativo),'UTF-8').'|'.$partida;
    }
}
