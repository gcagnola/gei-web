<?php

namespace App\Http\Controllers;

use App\Models\Usuario;
use App\Services\InmuebleMaestroConsultaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/** GEI_IMPUESTOS_INMUEBLE_V1_20261124: boletas manuales independientes de COBOL. */
final class InmuebleImpuestosController extends Controller
{
    public function __construct(private readonly InmuebleMaestroConsultaService $consulta)
    {
    }

    /** Reutiliza la autorización efectiva de la ficha de inmuebles (incluida sede). */
    private function autorizado(Request $request, int $inmueble): array
    {
        $usuario = $request->user();
        abort_unless($usuario instanceof Usuario && $usuario->activo
            && $usuario->perfil?->puedeVerModulo('ARCHIVO_INMUEBLES'), 403);
        $permitidas = array_values(array_intersect(['SF', 'ST'],
            array_map('strtoupper', $usuario->codigosSucursales())));
        abort_if($permitidas === [], 403);
        $admin = Gate::allows('administrar-unificaciones')
            && in_array('SF', $permitidas, true)
            && in_array('ST', $permitidas, true);

        $sede = strtoupper(trim((string) $request->input('sede', 'TODAS')));
        if (count($permitidas) === 1) {
            $sede = $permitidas[0];
        } elseif ($sede === 'SIN_SEDE' && ! $admin) {
            abort(403);
        } elseif (! in_array($sede, [...$permitidas, 'TODAS', 'SIN_SEDE'], true)) {
            $sede = 'TODAS';
        }
        $visibles = in_array($sede, ['TODAS', 'SIN_SEDE'], true)
            ? $permitidas : [$sede];
        $resultado = $this->consulta->consultar($visibles,
            $this->consulta->prefijosDeSedes($visibles), $sede,
            'TODOS', '', $inmueble, $admin);
        $detalle = $resultado['detalle'] ?? null;
        abort_if($detalle === null, 404);
        return [$detalle, $sede, $usuario];
    }

    private function puedeEditar(): void
    {
        // Primera versión: carga solo para administrador; ampliar con permiso propio.
        abort_unless(Gate::allows('administrar-unificaciones'), 403);
    }

