<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * V12: comparación documental entre COPIAS fiscales completas.
 * SOLO CONSULTAS SELECT. No publica, enlaza, borra ni calcula obligaciones.
 */
final class AuditarCambiosFiscalCobolV12 extends Command
{
    protected $signature = 'impuestos:cobol-auditar-cambios-v12
        {--sede=TODAS : SF, ST o TODAS}
        {--base= : Código de copia anterior; solo cuando se selecciona una sede}
        {--actual= : Código de copia actual; solo cuando se selecciona una sede}
        {--muestras=8 : Ejemplos por archivo (0 a 30)}';

    protected $description = 'Audita altas, ausencias y cambios entre copias fiscales; nunca escribe en BD';

    private const GRUPOS = [
        'MAEPART' => [
            'tabla' => 'impuestos_cobol_partidas',
            'campos' => ['cuenta_propietario_cobol', 'domicilio_fiscal', 'baja'],
        ],
        'NOVPART' => [
            'tabla' => 'impuestos_cobol_novedades',
            'campos' => ['cuota', 'importe', 'fecha_vencimiento_cobol',
                'fecha_desde_cobol', 'fecha_hasta_cobol'],
        ],
        'IMPACAR' => [
            'tabla' => 'impuestos_cobol_distribuciones',
            'campos' => ['porcentaje_cobol', 'garantia_cobol'],
        ],
    ];

    public function handle(): int
    {
        try {
            foreach (['impuestos_cobol_fotografias', 'impuestos_cobol_partidas',
                'impuestos_cobol_novedades','impuestos_cobol_distribuciones',
                'impuestos_cobol_vinculos'] as $t) {
                if (! Schema::hasTable($t)) {
                    throw new RuntimeException('Falta tabla: '.$t);
                }
            }
            $sede = strtoupper(trim((string) $this->option('sede')));
            if (! in_array($sede, ['SF', 'ST', 'TODAS'], true)) {
                throw new RuntimeException('--sede debe ser SF, ST o TODAS');
            }
            if ($sede === 'TODAS' &&
                ($this->option('base') !== null || $this->option('actual') !== null)) {
                throw new RuntimeException('Usar --sede=SF o --sede=ST para indicar --base/--actual.');
            }
            $muestras = (string) $this->option('muestras');
            if (! ctype_digit($muestras) || (int) $muestras > 30) {
                throw new RuntimeException('--muestras debe ser 0 a 30.');
            }
            $vinculos = [];
            foreach (DB::table('impuestos_cobol_vinculos')
                ->where('estado', 'CORROBORADO')
                ->get(['tipo', 'partida', 'sucursal_cobol', 'inmueble_id']) as $v) {
                $vinculos[self::clave($v)] = (int) $v->inmueble_id;
            }
            $this->info('V12 — AUDITORÍA DOCUMENTAL DE CAMBIOS. SOLO LECTURA.');
            foreach ($sede === 'TODAS' ? ['SF','ST'] : [$sede] as $s) {
                $this->auditarSede($s, $vinculos, (int) $muestras);
            }
            $this->warn('IMPORTANTE: AUSENTE no significa pagado, anulado ni baja.');
            $this->warn('No se actualizaron inmuebles, vínculos, evidencias, boletas ni movimientos.');
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('AUDITORÍA V12 INCOMPLETA: '.$e->getMessage());
            return self::FAILURE;
        }
    }

