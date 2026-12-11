<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Importación documental; la fase operativa es explícita y posterior.
 * No modifica boletas, saldos, cuentas corrientes ni evidencias V7.
 * Importa copias completas e INMUTABLES y omite contenido repetido.
 */
final class SincronizarFiscalCobolDiario extends Command
{
    protected $signature = 'impuestos:cobol-sincronizar-diario
        {archivo : Nombre SF/ST_DIARIO_xxx.json o SF/ST_HISTORICO_xxx.json en storage privado}
        {--historico : Importación histórica documental, solo Desarrollo, sin fase operativa}
        {--aplicar : Inserción documental en las tablas fiscales}
        {--confirmar= : Para aplicar debe ser IMPORTACION_FISCAL}
        {--operativo= : Después de importar, sincroniza vínculos y servicios; DESARROLLO o PRODUCCION}';

    protected $description = 'Importa copia COBOL fiscal verificada, solo staging, sin generar obligaciones';

    private const TABLAS = [
        'partidas' => 'impuestos_cobol_partidas',
        'novedades' => 'impuestos_cobol_novedades',
        'distribuciones' => 'impuestos_cobol_distribuciones',
    ];
    private const HEX_LARGO = ['partidas' => 172, 'novedades' => 120, 'distribuciones' => 112];

    public function handle(): int
    {
        try {
            $operativo = $this->option('operativo');
            $entorno = app()->environment('production') ? 'PRODUCCION' : 'DESARROLLO';
            if ($this->option('historico') && ($entorno !== 'DESARROLLO' || $operativo !== null)) {
                throw new RuntimeException('Importación histórica permitida solo en Desarrollo y sin fase operativa.');
            }
            if ($operativo !== null && ($operativo !== $entorno || ! $this->option('aplicar')
                || $this->option('confirmar') !== 'IMPORTACION_FISCAL')) {
                throw new RuntimeException('Fase operativa requiere --aplicar --confirmar=IMPORTACION_FISCAL --operativo='.$entorno);
            }
            $this->ejecutar();
        } catch (\Throwable $ex) {
            $this->error('Falló la fase documental: '.$ex->getMessage());
            return self::FAILURE;
        }
        if ($operativo === null) return self::SUCCESS;
        try {
            $this->sincronizarOperativo($entorno);
            return self::SUCCESS;
        } catch (\Throwable $ex) {
            $this->error('La fase documental terminó. Falló la fase operativa (puede haber etapas ya confirmadas); reintente la misma copia: '.$ex->getMessage());
            return self::FAILURE;
        }
    }

    private function sincronizarOperativo(string $entorno): void
    {
        // Serializa esta fase entre ejecuciones del sincronizador diario.
        $lock = DB::selectOne('SELECT CASE WHEN pg_try_advisory_lock(?) THEN 1 ELSE 0 END AS adquirido', [2146721110]);
        if ((int) $lock->adquirido !== 1) {
            throw new RuntimeException('Otra sincronización operativa está en curso. Reintentar.');
        }
        try {
            $salida = $this->ejecutarComando('impuestos:vincular-incremental');
            $huella = $this->extraer($salida, '/^HUELLA: ([a-f0-9]{64})$/m');
            $cantidad = (int) $this->extraer($salida, '/^SIMULACION, nuevos elegibles: ([0-9]+)$/m');
            if ($cantidad > 0) {
                $this->ejecutarComando('impuestos:vincular-incremental', ['--aplicar' => true, '--huella' => $huella]);
            }

            $salida = $this->ejecutarComando('impuestos:cobol-servicios-v5');
            $huella = $this->extraer($salida, '/^HUELLA SERVICIOS NUEVOS: ([a-f0-9]{64})$/m');
            $cantidad = (int) $this->extraer($salida, '/^\|\s*NUEVOS_SEGUROS\s*\|\s*([0-9]+)\s*\|$/m');
            $inconsistentes = (int) $this->extraer($salida, '/^\|\s*VINCULO_INCONSISTENTE\s*\|\s*([0-9]+)\s*\|$/m');
            $manuales = (int) $this->extraer($salida, '/^\|\s*EXISTENTE_MANUAL_REVISAR\s*\|\s*([0-9]+)\s*\|$/m');
            $actualizaciones = (int) $this->extraer($salida, '/^\|\s*ACTUALIZACIONES_SEGURAS\s*\|\s*([0-9]+)\s*\|$/m');
            if ($inconsistentes > 0 || $manuales > 0) throw new RuntimeException('V5 detectó conflictos. Revisar informe.');
            if ($cantidad > 0 || $actualizaciones > 0) {
                $this->ejecutarComando('impuestos:cobol-servicios-v5', [
                    '--aplicar' => true, '--confirmar' => $entorno,
                    '--esperadas' => (string) $cantidad, '--huella' => $huella,
                ]);
            }
            $this->info('SINCRONIZACION FISCAL OPERATIVA COMPLETADA. Sin generar boletas ni movimientos.');
        } finally {
            DB::select('SELECT pg_advisory_unlock(?)', [2146721110]);
        }
    }

