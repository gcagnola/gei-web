<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Publicacion controlada: cuenta COBOL primero; domicilio solo para
 * desambiguar cuentas historicas asociadas a mas de un inmueble fisico.
 */
final class PublicarPartidasImpuestosCobolV4 extends Command
{
    protected $signature = 'impuestos:cobol-publicar-v4 {--aplicar : Vincula solo claves corroboradas} {--confirmar= : Confirmación explícita: DESARROLLO o PRODUCCION} {--esperadas= : Cantidad exacta corroborada en la última auditoría} {--huella= : SHA-256 obligatorio para publicar en Produccion} {--exportar : Guarda CSV de evidencias}';
    protected $description = 'Vincula partidas por cuentas COBOL concordantes o propietario inequívoco; simula por defecto';

    public function handle(): int
    {
        // En Produccion la exportacion sigue bloqueada.
        // La publicacion requiere confirmacion, cantidad y huella exactas.
        if (app()->environment('production') && $this->option('exportar')) {
            $this->error('Exportacion CSV bloqueada en Produccion.');
            return self::FAILURE;
        }
        foreach (['impuestos_cobol_fotografias','impuestos_cobol_partidas',
            'impuestos_cobol_distribuciones','inmuebles','inmuebles_origenes',
            'inmuebles_propietarios','clientes_cuentas','impuestos_cobol_vinculos','contratos',
            'contratos_inmuebles','inmuebles_conflictos'] as $t) {
            if (! Schema::hasTable($t)) {
                $this->error('Falta tabla: '.$t);
                return self::FAILURE;
            }
        }

        if ($this->option('aplicar')) {
            $confirmacion = app()->environment('production')
                ? 'PRODUCCION' : 'DESARROLLO';

            if ((string)$this->option('confirmar') !== $confirmacion) {
                $this->error('Confirmacion incorrecta para el entorno.');
                return self::FAILURE;
            }
        }
        $canonRaw = [];
        $tieneCanon = Schema::hasColumn('inmuebles', 'id_inmueble_canonico');
        $campos = $tieneCanon ? ['id','id_inmueble_canonico','domicilio'] : ['id','domicilio'];
        $direcciones = [];
        foreach (DB::table('inmuebles')->select($campos)->cursor() as $i) {
            $id = (int) $i->id;
            $canonRaw[$id] = $tieneCanon && $i->id_inmueble_canonico !== null
                ? (int) $i->id_inmueble_canonico : $id;
            $direcciones[$id][self::dir((string) $i->domicilio)] = true;
        }
        $canon = static function (int $id) use (&$canonRaw): int {
            $vis = [];
            while (isset($canonRaw[$id]) && $canonRaw[$id] !== $id && !isset($vis[$id])) {
                $vis[$id] = true;
                $id = $canonRaw[$id];
            }
            return $id;
        };

        // Conservar direcciones fisicas de todos los origenes historicos,
        // canonizando a la unidad fisica consolidada.
        $direccionesCanon = [];
        foreach ($direcciones as $id => $ds) {
            foreach ($ds as $d => $_) {
                if ($d !== '') $direccionesCanon[$canon((int)$id)][$d] = true;
            }
        }
        $propietarios = [];
        foreach (DB::table('inmuebles_origenes')
            ->select('inmueble_id','cuenta_propietario','direccion_finca')->cursor() as $o) {
            $cuenta = trim((string) $o->cuenta_propietario);
            $id = $canon((int) $o->inmueble_id);
            if ($cuenta !== '') $propietarios[$cuenta][$id] = true;
            $d = self::dir((string) $o->direccion_finca);
            if ($d !== '') $direccionesCanon[$id][$d] = true;
        }
        // Las titularidades historicas pueden conservar cuentas ausentes del
        // ultimo archivo INQUILINO. No reemplazan los origenes anteriores.
        foreach (DB::table('inmuebles_propietarios as ip')
            ->join('clientes_cuentas as cc', 'cc.id', '=', 'ip.cliente_cuenta_id')
            ->where('cc.rol','PROPIETARIO')
            ->select('ip.inmueble_id','cc.cuenta')->cursor() as $o) {
            $cta = trim((string) $o->cuenta);
            if ($cta !== '') $propietarios[$cta][$canon((int)$o->inmueble_id)] = true;
        }

        $inquilinos = [];
        foreach (DB::table('contratos as c')
            ->join('contratos_inmuebles as ci', 'ci.contrato_id','=','c.id')
            ->select('c.cuenta_inquilino','ci.inmueble_id')->cursor() as $o) {
            $cta = trim((string) $o->cuenta_inquilino);
            if ($cta !== '') $inquilinos[$cta][$canon((int)$o->inmueble_id)] = true;
        }

        $conflictos = [];
        foreach (DB::table('inmuebles_conflictos')->where('estado','PENDIENTE')
            ->whereNotNull('inmueble_id')->distinct()->pluck('inmueble_id') as $id) {
            $conflictos[$canon((int)$id)] = true;
        }

        $fotos = DB::table('impuestos_cobol_fotografias')->pluck('codigo','id')->all();
        if (count($fotos) < 1) {
            $this->error('No hay fotografias fiscales.');
            return self::FAILURE;
        }

        $dist = [];
        foreach (DB::table('impuestos_cobol_distribuciones')
            ->select('fotografia_id','tipo','partida','sucursal_cobol',
                'cuenta_inquilino_cobol','porcentaje_cobol')->cursor() as $d) {
            $k = self::clave($d);
            $dist[$k][(int) $d->fotografia_id][] = $d;
        }
        $mae = [];
        foreach (DB::table('impuestos_cobol_partidas')
            ->select('fotografia_id','tipo','partida','sucursal_cobol',
                'cuenta_propietario_cobol','domicilio_fiscal','baja')->cursor() as $m) {
            $mae[self::clave($m)][(int) $m->fotografia_id] = $m;
        }
        ksort($mae);

        $csv = null; $ruta = null;
        if ($this->option('exportar')) {
            $carpeta = storage_path('app/private/importaciones/impuestos_cobol');
            File::ensureDirectoryExists($carpeta,0750,true);
            $ruta = $carpeta.'/conciliacion_v3_'.date('Ymd_His').'.csv';
            $csv = fopen($ruta,'xb');
            if ($csv === false) throw new RuntimeException('No se pudo crear CSV');
            fputcsv($csv,['tipo','partida','sucursal','estado','inmueble_candidato',
                'cuentas_propietarios','fotos','evidencia_propietarios',
                'evidencia_inquilinos','cuentas_inquilinos','observaciones',
                'baja_en_alguna','porcentajes_por_foto'], ';');
        }

        $totales = []; $muestras = []; $vinculosPublicables = [];
        try {
            foreach ($mae as $k => $fotosMae) {
                $primera = reset($fotosMae);
                $resolProp = []; $evidProp = []; $evidInq = [];
                $resolInq = []; $inquilinoCuentas = [];
                $fotosSinProp = 0; $propAmbiguos = 0;
                $inqAmbiguos = 0; $inqSinDatos = 0;
                $baja = false; $activa = false; $sucursalRara = false;
                $porcentajes = []; $propCuentas = [];
                foreach ($fotosMae as $fId => $m) {
                    $cta = trim((string) $m->cuenta_propietario_cobol);
                    $propCuentas[$cta] = true;
                    $suc = trim((string) $m->sucursal_cobol);
                    if (($suc === '1' && str_starts_with($cta,'2202')) ||
                        ($suc === '2' && str_starts_with($cta,'1202')) ||
                        !in_array($suc,['1','2'],true)) $sucursalRara = true;
                    $dom = self::dir((string)$m->domicilio_fiscal);
                    $p = self::resolverCuenta($cta,$dom,$propietarios,$direccionesCanon);
                    $evidProp[] = ($fotos[$fId] ?? (string)$fId).':'.$cta.':'.$p['motivo'].':'.implode(',',$p['ids']);
                    if ($p['id'] !== null) $resolProp[$p['id']] = true;
                    elseif ($p['motivo'] === 'CUENTA_DESCONOCIDA') $fotosSinProp++;
                    else $propAmbiguos++;
                    $baja = $baja || (bool)$m->baja;
                    $activa = $activa || !(bool)$m->baja;

                    foreach ($dist[$k][$fId] ?? [] as $d) {
                        $ctaInq = trim((string)$d->cuenta_inquilino_cobol);
                        if ($ctaInq === '') continue;
                        $inquilinoCuentas[$ctaInq] = true;
                        $i = self::resolverCuenta($ctaInq,$dom,$inquilinos,$direccionesCanon);
                        $evidInq[] = ($fotos[$fId] ?? (string)$fId).':'.$ctaInq.':'.$i['motivo'].':'.implode(',',$i['ids']);
                        if ($i['id'] !== null) $resolInq[$i['id']] = true;
                        elseif ($i['motivo'] === 'CUENTA_DESCONOCIDA') $inqSinDatos++;
                        else $inqAmbiguos++;
                        $porcentajes[] = ($fotos[$fId] ?? (string)$fId).':'.$ctaInq.':'.
                            number_format((float)$d->porcentaje_cobol,2,'.','').'%';
                    }
                }
                $id = count($resolProp) === 1 ? (int)array_key_first($resolProp) : null;
                $obs = [];
                if (count($propCuentas) > 1) $obs[] = 'CAMBIOS_PROPIETARIO_ENTRE_FOTOS';
                if ($fotosSinProp) $obs[] = 'PROPIETARIOS_SIN_RELACION:'.$fotosSinProp;
                if ($propAmbiguos) $obs[] = 'PROPIETARIOS_MULTIPLES_SIN_DOMICILIO_UNICO:'.$propAmbiguos;
                if ($inqSinDatos) $obs[] = 'INQUILINOS_SIN_CONTRATO:'.$inqSinDatos;
                if ($inqAmbiguos) $obs[] = 'INQUILINOS_MULTIPLES_SIN_DOMICILIO_UNICO:'.$inqAmbiguos;
                if ($baja) $obs[] = 'MARCA_BAJA_EN_ALGUNA_FOTO';

                if ($baja && !$activa) $estado = 'BAJA_EN_TODAS';
                elseif ($baja) $estado = 'HISTORIAL_DE_BAJA_REVISAR';
                elseif ($sucursalRara) $estado = 'SUCURSAL_INCONSISTENTE';
                elseif (count($resolProp) > 1) $estado = 'PROPIETARIOS_APUNTAN_A_INMUEBLES_DISTINTOS';
                elseif ($propAmbiguos) $estado = 'PROPIETARIO_MULTIPLE_DOMICILIO_AMBIGUO';
                elseif ($fotosSinProp) $estado = 'FOTO_SIN_CUENTA_PROPIETARIO_VINCULADA';
                elseif ($id === null) $estado = 'SIN_INMUEBLE_POR_CUENTA_PROPIETARIO';
                elseif (isset($conflictos[$id])) $estado = 'INMUEBLE_CON_CONFLICTO_PENDIENTE';
                elseif (count($resolInq) > 1 || ($resolInq !== [] && !isset($resolInq[$id]))) {
                    $estado = 'INQUILINOS_APUNTAN_A_OTROS_INMUEBLES';
                } elseif ($inqAmbiguos) $estado = 'INQUILINO_MULTIPLE_DOMICILIO_AMBIGUO';
                elseif ($inqSinDatos) $estado = 'CANDIDATO_CUENTA_PROP_INQUILINO_SIN_DATOS';
                elseif (count($resolInq) === 1 && isset($resolInq[$id])) {
                    $estado = 'CORROBORADO_POR_PROPIETARIO_E_INQUILINO';
                }
                else $estado = 'CANDIDATO_UNICO_POR_CUENTA_PROPIETARIO';

                $totales[$estado] = ($totales[$estado] ?? 0)+1;
                if (in_array($estado, [
                    'CORROBORADO_POR_PROPIETARIO_E_INQUILINO',
                    'CANDIDATO_UNICO_POR_CUENTA_PROPIETARIO',
                    'CANDIDATO_CUENTA_PROP_INQUILINO_SIN_DATOS',
                ], true) && $id !== null
                    && count(array_filter(array_keys($propCuentas),
                        static fn ($cta): bool =>
                            preg_match('/^[0-9]{11}$/D', (string)$cta) !== 1
                    )) === 0) {
                    $vinculosPublicables[] = [
                        'tipo'=>trim((string)$primera->tipo),
                        'partida'=>trim((string)$primera->partida),
                        'sucursal_cobol'=>trim((string)$primera->sucursal_cobol),
                        'inmueble_id'=>$id,
                        'estado'=>'CORROBORADO',
                        'metodo'=>$estado === 'CORROBORADO_POR_PROPIETARIO_E_INQUILINO'
                            ? 'COBOL_CUENTAS_PROPIETARIO_E_INQUILINO_V3'
                            : 'COBOL_CUENTA_PROPIETARIO',
                        'evidencia'=>json_encode([
                            'fotografias'=>array_map(static fn ($fid) => $fotos[$fid] ?? (string)$fid, array_keys($fotosMae)),
                            'cuentas_propietarios'=>array_keys($propCuentas),
                            'cuentas_inquilinos'=>array_keys($inquilinoCuentas),
                            'evidencia_propietario'=>$evidProp,
                            'evidencia_inquilino'=>$evidInq,
                            'porcentajes_solo_fotografias'=>$porcentajes,
                            'version_regla'=>$estado === 'CORROBORADO_POR_PROPIETARIO_E_INQUILINO'
                                ? 'V3' : 'V4_PROP',
                            'criterio_conciliacion'=>$estado,
                        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    ];
                }

                if (count($muestras[$estado] ?? []) < 3) {
                    $muestras[$estado][] = [trim($primera->tipo),trim($primera->partida),
                        trim($primera->sucursal_cobol),$id ?? '—',implode(',',array_keys($propCuentas))];
                }
                if ($csv !== null) {
                    fputcsv($csv,[trim($primera->tipo),trim($primera->partida),
                        trim($primera->sucursal_cobol),$estado,$id ?? '',
                        implode('|',array_keys($propCuentas)),
                        implode('|',array_map(static fn($fid) => $fotos[$fid] ?? (string)$fid,array_keys($fotosMae))),
                        implode('|',$evidProp),implode('|',$evidInq),
                        implode('|',array_keys($inquilinoCuentas)),implode('|',$obs),
                        $baja ? 'SI':'NO',implode('|',$porcentajes)],';');
                }
            }
        } finally {
            if ($csv !== null) fclose($csv);
        }

        arsort($totales);
        $this->newLine();
        $this->info('PUBLICACION V4 - RECONCILIACION V3 REEJECUTADA EN VIVO');
        $this->table(['Estado','Claves fiscales'],
            array_map(static fn($estado) => [$estado,$totales[$estado]],array_keys($totales)));
        foreach (['CORROBORADO_POR_PROPIETARIO_E_INQUILINO',
            'CANDIDATO_UNICO_POR_CUENTA_PROPIETARIO',
            'PROPIETARIO_MULTIPLE_DOMICILIO_AMBIGUO',
            'INQUILINOS_APUNTAN_A_OTROS_INMUEBLES'] as $e) {
            if (!empty($muestras[$e])) {
                $this->newLine(); $this->line($e);
                $this->table(['Tipo','Partida','Suc.','Inmueble','Cuentas propietario'],$muestras[$e]);
            }
        }
        if ($ruta) $this->info('CSV privado: '.$ruta);
        $this->line('CLAVES PUBLICABLES: '.count($vinculosPublicables));
        $huella = hash('sha256', implode("\n", array_map(static fn (array $r): string =>
            $r['tipo'].'|'.$r['partida'].'|'.$r['sucursal_cobol'].'|'.$r['inmueble_id'], $vinculosPublicables)));
        $this->line('HUELLA DEL LOTE: '.$huella);

        if ($this->option('aplicar') && app()->environment('production') &&
            !hash_equals($huella, (string)($this->option('huella') ?? ''))) {
            $this->error('Huella incorrecta o ausente. Publicacion bloqueada.');
            return self::FAILURE;
        }
        if ($this->option('aplicar') && (! ctype_digit((string)$this->option('esperadas')) ||
            (int)$this->option('esperadas') !== count($vinculosPublicables))) {
            $this->error('Cantidad corroborada distinta de --esperadas. Publicación bloqueada.');
            return self::FAILURE;
        }

        $existentes = DB::table('impuestos_cobol_vinculos')
            ->select('tipo','partida','sucursal_cobol','inmueble_id')->get()
            ->keyBy(static fn (object $r): string => trim($r->tipo).'|'.trim($r->partida).'|'.trim($r->sucursal_cobol));
        $nuevos = []; $ya = 0; $contradicciones = [];
        foreach ($vinculosPublicables as $fila) {
            $k = $fila['tipo'].'|'.$fila['partida'].'|'.$fila['sucursal_cobol'];
            $previo = $existentes->get($k);
            if ($previo === null) $nuevos[] = $fila;
            elseif ((int)$previo->inmueble_id === (int)$fila['inmueble_id']) ++$ya;
            else $contradicciones[] = [$k, $previo->inmueble_id, $fila['inmueble_id']];
        }
        $this->line('NUEVOS: '.count($nuevos).'; YA VINCULADOS: '.$ya.'; CONFLICTOS: '.count($contradicciones));
        if ($contradicciones !== []) {
            $this->error('Bloqueado: claves previamente vinculadas a otros inmuebles.');
            $this->table(['Clave','Actual','Propuesto'],array_slice($contradicciones,0,10));
            return self::FAILURE;
        }
        if (! $this->option('aplicar')) {
            $this->warn('SIMULACION. No se insertaron vinculos ni se modificaron boletas, porcentajes o movimientos.');
            return self::SUCCESS;
        }
        try {
            DB::transaction(function () use ($nuevos): void {
                // Volver a comprobar contra la BD dentro de la transacción (idempotencia).
                foreach ($nuevos as $fila) {
                    $q = DB::table('impuestos_cobol_vinculos')
                        ->where('tipo',$fila['tipo'])->where('partida',$fila['partida'])
                        ->where('sucursal_cobol',$fila['sucursal_cobol']);
                    $anterior = (clone $q)->lockForUpdate()->first();
                    if ($anterior !== null) {
                        if ((int)$anterior->inmueble_id !== (int)$fila['inmueble_id']) {
                            throw new RuntimeException('COLISION de vinculo fiscal. Transaccion revertida.');
                        }
                        continue;
                    }
                    DB::table('impuestos_cobol_vinculos')->insert([
                        ...$fila, 'created_at'=>now(), 'updated_at'=>now(),
                    ]);
                }
            }, 3);
        } catch (\Throwable $e) {
            $this->error('No se publicaron vinculos: '.$e->getMessage());
            return self::FAILURE;
        }
        $this->info('VINCULACION TERMINADA. Nuevos propuestos: '.count($nuevos));
        $this->warn('SOLO PARTIDAS: sin crear boletas, sin contabilizar, sin atribuir deudas ni porcentajes vigentes.');
        return self::SUCCESS;
    }

    private static function resolverCuenta(string $cuenta, string $domicilio, array $indice, array $direcciones): array
    {
        $ids = array_keys($indice[$cuenta] ?? []);
        sort($ids, SORT_NUMERIC);
        $n = count($ids);
        if ($n === 0) return ['id'=>null,'ids'=>[],'motivo'=>'CUENTA_DESCONOCIDA'];
        if ($n === 1) return ['id'=>(int)$ids[0],'ids'=>$ids,'motivo'=>'CUENTA_UNICA'];
        $exactos = array_values(array_filter($ids, static fn($id): bool =>
            $domicilio !== '' && isset($direcciones[(int)$id][$domicilio])));
        if (count($exactos) === 1) return [
            'id'=>(int)$exactos[0], 'ids'=>$exactos,
            'motivo'=>'CUENTA_MULTIPLE_DOMICILIO_UNICO'
        ];
        return ['id'=>null,'ids'=>$ids,
            'motivo'=>$domicilio === '' ? 'CUENTA_MULTIPLE_SIN_DOMICILIO' :
                (count($exactos) > 1 ? 'DOMICILIO_COMPARTIDO' : 'DOMICILIO_SIN_COINCIDENCIA')];
    }

    private static function clave(object $fila): string
    {
        return trim((string)$fila->tipo).'|'.trim((string)$fila->partida).'|'.trim((string)$fila->sucursal_cobol);
    }

    private static function dir(string $texto): string
    {
        return \App\Services\NormalizadorDomicilioFiscal::normalizar($texto);
    }
}