    /** @param array<string,int> $vinculos */
    private function auditarSede(string $sede, array $vinculos, int $limite): void
    {
        $actual = $this->seleccionarActual($sede);
        $base = $this->seleccionarBase($sede, (int) $actual->id);
        $this->newLine();
        $this->line("===== $sede =====");
        $this->line('COPIA ACTUAL: '.$actual->codigo.' (id='.$actual->id.')');
        if ($base === null) {
            $this->warn('SIN COPIA PREVIA: no es posible afirmar altas/modificaciones.');
            return;
        }
        $this->line('REFERENCIA: '.$base->codigo.' (id='.$base->id.')');
        if (! str_contains((string) $base->codigo, '_DIARIO_')) {
            $this->warn('Referencia histórica anterior al circuito diario. Interpretar diferencias con cautela.');
        }
        foreach (self::GRUPOS as $nombre => $cfg) {
            $a = $this->leer((string)$cfg['tabla'], (int)$base->id, $nombre);
            $b = $this->leer((string)$cfg['tabla'], (int)$actual->id, $nombre);
            $c = ['IGUALES'=>0, 'CAMBIO_DATOS'=>0, 'SOLO_BYTES'=>0,
                'ALTAS'=>0, 'AUSENTES'=>0, 'VINCULADAS'=>0, 'SIN_VINCULO'=>0];
            $campos = []; $ejemplos = [];
            foreach ($b as $key => $nuevo) {
                $fis = self::clave($nuevo);
                if (isset($vinculos[$fis])) $c['VINCULADAS']++;
                else $c['SIN_VINCULO']++;
                if (! isset($a[$key])) {
                    $c['ALTAS']++;
                    self::muestra($ejemplos, $limite, 'ALTA', $key, $nuevo,
                        $vinculos[$fis] ?? null);
                    continue;
                }
                $antes = $a[$key];
                $diferencias = [];
                foreach ($cfg['campos'] as $campo) {
                    if (self::valor($antes, $campo) !== self::valor($nuevo, $campo)) {
                        $diferencias[] = $campo;
                        $campos[$campo] = ($campos[$campo] ?? 0) + 1;
                    }
                }
                if ($diferencias !== []) {
                    $c['CAMBIO_DATOS']++;
                    $capturar = count($ejemplos) < $limite;
                    self::muestra($ejemplos, $limite, 'CAMBIO '.implode(',', $diferencias),
                        $key, $nuevo, $vinculos[$fis] ?? null);
                    if ($capturar) {
                        $detalle = [];
                        foreach ($diferencias as $campo) {
                            $detalle[] = $campo.': '.self::valor($antes, $campo).
                                ' -> '.self::valor($nuevo, $campo);
                        }
                        if (count($ejemplos) > 0) {
                            $pos = count($ejemplos)-1;
                            if (str_starts_with($ejemplos[$pos], 'CAMBIO ')) {
                                $ejemplos[$pos] .= ' ['.implode('; ', $detalle).']';
                            }
                        }
                    }
                } elseif ((string)$antes->registro_hex !== (string)$nuevo->registro_hex) {
                    $c['SOLO_BYTES']++;
                    self::muestra($ejemplos, $limite, 'SOLO_BYTES', $key, $nuevo,
                        $vinculos[$fis] ?? null);
                } else {
                    $c['IGUALES']++;
                }
            }
            foreach ($a as $key => $anterior) {
                if (! isset($b[$key])) {
                    $c['AUSENTES']++;
                    self::muestra($ejemplos, $limite, 'AUSENTE_EN_ACTUAL', $key, $anterior,
                        $vinculos[self::clave($anterior)] ?? null);
                }
            }
            $this->line("$nombre: referencia=".count($a).' actual='.count($b).
                ' iguales='.$c['IGUALES'].' cambiados='.$c['CAMBIO_DATOS'].
                ' solo_bytes='.$c['SOLO_BYTES'].' altas='.$c['ALTAS'].
                ' ausentes='.$c['AUSENTES']);
            $this->line('  Cobertura del lote actual: vinculadas='.$c['VINCULADAS'].
                ' sin_vinculo='.$c['SIN_VINCULO']);
            if ($campos !== []) {
                ksort($campos);
                $this->line('  Campos modificados: '.json_encode($campos, JSON_UNESCAPED_UNICODE));
            }
            foreach ($ejemplos as $e) $this->line('  • '.$e);
        }
    }