    private function ejecutarComando(string $comando, array $opciones = []): string
    {
        $buffer = new BufferedOutput();
        $buffer->setDecorated(false);
        $codigo = Artisan::call($comando, $opciones + ['--no-ansi' => true, '--no-interaction' => true], $buffer);
        $salida = str_replace("\r\n", "\n", $buffer->fetch());
        $this->line($salida);
        if ($codigo !== 0) throw new RuntimeException($comando.' devolvió código '.$codigo);
        return $salida;
    }

    private function extraer(string $salida, string $patron): string
    {
        if (preg_match_all($patron, $salida, $m) !== 1) {
            throw new RuntimeException('No se pudo identificar un resultado inequívoco de la simulación.');
        }
        return $m[1][0];
    }

    private function ejecutar(): void
    {
        $nombre = (string) $this->argument('archivo');
        $clase = $this->option('historico') ? 'HISTORICO' : 'DIARIO';
        if (! preg_match('/^(SF|ST)_'.$clase.'_[a-f0-9]{16}\.json$/D', $nombre)) {
            throw new RuntimeException('Nombre de archivo fiscal no permitido para esta modalidad.');
        }
        $dir = storage_path('app/private/importaciones/impuestos_cobol');
        $ruta = $dir.'/'.$nombre;
        if (! File::isFile($ruta) || is_link($ruta)) {
            throw new RuntimeException('Archivo inexistente o enlace simbólico: '.$nombre);
        }
        foreach (['impuestos_cobol_fotografias', ...array_values(self::TABLAS)] as $t) {
            if (! Schema::hasTable($t)) throw new RuntimeException('Falta tabla: '.$t);
        }
        $data = json_decode(File::get($ruta), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['foto'] ?? null)) {
            throw new RuntimeException('JSON sin metadatos válidos.');
        }
        $f = $data['foto'];
        if ((string) ($f['codigo'] ?? '') !== substr($nombre, 0, -5)) {
            throw new RuntimeException('El código de la copia no coincide con su archivo.');
        }
        $sede = substr($nombre, 0, 2);
        if (($f['carpeta_origen'] ?? '') !== 'RESPALDO_FEDORA_'.$sede) {
            throw new RuntimeException('Origen fiscal inesperado.');
        }
        foreach (['maepart', 'novpart', 'impacar'] as $parte) {
            if (! preg_match('/^[0-9a-f]{64}$/D', (string) ($f['sha256_'.$parte] ?? ''))) {
                throw new RuntimeException('Hash inválido: '.$parte);
            }
        }
        $huella = substr(hash('sha256', implode('|', [
            $f['sha256_maepart'], $f['sha256_novpart'], $f['sha256_impacar'],
        ])), 0, 16);
        if ($f['codigo'] !== $sede.'_'.$clase.'_'.$huella) {
            throw new RuntimeException('El código no coincide con los tres hashes.');
        }
        foreach (self::TABLAS as $grupo => $tabla) {
            if (! is_array($data[$grupo] ?? null) || ! array_is_list($data[$grupo])) {
                throw new RuntimeException('Grupo inválido: '.$grupo);
            }
            if ((int) ($f['cantidad_'.$grupo] ?? -1) !== count($data[$grupo])) {
                throw new RuntimeException('Cantidad incorrecta en '.$grupo);
            }
            $claves = [];
            foreach ($data[$grupo] as $r) {
                if (! is_array($r) || ! isset($r['registro_hex']) ||
                    ! preg_match('/^[0-9a-f]{'.self::HEX_LARGO[$grupo].'}$/D', (string) $r['registro_hex'])) {
                    throw new RuntimeException('Registro hexadecimal inválido en '.$grupo);
                }
                $k = implode('|', [(string) ($r['tipo'] ?? ''), (string) ($r['partida'] ?? ''),
                    (string) ($r['sucursal_cobol'] ?? ''),
                    $grupo === 'distribuciones' ? (string) ($r['cuenta_inquilino_cobol'] ?? '') : '']);
                if (isset($claves[$k])) throw new RuntimeException('Clave duplicada en '.$grupo.': '.$k);
                $claves[$k] = true;
                if (! preg_match('/^[0-9]$/D', (string) ($r['sucursal_cobol'] ?? ''))) {
                    throw new RuntimeException('Sucursal COBOL inválida en '.$grupo);
                }
                if ($grupo === 'partidas' && ! preg_match('/^[0-9]{11}$/D', (string) ($r['cuenta_propietario_cobol'] ?? ''))) {
                    throw new RuntimeException('Cuenta propietario incorrecta');
                }
                if ($grupo === 'distribuciones' && ! preg_match('/^[0-9]{11}$/D', (string) ($r['cuenta_inquilino_cobol'] ?? ''))) {
                    throw new RuntimeException('Cuenta inquilino incorrecta');
                }
                if ($grupo === 'novedades' && (!is_numeric($r['importe'] ?? null) || !preg_match('/^[0-9]{8}$/D', (string) ($r['fecha_vencimiento_cobol'] ?? '')))) {
                    throw new RuntimeException('Importe o fecha incorrecta en NOVPART');
                }
            }
        }
        [$data, $descartados] = app(\App\Services\DepuradorFiscalCobolService::class)->depurar($data);
        $f = $data['foto'];
        $this->line('DESCARTADOS POR PERTENENCIA / NOVPART SIN CLAVE: '.json_encode($descartados));
        $this->line('Copia: '.$f['codigo']);
        $this->line('Partidas='.count($data['partidas']).' Novedades='.count($data['novedades']).' Distribuciones='.count($data['distribuciones']));
        $anterior = DB::table('impuestos_cobol_fotografias')->where('codigo', $f['codigo'])->first();
        if ($anterior !== null) {
            $this->validarAnterior($anterior, $f, $data);
            $this->info('SIN NOVEDADES: esta copia ya está registrada con sus mismos hashes y cantidades.');
            return;
        }
        if (! $this->option('aplicar')) {
            $this->warn('SIMULACIÓN. No se modificó PostgreSQL.');
            return;
        }
        if ($this->option('confirmar') !== 'IMPORTACION_FISCAL') {
            throw new RuntimeException('Para aplicar indicar --aplicar --confirmar=IMPORTACION_FISCAL.');
        }
        DB::transaction(function () use ($f, $data): void {
            // Impide que dos ejecuciones creen a la vez el mismo lote.
            DB::select('SELECT pg_advisory_xact_lock(?)', [2146721109]);
            $prev = DB::table('impuestos_cobol_fotografias')->where('codigo', $f['codigo'])->first();
            if ($prev !== null) {
                $this->validarAnterior($prev, $f, $data);
                return;
            }
            $id = DB::table('impuestos_cobol_fotografias')->insertGetId([
                'codigo' => $f['codigo'],
                'carpeta_origen' => $f['carpeta_origen'],
                'sha256_maepart' => $f['sha256_maepart'],
                'sha256_novpart' => $f['sha256_novpart'],
                'sha256_impacar' => $f['sha256_impacar'],
                'cantidad_partidas' => count($data['partidas']),
                'cantidad_novedades' => count($data['novedades']),
                'cantidad_distribuciones' => count($data['distribuciones']),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (self::TABLAS as $grupo => $tabla) {
                foreach (array_chunk($data[$grupo], 300) as $chunk) {
                    $registros = array_map(static fn (array $r): array =>
                        ['fotografia_id' => $id, ...$r], $chunk);
                    DB::table($tabla)->insert($registros);
                }
            }
        }, 3);
        $this->info('COPIA FISCAL IMPORTADA EN STAGING. Sin boletas, saldos ni movimientos.');
    }

    private function validarAnterior(object $prev, array $f, array $data): void
    {
        foreach (['maepart', 'novpart', 'impacar'] as $p) {
            if ((string) $prev->{'sha256_'.$p} !== (string) $f['sha256_'.$p]) {
                throw new RuntimeException('El código de copia ya existe con contenido diferente.');
            }
        }
        foreach (self::TABLAS as $grupo => $tabla) {
            if ((int) $prev->{'cantidad_'.$grupo} !== count($data[$grupo])) {
                throw new RuntimeException('Existe copia con distinta cantidad.');
            }
            $cuenta = DB::table($tabla)->where('fotografia_id', $prev->id)->count();
            if ($cuenta !== count($data[$grupo])) {
                throw new RuntimeException('Copia anterior incompleta: '.$grupo);
            }
        }
    }
}
