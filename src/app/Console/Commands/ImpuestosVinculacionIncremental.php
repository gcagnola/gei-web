<?php

namespace App\Console\Commands;

use App\Http\Controllers\VinculacionFiscalController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ImpuestosVinculacionIncremental extends Command
{
    protected $signature = 'impuestos:vincular-incremental {--aplicar} {--huella=}';
    protected $description = 'Simula o registra nuevas vinculaciones fiscales inequívocas, sin reemplazar las existentes';

    public function handle(VinculacionFiscalController $resolver): int
    {
        $aplicar = (bool)$this->option('aplicar');
        if ($aplicar && !$this->option('huella')) {
            $this->error('Primero simule y suministre --huella=...');
            return self::FAILURE;
        }
        $r = DB::transaction(function () use ($resolver,$aplicar) {
            // Evita cambios concurrentes de las fuentes y destinos durante la publicación.
            if ($aplicar) {
                DB::statement("SET LOCAL lock_timeout = '5s'");
                DB::statement('LOCK TABLE clientes_cuentas, contratos, contratos_inmuebles, impuestos_cobol_distribuciones, impuestos_cobol_novedades, impuestos_cobol_partidas, impuestos_cobol_vinculos, inmuebles, inmuebles_conflictos, inmuebles_origenes, inmuebles_propietarios, sucursales IN SHARE ROW EXCLUSIVE MODE');
            } else {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            }
            $r = $resolver->planIncremental();
            if ($aplicar) {
                if (!hash_equals($r['huella'],(string)$this->option('huella'))) throw new \RuntimeException('La huella cambió. Simule nuevamente. No se registraron vínculos.');
                foreach ($r['plan'] as $x) {
                    DB::table('impuestos_cobol_vinculos')->insert([
                        'tipo'=>$x['tipo'],'partida'=>$x['partida'],'sucursal_cobol'=>$x['sucursal_cobol'],'inmueble_id'=>$x['inmueble_id'],
                        'estado'=>'CORROBORADO','metodo'=>'COBOL_INCREMENTAL_V1',
                        'evidencia'=>json_encode($x+['huella'=>$r['huella'],'fecha'=>now()->toIso8601String(),'modalidad'=>'ARTISAN_LOTE_VALIDADO'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
                        'created_at'=>now(),'updated_at'=>now(),
                    ]);
                }
            }
            return $r;
        });
        $this->table(['Cobertura fiscal por cuenta','Cantidad'],collect($r['coberturaFiscal'])->map(fn($n,$k)=>[$k,$n])->values()->all());
        $this->table(['Asociación física auxiliar','Cantidad'],collect($r['conteo'])->map(fn($n,$k)=>[$k,$n])->values()->all());
        $this->line('Alertas sobre vínculos existentes (no modificados): '.count($r['alertas']));
        $this->line('HUELLA: '.$r['huella']);
        $dir = storage_path('app/private/importaciones/impuestos_cobol');
        if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) throw new \RuntimeException('No se pudo crear el directorio de informes');
        $file = $dir.'/incremental_'.now()->format('Ymd_His').'_'.substr($r['huella'],0,12).'.json';
        file_put_contents($file,json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT),LOCK_EX);
        $this->line('Informe privado: '.$file);
        $this->info(($aplicar?'REGISTRADOS: ':'SIMULACION, nuevos elegibles: ').count($r['plan']));
        return self::SUCCESS;
    }
}