    private function seleccionarActual(string $sede): object
    {
        $nombre = $this->option('actual');
        $q = DB::table('impuestos_cobol_fotografias');
        if ($nombre !== null && trim((string)$nombre) !== '') {
            if (! preg_match('/^'.preg_quote($sede, '/').'_DIARIO_[a-f0-9]{16}$/D', (string)$nombre)) {
                throw new RuntimeException('Código actual inválido para '.$sede);
            }
            $f = $q->where('codigo', $nombre)->first();
        } else {
            $f = $q->where('codigo','like',$sede.'_DIARIO_%')->orderByDesc('id')->first();
        }
        if ($f === null) throw new RuntimeException('No se encontró copia diaria para '.$sede);
        return $f;
    }

    private function seleccionarBase(string $sede, int $actualId): ?object
    {
        $q = DB::table('impuestos_cobol_fotografias');
        $nombre = $this->option('base');
        if ($nombre !== null && trim((string)$nombre) !== '') {
            if (! preg_match('/^[A-Z0-9_]{4,70}$/D',(string)$nombre)) {
                throw new RuntimeException('Código de base inválido.');
            }
            $f = $q->where('codigo', $nombre)->first();
            if ($f === null || (int)$f->id === $actualId) {
                throw new RuntimeException('Copia anterior inexistente o igual a la actual.');
            }
            if (! str_starts_with((string)$f->codigo, $sede.'_') &&
                !($sede === 'ST' && str_starts_with((string)$f->codigo,'MIX_ST_'))) {
                throw new RuntimeException('La referencia corresponde a otra sucursal.');
            }
            return $f;
        }
        $previa = $q->where('codigo','like',$sede.'_DIARIO_%')
            ->where('id', '<', $actualId)->orderByDesc('id')->first();
        if ($previa !== null) return $previa;
        return DB::table('impuestos_cobol_fotografias')->where('codigo',
            $sede === 'SF' ? 'SF_ACT_20261119' : 'MIX_ST_20261113')->first();
    }

    /** @return array<string,object> */
    private function leer(string $tabla, int $fotoId, string $grupo): array
    {
        $result = [];
        foreach (DB::table($tabla)->where('fotografia_id', $fotoId)->cursor() as $r) {
            $k = self::clave($r);
            if ($grupo === 'IMPACAR') $k .= '|'.trim((string)$r->cuenta_inquilino_cobol);
            if (isset($result[$k])) throw new RuntimeException("Clave duplicada $grupo: $k");
            $result[$k] = $r;
        }
        return $result;
    }

    private static function clave(object $r): string
    {
        return trim((string)$r->tipo).'|'.trim((string)$r->partida).'|'.
            trim((string)$r->sucursal_cobol);
    }

    private static function valor(object $fila, string $campo): string
    {
        $valor = $fila->$campo;
        if ($campo === 'baja') {
            return in_array(strtolower(trim((string)$valor)),
                ['1', 't', 'true', 'yes'], true) ? '1' : '0';
        }
        if ($campo === 'importe' || $campo === 'porcentaje_cobol') {
            // PostgreSQL decimal devuelve string con dos decimales.
            return trim((string)$valor);
        }
        return trim((string)$valor);
    }

    /** @param array<int,string> $muestras */
    private static function muestra(array &$muestras, int $limite,
        string $estado, string $clave, object $fila, ?int $inmuebleId): void
    {
        if (count($muestras) >= $limite) return;
        $extras = [];
        if (isset($fila->cuenta_propietario_cobol)) {
            $extras[] = 'prop='.trim((string)$fila->cuenta_propietario_cobol);
        }
        if (isset($fila->cuenta_inquilino_cobol)) {
            $extras[] = 'inq='.trim((string)$fila->cuenta_inquilino_cobol);
            $extras[] = 'pct='.trim((string)$fila->porcentaje_cobol);
        }
        if (isset($fila->importe)) {
            $extras[] = 'importe='.trim((string)$fila->importe);
            $extras[] = 'per='.trim((string)$fila->fecha_desde_cobol).'-'.trim((string)$fila->fecha_hasta_cobol);
        }
        $extras[] = $inmuebleId === null ? 'SIN_VINCULO' : 'inmueble='.$inmuebleId;
        $muestras[] = "$estado [$clave] ".implode(' ', $extras);
    }
}