    public function index(Request $request, int $inmueble): View
    {
        [$detalle, $sede, $usuario] = $this->autorizado($request, $inmueble);
        $sedesFiscales = collect($usuario->codigosSucursales())->map(fn($c)=>strtoupper($c))
            ->filter(fn($c)=>in_array($c,['SF','ST'],true) && (!in_array($sede,['SF','ST'],true) || $c === $sede))
            ->map(fn($c)=>$c === 'SF' ? '1' : '2')->values();
        $puedeVerAntecedentes = Gate::allows('administrar-unificaciones')
            && $usuario->perfil?->puedeVerModulo('ARCHIVO_CLIENTES')
            && count(array_intersect(['SF','ST'],array_map('strtoupper',$usuario->codigosSucursales()))) === 2;
        $prestadores = DB::table('prestadores_servicios')
            ->where('activo', true)->orderBy('nombre')->get();
        $servicios = DB::table('inmuebles_servicios as s')
            ->leftJoin('prestadores_servicios as p', 'p.id', '=', 's.prestador_id')
            ->leftJoin('catalogo_impuestos as cat','cat.codigo_cobol','=','s.tipo_cobol')
            ->where('s.inmueble_id', $inmueble)
            ->where(fn($q)=>$q->whereIn('s.sucursal_cobol',$sedesFiscales)->orWhereNull('s.tipo_cobol'))
            ->select('s.*', 'p.codigo as prestador_codigo')
            ->selectRaw("COALESCE(cat.nombre,p.nombre,s.tipo_cobol) as prestador_nombre")
            ->orderBy('prestador_nombre')->orderBy('s.identificador_externo')->get();
        $boletas = DB::table('servicios_boletas as b')
            ->join('inmuebles_servicios as s', 's.id', '=', 'b.inmueble_servicio_id')
            ->leftJoin('prestadores_servicios as p', 'p.id', '=', 's.prestador_id')
            ->leftJoin('catalogo_impuestos as cat','cat.codigo_cobol','=','s.tipo_cobol')
            ->whereIn('s.id', $servicios->pluck('id'))
            ->select('b.*', 's.identificador_externo')->selectRaw("COALESCE(cat.nombre,p.nombre,s.tipo_cobol) as prestador_nombre")
            ->orderByDesc('b.periodo')->orderByDesc('b.id')->get();
        // Consulta fiscal documental y física, sin ampliar acceso a boletas operativas.
        $datosCobol = app(\App\Services\ImpuestosCobolFichaConsultaService::class)
            ->paraInmueble($inmueble, $sedesFiscales->all());
        foreach ($datosCobol as $k => $filas) {
            $datosCobol[$k] = $filas->filter(fn($r)=>$sedesFiscales->contains((string)$r->sucursal_cobol))->values();
        }
        $historialFiscal = collect();
        if ($puedeVerAntecedentes) {
            $cuentas = $datosCobol['fotografias']->map(fn($r)=>(object)['rol'=>'PROPIETARIO','cuenta'=>$r->cuenta_propietario_cobol])
                ->concat($datosCobol['distribuciones']->map(fn($r)=>(object)['rol'=>'INQUILINO','cuenta'=>$r->cuenta_inquilino_cobol]))
                ->filter(fn($c)=>preg_match('/^[0-9]{11}$/D',$c->cuenta) && $sedesFiscales->contains(substr($c->cuenta,0,1)))
                ->unique(fn($c)=>$c->rol.'|'.$c->cuenta);
            $historialFiscal = app(\App\Services\HistorialFiscalCuentaService::class)->paraCuentas($cuentas);
        }
        $agendaFiscal = app(\App\Services\AgendaFiscalService::class);
        $hoyFiscal = now()->toDateString();
        $agenda = $agendaFiscal->ordenar($agendaFiscal->consulta($servicios->pluck('id')),$hoyFiscal)->get();
        return view('inmuebles-maestro.impuestos', [
            'detalle' => $detalle, 'sede' => $sede,
            'prestadores' => $prestadores, 'servicios' => $servicios,
            'boletas' => $boletas,
            'datosCobol' => $datosCobol, 'puedeVerAntecedentes'=>$puedeVerAntecedentes, 'historialFiscal'=>$historialFiscal,
            'agenda' => $agenda, 'hoyFiscal' => $hoyFiscal,
            'puedeEditar' => Gate::allows('administrar-unificaciones'),
        ]);
    }

    public function guardarServicio(Request $request, int $inmueble): RedirectResponse
    {
        abort_unless(config('fiscal.operaciones_autonomas', false), 403, 'Operaciones fiscales autónomas deshabilitadas.');
        [, $sede, $usuario] = $this->autorizado($request, $inmueble);
        $this->puedeEditar();
        $datos = $request->validate([
            'prestador_id' => ['required', 'integer', 'exists:prestadores_servicios,id'],
            'identificador_externo' => ['required', 'string', 'max:100'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ]);
        $identificador = trim($datos['identificador_externo']);
        if ($identificador === '') {
            throw ValidationException::withMessages(['identificador_externo' => 'Indicá un número de cuenta o suministro.']);
        }
        DB::transaction(function () use ($datos,$identificador,$inmueble,$usuario): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('LOCK TABLE inmuebles_servicios IN SHARE ROW EXCLUSIVE MODE');
            $existeFiscal = DB::table('inmuebles_servicios')->whereNotNull('tipo_cobol')
                ->where('prestador_id',$datos['prestador_id'])->where('identificador_externo',$identificador)->exists();
            if ($existeFiscal) {
                throw ValidationException::withMessages(['identificador_externo'=>'Ya existe un servicio fiscal con ese prestador e identificador. Consultalo desde Impuestos y servicios; no se creará un duplicado.']);
            }
            $repetido = DB::table('inmuebles_servicios')->where('inmueble_id',$inmueble)
                ->where('prestador_id',$datos['prestador_id'])->where('identificador_externo',$identificador)->exists();
            if ($repetido) {
                throw ValidationException::withMessages(['identificador_externo'=>'Esta cuenta ya está vinculada a este inmueble.']);
            }
            DB::table('inmuebles_servicios')->insert([
                'inmueble_id'=>$inmueble, 'prestador_id'=>$datos['prestador_id'], 'identificador_externo'=>$identificador,
                'observaciones'=>$datos['observaciones'] ?? null, 'origen'=>'MANUAL', 'activo'=>true,
                'creado_por_usuario_id'=>$usuario->id, 'created_at'=>now(), 'updated_at'=>now(),
            ]);
        });
        return redirect()->route('inmuebles.impuestos.index', ['inmueble'=>$inmueble,'sede'=>$sede])
            ->with('success', 'Servicio vinculado al inmueble.');
    }

