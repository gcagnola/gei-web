<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Vincula una clave fiscal ya corroborada a un servicio operativo, SIN crear boletas ni debitos. */
final class PrepararServiciosImpuestosCobolV5 extends Command
{
    protected $signature = 'impuestos:cobol-servicios-v5
        {--aplicar : Crea únicamente servicios fiscales inequívocos}
        {--confirmar= : Confirmación explícita: DESARROLLO o PRODUCCION}
        {--esperadas= : Cantidad exacta de servicios nuevos mostrada en la simulación}
        {--huella= : SHA-256 obligatorio para publicar en Produccion}';

    protected $description = 'Incorpora cuentas fiscales COBOL corroboradas como suministros de inmuebles (simula por defecto)';

    /** Solo homologaciones verificadas con el diccionario COBOL. Nunca inferir AL/CL/CR. */
    private const PRESTADOR_POR_TIPO = [
        'II' => 'API',
        'SS' => 'ASSA',
        'TM' => 'MUNICIPAL',
    ];

    public function handle(): int
    {
        $aplicar = (bool) $this->option('aplicar');
        $produccion = app()->environment('production');

        $confirmacion = $produccion ? 'PRODUCCION' : 'DESARROLLO';

        if ($aplicar && (string) $this->option('confirmar') !== $confirmacion) {
            $this->error('Confirmacion incorrecta para el entorno.');
            return self::FAILURE;
        }
        foreach (['impuestos_cobol_vinculos', 'prestadores_servicios', 'inmuebles_servicios', 'servicios_boletas'] as $t) {
            if (! Schema::hasTable($t)) {
                $this->error('FALTA tabla: '.$t);
                return self::FAILURE;
            }
        }
        if (! Schema::hasColumn('inmuebles_servicios', 'impuesto_cobol_vinculo_id')) {
            $this->error('FALTA columna impuesto_cobol_vinculo_id: ejecutá la migración V5.');
            return self::FAILURE;
        }

        $prestadores = DB::table('prestadores_servicios')->pluck('id','codigo')->all();
        foreach (self::PRESTADOR_POR_TIPO as $codigo) {
            if (! isset($prestadores[$codigo])) {
                $this->error('FALTA prestador '.$codigo.' en prestadores_servicios.');
                return self::FAILURE;
            }
        }

        $nuevos = [];
        $conteos = ['CORROBORADAS' => 0, 'NUEVOS_SEGUROS' => 0,
            'YA_VINCULADOS' => 0, 'EXISTENTE_MANUAL_REVISAR' => 0,
            'IDENTIFICADOR_OTRO_INMUEBLE_REVISAR' => 0, 'VINCULO_INCONSISTENTE' => 0,
            'TIPO_SIN_HOMOLOGACION' => 0, 'IDENTIFICADOR_VACIO' => 0,
            'CLAVE_COMPARTIDA_ENTRE_VINCULOS_REVISAR' => 0];
        $ejemplos = [];

        // Precalculo completo antes de escribir. Detecta colisiones entre claves
        // COBOL corroboradas, incluso si todavia no existe ninguna cuenta operativa.
        $partidas = DB::table('impuestos_cobol_vinculos')
            ->where('estado','CORROBORADO')
            ->orderBy('id')
            ->select('id','tipo','partida','sucursal_cobol','inmueble_id')
            ->get();
        $conteosPorIdentificador = [];
        foreach ($partidas as $v) {
            $codigo = self::PRESTADOR_POR_TIPO[strtoupper(trim((string)$v->tipo))] ?? null;
            $cuenta = trim((string)$v->partida);
            if ($codigo !== null && $cuenta !== '') {
                $idCuenta = $codigo.'|'.$cuenta;
                $conteosPorIdentificador[$idCuenta] = ($conteosPorIdentificador[$idCuenta] ?? 0) + 1;
            }
        }
        foreach ($partidas as $v) {
            $conteos['CORROBORADAS']++;
            $tipo = strtoupper(trim((string)$v->tipo));
            $cuenta = trim((string)$v->partida);
            $clave = implode('|', [$tipo,$cuenta,trim((string)$v->sucursal_cobol)]);
            $idInmueble = (int)$v->inmueble_id;
            $prestadorCodigo = self::PRESTADOR_POR_TIPO[$tipo] ?? null;
            if ($prestadorCodigo === null) {
                $estado = 'TIPO_SIN_HOMOLOGACION';
            } elseif ($cuenta === '') {
                $estado = 'IDENTIFICADOR_VACIO';
            } elseif (($conteosPorIdentificador[$prestadorCodigo.'|'.$cuenta] ?? 0) > 1) {
                // No crear una cuenta única para varias claves fiscales ni
                // inferir que dos sucursales comparten el mismo suministro.
                $estado = 'CLAVE_COMPARTIDA_ENTRE_VINCULOS_REVISAR';
            } else {
                $idPrestador = (int)$prestadores[$prestadorCodigo];
                $vinculado = DB::table('inmuebles_servicios')
                    ->where('impuesto_cobol_vinculo_id',$v->id)->first();
                $coincidentes = DB::table('inmuebles_servicios')
                    ->where('prestador_id',$idPrestador)
                    ->where('identificador_externo',$cuenta)->get();
                if ($vinculado !== null) {
                    $estado = (int)$vinculado->inmueble_id === $idInmueble
                        && (int)$vinculado->prestador_id === $idPrestador
                        && (string)$vinculado->identificador_externo === $cuenta
                        ? 'YA_VINCULADOS' : 'VINCULO_INCONSISTENTE';
                } elseif ($coincidentes->contains(fn($s) => (int)$s->inmueble_id !== $idInmueble)) {
                    // Puede ser cuenta realmente compartida: requiere decisión humana.
                    $estado = 'IDENTIFICADOR_OTRO_INMUEBLE_REVISAR';
                } elseif ($coincidentes->isNotEmpty()) {
                    // No pisar una cuenta manual previa sin verificación.
                    $estado = 'EXISTENTE_MANUAL_REVISAR';
                } else {
                    $estado = 'NUEVOS_SEGUROS';
                    $nuevos[] = [
                        'inmueble_id' => $idInmueble,
                        'prestador_id' => $idPrestador,
                        'identificador_externo' => $cuenta,
                        'impuesto_cobol_vinculo_id' => (int)$v->id,
                        'origen' => 'COBOL_V5',
                        'activo' => true,
                        'observaciones' => 'Clave fiscal COBOL corroborada: '.$clave
                            .'. Sin verificar pago ni vigencia contractual.',
                        'creado_por_usuario_id' => null,
                        'vigencia_desde' => null,
                        'vigencia_hasta' => null,
                    ];
                }
            }
            $conteos[$estado]++;
            if (count($ejemplos[$estado] ?? []) < 4) {
                $ejemplos[$estado][] = [$clave, $idInmueble];
            }
        }

        // Huella deterministica de los servicios nuevos propuestos.
        $firmas = array_map(
            static fn(array $fila): string => json_encode([
                $fila['impuesto_cobol_vinculo_id'],
                $fila['inmueble_id'],
                $fila['prestador_id'],
                $fila['identificador_externo'],
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $nuevos
        );

        sort($firmas, SORT_STRING);
        $huella = hash('sha256', implode("\n", $firmas));

        $this->line('GEI COBOL V5: sincronizacion segura de identificadores fiscales');
        $this->table(['Resultado','Cantidad'], array_map(
            fn($k,$v)=>[$k,$v],array_keys($conteos),array_values($conteos)
        ));
        foreach ($ejemplos as $estado => $muestras) {
            if (! in_array($estado,['NUEVOS_SEGUROS','EXISTENTE_MANUAL_REVISAR',
                'IDENTIFICADOR_OTRO_INMUEBLE_REVISAR','CLAVE_COMPARTIDA_ENTRE_VINCULOS_REVISAR','VINCULO_INCONSISTENTE'],true)) continue;
            $this->line($estado.' (muestras): '.implode(' | ',array_map(
                fn($r)=>$r[0].' -> inmueble #'.$r[1], $muestras
            )));
        }
        $this->line('HUELLA SERVICIOS NUEVOS: '.$huella);

        if (! $aplicar) {
            $this->info('SIMULACIÓN: No se escribieron datos. No se crean boletas ni movimientos.');
            return self::SUCCESS;
        }
        $esperadas = $this->option('esperadas');
        if ($esperadas === null || ! ctype_digit((string)$esperadas)
            || (int)$esperadas !== $conteos['NUEVOS_SEGUROS']) {
            $this->error('Cantidad esperada distinta. Indicá --esperadas='.$conteos['NUEVOS_SEGUROS']
                .' solo después de revisar la simulación.');
            return self::FAILURE;
        }
        if ($aplicar && $produccion &&
            ! hash_equals($huella, (string) ($this->option('huella') ?? ''))) {
            $this->error('Huella incorrecta o ausente. Publicacion bloqueada.');
            return self::FAILURE;
        }

        if ($conteos['VINCULO_INCONSISTENTE'] > 0) {
            $this->error('Hay vínculos inconsistente(s); no se aplica ningún cambio.');
            return self::FAILURE;
        }
        try {
            // Una única transacción. Las FK y UNIQUE de la BD hacen fallar toda la operación ante carreras.
            DB::transaction(function() use($nuevos): void {
                $ahora = now();
                foreach ($nuevos as $row) {
                    DB::table('inmuebles_servicios')->insert([
                        ...$row, 'created_at'=>$ahora,'updated_at'=>$ahora,
                    ]);
                }
            }, 1);
        } catch (Throwable $e) {
            $this->error('No se aplicó el lote: '.$e->getMessage());
            return self::FAILURE;
        }
        $this->info('OK: '.$conteos['NUEVOS_SEGUROS'].' cuentas fiscales vinculadas.');
        $this->warn('NO se importaron boletas, deudas, porcentajes, pagos ni movimientos contables.');
        return self::SUCCESS;
    }
}
