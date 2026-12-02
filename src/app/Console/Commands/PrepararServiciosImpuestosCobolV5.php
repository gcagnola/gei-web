<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Registro fiscal por clave COBOL, independiente del vínculo físico. */
final class PrepararServiciosImpuestosCobolV5 extends Command
{
    protected $signature = 'impuestos:cobol-servicios-v5
        {--aplicar : Publica el plan fiscal}
        {--confirmar= : DESARROLLO o PRODUCCION}
        {--esperadas= : Cantidad exacta de servicios nuevos}
        {--huella= : SHA-256 del plan completo}';

    protected $description = 'Sincroniza identidades fiscales COBOL sin generar boletas ni movimientos';

    private const PRESTADOR_POR_TIPO = ['II'=>'API', 'SS'=>'ASSA', 'TM'=>'MUNICIPAL'];
    private const FUENTES = ['impuestos_cobol_partidas','impuestos_cobol_distribuciones','impuestos_cobol_novedades'];

    private static function clave(object $r): string
    {
        return json_encode([trim($r->tipo), $r->partida, trim((string)$r->sucursal_cobol)], JSON_THROW_ON_ERROR);
    }

    public function handle(): int
    {
        try {
            return DB::transaction(function (): int {
                DB::statement("SET LOCAL lock_timeout = '5s'");
                // Same lock for simulation/application: consistent inputs and no concurrent service writes.
                DB::statement('LOCK TABLE impuestos_cobol_partidas, impuestos_cobol_distribuciones, impuestos_cobol_novedades, impuestos_cobol_vinculos, inmuebles_servicios, prestadores_servicios IN SHARE ROW EXCLUSIVE MODE');
                return $this->ejecutar();
            }, 1);
        } catch (Throwable $e) {
            $this->error('Sincronización fiscal cancelada: '.$e->getMessage());
            return self::FAILURE;
        }
    }

