<?php

namespace App\Console\Commands;

use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Persiste una PROYECCIÓN DOCUMENTAL de la auditoría V6: NO crea boletas,
 * deudas, pagos, distribuciones operativas ni movimientos contables.
 * 205 evidencias concordantes + 46 pendientes se conservan separadas.
 */
final class PublicarEvidenciasPeriodosCobolV7 extends Command
{
    protected $signature = 'impuestos:cobol-evidencias-v7
        {--csv= : Nombre del informe V6 dentro de storage/app/private/importaciones/impuestos_cobol (por defecto, el más reciente)}
        {--aplicar : Guardar sólo evidencias documentales}
        {--confirmar= : Confirmación explícita según entorno}
        {--esperadas= : Total de identidades únicas esperado}
        {--concordantes= : Identidades contractuales concordantes esperadas}
        {--sha256= : SHA-256 obligatorio del CSV V6 para publicar en Produccion}';

    protected $description = 'Publicar para consulta las novedades y evidencias de V6 sin crear obligaciones';

    private const ESTADOS = [
        'EVIDENCIA_CONTRACTUAL_CONCORDANTE',
        'SIN_CONTRATO_CUBRIENDO_PERIODO',
        'CAMBIO_CONTRACTUAL_EN_PERIODO',
        'PARTIDA_BAJA_EN_FOTO',
        'INQUILINO_DE_FOTO_NO_APLICA_A_PERIODO',
        'VARIOS_INQUILINOS_APLICAN_AL_PERIODO',
        'CONTRATO_O_PORCENTAJE_MULTIPLE',
    ];

    private const CABECERA = [
        'inmueble_id','tipo','partida','sucursal','fotografia',
        'cuota','importe_nominal_cobol','fecha_desde_original','fecha_hasta_original',
        'fecha_vencimiento_original','estado','cuenta_inquilino','cuenta_propietario',
        'contrato_id','porcentaje_cobol','observacion',
    ];

    private static function fecha(string $s): ?string
    {
        if (! preg_match('/^[0-9]{8}$/D', $s)) return null;
        $d = DateTimeImmutable::createFromFormat('!dmY', $s);
        return $d !== false && $d->format('dmY') === $s ? $d->format('Y-m-d') : null;
    }

    private static function dinero(string $valor): string
    {
        if (! preg_match('/^[0-9]{1,13}(?:\.[0-9]{1,2})?$/D', $valor)) {
            throw new RuntimeException('Importe nominal inválido: '.$valor);
        }
        $partes = explode('.', $valor, 2);
        return $partes[0].'.'.str_pad($partes[1] ?? '', 2, '0');
    }

    private static function porcentaje(string $valor): string
    {
        if (! preg_match('/^[0-9]{1,3}(?:\.[0-9]{1,2})?$/D', $valor)) {
            throw new RuntimeException('Porcentaje fuera de formato: '.$valor);
        }
        $numero = (float) $valor;
        if ($numero < 0 || $numero > 100) {
            throw new RuntimeException('Porcentaje fuera de rango: '.$valor);
        }
        return number_format($numero, 2, '.', '');
    }

    /**
     * Identidad estable: NO incluye fotografía ni ID de NOVPART.
     * Fechas COBOL originales forman parte de la identidad documental.
     */
    private static function identidad(object|array $r): string
    {
        $campos = [
            'tipo','partida','sucursal_cobol','cuota',
            'fecha_desde_cobol','fecha_hasta_cobol','fecha_vencimiento_cobol',
        ];
        return implode('|', array_map(static function (string $campo) use ($r): string {
            return trim((string)(is_array($r) ? ($r[$campo] ?? '') : ($r->$campo ?? '')));
        }, $campos));
    }

