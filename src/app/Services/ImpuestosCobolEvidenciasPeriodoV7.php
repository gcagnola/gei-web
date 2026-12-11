<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Proyección estrictamente documental; no consulta ni genera saldos. */
final class ImpuestosCobolEvidenciasPeriodoV7
{
    private function base()
    {
        return DB::table('impuestos_cobol_evidencias_periodo as e')
            ->join('impuestos_cobol_fotografias as f', 'f.id', '=', 'e.fotografia_id')
            ->join('inmuebles as i', 'i.id', '=', 'e.inmueble_id')
            ->select('e.*', 'f.codigo as fotografia', 'i.domicilio');
    }

    public function paraInmueble(int $inmuebleId): Collection
    {
        return $this->conDestinos($this->base()->where('e.inmueble_id', $inmuebleId)
            ->orderByDesc('e.periodo_desde')->orderBy('e.tipo')->orderBy('e.partida')
            ->limit(500)->get());
    }

    /** Solo cuentas de roles visibles en la ficha autorizada del cliente. */
    public function paraCuentas(iterable $cuentas, string $filtroRol = 'TODOS', ?string $desdeVencimiento = null): Collection
    {
        $prop = []; $inq = [];
        foreach ($cuentas as $cuenta) {
            $numero = trim((string)($cuenta->cuenta ?? ''));
            $rol = strtoupper(trim((string)($cuenta->rol ?? '')));
            if ($numero === '') continue;
            if ($rol === 'PROPIETARIO') $prop[$numero] = true;
            if ($rol === 'INQUILINO') $inq[$numero] = true;
        }
        $rol = strtoupper(trim($filtroRol));
        $rows = collect();
        if ($prop !== [] && $rol !== 'INQUILINO') {
            // Incluso sin contrato cubriendo todo el período, puede haber
            // evidencia de NOVPART asociada al propietario de ESA fotografía.
            $rows = $rows->concat($this->base()
                ->whereIn('e.cuenta_propietario_foto', array_keys($prop))
                ->selectRaw("'PROPIETARIO' as rol_consulta")
                ->orderByDesc('e.periodo_desde')->limit(350)->get());
        }
        if ($inq !== [] && $rol !== 'PROPIETARIO') {
            // NO atribuir a inquilinos 43+3 novedades sin correspondencia
            // contractual verificada con vigencia y misma fotografía.
            $consulta = $this->base()
                ->where('e.estado_conciliacion', 'EVIDENCIA_CONTRACTUAL_CONCORDANTE')
                ->whereIn('e.cuenta_inquilino_contrato', array_keys($inq))
                ->selectRaw("'INQUILINO' as rol_consulta")
                ->orderByDesc('e.periodo_desde');
            if ($desdeVencimiento !== null) {
                $consulta->where('e.vencimiento', '>=', $desdeVencimiento);
            } else {
                $consulta->limit(350);
            }
            $rows = $rows->concat($consulta->get());
        }
        return $this->conDestinos($rows->unique(fn(object $e): string => $e->novedad_id.'|'.$e->rol_consulta)
            ->sortByDesc('periodo_desde')->values());
    }

    /** GEI_FISCAL_UI_V8: nunca resolver fichas por nombre o por inmueble solamente. */
    private function conDestinos(Collection $filas): Collection
    {
        if ($filas->isEmpty()) {
            return $filas;
        }
        $cuentas = $filas->flatMap(static fn (object $f): array => [
            trim((string) ($f->cuenta_inquilino_contrato ?? '')),
            trim((string) ($f->cuenta_propietario_foto ?? '')),
        ])->filter(static fn (string $cta): bool => strlen($cta) === 11 && ctype_digit($cta))
          ->unique()->values()->all();

        if ($cuentas === []) {
            foreach ($filas as $f) {
                $f->cliente_inquilino_id = null;
                $f->cliente_propietario_id = null;
            }
            return $filas;
        }

        // Solamente cuentas COBOL exactas, diferenciadas por rol. Si existen
        // dos clientes canónicos para una cuenta+rol, omitir el enlace.
        $vinculos = DB::table('clientes_cuentas as cc')
            ->join('clientes as c', 'c.id', '=', 'cc.cliente_id')
            ->whereIn('cc.cuenta', $cuentas)
            ->whereIn('cc.rol', ['INQUILINO', 'PROPIETARIO'])
            ->select('cc.cuenta', 'cc.rol')
            ->selectRaw('COALESCE(c.id_cliente_canonico, c.id) AS cliente_id')
            ->distinct()->get()
            ->groupBy(static fn (object $r): string =>
                strtoupper(trim((string) $r->rol)).'|'.trim((string) $r->cuenta)
            );

        foreach ($filas as $f) {
            foreach ([
                'INQUILINO' => ['cuenta_inquilino_contrato', 'cliente_inquilino_id'],
                'PROPIETARIO' => ['cuenta_propietario_foto', 'cliente_propietario_id'],
            ] as $rol => [$campo, $destino]) {
                $cta = trim((string) ($f->{$campo} ?? ''));
                $ids = $vinculos->get($rol.'|'.$cta, collect())
                    ->pluck('cliente_id')->filter()->unique()->values();
                $f->{$destino} = $ids->count() === 1 ? (int) $ids->first() : null;
            }
        }
        return $filas;
    }

    public static function formatearCuenta(?string $cuenta): string
    {
        $cuenta = trim((string) $cuenta);
        if (strlen($cuenta) === 11 && ctype_digit($cuenta)) {
            return substr($cuenta, 0, 4).'/'.substr($cuenta, 4, 5).'/'.substr($cuenta, 9, 2);
        }
        return $cuenta === '' ? '—' : $cuenta;
    }

    public static function formatearFechaCobol(?string $fecha): string
    {
        // En NOVPART: DDMMAAAA. No inferir fechas de valores inválidos.
        $fecha = trim((string) $fecha);
        if (preg_match('/^(\\d{2})(\\d{2})(\\d{4})$/D', $fecha, $m)
            && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return $m[1].'/'.$m[2].'/'.$m[3];
        }
        return $fecha === '' ? '—' : 'Fecha sin validar';
    }

    public static function descripcionCopia(?string $codigo): string
    {
        $codigo = trim((string) $codigo);
        if (preg_match('/^(SF_ACT|SF_RESP|MIX_ST)_(\\d{4})(\\d{2})(\\d{2})$/D', $codigo, $m)
            && checkdate((int) $m[3], (int) $m[4], (int) $m[2])) {
            $tipo = [
                'SF_ACT' => 'Santa Fe · archivo operativo',
                'SF_RESP' => 'Santa Fe · respaldo',
                'MIX_ST' => 'Lote mixto (SF / ST)',
            ][$m[1]];
            return $tipo.' · '.$m[4].'/'.$m[3].'/'.$m[2];
        }
        return $codigo === '' ? 'Sin origen identificado' : 'Lote '. $codigo;
    }

}
