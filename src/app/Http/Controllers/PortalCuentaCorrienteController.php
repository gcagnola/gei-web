<?php

namespace App\Http\Controllers;

use App\Services\Portal\PortalCuentaCorrienteService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

final class PortalCuentaCorrienteController extends Controller
{
    public function index(Request $request, PortalCuentaCorrienteService $servicio): View
    {
        $datos = $request->validate([
            'seleccion' => ['nullable', 'string', 'max:30'],
            'periodo' => ['nullable', 'regex:/^(19|20)[0-9]{2}(0[1-9]|1[0-2])$/'],
            'page' => ['nullable', 'integer', 'min:1'],
            'pagina_historial' => ['nullable', 'integer', 'min:1'],
            'mes' => ['nullable', 'regex:/^(19|20)[0-9]{2}(0[1-9]|1[0-2])$/'],
            'fecha_desde_historial' => ['nullable', 'date_format:Y-m-d', 'regex:/^(19|20)[0-9]{2}-[0-9]{2}-[0-9]{2}$/'],
        ]);

        $portalUsuario = Auth::guard('portal')->user();
        $portalUsuario->loadMissing('cliente.cuentas');

        // La selección parte exclusivamente de las cuentas asociadas al cliente
        // autenticado. Nunca se consulta una cuenta indicada por URL sin validarla.
        $cuentas = \App\Services\Portal\PortalCuentasCorrientesAutorizadas::desdeCliente(
            $portalUsuario->cliente
        );

        $seleccionada = null;
        $seleccionSolicitud = trim((string) ($datos['seleccion'] ?? ''));
        if ($seleccionSolicitud !== '') {
            abort_unless(preg_match('/^(INQUILINO|PROPIETARIO)\|[0-9]{11}$/D', $seleccionSolicitud) === 1, 404);
            [$rol, $cuenta] = explode('|', $seleccionSolicitud, 2);
            $seleccionada = $cuentas->first(static fn (array $fila): bool =>
                $fila['cuenta'] === $cuenta && $fila['rol'] === $rol);
            abort_unless($seleccionada !== null, 404);
        } else {
            $seleccionada = $cuentas->first();
        }

        // El propietario consulta el mismo libro y resumen que Administracion.
        // No pasa por LCCINQ, ni por las simulaciones de intereses de inquilinos.
        if ($seleccionada !== null && $seleccionada['rol'] === 'PROPIETARIO') {
            return $this->mostrarPropietario($request, $datos, $portalUsuario, $cuentas, $seleccionada);
        }

        $periodo = (string) ($datos['periodo'] ?? '');
        $paginador = null;
        $saldosCoccte = null;
        $snapshot = null;
        $diagnostico = null;
        $fechaCalculo = \Carbon\CarbonImmutable::now('America/Argentina/Cordoba')->toDateString();
        $pruebaWeb = false; // Portal siempre consulta gei_db (sin overlays de prueba).
        $cuadrosCuentaCobol = [];

        if ($seleccionada !== null) {
            // WEB_CTACTE_DIAGNOSTICO_20261026
            // Solo en desarrollo, y siempre para cuentas asociadas al portal autenticado.
            $sf = in_array(substr($seleccionada['cuenta'], 0, 4), ['1103', '1202'], true);
            $snapshot = $pruebaWeb && $sf
                ? $servicio->consultarEnPrueba($seleccionada['cuenta'], $seleccionada['rol'])
                : $servicio->consultar($seleccionada['cuenta'], $seleccionada['rol']);

            // Período inicial: mes del último cierre COBOL disponible.
            // Un período enviado explícitamente, incluso vacío, se respeta.
            if (! $request->exists('periodo')) {
                $cierreCobol = (string) ($snapshot['cierre'] ?? '');

                if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $cierreCobol) === 1) {
                    $periodo = substr($cierreCobol, 0, 4)
                        .substr($cierreCobol, 5, 2);
                }
            }

            if ($seleccionada['rol'] === 'INQUILINO') {
                // Misma lectura y transformacion que la ficha de Administracion.
                // La seleccion de cuenta ya fue autorizada por cliente portal.
                $cuadrosCuentaCobol[] = app(\App\Services\CuentaCorrienteLccinqCompartidaService::class)
                    ->preparar(
                        $snapshot, $seleccionada['cuenta'], 'INQUILINO', $fechaCalculo,
                        // SOLO GeI-Desarrollo: previsualizar GIMB38 sin autorizar deuda exigible.
                        app()->environment('local', 'development', 'desarrollo', 'testing')
                    );
            }