    private function ejecutar(): int
    {
        $aplicar = (bool)$this->option('aplicar');
        $entorno = app()->environment('production') ? 'PRODUCCION' : 'DESARROLLO';
        if ($aplicar && $this->option('confirmar') !== $entorno) throw new RuntimeException('Confirmación incorrecta para el entorno.');
        $prestadores = DB::table('prestadores_servicios')->pluck('id','codigo');
        foreach (self::PRESTADOR_POR_TIPO as $codigo) {
            if (!$prestadores->has($codigo)) throw new RuntimeException('Falta prestador '.$codigo);
        }
        $base = DB::table(self::FUENTES[0])->select('tipo','partida','sucursal_cobol');
        foreach (array_slice(self::FUENTES,1) as $tabla) {
            $base->union(DB::table($tabla)->select('tipo','partida','sucursal_cobol'));
        }
        $claves = DB::query()->fromSub($base,'k')->orderBy('tipo')->orderBy('partida')->orderBy('sucursal_cobol')->get();
        $vinculos = DB::table('impuestos_cobol_vinculos')->where('estado','CORROBORADO')->get()->keyBy(self::clave(...));
        $servicios = DB::table('inmuebles_servicios')->orderBy('id')->get();
        $fiscales = $servicios->whereNotNull('tipo_cobol')->keyBy(fn($s) => self::clave((object)['tipo'=>$s->tipo_cobol,'partida'=>$s->partida_cobol,'sucursal_cobol'=>$s->sucursal_cobol]));
        $ocupados = []; $manuales = [];
        $identidadPrestador = static fn($p,$partida) => json_encode([(int)$p,$partida], JSON_THROW_ON_ERROR);
        $identidadFisica = static fn($i,$p,$partida) => json_encode([(int)$i,(int)$p,$partida], JSON_THROW_ON_ERROR);
        foreach ($servicios as $s) {
            if ($s->prestador_id !== null && $s->inmueble_id !== null) $ocupados[$identidadFisica($s->inmueble_id,$s->prestador_id,$s->identificador_externo)] = $s->id;
            if ($s->tipo_cobol === null && $s->prestador_id !== null) $manuales[$identidadPrestador($s->prestador_id,$s->identificador_externo)] = true;
        }
        $nuevos = []; $actualizaciones = []; $problemas = [];
        $conteos = ['CLAVES_FISCALES'=>count($claves),'CORROBORADAS'=>0,'NUEVOS_SEGUROS'=>0,'ACTUALIZACIONES_SEGURAS'=>0,'YA_REGISTRADOS'=>0,'SIN_PRESTADOR_HOMOLOGADO'=>0,'SIN_VINCULO_FISICO'=>0,'VINCULO_INCONSISTENTE'=>0,'EXISTENTE_MANUAL_REVISAR'=>0];
        foreach ($claves as $r) {
            $tipo = trim($r->tipo); $partida = $r->partida; $sede = trim((string)$r->sucursal_cobol);
            if ($tipo === '' || trim($partida) === '' || $sede === '') throw new RuntimeException('Clave fiscal vacía.');
            $key = self::clave($r); $s = $fiscales->get($key); $v = $vinculos->get($key);
            if ($v) $conteos['CORROBORADAS']++; else $conteos['SIN_VINCULO_FISICO']++;
            $p = $prestadores->get(self::PRESTADOR_POR_TIPO[$tipo] ?? '');
            if ($p === null) $conteos['SIN_PRESTADOR_HOMOLOGADO']++;
            // Existing provider/physical decisions are never overwritten.
            if ($s && (($s->impuesto_cobol_vinculo_id !== null && (!$v || (int)$s->impuesto_cobol_vinculo_id !== (int)$v->id || (int)$s->inmueble_id !== (int)$v->inmueble_id)) || ($s->inmueble_id !== null && $s->impuesto_cobol_vinculo_id === null))) {
                $conteos['VINCULO_INCONSISTENTE']++; $problemas[]=$key; continue;
            }
            if (!$s && $p !== null && isset($manuales[$identidadPrestador($p,$partida)])) {
                $conteos['EXISTENTE_MANUAL_REVISAR']++; $problemas[]=$key; continue;
            }
            $destino = $v ? (int)$v->inmueble_id : null;
            $prestador = $s ? $s->prestador_id : $p;
            if ($destino !== null && $prestador !== null) {
                $f = $identidadFisica($destino,$prestador,$partida);
                if (isset($ocupados[$f]) && (!$s || (string)$ocupados[$f] !== (string)$s->id)) {
                    $conteos['VINCULO_INCONSISTENTE']++; $problemas[]=$key; continue;
                }
                $ocupados[$f] = $s?->id ?? 'nuevo:'.$key;
            }
            if ($s) {
                if ($v && $s->impuesto_cobol_vinculo_id === null) {
                    $actualizaciones[]=['id'=>(int)$s->id,'inmueble_id'=>$destino,'impuesto_cobol_vinculo_id'=>(int)$v->id];
                } else $conteos['YA_REGISTRADOS']++;
                continue;
            }
            $nuevos[]=['tipo_cobol'=>$tipo,'partida_cobol'=>$partida,'sucursal_cobol'=>$sede,'identificador_externo'=>$partida,'inmueble_id'=>$destino,'prestador_id'=>$p === null ? null : (int)$p,'impuesto_cobol_vinculo_id'=>$v ? (int)$v->id : null,'origen'=>'COBOL_FISCAL','activo'=>true,'observaciones'=>'Identidad fiscal documental. No acredita vigencia contractual, deuda ni pago.'];
        }
        $conteos['NUEVOS_SEGUROS']=count($nuevos); $conteos['ACTUALIZACIONES_SEGURAS']=count($actualizaciones);
        $huella = hash('sha256',json_encode([$nuevos,$actualizaciones], JSON_THROW_ON_ERROR));
        $this->table(['Resultado','Cantidad'],array_map(fn($k,$v)=>[$k,$v],array_keys($conteos),array_values($conteos)));
        if ($problemas) $this->warn('Conflictos: '.implode(' | ',array_slice($problemas,0,20)));
        $this->line('HUELLA SERVICIOS NUEVOS: '.$huella);
        if (!$aplicar) { $this->info('SIMULACIÓN: sin escrituras.'); return self::SUCCESS; }
        if ($problemas) throw new RuntimeException('Conflictos detectados. No se aplicó el plan.');
        if (!ctype_digit((string)$this->option('esperadas')) || (int)$this->option('esperadas') !== count($nuevos) || !hash_equals($huella,(string)$this->option('huella'))) throw new RuntimeException('Cantidad o huella distinta. Repetir simulación.');
        $ahora=now();
        foreach (array_chunk($nuevos,300) as $chunk) DB::table('inmuebles_servicios')->insert(array_map(fn($r)=>$r+['created_at'=>$ahora,'updated_at'=>$ahora],$chunk));
        foreach ($actualizaciones as $r) DB::table('inmuebles_servicios')->where('id',$r['id'])->update(['inmueble_id'=>$r['inmueble_id'],'impuesto_cobol_vinculo_id'=>$r['impuesto_cobol_vinculo_id'],'updated_at'=>$ahora]);
        $this->info('OK: '.count($nuevos).' nuevos; '.count($actualizaciones).' asociaciones físicas completadas. Sin boletas ni movimientos.');
        return self::SUCCESS;
    }
}
