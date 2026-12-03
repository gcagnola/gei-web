<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Solo importa archivos TXT previamente exportados desde COPIAS de COBOL.
 * No modifica entidades operativas, inmuebles, boletas o cuentas corrientes.
 */
final class ImportarFotografiasImpuestosCobol extends Command
{
    protected $signature = 'impuestos:cobol-importar-fotografia {archivo : Nombre JSON en storage/app/private/importaciones/impuestos_cobol/} {--analizar : Calcula coincidencias estrictas contra inmuebles_origenes}';
    protected $description = 'Importa fotografía fiscal de MAEPART / NOVPART / IMPACAR a staging auditado';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('PROHIBIDO importar por este comando en producción.');
            return self::FAILURE;
        }
        $nombre = (string) $this->argument('archivo');
        if (! preg_match('/^[a-zA-Z0-9_\-]+\.json$/D', $nombre)) {
            $this->error('Nombre JSON inválido. No se aceptan rutas externas.');
            return self::FAILURE;
        }
        $ruta = storage_path('app/private/importaciones/impuestos_cobol/'.$nombre);
        if (! File::isFile($ruta)) {
            $this->error('No está accesible desde Laravel: '.$ruta);
            return self::FAILURE;
        }
        try {
            $datos = json_decode(File::get($ruta), true, 512, JSON_THROW_ON_ERROR);
            $meta = $datos['foto'] ?? null;
            if (! is_array($meta) || ! preg_match('/^[A-Z0-9_]{4,70}$/', (string) ($meta['codigo'] ?? ''))) {
                throw new RuntimeException('Metadatos de fotografía inválidos.');
            }
            foreach (['partidas', 'novedades', 'distribuciones'] as $grupo) {
                if (! is_array($datos[$grupo] ?? null)) {
                    throw new RuntimeException("Bloque {$grupo} inválido.");
                }
                if (count($datos[$grupo]) !== (int) ($meta['cantidad_'.$grupo] ?? -1)) {
                    throw new RuntimeException("Cantidad de {$grupo} no coincide con manifest.");
                }
            }
            foreach (['maepart', 'novpart', 'impacar'] as $f) {
                if (! preg_match('/^[0-9a-f]{64}$/', (string) ($meta['sha256_'.$f] ?? ''))) {
                    throw new RuntimeException("SHA-256 de {$f} inválido.");
                }
            }

            [$datos, $descartados] = app(\App\Services\DepuradorFiscalCobolService::class)->depurar($datos);
            $meta = $datos['foto'];
            $this->line('DESCARTADOS POR PERTENENCIA / NOVPART SIN CLAVE: '.json_encode($descartados));
            $fotoId = DB::transaction(function () use ($datos, $meta): int {
                $codigo = $meta['codigo'];
                $previa = DB::table('impuestos_cobol_fotografias')->where('codigo', $codigo)->first();
                if ($previa !== null) {
                    foreach (['maepart', 'novpart', 'impacar'] as $f) {
                        if ($previa->{'sha256_'.$f} !== $meta['sha256_'.$f]) {
                            throw new RuntimeException('YA EXISTE fotografía '.$codigo.' con hash distinto: no sobrescribir.');
                        }
                    }
                    foreach (['partidas', 'novedades', 'distribuciones'] as $grupo) {
                        if ((int) $previa->{'cantidad_'.$grupo} !== count($datos[$grupo])) {
                            throw new RuntimeException('YA EXISTE fotografía '.$codigo.' con cantidad distinta.');
                        }
                    }
                    $this->info('Fotografía ya importada con los mismos hashes.');
                    return (int) $previa->id;
                }
                $id = DB::table('impuestos_cobol_fotografias')->insertGetId([
                    'codigo' => $codigo,
                    'carpeta_origen' => $meta['carpeta_origen'],
                    'sha256_maepart' => $meta['sha256_maepart'],
                    'sha256_novpart' => $meta['sha256_novpart'],
                    'sha256_impacar' => $meta['sha256_impacar'],
                    'cantidad_partidas' => count($datos['partidas']),
                    'cantidad_novedades' => count($datos['novedades']),
                    'cantidad_distribuciones' => count($datos['distribuciones']),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $tablas = [
                    'partidas' => 'impuestos_cobol_partidas',
                    'novedades' => 'impuestos_cobol_novedades',
                    'distribuciones' => 'impuestos_cobol_distribuciones',
                ];
                foreach ($tablas as $grupo => $tabla) {
                    foreach (array_chunk($datos[$grupo], 350) as $fragmento) {
                        $filas = array_map(static fn (array $r): array =>
                            ['fotografia_id' => $id, ...$r], $fragmento);
                        DB::table($tabla)->insert($filas);
                    }
                }
                return $id;
            });
            $this->info("Fotografía {$meta['codigo']} ID={$fotoId}");
            foreach (['partidas', 'novedades', 'distribuciones'] as $grupo) {
                $this->line(strtoupper($grupo).': '.count($datos[$grupo]));
            }
            if ($this->option('analizar')) {
                $this->analizar($fotoId);
            }
            $this->warn('Sólo staging: no se vinculó ningún inmueble ni se generaron movimientos/boletas.');
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }

    /** Una coincidencia única de propietario + domicilio exacto es sólo CANDIDATO, no vinculación. */
    private function analizar(int $fotoId): void
    {
        $origenes = DB::table('inmuebles_origenes')
            ->select('inmueble_id', 'cuenta_propietario', 'direccion_finca')->get();
        $mapa = [];
        foreach ($origenes as $o) {
            $clave = (string) $o->cuenta_propietario.'|'.$this->normalizar((string) $o->direccion_finca);
            $mapa[$clave][(int) $o->inmueble_id] = true;
        }
        $sin = $unico = $ambiguo = 0;
        $ejemplos = [];
        foreach (DB::table('impuestos_cobol_partidas')->where('fotografia_id', $fotoId)->where('baja', false)->cursor() as $p) {
            $clave = (string) $p->cuenta_propietario_cobol.'|'.$this->normalizar((string) $p->domicilio_fiscal);
            $ids = array_keys($mapa[$clave] ?? []);
            if (count($ids) === 0) {
                ++$sin;
            } elseif (count($ids) === 1) {
                ++$unico;
                if (count($ejemplos) < 8) {
                    $ejemplos[] = [(string) $p->tipo, (string) $p->partida,
                        (string) $p->sucursal_cobol, (string) $p->cuenta_propietario_cobol,
                        (string) $p->domicilio_fiscal, $ids[0]];
                }
            } else {
                ++$ambiguo;
            }
        }
        $this->newLine();
        $this->line('CANDIDATOS POR CUENTA COBOL + DOMICILIO EXACTO NORMALIZADO:');
        $this->line("Únicos (sin confirmar): {$unico}; sin coincidencia: {$sin}; ambiguos: {$ambiguo}");
        if ($ejemplos !== []) {
            $this->table(['Tipo','Partida','Suc.','Propietario','Domicilio fiscal','Inmueble candidato'], $ejemplos);
        }
        $this->warn('El informe NO considera cambios históricos de propietario: no vincular automáticamente aún.');
    }

    private function normalizar(string $s): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(Str::ascii(trim($s)))) ?? '';
    }
}
