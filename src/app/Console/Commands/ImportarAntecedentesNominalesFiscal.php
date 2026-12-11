<?php

namespace App\Console\Commands;

use App\Services\AntecedentesNominalesFiscalService as Nominal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class ImportarAntecedentesNominalesFiscal extends Command
{
    protected $signature = 'impuestos:cobol-importar-nominal {archivo* : Archivos TXT en storage privado} {--sha256=* : Una huella por archivo, en el mismo orden} {--aplicar} {--confirmar=}';
    protected $description = 'Archiva NOVPART nominal sin crear distribuciones ni obligaciones; simulación por defecto';

    public function handle(): int
    {
        try {
            if (app()->environment('production')) throw new RuntimeException('Prohibido en Producción.');
            if ($this->option('aplicar') && $this->option('confirmar') !== 'DESARROLLO') throw new RuntimeException('Confirmación inválida.');
            if (!Schema::hasTable(Nominal::TABLA)) throw new RuntimeException('Falta la tabla nominal.');
            $archivos = $this->argument('archivo'); $hashes = $this->option('sha256');
            if (count($archivos) !== count($hashes) || count(array_unique($archivos)) !== count($archivos)) throw new RuntimeException('Indicar un hash por archivo, sin archivos repetidos.');
            $lotes = [];
            foreach ($archivos as $i => $nombre) {
                if (!preg_match('/^(SF|ST)-(ANTNOVPART|BKP\.INQNOVPART|INQNOVPART)\.TXT$/D',$nombre,$m)) throw new RuntimeException('Nombre no permitido: '.$nombre);
                $ruta = storage_path('app/private/importaciones/impuestos_cobol/nominal/'.$nombre);
                if (!is_file($ruta) || is_link($ruta)) throw new RuntimeException('Archivo inexistente o enlace: '.$nombre);
                $raw = file_get_contents($ruta);
                if ($raw === false || !preg_match('/^[a-f0-9]{64}$/D',$hashes[$i]) || !hash_equals($hashes[$i],hash('sha256',$raw))) throw new RuntimeException('SHA256 incorrecto: '.$nombre);
                $lineas = explode("\n",$raw);
                if (end($lineas) === '') array_pop($lineas);
                if ($lineas === []) throw new RuntimeException('Archivo vacío: '.$nombre);
                $filas = []; $otras = 0;
                foreach ($lineas as $n => $linea) {
                    try { $r = Nominal::decodificar(rtrim($linea,"\r")); }
                    catch (\Throwable $e) { throw new RuntimeException($nombre.' línea '.($n+1).': '.$e->getMessage()); }
                    if ($r['sucursal_cobol'] !== ($m[1] === 'SF' ? '1' : '2')) ++$otras;
                    $filas[] = ['sede_origen'=>$m[1],'archivo_origen'=>$nombre,'sha256_origen'=>$hashes[$i],'linea_origen'=>$n+1,...$r];
                }
                $lotes[] = $filas;
                $this->line($nombre.': '.count($filas).' registros; sede de clave distinta: '.$otras);
            }
            $total = DB::transaction(function () use ($lotes): int {
                if ($this->option('aplicar')) DB::select('SELECT pg_advisory_xact_lock(?)',[2146721121]);
                $total = 0;
                foreach ($lotes as $filas) {
                    $f = $filas[0];
                    $q = DB::table(Nominal::TABLA)->where('sede_origen',$f['sede_origen'])->where('archivo_origen',$f['archivo_origen'])->where('sha256_origen',$f['sha256_origen']);
                    $prev = $q->orderBy('linea_origen')->get(['linea_origen','registro_hex']);
                    if ($prev->isNotEmpty()) {
                        if ($prev->count() !== count($filas)) throw new RuntimeException('Lote anterior incompleto: '.$f['archivo_origen']);
                        foreach ($prev as $i => $p) if ((int)$p->linea_origen !== $filas[$i]['linea_origen'] || $p->registro_hex !== $filas[$i]['registro_hex']) throw new RuntimeException('Lote anterior diferente: '.$f['archivo_origen']);
                        continue;
                    }
                    $total += count($filas);
                    if ($this->option('aplicar')) foreach (array_chunk($filas,250) as $chunk) DB::table(Nominal::TABLA)->insert($chunk);
                }
                return $total;
            });
            $this->info(($this->option('aplicar') ? 'IMPORTADOS' : 'SIMULACION, NUEVOS').' = '.$total);
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage()); return self::FAILURE;
        }
    }
}