            if ($pruebaWeb && $sf && $seleccionada['rol'] === 'INQUILINO'
                && $snapshot['fuente'] === 'CIERRE_PRUEBA') {
                $diagnostico = $this->simularDeuda($servicio, $snapshot, $seleccionada['cuenta'], $fechaCalculo);
            }
            // Diagnóstico contable GIMB68/COCCTE: exclusivamente desarrollo.
            if ($pruebaWeb
                && $seleccionada['rol'] === 'INQUILINO'
                && ($snapshot['fuente'] ?? '') === 'CIERRE_PRUEBA') {
                $saldosCoccte = \App\Support\Cobol\Gimb68Saldos::calcular(
                    $snapshot['movimientos'],
                    $periodo
                );
                $movimientos = collect($saldosCoccte['movimientos']);
            } else {
                $movimientos = collect($snapshot['movimientos'])
                    ->when($periodo !== '', static fn ($items) => $items->filter(
                        static fn (array $mov): bool => (string) ($mov['periodo'] ?? '') === $periodo
                    ))
                    ->sortByDesc(static fn (array $mov): string => implode('|', [
                        (string) ($mov['fecha_origen'] ?? ''),
                        (string) ($mov['codigo'] ?? ''),
                        (string) ($mov['numero'] ?? ''),
                    ]))->values();
            }

