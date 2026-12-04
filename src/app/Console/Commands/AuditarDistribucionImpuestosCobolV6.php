<?php

namespace App\Console\Commands;

use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * V6: auditoría read-only de importes/porcentajes COBOL frente a contratos
 * y sus vigencias. NO genera boletas, cargos, pagos, porcentajes operativos
 * ni modifica relaciones. Un registro NOVPART es evidencia de una fotografía,
 * no una obligación fiscal independiente certificada.
 */
final class AuditarDistribucionImpuestosCobolV6 extends Command
{
    protected $signature = 'impuestos:cobol-auditar-periodos-v6
        {--inmueble= : Acotar el análisis a un inmueble físico canónico}
        {--exportar : Exportar CSV privado de la auditoría}
        {--confirmar= : Confirmación para exportar en Produccion}';

    protected $description = 'Audita novedades COBOL y porcentajes por cuenta y vigencia de contrato; sin escrituras operativas';

    /** Solo se interpreta como DDMMYYYY si es una fecha estrictamente válida. */
    private static function fecha(?string $fecha): ?string
    {
        $s = trim((string)$fecha);
        if (! preg_match('/^[0-9]{8}$/D', $s)) return null;
        $d = DateTimeImmutable::createFromFormat('!dmY', $s);
        return $d !== false && $d->format('dmY') === $s ? $d->format('Y-m-d') : null;
    }

    private static function clave(object $f): string
    {
        return trim((string)$f->tipo).'|'.trim((string)$f->partida).'|'.trim((string)$f->sucursal_cobol);
    }

    /** Contrato que cubre *todo* el período; un cambio parcial exige prorrateo revisado. */
    private static function cubre(object $c, string $desde, string $hasta): bool
    {
        return $c->fecha_inicio !== null && (string)$c->fecha_inicio <= $desde
            && ($c->fecha_fin === null || (string)$c->fecha_fin >= $hasta)
            && ($c->fecha_baja === null || (string)$c->fecha_baja >= $hasta);
    }

    private static function solapa(object $c, string $desde, string $hasta): bool
    {
        return $c->fecha_inicio !== null && (string)$c->fecha_inicio <= $hasta
            && ($c->fecha_fin === null || (string)$c->fecha_fin >= $desde)
            && ($c->fecha_baja === null || (string)$c->fecha_baja >= $desde);
    }

