<?php

namespace App\Services;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Prepara insumos documentales. Nunca modifica staging, boletas ni cuentas corrientes. */
final class ImpuestosGarantizadosPreparacionService
{
    public function __construct(private ImpuestosGarantizadosFotografiaService $fotografias) {}

    private static function fecha(string $valor): DateTimeImmutable
    {
        $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', $valor);
        if (!$fecha || $fecha->format('Y-m-d') !== $valor) {
            throw new RuntimeException('Fecha invalida: '.$valor);
        }
        return $fecha;
    }

    /** NOVPART de prueba: clave original de MAEPART, importe en centavos y fechas reales. */
    public static function novedadBoleta(string $clave, object $boleta): string
    {
        if (strlen($clave) !== 21 || !preg_match('/^[0-9]{1,2}$/D', (string) $boleta->cuota)) {
            throw new RuntimeException('Clave o cuota invalida');
        }
        if (!preg_match('/^([0-9]{1,9})\.([0-9]{2})$/D', (string) $boleta->importe, $m)
            || (int) ($m[1].$m[2]) <= 0) {
            throw new RuntimeException('Importe positivo con dos decimales requerido');
        }
        $desde = self::fecha((string) $boleta->periodo_desde);
        $hasta = self::fecha((string) $boleta->periodo_hasta);
        $vto = self::fecha((string) $boleta->vencimiento);
        if ($desde > $hasta) {
            throw new RuntimeException('Periodo de boleta invertido');
        }
        return $clave.str_pad((string) $boleta->cuota, 2, '0', STR_PAD_LEFT)
            .str_pad($m[1], 9, '0', STR_PAD_LEFT).$m[2]
            .$vto->format('dmY').$desde->format('dmY').$hasta->format('dmY').'  ';
    }

    private function registros(string $tabla, int $id, int $largo, int $clave): array
    {
        $filas = [];
        foreach (DB::table($tabla)->where('fotografia_id', $id)->orderBy('registro_hex')->cursor() as $fila) {
            $hex = trim((string) $fila->registro_hex);
            if (strlen($hex) !== $largo * 2 || !ctype_xdigit($hex)) {
                throw new RuntimeException('Registro invalido en '.$tabla.': '.$fila->id);
            }
            $raw = hex2bin($hex);
            $k = substr($raw, 0, $clave);
            if (isset($filas[$k]) || str_contains($raw, "\n") || str_contains($raw, "\r")) {
                throw new RuntimeException('Registro duplicado o invalido en '.$tabla);
            }
            $filas[$k] = $raw;
        }
        return $filas;
    }