    public function guardarBoleta(Request $request, int $inmueble): RedirectResponse
    {
        abort_unless(config('fiscal.operaciones_autonomas', false)
            || config('fiscal.impuestos_garantizados_autonomos', false), 403, 'Carga documental de boletas deshabilitada.');
        [, $sede, $usuario] = $this->autorizado($request, $inmueble);
        $this->puedeEditar();
        $seleccion = $request->validate(['servicio_id' => ['required', 'integer']]);
        $servicio = DB::table('inmuebles_servicios')->where('id', $seleccion['servicio_id'])
            ->where('inmueble_id', $inmueble)->first();
        abort_if($servicio === null, 404);
        $this->registrarBoleta($request, $servicio, $usuario);
        return redirect()->route('inmuebles.impuestos.index', ['inmueble'=>$inmueble,'sede'=>$sede])
            ->with('success', 'Boleta registrada. Estado del prestador: sin verificar. No se generaron movimientos.');
    }

    /** Same global authorization as InventarioFiscalController; no inference from historical accounts. */
    private function autorizadoInventario(Request $request): Usuario
    {
        $usuario = $request->user();
        abort_unless($usuario instanceof Usuario && $usuario->activo
            && $usuario->perfil?->puedeVerModulo('ARCHIVO_INMUEBLES')
            && $usuario->perfil?->puedeVerModulo('ARCHIVO_CLIENTES')
            && Gate::allows('administrar-unificaciones')
            && count(array_intersect(['SF','ST'], array_map('strtoupper',$usuario->codigosSucursales()))) === 2, 403);
        return $usuario;
    }

    public function guardarBoletaFiscal(Request $request, int $servicio): RedirectResponse
    {
        abort_unless(config('fiscal.operaciones_autonomas', false)
            || config('fiscal.impuestos_garantizados_autonomos', false), 403, 'Carga documental de boletas deshabilitada.');
        $usuario = $this->autorizadoInventario($request);
        $fila = DB::table('inmuebles_servicios')->where('id',$servicio)->first();
        abort_if($fila === null, 404);
        $this->registrarBoleta($request, $fila, $usuario);
        return redirect()->route('inmuebles.impuestos.inventario',['vista'=>'servicios','buscar'=>$fila->identificador_externo])
            ->with('success','Boleta registrada. Sin verificar pago ni generar movimientos.');
    }

    public function distribucionFiscal(Request $request, int $servicio, int $boleta): View
    {
        abort_unless(config('fiscal.operaciones_autonomas', false), 403, 'Operaciones fiscales autónomas deshabilitadas.');
        $this->autorizadoInventario($request);
        $s = DB::table('inmuebles_servicios')->where('id',$servicio)->first();
        $b = DB::table('servicios_boletas')->where('id',$boleta)->where('inmueble_servicio_id',$servicio)->first();
        abort_if(!$s || !$b,404);
        $candidatos = app(\App\Services\DistribucionFiscalService::class)->candidatos($s);
        $distribuciones = DB::table('servicios_boletas_distribuciones as d')->leftJoin('clientes_cuentas as c','c.id','=','d.cliente_cuenta_id')->where('d.boleta_id',$boleta)->select('d.*','c.cuenta')->get();
        return view('inventario-fiscal.distribucion',compact('s','b','candidatos','distribuciones'));
    }

