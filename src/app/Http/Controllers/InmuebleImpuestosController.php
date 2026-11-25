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
        [$detalle, $sede] = $this->autorizado($request, $inmueble);
        $prestadores = DB::table('prestadores_servicios')
            ->where('activo', true)->orderBy('nombre')->get();
        $servicios = DB::table('inmuebles_servicios as s')
            ->join('prestadores_servicios as p', 'p.id', '=', 's.prestador_id')
            ->where('s.inmueble_id', $inmueble)
            ->select('s.*', 'p.codigo as prestador_codigo', 'p.nombre as prestador_nombre')
            ->orderBy('p.nombre')->orderBy('s.identificador_externo')->get();
        $boletas = DB::table('servicios_boletas as b')
            ->join('inmuebles_servicios as s', 's.id', '=', 'b.inmueble_servicio_id')
            ->join('prestadores_servicios as p', 'p.id', '=', 's.prestador_id')
            ->where('s.inmueble_id', $inmueble)
            ->select('b.*', 's.identificador_externo', 'p.nombre as prestador_nombre')
            ->orderByDesc('b.periodo')->orderByDesc('b.id')->limit(300)->get();
        // GEI_FISCAL_COBOL_V4: solamente información fiscal corroborada, sin boletas operativas.
        $datosCobol = app(\App\Services\ImpuestosCobolFichaConsultaService::class)
            ->paraInmueble($inmueble);
        return view('inmuebles-maestro.impuestos', [
            'detalle' => $detalle, 'sede' => $sede,
            'prestadores' => $prestadores, 'servicios' => $servicios,
            'boletas' => $boletas,
            'datosCobol' => $datosCobol,
            'puedeEditar' => Gate::allows('administrar-unificaciones'),
        ]);
    }

    public function guardarServicio(Request $request, int $inmueble): RedirectResponse
    {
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
        $repetido = DB::table('inmuebles_servicios')
            ->where('inmueble_id', $inmueble)
            ->where('prestador_id', $datos['prestador_id'])
            ->where('identificador_externo', $identificador)->exists();
        if ($repetido) {
            throw ValidationException::withMessages(['identificador_externo' => 'Esta cuenta ya está vinculada a este inmueble.']);
        }
        DB::table('inmuebles_servicios')->insert([
            'inmueble_id' => $inmueble,
            'prestador_id' => $datos['prestador_id'],
            'identificador_externo' => $identificador,
            'observaciones' => $datos['observaciones'] ?? null,
            'origen' => 'MANUAL', 'activo' => true,
            'creado_por_usuario_id' => $usuario->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return redirect()->route('inmuebles.impuestos.index', ['inmueble'=>$inmueble,'sede'=>$sede])
            ->with('success', 'Servicio vinculado al inmueble.');
    }

    public function guardarBoleta(Request $request, int $inmueble): RedirectResponse
    {
        [, $sede, $usuario] = $this->autorizado($request, $inmueble);
        $this->puedeEditar();
        $datos = $request->validate([
            'servicio_id' => ['required', 'integer'],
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
        $servicio = DB::table('inmuebles_servicios')
            ->where('id', $datos['servicio_id'])
            ->where('inmueble_id', $inmueble)->first();
        abort_if($servicio === null, 404);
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
            $subdir = 'impuestos_inmuebles/'.$inmueble.'/'.$servicio->id;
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
        return redirect()->route('inmuebles.impuestos.index', ['inmueble'=>$inmueble,'sede'=>$sede])
            ->with('success', 'Boleta registrada. Estado del prestador: sin verificar. No se generaron movimientos.');
    }

    public function verPdf(Request $request, int $inmueble, int $boleta): BinaryFileResponse
    {
        $this->autorizado($request, $inmueble);
        $fila = DB::table('servicios_boletas as b')
            ->join('inmuebles_servicios as s', 's.id', '=', 'b.inmueble_servicio_id')
            ->where('s.inmueble_id', $inmueble)->where('b.id', $boleta)
            ->select('b.ruta_pdf', 'b.sha256_pdf')->first();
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