    public function handle(): int
    {
        // La auditoria V6 no modifica PostgreSQL.
        // En Produccion, generar el CSV privado exige confirmacion.
        if (app()->environment('production')
            && $this->option('exportar')
            && (string) $this->option('confirmar') !== 'PRODUCCION') {
            $this->error(
                'Para exportar V6 en Produccion usar --exportar --confirmar=PRODUCCION.'
            );
            return self::FAILURE;
        }
        $exigidas = [
            'impuestos_cobol_vinculos', 'impuestos_cobol_novedades',
            'impuestos_cobol_distribuciones', 'impuestos_cobol_partidas',
            'impuestos_cobol_fotografias', 'inmuebles_servicios',
            'contratos', 'contratos_inmuebles',
        ];
        foreach ($exigidas as $tabla) {
            if (! Schema::hasTable($tabla)) {
                $this->error('Falta la tabla '.$tabla);
                return self::FAILURE;
            }
        }
        $idFiltro = null;
        if ($this->option('inmueble') !== null) {
            $s = (string)$this->option('inmueble');
            if (! ctype_digit($s) || (int)$s < 1) {
                $this->error('--inmueble debe ser un ID positivo');
                return self::FAILURE;
            }
            $idFiltro = (int)$s;
        }

        $q = DB::table('impuestos_cobol_novedades as n')
            ->join('impuestos_cobol_vinculos as v', static function ($j): void {
                $j->on('v.tipo','=','n.tipo')->on('v.partida','=','n.partida')
                  ->on('v.sucursal_cobol','=','n.sucursal_cobol');
            })
            ->join('inmuebles_servicios as s', 's.impuesto_cobol_vinculo_id','=','v.id')
            ->join('impuestos_cobol_fotografias as f', 'f.id','=','n.fotografia_id')
            ->where('v.estado','CORROBORADO')
            ->whereIn('s.origen', ['COBOL_FISCAL', 'COBOL_V5']);
        if ($idFiltro !== null) $q->where('v.inmueble_id',$idFiltro);
        $novedades = $q->select('v.inmueble_id','n.fotografia_id','f.codigo as fotografia',
                'n.tipo','n.partida','n.sucursal_cobol','n.cuota','n.importe',
                'n.fecha_vencimiento_cobol','n.fecha_desde_cobol','n.fecha_hasta_cobol')
            ->orderBy('v.inmueble_id')->orderBy('n.tipo')->orderBy('n.partida')
            ->orderBy('n.fotografia_id')->get();

        $idsInmuebles = $novedades->pluck('inmueble_id')->map(static fn ($id) => (int)$id)->unique()->values()->all();
        $contratos = [];
        foreach (array_chunk($idsInmuebles, 750) as $ids) {
            foreach (DB::table('contratos as c')
                ->join('contratos_inmuebles as ci','ci.contrato_id','=','c.id')
                ->whereIn('ci.inmueble_id',$ids)
                ->select('ci.inmueble_id','c.id as contrato_id','c.cuenta_propietario',
                    'c.cuenta_inquilino','c.fecha_inicio','c.fecha_fin','c.fecha_baja')
                ->get() as $c) {
                $contratos[(int)$c->inmueble_id][] = $c;
            }
        }

        $dists = [];
        $maestros = [];
        $idsFotos = $novedades->pluck('fotografia_id')->map(static fn ($id) => (int)$id)->unique()->values()->all();
        foreach (array_chunk($idsFotos, 200) as $ids) {
            foreach (DB::table('impuestos_cobol_distribuciones')
                ->whereIn('fotografia_id',$ids)
                ->select('fotografia_id','tipo','partida','sucursal_cobol',
                    'cuenta_inquilino_cobol','porcentaje_cobol','garantia_cobol')->get() as $d) {
                $dists[(int)$d->fotografia_id][self::clave($d)][] = $d;
            }
            foreach (DB::table('impuestos_cobol_partidas')
                ->whereIn('fotografia_id',$ids)
                ->select('fotografia_id','tipo','partida','sucursal_cobol',
                    'cuenta_propietario_cobol','baja')->get() as $m) {
                $maestros[(int)$m->fotografia_id][self::clave($m)] = $m;
            }
        }

        // Los registros de fotografías no equivalen necesariamente a boletas distintas.
        // Si dos fotografías difieren en importe para el mismo período, no elegir una.
        $identidades = [];
        $huellas = [];
        foreach ($novedades as $n) {
            $identidad = self::clave($n).'|'.$n->cuota.'|'.trim((string)$n->fecha_vencimiento_cobol)
                .'|'.trim((string)$n->fecha_desde_cobol).'|'.trim((string)$n->fecha_hasta_cobol);
            $identidades[$identidad][(string)$n->importe] = true;
            $huellas[$identidad.'|'.(string)$n->importe] = true;
        }
        $conteos = [];
        $muestras = [];
        $csv = null; $ruta = null;
        if ($this->option('exportar')) {
            $dir = storage_path('app/private/importaciones/impuestos_cobol');
            File::ensureDirectoryExists($dir, 0750, true);
            $ruta = $dir.'/auditoria_periodos_v6_'.date('Ymd_His').'_'.bin2hex(random_bytes(2)).'.csv';
            $csv = fopen($ruta,'xb');
            if ($csv === false) {
                $this->error('No se pudo crear CSV privado');
                return self::FAILURE;
            }
            fputcsv($csv, ['inmueble_id','tipo','partida','sucursal','fotografia',
                'cuota','importe_nominal_cobol','fecha_desde_original','fecha_hasta_original',
                'fecha_vencimiento_original','estado','cuenta_inquilino','cuenta_propietario',
                'contrato_id','porcentaje_cobol','observacion'], ';', '"', '');
        }

        try {
            foreach ($novedades as $n) {
                $id = (int)$n->inmueble_id;
                $k = self::clave($n);
                $fotoId = (int)$n->fotografia_id;
                $desde = self::fecha($n->fecha_desde_cobol);
                $hasta = self::fecha($n->fecha_hasta_cobol);
                $vto = self::fecha($n->fecha_vencimiento_cobol);
                $m = $maestros[$fotoId][$k] ?? null;
                $cuentaFoto = trim((string)($m->cuenta_propietario_cobol ?? ''));
                $cuentaInq = ''; $cuentaProp = ''; $contratoId = null; $porcentaje = null; $obs = '';
                $identidad = $k.'|'.$n->cuota.'|'.trim((string)$n->fecha_vencimiento_cobol)
                    .'|'.trim((string)$n->fecha_desde_cobol).'|'.trim((string)$n->fecha_hasta_cobol);
                if (count($identidades[$identidad] ?? []) > 1) {
                    $estado = 'IMPORTE_DIFERENTE_ENTRE_FOTOS';
                } elseif ($desde === null || $hasta === null || $desde > $hasta) {
                    $estado = 'SIN_PERIODO_FISCAL_VALIDO';
                } elseif ($m === null) {
                    $estado = 'FOTO_SIN_MAESTRO_PARTIDA';
                } elseif ((bool)$m->baja) {
                    $estado = 'PARTIDA_BAJA_EN_FOTO';
                } else {
                    $cobertura = [];
                    $parciales = [];
                    foreach ($contratos[$id] ?? [] as $c) {
                        if (self::cubre($c,$desde,$hasta)) $cobertura[(int)$c->contrato_id] = $c;
                        elseif (self::solapa($c,$desde,$hasta)) $parciales[(int)$c->contrato_id] = $c;
                    }
                    if ($parciales !== []) {
                        $estado = 'CAMBIO_CONTRACTUAL_EN_PERIODO';
                        $obs = 'Hay contratos que cubren sólo parte del período fiscal';
                    } elseif ($cobertura === []) {
                        $estado = 'SIN_CONTRATO_CUBRIENDO_PERIODO';
                    } else {
                        // IMPACAR carece de vigencia propia: se limita a la misma fotografía.
                        $porCuenta = [];
                        foreach ($dists[$fotoId][$k] ?? [] as $d) {
                            $cta = trim((string)$d->cuenta_inquilino_cobol);
                            if ($cta !== '') $porCuenta[$cta][] = $d;
                        }
                        $coinciden = [];
                        foreach ($cobertura as $c) {
                            $cta = trim((string)$c->cuenta_inquilino);
                            if (isset($porCuenta[$cta])) $coinciden[$cta][] = $c;
                        }
                        if (count($coinciden) !== 1) {
                            $estado = $coinciden === []
                                ? 'INQUILINO_DE_FOTO_NO_APLICA_A_PERIODO'
                                : 'VARIOS_INQUILINOS_APLICAN_AL_PERIODO';
                        } else {
                            $cuentaInq = (string)array_key_first($coinciden);
                            $cc = $coinciden[$cuentaInq];
                            if (count($cc) !== 1 || count($porCuenta[$cuentaInq]) !== 1) {
                                $estado = 'CONTRATO_O_PORCENTAJE_MULTIPLE';
                            } else {
                                $c = $cc[0];
                                $cuentaProp = trim((string)$c->cuenta_propietario);
                                $contratoId = (int)$c->contrato_id;
                                $porcentaje = (string)$porCuenta[$cuentaInq][0]->porcentaje_cobol;
                                if ($cuentaProp !== $cuentaFoto) {
                                    $estado = 'PROPIETARIO_FOTO_DISTINTO_DE_CONTRATO';
                                } elseif (! is_numeric($porcentaje) || (float)$porcentaje < 0 || (float)$porcentaje > 100) {
                                    $estado = 'PORCENTAJE_FUERA_DE_RANGO';
                                } else {
                                    $estado = 'EVIDENCIA_CONTRACTUAL_CONCORDANTE';
                                    $obs = 'Candidato NO publicable: verificar regla GIMB98, cuota, devengo y pagos';
                                }
                            }
                        }
                    }
                }
                $conteos[$estado] = ($conteos[$estado] ?? 0) + 1;
                if (count($muestras[$estado] ?? []) < 5) {
                    $muestras[$estado][] = [
                        $id, trim((string)$n->tipo).' '.trim((string)$n->partida),
                        $n->fotografia, (string)$n->importe,
                        $desde ?? '—', $hasta ?? '—', $cuentaInq ?: '—',
                        $porcentaje === null ? '—' : $porcentaje.'%',
                    ];
                }
                if ($csv !== null) {
                    fputcsv($csv, [$id,trim((string)$n->tipo),trim((string)$n->partida),
                        trim((string)$n->sucursal_cobol),(string)$n->fotografia,(int)$n->cuota,
                        (string)$n->importe,(string)$n->fecha_desde_cobol,
                        (string)$n->fecha_hasta_cobol,(string)$n->fecha_vencimiento_cobol,
                        $estado,$cuentaInq,$cuentaProp,$contratoId,$porcentaje,$obs], ';', '"', '');
                }
            }
        } catch (Throwable $e) {
            if ($csv !== null) fclose($csv);
            $this->error('Auditoría interrumpida: '.$e->getMessage());
            return self::FAILURE;
        }
        if ($csv !== null) fclose($csv);

        arsort($conteos);
        $this->info('AUDITORÍA V6 — NOVPART / IMPACAR / CONTRATOS (SOLO LECTURA)');
        $this->table(['Métrica','Cantidad'], [
            ['Registros NOVPART de claves fiscales corroboradas', $novedades->count()],
            ['Identidades fiscales de período/cuota/vencimiento', count($identidades)],
            ['Observaciones idénticas entre fotografías (sin contar como boletas nuevas)',
                $novedades->count()-count($huellas)],
            ['Identidades con importes distintos entre fotografías',
                count(array_filter($identidades,static fn(array $x): bool => count($x)>1))],
        ]);
        $this->table(['Estado','Registros de fotografía'], array_map(
            static fn($k,$v)=>[$k,$v],array_keys($conteos),array_values($conteos)
        ));
        foreach (['EVIDENCIA_CONTRACTUAL_CONCORDANTE','CAMBIO_CONTRACTUAL_EN_PERIODO',
            'INQUILINO_DE_FOTO_NO_APLICA_A_PERIODO','PROPIETARIO_FOTO_DISTINTO_DE_CONTRATO',
            'SIN_PERIODO_FISCAL_VALIDO'] as $estado) {
            if (! empty($muestras[$estado])) {
                $this->line('Muestra: '.$estado);
                $this->table(['Inmueble','Partida','Fotografía','Nominal','Desde','Hasta','Inquilino','% foto'],
                    $muestras[$estado]);
            }
        }
        if ($ruta !== null) $this->info('CSV privado: '.$ruta);
        $this->warn('NO se crearon boletas, obligaciones, pagos, porcentajes operativos ni movimientos.');
        $this->warn('Incluso EVIDENCIA_CONTRACTUAL_CONCORDANTE requiere revisar GIMB98 y documentación.');
        return self::SUCCESS;
    }
}
