<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use RuntimeException;
final class ImportarAntecedentesDailocFiscal extends Command
{
    private const TABLA = 'impuestos_cobol_antecedentes_dailoc';
    protected $signature = 'impuestos:cobol-importar-dailoc {--aplicar} {--confirmar=}';
    protected $description = 'Archiva evidencia DAILOC desde junio de 2026 sin generar obligaciones, vencimientos o saldos';
    public function handle(): int
    {
        try {
            if (app()->environment('production') || ($this->option('aplicar') && $this->option('confirmar') !== 'DESARROLLO')) throw new RuntimeException('Solo Desarrollo con confirmación explícita.');
            if (!Schema::hasTable(self::TABLA)) throw new RuntimeException('Falta migración DAILOC.');
            $python = (string)config('gei.impuestos_garantizados.python', config('gei.liquidaciones_propietarios.python'));
            if (!is_file($python) || !is_executable($python)) $python = '/opt/gei-python/bin/python';
            $base = storage_path('app/private/liquidaciones/periodos');
            $p = new Process([$python, base_path('python/impuestos_garantizados/exportar_antecedentes_dailoc.py'), $base]);
            $p->setTimeout(180); $p->mustRun();
            $lotes = json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($lotes) || !$lotes) throw new RuntimeException('No se encontraron archivos DAILOC.');
            $total = DB::transaction(function () use ($lotes, $base) {
                if ($this->option('aplicar')) DB::select('SELECT pg_advisory_xact_lock(?)', [2146721122]);
                $total = 0;
                foreach ($lotes as $l) {
                    $archivo = $l['archivo_origen']; $sha = $l['sha256_origen']; $periodo = $l['periodo_liquidacion'];
                    if ($periodo < '202606' || !preg_match('~^20\d{2}(?:0[1-9]|1[012])/(?:[^/]+/)*dailoc[0-9]*\.(SF|ST)\.txt$~iD', $archivo) || str_contains($archivo, '..') || !str_starts_with($archivo,$periodo.'/') || !hash_equals($sha,hash_file('sha256',$base.'/'.$archivo))) throw new RuntimeException('Origen inválido: '.$archivo);
                    $filas = $l['filas'];
                    $prev = DB::table(self::TABLA)->where('archivo_origen',$archivo)->where('sha256_origen',$sha)->orderBy('ordinal')->get();
                    if ($prev->isNotEmpty() && $prev->count() !== count($filas)) throw new RuntimeException('Lote previo incompleto: '.$archivo);
                    $this->line($archivo.': '.count($filas).' registros'.($prev->isNotEmpty() ? ' (ya archivados)' : ''));
                    if ($prev->isNotEmpty()) {
                        foreach ($filas as $i=>$f) foreach ($f as $k=>$v) if ((string)$prev[$i]->{$k} !== (string)$v) throw new RuntimeException('Contenido previo diferente: '.$archivo.' / '.$k);
                        continue;
                    }
                    $total += count($filas);
                    if ($this->option('aplicar')) foreach (array_chunk($filas, 200) as $chunk) DB::table(self::TABLA)->insert(array_map(fn($r)=>['periodo_liquidacion'=>$periodo,'archivo_origen'=>$archivo,'sha256_origen'=>$sha,...$r], $chunk));
                }
                return $total;
            });
            $this->info(($this->option('aplicar') ? 'IMPORTADOS' : 'SIMULACION, NUEVOS').' = '.$total);
            return self::SUCCESS;
        } catch (\Throwable $e) { $this->error($e->getMessage()); return self::FAILURE; }
    }
}
