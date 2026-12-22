<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;

final class ImpuestosGarantizadosPdfService
{
    /** @var array<string, array<string, array<int, array{sucursal: string, numero: int}>>> */
    private array $indiceDailocCache = [];

    /** @var array<string, array<int, array<int, string>>> */
    private array $pdfsDailocCache = [];

    /** @return array<string, mixed> */
    public function analizar(string $periodo): array
    {
        return $this->ejecutar($periodo, 'analizar');
    }

    /**
     * @return list<string>
     */
    public function cuentasPeriodo(string $periodo): array
    {
        $this->validarPeriodo($periodo);

        return array_map('strval', array_keys($this->indiceDailocPorCuenta($periodo)));
    }

    public function rutaPdfParaLiquidacion(
        string $periodo,
        ?string $rutaLiquidacion,
        ?string $cuenta = null,
    ): ?string {
        if (preg_match('/^(19|20)\\d{2}(0[1-9]|1[0-2])$/', $periodo) !== 1) {
            return null;
        }

        $cuentaDigitos = preg_replace('/\\D+/', '', trim((string) $cuenta)) ?? '';
        if ($cuentaDigitos === '') {
            return null;
        }

        $indice = $this->indiceDailocPorCuenta($periodo);
        $numeros = $indice[$cuentaDigitos] ?? [];

        // Una cuenta debe resolver a un único detalle DAILOC. Ante cualquier
        // ambigüedad no se adjunta ni se muestra un PDF posiblemente incorrecto.
        if (count($numeros) !== 1) {
            return null;
        }

        $numero = $numeros[0]['numero'];
        $pdfs = $this->pdfsDailocPorNumero($periodo, $numeros[0]['sucursal']);
        $rutas = $pdfs[$numero] ?? [];

        return count($rutas) === 1 ? $rutas[0] : null;
    }

    /** @return array<string, mixed> */
    public function generar(string $periodo): array
    {
        $analisis = $this->analizar($periodo);

        if (! ($analisis['validacion_ok'] ?? false)) {
            throw new RuntimeException(sprintf(
                'DAILOC tiene %d diferencia(s) de validación y %d error(es). No se generan los PDF de impuestos.',
                (int) ($analisis['validaciones_con_diferencia'] ?? 0),
                (int) ($analisis['errores'] ?? 0),
            ));
        }

        return $this->ejecutar($periodo, 'generar');
    }

    /** @return array<string, mixed> */
    private function ejecutar(string $periodo, string $accion): array
    {
        $this->validarPeriodo($periodo);

        $directorio = Storage::path("liquidaciones/periodos/{$periodo}/liquidaciones");
        $sucursales = ['SF'];
        if ($this->buscarDailoc($directorio, 'SF') === null) {
            throw new RuntimeException("Falta dailoc.SF.txt para el período {$periodo}.");
        }
        if ($this->buscarDailoc($directorio, 'ST') !== null) {
            $sucursales[] = 'ST';
        }

        $resultados = [];
        foreach ($sucursales as $sucursal) {
            $resultados[$sucursal] = $this->ejecutarSucursal($periodo, $accion, $directorio, $sucursal);
        }

        // Mantener todas las claves históricas y agregar el detalle por sede.
        $total = $resultados['SF'];
        foreach ([
            'detalles_detectados', 'paginas_cobol', 'pdf_esperados', 'pdf_existentes',
            'pdf_faltantes', 'pdf_generados', 'validaciones_ok',
            'validaciones_con_diferencia', 'excepciones_manuales', 'errores',
        ] as $campo) {
            $total[$campo] = array_sum(array_column($resultados, $campo));
        }
        $total['validacion_ok'] = true;
        $total['detalle_excepciones'] = [];
        foreach ($resultados as $sucursal => $resultado) {
            $total['validacion_ok'] = $total['validacion_ok'] && ($resultado['validacion_ok'] ?? false);
            foreach ($resultado['detalle_excepciones'] ?? [] as $excepcion) {
                $total['detalle_excepciones'][] = [...$excepcion, 'sucursal' => $sucursal];
            }
        }
        $total['por_sucursal'] = $resultados;
        $total['archivos'] = array_column($resultados, 'archivo');
        $total['santo_tome_disponible'] = isset($resultados['ST']);

        return $total;
    }