    public function confirmarDistribucionFiscal(Request $request, int $servicio, int $boleta): RedirectResponse
    {
        abort_unless(config('fiscal.operaciones_autonomas', false), 403, 'Operaciones fiscales autónomas deshabilitadas.');
        $usuario = $this->autorizadoInventario($request);
        $datos = $request->validate(['porcentajes'=>['required','array','max:500'],'porcentajes.*'=>['nullable','regex:/^[0-9]{1,3}(\\.[0-9]{1,2})?$/','numeric','between:0,100'],'fundamento'=>['required','string','min:15','max:2000'],'confirmo'=>['accepted']]);
        app(\App\Services\DistribucionFiscalService::class)->confirmar($servicio,$boleta,$usuario->id,$datos);
        return back()->with('success','Distribución confirmada. No se generaron débitos.');
    }

    public function registrarPagoFiscal(Request $request, int $servicio, int $boleta): RedirectResponse
    {
        abort_unless(config('fiscal.operaciones_autonomas', false), 403, 'Operaciones fiscales autónomas deshabilitadas.');
        $usuario = $this->autorizadoInventario($request);
        $datos = $request->validate([
            'importe'=>['required','regex:/^[0-9]{1,13}(\\.[0-9]{1,2})?$/','numeric','gt:0'],
            'fecha_pago'=>['required','date_format:Y-m-d','before_or_equal:today'],
            'referencia'=>['required','string','max:160'],
            'observaciones'=>['nullable','string','max:2000'],
            'confirmo'=>['accepted'],
        ]);
        app(\App\Services\PagosBoletasFiscalService::class)->registrar($servicio,$boleta,$usuario->id,$datos);
        return back()->with('success','Pago al prestador registrado. No se generaron movimientos contables.');
    }

    public function verificarPendienteFiscal(Request $request, int $servicio, int $boleta): RedirectResponse
    {
        abort_unless(config('fiscal.operaciones_autonomas', false), 403, 'Operaciones fiscales autónomas deshabilitadas.');
        $usuario = $this->autorizadoInventario($request);
        $datos = $request->validate(['evidencia'=>['required','string','min:10','max:2000'],'confirmo'=>['accepted']]);
        app(\App\Services\PagosBoletasFiscalService::class)->confirmarPendiente($servicio,$boleta,$usuario->id,$datos['evidencia']);
        return back()->with('success','Pendiente ante el prestador confirmado.');
    }

    public function anularPagoFiscal(Request $request, int $servicio, int $boleta, int $pago): RedirectResponse
    {
        abort_unless(config('fiscal.operaciones_autonomas', false), 403, 'Operaciones fiscales autónomas deshabilitadas.');
        $usuario = $this->autorizadoInventario($request);
        $datos = $request->validate(['motivo'=>['required','string','min:10','max:2000'],'confirmo'=>['accepted']]);
        app(\App\Services\PagosBoletasFiscalService::class)->anular($servicio,$boleta,$pago,$usuario->id,$datos['motivo']);
        return back()->with('success','Registro de pago anulado, sin eliminar su antecedente.');
    }