    public function preparar(int $fotoId, string $fecha, string $periodoMaestros, int $parametrosId,
        array $boletas = [], bool $aplicar = false, bool $parametrosCompartidos = false): array
    {
        if ($aplicar && !config('fiscal.impuestos_garantizados_autonomos', false)) {
            throw new RuntimeException('Motor documental autonomo deshabilitado');
        }
        self::fecha($fecha);
        if (!preg_match('/^[0-9]{4}(0[1-9]|1[0-2])$/D', $periodoMaestros)) {
            throw new RuntimeException('Periodo de maestros invalido');
        }
        $foto = DB::table('impuestos_cobol_fotografias')->where('id', $fotoId)->first();
        if (!$foto || !preg_match('/^(SF|ST)_(DIARIO|HISTORICO)_/', $foto->codigo, $m)) {
            throw new RuntimeException('Fotografia fiscal sin sucursal identificable');
        }
        $sede = $m[1];
        $sedeFiscal = $sede === 'SF' ? '1' : '2';
        $prefijo = $sede === 'SF' ? '1202' : '2202';
        $param = DB::table('impuestos_garantizados_fotografias')->where('id', $parametrosId)->first();
        if (!$param) throw new RuntimeException('Fotografia de parametros inexistente');
        $manifest = $this->fotografias->verificar($param)['manifest'];
        if (($manifest['sucursal'] ?? null) !== $sede && !$parametrosCompartidos) {
            throw new RuntimeException('Parametros de otra sucursal: requiere confirmacion explicita para simulacion');
        }
        $mae = $this->registros('impuestos_cobol_partidas', $fotoId, 86, 21);
        $nov = $this->registros('impuestos_cobol_novedades', $fotoId, 60, 21);
        $imp = $this->registros('impuestos_cobol_distribuciones', $fotoId, 56, 32);
        if (count($mae) !== (int) $foto->cantidad_partidas || count($nov) !== (int) $foto->cantidad_novedades
            || count($imp) !== (int) $foto->cantidad_distribuciones) {
            throw new RuntimeException('Cantidad de registros distinta de la fotografia');
        }
        $boletas = array_values(array_unique(array_map('intval', $boletas)));
        sort($boletas);
        $evidencia = [];
        if ($boletas) {
            // Una seleccion manual reemplaza NOVPART de prueba; nunca se mezclan ni alteran originales.
            $nov = [];
            foreach ($boletas as $id) {
                $b = DB::table('servicios_boletas as b')->join('inmuebles_servicios as s', 's.id', '=', 'b.inmueble_servicio_id')
                    ->where('b.id', $id)->select('b.*', 's.tipo_cobol', 's.partida_cobol', 's.sucursal_cobol')->first();
                if (!$b || (string) $b->sucursal_cobol !== $sedeFiscal || $b->origen !== 'MANUAL') {
                    throw new RuntimeException('Boleta no disponible para la sucursal: '.$id);
                }
                if (DB::table('servicios_boletas_distribuciones')->where('boleta_id', $id)->exists()) {
                    throw new RuntimeException('Boleta '.$id.' ya distribuida manualmente: no se sustituira por IMPACAR');
                }
                $claves = array_keys(array_filter($mae, static fn ($raw) =>
                    trim(substr($raw, 0, 2)) === trim((string) $b->tipo_cobol)
                    && trim(substr($raw, 2, 18)) === trim((string) $b->partida_cobol)
                    && substr($raw, 20, 1) === $sedeFiscal));
                if (count($claves) !== 1) throw new RuntimeException('Partida no identificada de forma unica: boleta '.$id);
                $clave = $claves[0];
                if ($mae[$clave][67] === '*' || !str_starts_with(substr($mae[$clave], 21, 11), $prefijo)) {
                    throw new RuntimeException('Partida dada de baja o propietario fuera de sucursal: boleta '.$id);
                }
                if (isset($nov[$clave])) throw new RuntimeException('El motor admite una cuota por partida por ejecucion');
                $nov[$clave] = self::novedadBoleta($clave, $b);
                $evidencia[] = ['boleta_id'=>$id, 'servicio_id'=>$b->inmueble_servicio_id, 'sha256_registro'=>hash('sha256', $nov[$clave])];
            }
        }
        $activas = 0; $bajas = 0; $sinImporte = 0; $total = 0; $sinMaestro = 0; $fuera = 0;
        foreach ($nov as $k => $raw) {
            if (!isset($mae[$k])) { $sinMaestro++; continue; }
            if ($mae[$k][67] === '*') { $bajas++; continue; }
            if (!str_starts_with(substr($mae[$k], 21, 11), $prefijo)) { $fuera++; continue; }
            $importe = substr($raw, 23, 11);
            if (!ctype_digit($importe)) throw new RuntimeException('Importe original no numerico');
            if ((int) $importe === 0) { $sinImporte++; continue; }
            $activas++; $total += (int) $importe;
        }
        $resumen = ['sucursal'=>$sede, 'fotografia_cobol'=>$fotoId, 'fecha'=>$fecha,
            'periodo_maestros'=>$periodoMaestros, 'fotografia_parametros'=>$parametrosId,
            'origen_parametros'=>$manifest['sucursal'], 'partidas'=>count($mae),
            'partidas_activas'=>count(array_filter($mae, static fn ($r) => $r[67] !== '*' && str_starts_with(substr($r, 21, 11), $prefijo))),
            'novedades'=>count($nov), 'activas_con_importe'=>$activas, 'bajas'=>$bajas,
            'sin_importe'=>$sinImporte, 'sin_maestro'=>$sinMaestro, 'fuera_sucursal'=>$fuera,
            'total_nominal'=>sprintf('%d.%02d', intdiv($total,100), $total%100), 'boletas_seleccionadas'=>$boletas];
        if (!$aplicar) return $resumen;
        if (!$activas) throw new RuntimeException('No hay novedades activas con importe positivo');
        if ($sinMaestro || $fuera) throw new RuntimeException('Novedades incompatibles con maestro o sucursal');
        $dir = sys_get_temp_dir().'/gei-ig-'.bin2hex(random_bytes(12));
        if (!mkdir($dir,0700)) throw new RuntimeException('No se pudo crear directorio temporal');
        try {
            foreach (['MAEPART.TXT'=>$mae,'NOVPART.TXT'=>$nov,'IMPACAR.TXT'=>$imp] as $nombre=>$filas) {
                ksort($filas, SORT_STRING);
                $contenido = $filas ? implode("\n",$filas)."\n" : '';
                if (file_put_contents($dir.'/'.$nombre,$contenido) !== strlen($contenido)) throw new RuntimeException('Error de exportacion '.$nombre);
            }
            foreach (['INQUILINO.TXT','PROPIETAR.TXT'] as $nombre) {
                $origen = storage_path('app/private/liquidaciones/periodos/'.$periodoMaestros.'/cobol/'.$nombre);
                if (!is_file($origen) || !is_readable($origen) || !copy($origen,$dir.'/'.$nombre)) throw new RuntimeException('Maestro no disponible: '.$nombre);
            }
            foreach (['INQREDONDE','INQIVA','TABLACOD'] as $nombre) {
                $origen = storage_path('app/private/'.$param->ruta_privada.'/'.$nombre);
                if (!copy($origen,$dir.'/'.$nombre) || hash_file('sha256',$dir.'/'.$nombre) !== $manifest['archivos'][$nombre]['sha256']) throw new RuntimeException('Parametro alterado: '.$nombre);
            }
            $nueva = $this->fotografias->registrar($sede,$fecha,$dir,$boletas ? 'SINTETICA' : 'RECONSTRUIDA', [
                'tipo'=>'SIMULACION_DOCUMENTAL_POSTGRESQL', 'advertencia'=>'No certificada ni publicable; sin efectos contables',
                'fotografia_cobol_id'=>$fotoId, 'periodo_maestros'=>$periodoMaestros, 'fotografia_parametros_id'=>$parametrosId,
                'hash_manifest_parametros'=>$param->hash_manifest, 'sucursal_parametros'=>$manifest['sucursal'], 'boletas'=>$evidencia,
                'distribucion'=>'IMPACAR de la fotografia seleccionada',
            ]);
            return $resumen + ['fotografia_autonoma'=>$nueva->id];
        } finally {
            foreach (glob($dir.'/*') ?: [] as $archivo) unlink($archivo);
            rmdir($dir);
        }
    }
}