    private function directorioSalida(string $periodo, string $sucursal): string
    {
        $base = sprintf('%s/%s/impuestos_garantizados', substr($periodo, 0, 4), substr($periodo, 4, 2));
        return $sucursal === 'ST' ? $base.'/ST' : $base;
    }

    /** @return array<string, mixed> */
    private function ejecutarSucursal(string $periodo, string $accion, string $directorio, string $sucursal): array
    {
        $python = $this->python();
        $script = $this->script();
        $relativa = $this->directorioSalida($periodo, $sucursal);
        $salida = Storage::disk('liquidaciones')->path($relativa);
        $resultadoPath = storage_path(
            "app/private/liquidaciones/tmp/dailoc_{$accion}_{$periodo}_{$sucursal}_".uniqid('', true).'.json'
        );

        File::ensureDirectoryExists(dirname($resultadoPath));
        if ($accion === 'generar') {
            unset($this->indiceDailocCache[$periodo], $this->pdfsDailocCache[$periodo.'|'.$sucursal]);
            File::ensureDirectoryExists($salida);
        }

        $process = new Process([
            $python,
            $script,
            $accion,
            '--sucursal',
            $sucursal,
            '--directorio',
            $directorio,
            '--periodo',
            $periodo,
            '--salida',
            $salida,
            '--resultado',
            $resultadoPath,
            '--encoding',
            (string) config('gei.impuestos_garantizados.encoding', 'cp1252'),
        ], base_path());
        $process->setTimeout((int) config(
            'gei.impuestos_garantizados.timeout',
            config('gei.liquidaciones_propietarios.timeout', 1800)
        ));

        try {
            $process->run();

            $resultado = null;
            if (is_file($resultadoPath)) {
                try {
                    $resultado = json_decode(
                        (string) File::get($resultadoPath),
                        true,
                        512,
                        JSON_THROW_ON_ERROR
                    );
                } catch (JsonException $error) {
                    throw new RuntimeException(
                        'El resultado de DAILOC no es JSON válido.',
                        0,
                        $error
                    );
                }
            }

            if (! $process->isSuccessful()) {
                $mensaje = trim($process->getErrorOutput());
                if ($mensaje === '') {
                    $mensaje = trim($process->getOutput());
                }
                if ($mensaje === '' && is_array($resultado)) {
                    $mensaje = sprintf(
                        'DAILOC terminó con %d diferencia(s) y %d error(es).',
                        (int) ($resultado['validaciones_con_diferencia'] ?? 0),
                        (int) ($resultado['errores'] ?? 0),
                    );
                }
                throw new RuntimeException('DAILOC '.$sucursal.': '.($mensaje !== '' ? $mensaje : 'Falló el proceso.'));
            }

            if (! is_array($resultado)) {
                throw new RuntimeException('DAILOC no devolvió un resultado verificable.');
            }

            if (($resultado['sucursal'] ?? null) !== $sucursal) {
                throw new RuntimeException("El resultado DAILOC no corresponde a {$sucursal}.");
            }

            return [
                ...$resultado,
                'salida_relativa' => $relativa.'/pdf',
            ];
        } finally {
            File::delete($resultadoPath);
        }
    }

    /** @return array<string, array<int, array{sucursal: string, numero: int}>> */
    private function indiceDailocPorCuenta(string $periodo): array
    {
        if (array_key_exists($periodo, $this->indiceDailocCache)) {
            return $this->indiceDailocCache[$periodo];
        }

        $indice = [];
        foreach (['SF', 'ST'] as $sucursal) {
            foreach ($this->indiceSucursal($periodo, $sucursal) as $cuenta => $numeros) {
                foreach (array_unique($numeros) as $numero) {
                    $indice[$cuenta][] = ['sucursal' => $sucursal, 'numero' => (int) $numero];
                }
            }
        }
        return $this->indiceDailocCache[$periodo] = $indice;
    }