    private function registrarBoleta(Request $request, object $servicio, Usuario $usuario): void
    {
        $datos = $request->validate([
            'periodo' => ['required', 'regex:/^[0-9]{4}(0[1-9]|1[0-2])$/'],
            'cuota' => ['required', 'integer', 'between:0,99'],
            'numero_boleta' => ['nullable', 'string', 'max:100'],
            'importe' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'vencimiento' => ['nullable', 'date_format:Y-m-d'],
            'periodo_desde' => ['nullable', 'date_format:Y-m-d'],
            'periodo_hasta' => ['nullable', 'date_format:Y-m-d'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'pdf' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
        ]);
        if (! empty($datos['periodo_desde']) && ! empty($datos['periodo_hasta'])
            && $datos['periodo_desde'] > $datos['periodo_hasta']) {
            throw ValidationException::withMessages(['periodo_hasta'=>'El período hasta debe ser posterior al desde.']);
        }
        $numero = trim((string) ($datos['numero_boleta'] ?? ''));
        $importe = number_format((float) $datos['importe'], 2, '.', '');
        $clave = hash('sha256', implode('|', [
            $servicio->id, $datos['periodo'], $datos['cuota'], mb_strtoupper($numero),
            $numero === '' ? ($datos['vencimiento'] ?? '') : '',
            $numero === '' ? $importe : '',
        ]));
        if (DB::table('servicios_boletas')->where('clave_idempotencia', $clave)->exists()) {
            throw ValidationException::withMessages(['numero_boleta'=>'Esta boleta ya fue cargada para este servicio.']);
        }
        $ruta = null;
        $absoluta = null;
        $sha = null;
        if ($request->hasFile('pdf')) {
            $subdir = $servicio->inmueble_id === null ? 'impuestos_servicios/'.$servicio->id : 'impuestos_inmuebles/'.$servicio->inmueble_id.'/'.$servicio->id;
            $directorio = storage_path('app/private/'.$subdir);
            File::ensureDirectoryExists($directorio, 0750, true);
            $nombre = bin2hex(random_bytes(16)).'.pdf';
            $archivo = $request->file('pdf');
            $archivo->move($directorio, $nombre);
            $absoluta = $directorio.'/'.$nombre;
            $ruta = $subdir.'/'.$nombre;
            $sha = hash_file('sha256', $absoluta);
            chmod($absoluta, 0640);
        }
        try {
            DB::table('servicios_boletas')->insert([
                'inmueble_servicio_id' => $servicio->id,
                'periodo' => $datos['periodo'], 'cuota' => $datos['cuota'],
                'numero_boleta' => $numero === '' ? null : $numero,
                'importe' => $importe, 'vencimiento' => $datos['vencimiento'] ?? null,
                'periodo_desde' => $datos['periodo_desde'] ?? null,
                'periodo_hasta' => $datos['periodo_hasta'] ?? null,
                'observaciones' => $datos['observaciones'] ?? null,
                'origen' => 'MANUAL', 'estado_prestador' => 'NO_VERIFICADO',
                'estado_gei' => 'SIN_DISTRIBUIR', 'ruta_pdf' => $ruta,
                'sha256_pdf' => $sha, 'clave_idempotencia' => $clave,
                'creado_por_usuario_id' => $usuario->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            if ($absoluta !== null && is_file($absoluta)) {
                @unlink($absoluta);
            }
            throw $e;
        }
    }

    public function verPdf(Request $request, int $inmueble, int $boleta): BinaryFileResponse
    {
        [, $sede, $usuario] = $this->autorizado($request, $inmueble);
        $sedesFiscales = collect($usuario->codigosSucursales())->map(fn($c)=>strtoupper($c))
            ->filter(fn($c)=>in_array($c,['SF','ST'],true) && (!in_array($sede,['SF','ST'],true) || $c === $sede))
            ->map(fn($c)=>$c === 'SF' ? '1' : '2')->values();
        $fila = DB::table('servicios_boletas as b')
            ->join('inmuebles_servicios as s', 's.id', '=', 'b.inmueble_servicio_id')
            ->where('s.inmueble_id', $inmueble)->where('b.id', $boleta)
            ->where(fn($q)=>$q->whereIn('s.sucursal_cobol',$sedesFiscales)->orWhereNull('s.tipo_cobol'))
            ->select('b.ruta_pdf', 'b.sha256_pdf')->first();
        return $this->respuestaPdf($fila);
    }

    public function verPdfFiscal(Request $request, int $servicio, int $boleta): BinaryFileResponse
    {
        $this->autorizadoInventario($request);
        $fila = DB::table('servicios_boletas')->where('id',$boleta)
            ->where('inmueble_servicio_id',$servicio)->select('ruta_pdf','sha256_pdf')->first();
        return $this->respuestaPdf($fila);
    }

    private function respuestaPdf(?object $fila): BinaryFileResponse
    {
        abort_if($fila === null || $fila->ruta_pdf === null, 404);
        $base = realpath(storage_path('app/private'));
        $ruta = realpath(storage_path('app/private/'.$fila->ruta_pdf));
        abort_if($base === false || $ruta === false
            || ! str_starts_with($ruta, $base.DIRECTORY_SEPARATOR), 404);
        abort_unless(hash_equals((string) $fila->sha256_pdf, hash_file('sha256', $ruta)), 404);
        return response()->file($ruta, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