            $pagina = max(1, (int) ($datos['page'] ?? 1));
            $porPagina = 100;
            $paginador = new LengthAwarePaginator(
                $movimientos->slice(($pagina - 1) * $porPagina, $porPagina)->values(),
                $movimientos->count(),
                $porPagina,
                $pagina,
                ['path' => $request->url(), 'query' => $request->only('seleccion', 'periodo')]
            );
        }

        // GEI_PORTAL_SALDO_APERTURA_20261110: libro contable historico.
        // NO se agrega al saldo LCCINQ de pendientes del cierre COBOL.
        // La cuenta ya fue autorizada contra el usuario portal autenticado.
        $saldoContable = null;
        if ($seleccionada !== null && $periodo !== '') {
            $claveAutorizada = collect([(object) [
                'rol' => $seleccionada['rol'],
                'cuenta' => $seleccionada['cuenta'],
            ]]);
            $saldoContable = app(\App\Services\CuentaCorrienteSaldosClienteService::class)
                ->consultar($claveAutorizada, $periodo, $fechaCalculo)
                ->first();
        }

        // GEI_PORTAL_CTACTE_LIBRO_20261110
        // Los movimientos del cuerpo de esta cuenta corriente proceden del mismo
        // libro historico y del mismo periodo que saldo_anterior y saldo_al_corte.
        // NO se suman a los pendientes del ultimo cierre COBOL.
        $movimientosLibro = collect();
        $libroConciliado = true;
        if ($seleccionada !== null && $seleccionada['rol'] === 'INQUILINO'
            && $periodo !== '' && $saldoContable !== null) {
            $desdeLibro = substr($periodo, 0, 4).'-'.substr($periodo, 4, 2).'-01';
            $hastaLibro = min(\Carbon\CarbonImmutable::parse($desdeLibro)
                ->addMonthNoOverflow()->toDateString(),
                \Carbon\CarbonImmutable::parse($fechaCalculo)->addDay()->toDateString());
            $movimientosLibro = \Illuminate\Support\Facades\DB::table('cuentas_corrientes as cc')
                ->join('cuentas_corrientes_movimientos as m', 'm.cuenta_corriente_id', '=', 'cc.id')
                ->where('cc.dominio', $seleccionada['rol'])
                ->where('cc.cuenta', $seleccionada['cuenta'])
                ->where('m.fecha', '>=', $desdeLibro)
                ->where('m.fecha', '<', $hastaLibro)
                ->whereRaw('COALESCE(m.afecta_saldo, TRUE) = TRUE')
                ->orderBy('m.fecha')->orderBy('m.codigo')->orderBy('m.numero')->orderBy('m.id')
                ->get(['m.fecha', 'm.codigo', 'm.numero', 'm.descripcion', 'm.debe', 'm.haber'])
                ->map(static function (object $m): object {
                    $m->debe_centavos = \App\Services\CuentaCorrienteLccinqCompartidaService::centavos($m->debe ?? '0.00');
                    $m->haber_centavos = \App\Services\CuentaCorrienteLccinqCompartidaService::centavos($m->haber ?? '0.00');
                    return $m;
                });
            $libroConciliado = $movimientosLibro->sum('debe_centavos')
                    === \App\Services\CuentaCorrienteLccinqCompartidaService::centavos($saldoContable->debe_mes)
                && $movimientosLibro->sum('haber_centavos')
                    === \App\Services\CuentaCorrienteLccinqCompartidaService::centavos($saldoContable->haber_mes);
        }

        // GEI_CTACTE_HISTORIAL_COMPARTIDO_ADMIN_PORTAL
        // Reutilizar el historial de Administracion exclusivamente
        // para la cuenta previamente autorizada del portal.
        $historialCobolDesde = null;
        $saldosInicialesHistorial = collect();

        $mesHistorial = (string) (
            $datos['mes'] ?? str_replace('-', '', substr($fechaCalculo, 0, 7))
        );

        $mesActualHistorial = str_replace('-', '', substr($fechaCalculo, 0, 7));

        if ($mesHistorial > $mesActualHistorial) {
            $mesHistorial = $mesActualHistorial;
        }

        $fechaDesdeHistorial = (string) (
            $datos['fecha_desde_historial']
            ?? substr($mesHistorial, 0, 4).'-'.substr($mesHistorial, 4, 2).'-01'
        );

        abort_unless($fechaDesdeHistorial <= $fechaCalculo, 422);

        $mesHistorial = str_replace('-', '', substr($fechaDesdeHistorial, 0, 7));

        if ($seleccionada !== null && $seleccionada['rol'] === 'INQUILINO') {
            $cuentasHistorial = collect([(object) [
                'rol' => $seleccionada['rol'],
                'cuenta' => $seleccionada['cuenta'],
            ]]);

            $servicioHistorial = app(
                \App\Services\CuentaCorrienteHistorialDesdeService::class
            );

            $historialCobolDesde = $servicioHistorial
                ->consultar($cuentasHistorial, $fechaDesdeHistorial);

            $historialCobolDesde
                ->withPath($request->url())
                ->appends([
                    'seleccion' => $seleccionada['rol'].'|'.$seleccionada['cuenta'],
                    'fecha_desde_historial' => $fechaDesdeHistorial,
                ]);

            $saldosInicialesHistorial = $servicioHistorial
                ->saldosIniciales($cuentasHistorial, $fechaDesdeHistorial);
        }

        return view($seleccionada !== null && $seleccionada['rol'] === 'INQUILINO'
            ? 'portal.cuenta-corriente-lccinq' : 'portal.cuenta-corriente', [
            'portalUsuario' => $portalUsuario,
            'cuentas' => $cuentas,
            'seleccionada' => $seleccionada,
            'periodo' => $periodo,
            'snapshot' => $snapshot,
            'movimientos' => $paginador,
            'saldosCoccte' => $saldosCoccte,
            'diagnostico' => $diagnostico,
            'fechaCalculo' => $fechaCalculo,
            'pruebaWeb' => $pruebaWeb,
            'cuadrosCuentaCobol' => $cuadrosCuentaCobol,
            'saldoContable' => $saldoContable,
            'movimientosLibro' => $movimientosLibro,
            'libroConciliado' => $libroConciliado,
            'mes' => $mesHistorial,
            'fechaDesdeHistorial' => $fechaDesdeHistorial,
            'historialCobolDesde' => $historialCobolDesde,
            'saldosInicialesHistorial' => $saldosInicialesHistorial,
            'formatearCuentaCobol' => static fn (string $cuenta): string =>
                substr($cuenta, 0, 4).'/'.substr($cuenta, 4, 5).'/'.substr($cuenta, 9, 2),
        ]);
    }

    private function mostrarPropietario(
        Request $request,
        array $datos,
        \App\Models\PortalUsuario $portalUsuario,
        \Illuminate\Support\Collection $cuentas,
        array $seleccionada
    ): View {
        $hoy = \Carbon\CarbonImmutable::now('America/Argentina/Cordoba')->toDateString();
        $mesActual = str_replace('-', '', substr($hoy, 0, 7));
        $mes = (string) ($datos['mes'] ?? $datos['periodo'] ?? $mesActual);
        if ($mes === '' || $mes > $mesActual) {
            $mes = $mesActual;
        }
        $fechaDesdeHistorial = (string) ($datos['fecha_desde_historial']
            ?? substr($mes, 0, 4).'-'.substr($mes, 4, 2).'-01');
        abort_unless($fechaDesdeHistorial <= $hoy, 422);
        $mes = str_replace('-', '', substr($fechaDesdeHistorial, 0, 7));

        // La cuenta y el rol ya fueron validados contra el usuario autenticado.
        $autorizadas = collect([(object) $seleccionada]);
        $resumenSaldosCuentas = app(\App\Services\CuentaCorrienteSaldosClienteService::class)
            ->consultar($autorizadas, $mes);
        $historial = app(\App\Services\CuentaCorrienteHistorialDesdeService::class);
        $historialCobolDesde = $historial->consultar($autorizadas, $fechaDesdeHistorial);
        $historialCobolDesde->withPath($request->url())->appends([
            'seleccion' => $seleccionada['rol'].'|'.$seleccionada['cuenta'],
            'fecha_desde_historial' => $fechaDesdeHistorial,
        ]);
        $saldosInicialesHistorial = $historial->saldosIniciales($autorizadas, $fechaDesdeHistorial);

        $fechaCorteAutogestion = \Illuminate\Support\Facades\DB::table('cobol_publicaciones')
            ->where('estado', 'PUBLICADO')
            ->max('fecha_cierre');

        return view('portal.cuenta-corriente-propietario', compact(
            'fechaCorteAutogestion',
            'portalUsuario', 'cuentas', 'seleccionada', 'mes', 'fechaDesdeHistorial',
            'resumenSaldosCuentas', 'historialCobolDesde', 'saldosInicialesHistorial'
        ) + [
            'formatearCuentaCobol' => static fn (string $cuenta): string =>
                substr($cuenta, 0, 4).'/'.substr($cuenta, 4, 5).'/'.substr($cuenta, 9, 2),
        ]);
    }

    /**
     * Simulación de deuda y mora SOLO para desarrollo. No es una liquidación exigible.
     * Reconstruye movimientos y TIPOIVA desde el mismo cierre PRUEBA.
     */
    private function simularDeuda(
        PortalCuentaCorrienteService $servicio,
        array $snapshot,
        string $cuenta,
        string $fecha
    ): array {
        if ($fecha < (string) $snapshot['cierre']) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'fecha_calculo' => 'La simulación no puede preceder al cierre COBOL.',
            ]);
        }

        $iva = $servicio->tipoIvaInquilinoEnPrueba($cuenta);
        if ((string) $iva['cierre'] !== (string) $snapshot['cierre']) {
            throw new \RuntimeException('Cierres de movimientos y TIPOIVA no coinciden.');
        }

        $calc = \App\Support\Cobol\Gimb38InteresDiagnostico::desdeDirectorio(
            storage_path('app/private/cobol/parametros_autogestion')
        );
        $centavos = static function ($valor): int {
            $v = (string) $valor;
            if (! preg_match('/^([0-9]+)\.([0-9]{2})$/D', $v, $m)) {
                throw new \RuntimeException('Importe COBOL inválido.');
            }
            return ((int) $m[1]) * 100 + (int) $m[2];
        };

        $capital = $interes = $impuesto = $sobre = $creditos = 0;
        $filas = [];
        foreach ($snapshot['movimientos'] as $m) {
            $tipo = $m['tipo_movimiento'] ?? '';

            if (! in_array($tipo, ['DEBITO', 'CREDITO'], true)) {
                continue;
            }
            $pendiente = $centavos($m['importe']) - $centavos($m['importe_abonado'] ?? '0.00');
            if ($pendiente < 0) {
                throw new \RuntimeException('Cargo con importe abonado superior al original.');
            }
            if ($pendiente === 0) {
                continue;
            }

            // GIMB38: los creditos con remanente
            // participan del saldo sin generar intereses.
            if ($tipo === 'CREDITO') {
                $creditos += $pendiente;

                $filas[] = [
                    'fecha' => $m['fecha'],
                    'codigo' => $m['codigo'],
                    'numero' => $m['numero'],
                    'concepto' => 'CREDITO: '.$m['descripcion'],
                    'vence' => '-',
                    'dias' => 0,
                    'capital' => -$pendiente,
                    'interes' => 0,
                    'iva' => 0,
                    'sobretasa' => 0,
                ];

                continue;
            }

            if (empty($m['fecha_vencimiento'])) {
                throw new \RuntimeException('Cargo pendiente sin vencimiento.');
            }
            $r = $calc->calcular(
                $pendiente,
                (string) $m['fecha_vencimiento'],
                $fecha,
                (int) $iva['tipo_iva']
            );
            $capital += $pendiente;
            $interes += $r['interes'];
            $impuesto += $r['iva'];
            $sobre += $r['sobretasa'];
            $filas[] = [
                'fecha' => $m['fecha'],
                'codigo' => $m['codigo'],
                'numero' => $m['numero'],
                'concepto' => $m['descripcion'],
                'vence' => $m['fecha_vencimiento'],
                'dias' => $r['dias'],
                'capital' => $pendiente,
                'interes' => $r['interes'],
                'iva' => $r['iva'],
                'sobretasa' => $r['sobretasa'],
            ];
        }
        return [
            'cuenta' => $cuenta,
            'fecha' => $fecha,
            'cierre' => $snapshot['cierre'],
            'tipo_iva' => $iva['tipo_iva'],
            'capital' => $capital,
            'creditos' => $creditos,
            'interes' => $interes,
            'iva' => $impuesto,
            'sobretasa' => $sobre,
            'total' => $capital + $interes + $impuesto + $sobre - $creditos,
            'filas' => $filas,
        ];
    }

}