    /** @return array<string, array<int, int>> */
    private function indiceSucursal(string $periodo, string $sucursal): array
    {
        $relativa = $this->directorioSalida($periodo, $sucursal).'/detalles.jsonl';
        if (! Storage::disk('liquidaciones')->exists($relativa)) {
            return $this->indiceDesdeArchivoDailoc($periodo, $sucursal);
        }

        $indice = [];
        $lineas = preg_split(
            '/\\R/u',
            Storage::disk('liquidaciones')->get($relativa),
            -1,
            PREG_SPLIT_NO_EMPTY
        ) ?: [];

        foreach ($lineas as $linea) {
            try {
                $detalle = json_decode($linea, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }
            if (! is_array($detalle) || ($detalle['sede'] ?? 'SF') !== $sucursal) {
                continue;
            }

            $cuenta = preg_replace('/\\D+/', '', (string) ($detalle['cuenta'] ?? '')) ?? '';
            $numero = (int) ($detalle['numero'] ?? 0);
            if ($cuenta !== '' && $numero > 0) {
                $indice[$cuenta][] = $numero;
            }
        }

        // Un manifiesto existente (incluso vacío) es autoritativo:
        // no recuperar de la fuente detalles excluidos de la generación.
        return $indice;
    }

    /** @return array<string, array<int, int>> */
    private function indiceDesdeArchivoDailoc(string $periodo, string $sucursal): array
    {
        $directorio = Storage::path("liquidaciones/periodos/{$periodo}/liquidaciones");
        $origen = $this->buscarDailoc($directorio, $sucursal);
        if ($origen === null || ! is_file($origen)) {
            return [];
        }

        $contenido = (string) File::get($origen);
        $paginas = preg_split('/\\f/', str_replace("\\r", '', $contenido)) ?: [];
        $indice = [];

        foreach ($paginas as $pagina) {
            $lineas = explode("\\n", $pagina);
            foreach (array_slice($lineas, 0, 8) as $linea) {
                $izquierda = rtrim(substr($linea, 0, 114));
                if (preg_match('/\\b(\\d{9}\\/\\d{2})\\b.*?(\\*+\\d+)\\s*$/', $izquierda, $match) !== 1) {
                    continue;
                }

                $cuenta = preg_replace('/\\D+/', '', $match[1]) ?? '';
                $numero = (int) (preg_replace('/\\D+/', '', $match[2]) ?? '0');
                if ($cuenta !== '' && $numero > 0) {
                    $indice[$cuenta][] = $numero;
                }
                break;
            }
        }

        return $indice;
    }

    /** @return array<int, array<int, string>> */
    private function pdfsDailocPorNumero(string $periodo, string $sucursal): array
    {
        $clave = $periodo.'|'.$sucursal;
        if (array_key_exists($clave, $this->pdfsDailocCache)) {
            return $this->pdfsDailocCache[$clave];
        }

        $directorio = $this->directorioSalida($periodo, $sucursal).'/pdf';
        $indice = [];

        foreach (Storage::disk('liquidaciones')->files($directorio) as $ruta) {
            if (preg_match('/ I0000-(\\d{8})\\.pdf$/iu', basename($ruta), $match) !== 1) {
                continue;
            }

            $indice[(int) $match[1]][] = $ruta;
        }

        return $this->pdfsDailocCache[$clave] = $indice;
    }

    private function validarPeriodo(string $periodo): void
    {
        if (preg_match('/^(19|20)\d{2}(0[1-9]|1[0-2])$/', $periodo) !== 1) {
            throw new RuntimeException('El período debe tener formato AAAAMM.');
        }
    }

    private function python(): string
    {
        $python = (string) config(
            'gei.impuestos_garantizados.python',
            config('gei.liquidaciones_propietarios.python')
        );

        if (! is_file($python) || ! is_executable($python)) {
            throw new RuntimeException("No se encontró el runtime Python para DAILOC: {$python}");
        }

        return $python;
    }

    private function script(): string
    {
        $script = (string) config(
            'gei.impuestos_garantizados.script',
            base_path('python/impuestos_garantizados/generar.py')
        );

        if (! is_file($script)) {
            throw new RuntimeException("No se encontró el generador DAILOC: {$script}");
        }

        return $script;
    }

    private function buscarDailoc(string $directorio, string $sucursal): ?string
    {
        foreach (["dailoc.{$sucursal}.txt", 'dailoc.'.strtolower($sucursal).'.txt'] as $nombre) {
            $path = $directorio.DIRECTORY_SEPARATOR.$nombre;
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }
}