    /**
     * Diferencias que impiden publicar otra fotografía como si fuera una
     * identidad fiscal nueva. Se conservan en NOVPART para revisión.
     */
    private static function divergencia(object|array $a, object|array $b): ?string
    {
        foreach ([
            'impuesto_cobol_vinculo_id','inmueble_id',
            'contrato_id','importe_nominal',
            'cuenta_propietario_foto','cuenta_propietario_contrato',
            'cuenta_inquilino_contrato','porcentaje_inquilino_foto',
            'estado_conciliacion',
        ] as $campo) {
            $av = is_array($a) ? ($a[$campo] ?? null) : ($a->$campo ?? null);
            $bv = is_array($b) ? ($b[$campo] ?? null) : ($b->$campo ?? null);
            if (($av === null ? null : trim((string)$av)) !==
                ($bv === null ? null : trim((string)$bv))) {
                return $campo;
            }
        }
        return null;
    }

    public function handle(): int
    {
        try {
            $this->ejecutar();
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('V7 detenida sin publicar datos nuevos: '.$e->getMessage());
            return self::FAILURE;
        }
    }

    private function ejecutar(): void
    {
        $produccion = app()->environment('production');
        $aplicar = (bool) $this->option('aplicar');

        if ($aplicar) {
            $confirmacion = $produccion ? 'PRODUCCION' : 'DESARROLLO';

            if ((string) $this->option('confirmar') !== $confirmacion) {
                throw new RuntimeException('Confirmacion incorrecta para el entorno.');
            }

            if ($produccion && trim((string) $this->option('csv')) === '') {
                throw new RuntimeException('En Produccion --csv es obligatorio.');
            }
        }
        foreach ([
            'impuestos_cobol_evidencias_periodo','impuestos_cobol_novedades',
            'impuestos_cobol_vinculos','impuestos_cobol_fotografias',
            'impuestos_cobol_partidas','impuestos_cobol_distribuciones',
            'inmuebles_servicios','contratos','contratos_inmuebles',
        ] as $t) {
            if (! Schema::hasTable($t)) throw new RuntimeException('Falta tabla '.$t);
        }

        $dir = storage_path('app/private/importaciones/impuestos_cobol');
        $nombre = (string)($this->option('csv') ?? '');
        if ($nombre === '') {
            $encontrados = glob($dir.'/auditoria_periodos_v6_*.csv') ?: [];
            rsort($encontrados, SORT_STRING);
            if ($encontrados === []) throw new RuntimeException('Ejecutar primero V6 --exportar.');
            $ruta = $encontrados[0];
        } else {
            if (! preg_match('/^auditoria_periodos_v6_[0-9]{8}_[0-9]{6}_[a-z0-9]{4}\.csv$/D', $nombre)) {
                throw new RuntimeException('--csv debe ser el nombre de un informe V6, no una ruta.');
            }
            $ruta = $dir.'/'.$nombre;
        }
        $real = realpath($ruta);
        if ($real === false || !str_starts_with($real, (realpath($dir) ?: $dir).'/')) {
            throw new RuntimeException('Informe V6 no encontrado en el directorio privado.');
        }
        $sha = hash_file('sha256', $real);
        if (!is_string($sha)) throw new RuntimeException('No se pudo leer SHA256.');

        if ($aplicar && $produccion) {
            $shaEsperado = strtolower(trim((string) $this->option('sha256')));

            if (! preg_match('/^[a-f0-9]{64}$/D', $shaEsperado)
                || ! hash_equals($shaEsperado, $sha)) {
                throw new RuntimeException(
                    'SHA256 del CSV V6 incorrecto o ausente. Publicacion bloqueada.'
                );
            }
        }

        // Volver a contrastar TODO NOVPART vinculado: un CSV anterior deja de ser
        // admisible si aparecieron nuevas novedades o cambiaron los datos maestros.
        $fuentes = [];
        $nov = DB::table('impuestos_cobol_novedades as n')
            ->join('impuestos_cobol_fotografias as f','f.id','=','n.fotografia_id')
            ->join('impuestos_cobol_vinculos as v',function($j): void {
                $j->on('v.tipo','=','n.tipo')->on('v.partida','=','n.partida')
                    ->on('v.sucursal_cobol','=','n.sucursal_cobol');
            })
            ->join('inmuebles_servicios as s','s.impuesto_cobol_vinculo_id','=','v.id')
            ->whereIn('s.origen', ['COBOL_FISCAL', 'COBOL_V5'])->where('v.estado','CORROBORADO')
            ->select('n.id as novedad_id','n.fotografia_id','f.codigo as fotografia',
                'v.id as vinculo_id','v.inmueble_id','n.tipo','n.partida','n.sucursal_cobol',
                'n.cuota','n.importe','n.fecha_desde_cobol','n.fecha_hasta_cobol',
                'n.fecha_vencimiento_cobol')->get();
        foreach ($nov as $n) {
            $k = implode('|',[$n->fotografia,trim($n->tipo),trim($n->partida),trim($n->sucursal_cobol)]);
            if (isset($fuentes[$k])) throw new RuntimeException('Novedad duplicada en la consulta fiscal: '.$k);
            $fuentes[$k] = $n;
        }

        $h = fopen($real,'rb');
        if ($h === false) throw new RuntimeException('No se puede abrir CSV V6.');
        $datos = [];
        $conteos = [];
        $linea = 0;
        try {
            $cab = fgetcsv($h, 0, ';', '"', '');
            if ($cab !== self::CABECERA) {
                throw new RuntimeException('Cabecera CSV V6 inesperada.');
            }
            while (($r = fgetcsv($h, 0, ';', '"', '')) !== false) {
                ++$linea;
                if (count($r) !== 16) throw new RuntimeException('Columnas incorrectas en línea '.$linea);
                $x = array_combine(self::CABECERA, $r);
                $k = implode('|',[$x['fotografia'],$x['tipo'],$x['partida'],$x['sucursal']]);
                $n = $fuentes[$k] ?? null;
                if ($n === null) throw new RuntimeException('Fotografía y clave fiscal no encontrada: '.$k);
                if (!in_array($x['estado'],self::ESTADOS,true)) {
                    throw new RuntimeException('Estado V6 desconocido en línea '.$linea.': '.$x['estado']);
                }
                if (isset($datos[(int)$n->novedad_id])) {
                    throw new RuntimeException('Novedad repetida en informe V6: '.$k);
                }
                if (!ctype_digit($x['inmueble_id']) || (int)$x['inmueble_id'] !== (int)$n->inmueble_id
                    || !ctype_digit($x['cuota']) || (int)$x['cuota'] !== (int)$n->cuota
                    || self::dinero($x['importe_nominal_cobol']) !== self::dinero((string)$n->importe)
                    || $x['fecha_desde_original'] !== trim((string)$n->fecha_desde_cobol)
                    || $x['fecha_hasta_original'] !== trim((string)$n->fecha_hasta_cobol)
                    || $x['fecha_vencimiento_original'] !== trim((string)$n->fecha_vencimiento_cobol)) {
                    throw new RuntimeException('La fotografía NOVPART ya no coincide con el CSV V6: '.$k);
                }
                $fotoProp = DB::table('impuestos_cobol_partidas')
                    ->where('fotografia_id',$n->fotografia_id)
                    ->where('tipo',$n->tipo)->where('partida',$n->partida)
                    ->where('sucursal_cobol',$n->sucursal_cobol)->first();
                if ($fotoProp === null) {
                    throw new RuntimeException('Partida ausente en la misma fotografía: '.$k);
                }

                $bajaFoto = (bool)$fotoProp->baja;
                $estadoBaja = $x['estado'] === 'PARTIDA_BAJA_EN_FOTO';

                if ($bajaFoto !== $estadoBaja) {
                    throw new RuntimeException('Estado de baja contradictorio con MAEPART: '.$k);
                }
                $propFoto = trim((string)$fotoProp->cuenta_propietario_cobol);
                $desde = self::fecha(trim((string)$n->fecha_desde_cobol));
                $hasta = self::fecha(trim((string)$n->fecha_hasta_cobol));
                $vto = self::fecha(trim((string)$n->fecha_vencimiento_cobol));
                if ($desde === null || $hasta === null || $desde > $hasta) {
                    throw new RuntimeException('Período inválido en informe V6: '.$k);
                }
                $contratoId = null; $cuentaInq = null; $cuentaPropContrato = null; $pct = null;
                if ($x['estado'] === 'EVIDENCIA_CONTRACTUAL_CONCORDANTE') {
                    if (!ctype_digit($x['contrato_id']) || (int)$x['contrato_id'] < 1) {
                        throw new RuntimeException('Contrato faltante para evidencia concordante: '.$k);
                    }
                    $contratoId = (int)$x['contrato_id'];
                    $c = DB::table('contratos as c')
                        ->join('contratos_inmuebles as ci','ci.contrato_id','=','c.id')
                        ->where('c.id',$contratoId)->where('ci.inmueble_id',$n->inmueble_id)
                        ->select('c.cuenta_inquilino','c.cuenta_propietario',
                            'c.fecha_inicio','c.fecha_fin','c.fecha_baja')->first();
                    if ($c === null || $c->fecha_inicio === null
                        || (string)$c->fecha_inicio > $desde
                        || ($c->fecha_fin !== null && (string)$c->fecha_fin < $hasta)
                        || ($c->fecha_baja !== null && (string)$c->fecha_baja < $hasta)) {
                        throw new RuntimeException('Contrato ya no cubre el período: '.$k);
                    }
                    $cuentaInq = trim((string)$x['cuenta_inquilino']);
                    $cuentaPropContrato = trim((string)$x['cuenta_propietario']);
                    if ($cuentaInq === '' || $cuentaPropContrato === ''
                        || $cuentaInq !== trim((string)$c->cuenta_inquilino)
                        || $cuentaPropContrato !== trim((string)$c->cuenta_propietario)
                        || $cuentaPropContrato !== $propFoto) {
                        throw new RuntimeException('Cuenta completa de contrato/propietario contradictoria: '.$k);
                    }
                    $pct = self::porcentaje(trim((string)$x['porcentaje_cobol']));
                    $porcs = DB::table('impuestos_cobol_distribuciones')
                        ->where('fotografia_id',$n->fotografia_id)
                        ->where('tipo',$n->tipo)->where('partida',$n->partida)
                        ->where('sucursal_cobol',$n->sucursal_cobol)
                        ->where('cuenta_inquilino_cobol',$cuentaInq)
                        ->get(['porcentaje_cobol']);
                    if ($porcs->count() !== 1 || self::porcentaje((string)$porcs[0]->porcentaje_cobol) !== $pct) {
                        throw new RuntimeException('Porcentaje no coincide con IMPACAR de la misma fotografía: '.$k);
                    }
                } elseif ($x['contrato_id'] !== '' || $x['porcentaje_cobol'] !== '') {
                    throw new RuntimeException('Porcentaje/contrato de una evidencia pendiente no permitido: '.$k);
                }
                $datos[(int)$n->novedad_id] = [
                    'novedad_id'=>(int)$n->novedad_id,
                    'impuesto_cobol_vinculo_id'=>(int)$n->vinculo_id,
                    'inmueble_id'=>(int)$n->inmueble_id,
                    'fotografia_id'=>(int)$n->fotografia_id,
                    'contrato_id'=>$contratoId,
                    'tipo'=>trim((string)$n->tipo),
                    'partida'=>trim((string)$n->partida),
                    'sucursal_cobol'=>trim((string)$n->sucursal_cobol),
                    'cuota'=>(int)$n->cuota,
                    'importe_nominal'=>self::dinero((string)$n->importe),
                    'periodo_desde'=>$desde,
                    'periodo_hasta'=>$hasta,
                    'vencimiento'=>$vto,
                    'fecha_desde_cobol'=>trim((string)$n->fecha_desde_cobol),
                    'fecha_hasta_cobol'=>trim((string)$n->fecha_hasta_cobol),
                    'fecha_vencimiento_cobol'=>trim((string)$n->fecha_vencimiento_cobol),
                    'cuenta_propietario_foto'=>$propFoto,
                    'cuenta_propietario_contrato'=>$cuentaPropContrato,
                    'cuenta_inquilino_contrato'=>$cuentaInq,
                    'porcentaje_inquilino_foto'=>$pct,
                    'estado_conciliacion'=>$x['estado'],
                    'sha256_informe_v6'=>$sha,
                ];
                $conteos[$x['estado']] = ($conteos[$x['estado']] ?? 0) + 1;
            }
        } finally {
            fclose($h);
        }
        if (count($datos) !== count($fuentes)) {
            throw new RuntimeException('El CSV no contiene exactamente todas las novedades fiscales actuales: '.count($datos).'/'.count($fuentes));
        }
        // V14: se procesan todas las observaciones para comprobar su validez,
        // pero SOLO una representante por identidad fiscal puede publicarse.
        $porIdentidad = [];
        foreach ($datos as $d) {
            $clave = self::identidad($d);
            if (isset($porIdentidad[$clave])) {
                $diferencia = self::divergencia($porIdentidad[$clave], $d);
                if ($diferencia !== null) {
                    throw new RuntimeException('Fotografías contradictorias para identidad '.
                        $clave.'; campo: '.$diferencia.'. Revisión manual.');
                }
                continue;
            }
            $porIdentidad[$clave] = $d;
        }

        $historicas = [];
        foreach (DB::table('impuestos_cobol_evidencias_periodo')->get() as $e) {
            $clave = self::identidad($e);
            if (isset($historicas[$clave])) {
                throw new RuntimeException('Ya hay evidencias V7 duplicadas para '.
                    $clave.'; no se publica hasta resolverlo.');
            }
            $historicas[$clave] = $e;
        }

        $nuevos = 0; $iguales = 0; $conflictos = 0; $aInsertar = [];
        foreach ($porIdentidad as $clave => $d) {
            $anterior = $historicas[$clave] ?? null;
            if ($anterior === null) {
                $nuevos++;
                $aInsertar[] = $d;
                continue;
            }
            $diferencia = self::divergencia($d, $anterior);
            if ($diferencia === null) {
                $iguales++;
            } else {
                $conflictos++;
                $this->warn('IDENTIDAD CON CAMBIO: '.$clave.' campo='.$diferencia);
            }
        }
        $total = count($porIdentidad);
        $repetidas = count($datos) - $total;
        $concordantes = count(array_filter($porIdentidad, static fn(array $d): bool =>
            $d['estado_conciliacion'] === 'EVIDENCIA_CONTRACTUAL_CONCORDANTE'));
        $this->info('V7 / V14 — PROYECCIÓN FISCAL DOCUMENTAL (NO OBLIGACIONES)');
        $this->line('CSV V6: '.basename($real));
        $this->line('SHA256: '.$sha);
        $this->table(['Estado V6','Observaciones'],array_map(static fn($k,$v)=>[$k,$v],
            array_keys($conteos), array_values($conteos)));
        $this->table(['Control','Cantidad'],[
            ['Observaciones en CSV',count($datos)],
            ['Identidades únicas',$total],
            ['Observaciones repetidas entre fotografías',$repetidas],
            ['Identidades concordantes (informativas)',$concordantes],
            ['Nuevas identidades',$nuevos],
            ['Identidades ya iguales',$iguales],
            ['Identidades con cambios que exigen revisión',$conflictos],
        ]);
        if ($conflictos !== 0) {
            throw new RuntimeException('Hay cambios en identidades existentes: revisión manual.');
        }
        if (!$this->option('aplicar')) {
            $this->warn('SIMULACIÓN: cero escrituras. No crea boletas ni movimientos.');
            return;
        }
        if (!ctype_digit((string)$this->option('esperadas')) ||
            (int)$this->option('esperadas') !== $total ||
            !ctype_digit((string)$this->option('concordantes')) ||
            (int)$this->option('concordantes') !== $concordantes) {
            throw new RuntimeException('Esperadas/concordantes distintas: usar TOTALES ÚNICOS de la simulación.');
        }
        if ($aInsertar === []) {
            $this->info('SIN NOVEDADES: todas las identidades ya están publicadas.');
            return;
        }
        DB::transaction(static function () use ($aInsertar): void {
            $ahora = now();
            foreach (array_chunk($aInsertar, 100) as $grupo) {
                foreach ($grupo as &$r) { $r['created_at'] = $ahora; $r['updated_at'] = $ahora; }
                unset($r);
                DB::table('impuestos_cobol_evidencias_periodo')->insert($grupo);
            }
        });
        $this->info('GUARDADA PROYECCIÓN DOCUMENTAL. Sin boletas operativas ni cargos.');
    }
}
