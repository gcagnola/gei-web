<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\PortalToken;
use App\Models\PortalUsuario;
use App\Services\Portal\PortalAccesoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PortalAuthController extends Controller
{
    public function login(): View|RedirectResponse
    {
        if (Auth::guard('portal')->check()) {
            return redirect()->route('portal.inicio');
        }

        return view('portal.auth.login');
    }

    public function ingresar(Request $request, PortalAccesoService $acceso): RedirectResponse
    {
        $datos = $request->validate([
            'identificador' => ['required', 'string', 'max:30'],
            'password' => ['required', 'string'],
        ]);

        $portalUsuario = $acceso->buscarPortalUsuarioPorIdentificador($datos['identificador']);

        if (! $portalUsuario
            || ! $portalUsuario->estaActivado()
            || $this->estaBloqueado($portalUsuario)
            || ! Hash::check($datos['password'], (string) $portalUsuario->password)) {
            if ($portalUsuario && $portalUsuario->estaActivado() && ! $this->estaBloqueado($portalUsuario)) {
                $this->registrarIntentoFallido($portalUsuario);
            }

            throw ValidationException::withMessages([
                'identificador' => 'Usuario o contraseña incorrectos.',
            ]);
        }

        $portalUsuario->forceFill([
            'ultimo_acceso_at' => now(),
            'ultimo_acceso_ip' => $request->ip(),
            'intentos_fallidos' => 0,
            'bloqueado_hasta' => null,
        ])->save();

        Auth::guard('web')->logout();
        Auth::guard('portal')->login($portalUsuario, $request->boolean('recordarme'));
        $request->session()->regenerate();

        return redirect()->route('portal.inicio');
    }

    public function salir(Request $request): RedirectResponse
    {
        Auth::guard('portal')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function solicitarActivacion(): View
    {
        abort_unless(config('portal.solicitud_publica_enabled'), 404);

        return view('portal.auth.solicitar-acceso');
    }

    public function enviarSolicitudActivacion(Request $request, PortalAccesoService $acceso): RedirectResponse
    {
        abort_unless(config('portal.solicitud_publica_enabled'), 404);

        $datos = $request->validate([
            'identificador' => ['required', 'string', 'max:30'],
            'email' => ['required', 'string', 'email', 'max:254'],
        ]);

        $identificador = preg_replace('/\D+/', '', $datos['identificador']) ?? '';
        $email = strtolower(trim($datos['email']));
        $clave = 'portal:solicitud:' . hash('sha256', $identificador . '|' . $email);

        // Límite por combinación de datos, además del throttle por IP de la ruta.
        // Una respuesta uniforme también cubre los casos inválidos o ya activados.
        if (! RateLimiter::tooManyAttempts($clave, 3)) {
            RateLimiter::hit($clave, 900);

            try {
                $acceso->solicitarActivacionPublica($identificador, $email);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return redirect()->route('portal.activacion.solicitar')->with(
            'estado',
            'Si tus datos coinciden con un cliente habilitado y todavía no activaste tu cuenta, recibirás un enlace en el correo registrado. Si ya tenés un enlace de activación vigente, revisá ese correo y la carpeta de spam.'
        );
    }

    public function activacion(string $token, PortalAccesoService $acceso): View|RedirectResponse
    {
        $registro = $acceso->buscarTokenVigente($token, PortalToken::PROPOSITO_ACTIVACION);
        if (! $registro && config('portal.solicitud_publica_enabled')) {
            return redirect()->route('portal.activacion.solicitar')
                ->with('estado', 'El enlace ya no está disponible. Podés solicitar acceso nuevamente o ingresar si tu cuenta ya está activada.');
        }

        abort_if(! $registro, 404, 'El enlace de activación es inválido o ha vencido.');

        return view('portal.auth.activar', [
            'token' => $token,
            'portalUsuario' => $registro->portalUsuario,
        ]);
    }

    public function activar(Request $request, PortalAccesoService $acceso): RedirectResponse
    {
        $datos = $request->validate([
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $registro = $acceso->buscarTokenVigente($datos['token'], PortalToken::PROPOSITO_ACTIVACION);
        if (! $registro) {
            return back()->withErrors(['password' => 'El enlace es inválido o ha vencido.']);
        }

        $activado = DB::transaction(function () use ($registro, $datos, $acceso): bool {
            // Serializa emisión y consumo por identidad, e impide que dos
            // POST concurrentes usen el mismo token para cambiar la contraseña.
            // El orden de bloqueo coincide con el del servicio de activación.
            $cliente = Cliente::query()->lockForUpdate()->find($registro->portalUsuario->cliente_id);
            $portalUsuario = PortalUsuario::query()->lockForUpdate()->find($registro->portal_usuario_id);
            $token = PortalToken::query()->lockForUpdate()->find($registro->id);

            if (! $cliente || ! $portalUsuario || ! $token) {
                return false;
            }

            $vigente = $acceso->buscarTokenVigente($datos['token'], PortalToken::PROPOSITO_ACTIVACION);
            if (! $vigente
                || $vigente->id !== $token->id
                || $vigente->portal_usuario_id !== $portalUsuario->id
                || $portalUsuario->cliente_id !== $cliente->id) {
                return false;
            }

            $portalUsuario->forceFill([
                'password' => Hash::make($datos['password']),
                'activo' => true,
                'activado_at' => now(),
                'intentos_fallidos' => 0,
                'bloqueado_hasta' => null,
            ])->save();

            $token->forceFill(['usado_at' => now()])->save();

            return true;
        });

        if (! $activado) {
            return back()->withErrors(['password' => 'El enlace es inválido o ha vencido.']);
        }

        return redirect()->route('login')
            ->with('estado', 'Tu acceso quedó activado. Ya podés iniciar sesión.');
    }

    public function solicitarRecuperacion(): View
    {
        return view('portal.auth.clave-olvidada');
    }

    public function enviarRecuperacion(Request $request, PortalAccesoService $acceso): RedirectResponse
    {
        $datos = $request->validate([
            'identificador' => ['required', 'string', 'max:30'],
        ]);

        $acceso->enviarRecuperacion($datos['identificador']);

        return back()->with(
            'estado',
            'Si el usuario está habilitado, recibirás un enlace en el correo registrado.'
        );
    }

    public function mostrarReset(string $token, PortalAccesoService $acceso): View
    {
        $registro = $acceso->buscarTokenVigente($token, PortalToken::PROPOSITO_RECUPERACION);
        abort_if(! $registro, 404, 'El enlace de recuperación es inválido o ha vencido.');

        return view('portal.auth.restablecer-clave', ['token' => $token]);
    }

    public function reset(Request $request, PortalAccesoService $acceso): RedirectResponse
    {
        $datos = $request->validate([
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $registro = $acceso->buscarTokenVigente($datos['token'], PortalToken::PROPOSITO_RECUPERACION);
        if (! $registro) {
            return back()->withErrors(['password' => 'El enlace es inválido o ha vencido.']);
        }

        DB::transaction(function () use ($registro, $datos): void {
            $registro->portalUsuario->forceFill([
                'password' => Hash::make($datos['password']),
                'intentos_fallidos' => 0,
                'bloqueado_hasta' => null,
            ])->save();

            $registro->forceFill(['usado_at' => now()])->save();
        });

        return redirect()->route('login')
            ->with('estado', 'La contraseña fue actualizada. Ya podés iniciar sesión.');
    }

    private function estaBloqueado(PortalUsuario $usuario): bool
    {
        return $usuario->bloqueado_hasta !== null && $usuario->bloqueado_hasta->isFuture();
    }

    private function registrarIntentoFallido(PortalUsuario $usuario): void
    {
        $intentos = $usuario->intentos_fallidos + 1;

        if ($intentos >= 5) {
            $usuario->forceFill([
                'intentos_fallidos' => 0,
                'bloqueado_hasta' => now()->addMinutes(15),
            ])->save();
            return;
        }

        $usuario->forceFill(['intentos_fallidos' => $intentos])->save();
    }
}
