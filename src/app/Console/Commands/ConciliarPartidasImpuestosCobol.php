<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Analiza evidencias de una misma clave fiscal a través de varias fotografías.
 * NO genera boletas, porcentajes vigentes, vínculos operativos ni asientos.
 */
final class ConciliarPartidasImpuestosCobol extends Command
{
    protected $signature = 'impuestos:cobol-conciliar {--exportar : Exportar informe CSV privado}';
    protected $description = 'Concilia partidas fiscales entre fotografías con orígenes y contratos (sólo lectura)';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Ejecución de este diagnóstico deshabilitada en producción.');
            return self::FAILURE;
        }
        foreach (['impuestos_cobol_fotografias', 'impuestos_cobol_partidas',
            'impuestos_cobol_distribuciones', 'inmuebles_origenes', 'inmuebles',
            'contratos', 'contratos_inmuebles', 'inmuebles_conflictos'] as $tabla) {
            if (! Schema::hasTable($tabla)) {
                $this->error('Falta la tabla '.$tabla);
                return self::FAILURE;
            }
        }
        $fotos = DB::table('impuestos_cobol_fotografias')->pluck('codigo', 'id')->all();
        if (count($fotos) < 2) {
            $this->error('Se necesitan al menos dos fotografías fiscales.');
            return self::FAILURE;
        }
        $this->line('Fotografías: '.implode(', ', array_values($fotos)));

        // Resolvemos IDs absorbidos al inmueble físico canónico, si la columna existe.
        $canonic = [];
        $tieneCanonico = Schema::hasColumn('inmuebles', 'id_inmueble_canonico');
        $campos = $tieneCanonico ? ['id', 'id_inmueble_canonico'] : ['id'];
        foreach (DB::table('inmuebles')->select($campos)->get() as $i) {
            $canonic[(int) $i->id] = $tieneCanonico && $i->id_inmueble_canonico !== null
                ? (int) $i->id_inmueble_canonico : (int) $i->id;
        }
        $canon = static function (int $id) use ($canonic): int {
            $vistos = [];
            while (isset($canonic[$id]) && $canonic[$id] !== $id && ! isset($vistos[$id])) {
                $vistos[$id] = true;
                $id = $canonic[$id];
            }
            return $id;
        };

        $porPropDir = [];
        foreach (DB::table('inmuebles_origenes')->select('inmueble_id', 'cuenta_propietario', 'direccion_finca')->cursor() as $o) {
            $cuenta = trim((string) $o->cuenta_propietario);
            $dir = self::normalizar((string) $o->direccion_finca);
            if ($cuenta === '' || $dir === '') continue;
            $porPropDir[$cuenta.'|'.$dir][$canon((int) $o->inmueble_id)] = true;
        }
        $porInquilino = [];
        foreach (DB::table('contratos as c')
            ->join('contratos_inmuebles as ci', 'ci.contrato_id', '=', 'c.id')
            ->select('c.cuenta_inquilino', 'ci.inmueble_id')->cursor() as $r) {
            $cuenta = trim((string) $r->cuenta_inquilino);
            if ($cuenta !== '') $porInquilino[$cuenta][$canon((int) $r->inmueble_id)] = true;
        }
        $conflictos = [];
        foreach (DB::table('inmuebles_conflictos')
            ->where('estado', 'PENDIENTE')->whereNotNull('inmueble_id')
            ->distinct()->pluck('inmueble_id') as $id) {
            $conflictos[$canon((int) $id)] = true;
        }

        $distribuciones = [];
        foreach (DB::table('impuestos_cobol_distribuciones')
            ->select('fotografia_id', 'tipo', 'partida', 'sucursal_cobol',
                     'cuenta_inquilino_cobol', 'porcentaje_cobol', 'garantia_cobol')
            ->cursor() as $d) {
            $fiscal = self::clave((string) $d->tipo, (string) $d->partida, (string) $d->sucursal_cobol);
            $distribuciones[$fiscal][(int) $d->fotografia_id][] = $d;
        }
        $partidas = [];
        foreach (DB::table('impuestos_cobol_partidas')->select(
            'fotografia_id', 'tipo', 'partida', 'sucursal_cobol', 'cuenta_propietario_cobol',
            'domicilio_fiscal', 'baja')->cursor() as $r) {
            $partidas[self::clave((string) $r->tipo, (string) $r->partida,
                (string) $r->sucursal_cobol)][(int) $r->fotografia_id] = $r;
        }
        ksort($partidas);
        $conteo = [];
        $ejemplos = [];
        $exportar = (bool) $this->option('exportar');
        $fp = null;
        $ruta = null;
        if ($exportar) {
            $carpeta = storage_path('app/private/importaciones/impuestos_cobol');
            File::ensureDirectoryExists($carpeta, 0750, true);
            $ruta = $carpeta.'/conciliacion_v2_'.date('Ymd_His').'.csv';
            $fp = fopen($ruta, 'xb');
            if ($fp === false) throw new RuntimeException('No se pudo crear CSV');
            fputcsv($fp, ['tipo', 'partida', 'sucursal_cobol', 'estado', 'inmueble_candidato',
                'fotografias', 'propietarios_por_foto', 'inquilinos_por_foto',
                'candidatos_por_propietario', 'candidatos_por_inquilino',
                'partida_de_baja_en_alguna', 'porcentajes_cobol_por_foto',
                'motivos'], ';');
        }
        try {
            foreach ($partidas as $fiscal => $porFoto) {
                $p = reset($porFoto);
                $idsProp = []; $propPorFoto = []; $inqPorFoto = [];
                $ambiguosProp = false; $faltanProp = false;
                $cuentasProp = []; $candidatosProp = [];
                $candidatosInq = []; $inquilinosUnivocos = [];
                $inquilinoAmbiguo = false; $sucursalIncoherente = false;
                $tieneBaja = false; $tieneActivo = false;
                $variantesPorcentaje = []; $porcentajesPorFoto = [];
                foreach ($porFoto as $fotoId => $fila) {
                    $prop = trim((string) $fila->cuenta_propietario_cobol);
                    $cuentasProp[$prop] = true;
                    $propPorFoto[] = $fotos[$fotoId].':'.$prop;
                    $dir = self::normalizar((string) $fila->domicilio_fiscal);
                    $ids = array_keys($porPropDir[$prop.'|'.$dir] ?? []);
                    if (count($ids) === 0) $faltanProp = true;
                    if (count($ids) > 1) $ambiguosProp = true;
                    foreach ($ids as $id) $candidatosProp[$id] = true;
                    if (count($ids) === 1) $idsProp[$ids[0]] = true;
                    $tieneBaja = $tieneBaja || (bool) $fila->baja;
                    $tieneActivo = $tieneActivo || ! (bool) $fila->baja;
                    $suc = (string) $fila->sucursal_cobol;
                    if (($suc === '1' && str_starts_with($prop, '2202'))
                        || ($suc === '2' && str_starts_with($prop, '1202'))
                        || ! in_array($suc, ['1', '2'], true)) {
                        $sucursalIncoherente = true;
                    }
                    $inquilinosFoto = [];
                    foreach ($distribuciones[$fiscal][$fotoId] ?? [] as $d) {
                        $cta = trim((string) $d->cuenta_inquilino_cobol);
                        $inquilinosFoto[$cta] = true;
                        $candidatos = array_keys($porInquilino[$cta] ?? []);
                        if (count($candidatos) > 1) $inquilinoAmbiguo = true;
                        if (count($candidatos) === 1) $inquilinosUnivocos[$candidatos[0]] = true;
                        foreach ($candidatos as $id) $candidatosInq[$id] = true;
                        $porcentaje = number_format((float) $d->porcentaje_cobol, 2, '.', '');
                        $variantesPorcentaje[$cta][$porcentaje] = true;
                        $porcentajesPorFoto[] = $fotos[$fotoId].':'.$cta.':'.$porcentaje.'%';
                    }
                    $inqPorFoto[] = $fotos[$fotoId].':'.implode(',', array_keys($inquilinosFoto));
                }
                $id = count($idsProp) === 1 ? (int) array_key_first($idsProp) : null;
                $inquilinosCompatibles = $id !== null && isset($inquilinosUnivocos[$id])
                    && count($inquilinosUnivocos) === 1 && ! $inquilinoAmbiguo;
                $porcentajesCambiantes = false;
                $porcentajes = [];
                foreach ($variantesPorcentaje as $cta => $valores) {
                    $porcentajes[] = $cta.':'.implode('/', array_keys($valores));
                    if (count($valores) > 1) $porcentajesCambiantes = true;
                }
                $motivos = [];
                if ($tieneBaja && ! $tieneActivo) {
                    $estado = 'BAJA_EN_TODAS';
                } elseif ($tieneBaja) {
                    $estado = 'HISTORIAL_DE_BAJA';
                } elseif ($sucursalIncoherente) {
                    $estado = 'SUCURSAL_INCONSISTENTE';
                } elseif (count($idsProp) > 1) {
                    $estado = 'PROPIETARIOS_A_INMUEBLES_DISTINTOS';
                } elseif ($ambiguosProp) {
                    $estado = 'DOMICILIO_O_PROPIETARIO_AMBIGUO';
                } elseif ($id !== null && isset($conflictos[$id])) {
                    $estado = 'INMUEBLE_CON_CONFLICTO';
                } elseif ($id !== null && count($inquilinosUnivocos) > 0 && ! isset($inquilinosUnivocos[$id])) {
                    $estado = 'INQUILINO_CONTRADICE';
                } elseif ($id !== null && $inquilinoAmbiguo) {
                    $estado = 'INQUILINO_AMBIGUO';
                } elseif ($id !== null && $inquilinosCompatibles) {
                    $estado = 'CORROBORADO_SIN_PUBLICAR';
                } elseif ($faltanProp && $id !== null) {
                    $estado = 'UNICO_FOTOS_INCOMPLETAS';
                } elseif ($id !== null && count($candidatosProp) === 1) {
                    $estado = 'UNICO_NO_CORROBORADO';
                } else {
                    $estado = 'SIN_VINCULO_FIABLE';
                }
                if (count($cuentasProp) > 1) $motivos[] = 'CAMBIO_CUENTA_PROPIETARIO';
                if ($faltanProp) $motivos[] = 'ALGUNA_FOTO_SIN_COINCIDENCIA';
                if ($porcentajesCambiantes) $motivos[] = 'PORCENTAJE_HISTORICO_CAMBIO';
                $conteo[$estado] = ($conteo[$estado] ?? 0) + 1;
                if (count($ejemplos[$estado] ?? []) < 4) {
                    $ejemplos[$estado][] = [$p->tipo, $p->partida, $p->sucursal_cobol,
                        $id ?? '—', implode(',', array_keys($cuentasProp))];
                }
                if ($fp !== null) {
                    fputcsv($fp, [(string) $p->tipo, (string) $p->partida,
                        (string) $p->sucursal_cobol, $estado, $id ?? '',
                        implode('|', array_map(static fn (int $id): string => $fotos[$id], array_keys($porFoto))),
                        implode('|', $propPorFoto), implode('|', $inqPorFoto),
                        implode(',', array_keys($candidatosProp)),
                        implode(',', array_keys($candidatosInq)), $tieneBaja ? 'SI' : 'NO',
                        implode('|', $porcentajesPorFoto), implode('|', $motivos)], ';');
                }
            }
        } finally {
            if ($fp !== null) fclose($fp);
        }
        arsort($conteo);
        $this->newLine();
        $this->info('RESULTADOS DE CONCILIACIÓN POR CLAVE FISCAL (NO POR FOTO):');
        $this->table(['Estado', 'Claves'], array_map(static fn (string $k): array =>
            [$k, $conteo[$k]], array_keys($conteo)));
        foreach (['CORROBORADO_SIN_PUBLICAR', 'PROPIETARIOS_A_INMUEBLES_DISTINTOS',
            'INQUILINO_CONTRADICE', 'SUCURSAL_INCONSISTENTE'] as $estado) {
            if (($ejemplos[$estado] ?? []) !== []) {
                $this->newLine();
                $this->line($estado.':');
                $this->table(['Tipo', 'Partida', 'Suc.', 'Inmueble', 'Propietarios'], $ejemplos[$estado]);
            }
        }
        if ($ruta !== null) $this->info('CSV privado: '.$ruta);
        $this->warn('Sólo análisis. NO se vinculó ningún inmueble, NO se publicaron boletas ni porcentajes.');
        return self::SUCCESS;
    }

    private static function clave(string $tipo, string $partida, string $sucursal): string
    {
        return trim($tipo).'|'.trim($partida).'|'.trim($sucursal);
    }

    private static function normalizar(string $texto): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(Str::ascii(trim($texto)))) ?? '';
    }
}
