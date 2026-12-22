<?php

namespace App\Console\Commands;

use App\Mail\PortalCampanaAutogestionMail;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PortalCampanaAutogestion extends Command
{
    protected $signature = 'portal:campana {accion : preparar, estado, contenido, registros, reservar, evento, excluir-pendientes, cliente}
        {--codigo=autogestion-2026 : Código único de campaña}
        {--simular : Preparar sin escrituras}
        {--exclusiones= : Archivo revisado con un email excluido por línea}
        {--cliente= : ID histórico del cliente}
        {--max-hora=30 : Máximo de reservas de campaña por hora (1 a 50)}
        {--id= : ID del destinatario}
        {--evento= : en_cola, diferido, aceptado_smtp, rechazado, revision}
        {--clave= : SHA-256 del evento, para sincronización idempotente}
        {--postfix-id= : ID de cola}
        {--fecha= : Fecha ISO-8601 del evento}
        {--detalle= : Detalle del resultado}';

    protected $description = 'Auditoría y coordinación de la invitación de Autogestión (no envía correos por sí mismo)';

    private const CAMP = 'portal_campanas';
    private const DEST = 'portal_campana_destinatarios';
    private const VINC = 'portal_campana_destinatario_clientes';
    private const EVT = 'portal_campana_eventos';

    public function handle(): int
    {
        try {
            $codigo = (string) $this->option('codigo');
            if (! preg_match('/\\A[a-z0-9][a-z0-9_-]{0,62}\\z/', $codigo)) {
                throw new RuntimeException('Código de campaña inválido.');
            }

            $accion = $this->argument('accion');
            if ($this->option('simular') && $accion !== 'preparar') {
                throw new RuntimeException('--simular sólo corresponde a preparar.');
            }
            $resultado = match ($accion) {
                'preparar' => $this->preparar($codigo),
                'estado' => $this->estado($this->campana($codigo)),
                'contenido' => $this->contenido($this->campana($codigo)),
                'registros' => $this->registros($this->campana($codigo)),
                'reservar' => $this->reservar($this->campana($codigo)),
                'evento' => $this->registrarEvento($this->campana($codigo)),
                'excluir-pendientes' => $this->excluirPendientes($this->campana($codigo)),
                'cliente' => $this->historialCliente(),
                default => throw new RuntimeException('Acción inválida.'),
            };
            $this->line(json_encode($resultado, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }

    private function campana(string $codigo): object
    {
        return DB::table(self::CAMP)->where('codigo', $codigo)->first()
            ?? throw new RuntimeException('Campaña no preparada.');
    }

    private function normalizar(?string $email): ?string
    {
        $email = strtolower(trim((string) $email));
        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    private function leerExclusiones(bool $simular): array
    {
        $archivo = $this->option('exclusiones');
        if (! $archivo && $simular) {
            return [];
        }
        if (! $archivo || ! is_file($archivo) || ! is_readable($archivo)) {
            throw new RuntimeException('Indique --exclusiones con un archivo revisado (puede estar vacío).');
        }
        $exclusiones = [];
        foreach (file($archivo, FILE_IGNORE_NEW_LINES) as $linea) {
            $linea = trim($linea);
            if ($linea === '' || str_starts_with($linea, '#')) {
                continue;
            }
            $email = $this->normalizar($linea);
            if ($email === null) {
                throw new RuntimeException('El archivo de exclusiones contiene una dirección inválida.');
            }
            $exclusiones[$email] = true;
        }
        return $exclusiones;
    }

    private function preparar(string $codigo): array
    {
        $simular = (bool) $this->option('simular');
        $excluir = $this->leerExclusiones($simular);
        $total = 0;
        $invalidos = 0;
        $direcciones = [];
        foreach (DB::table('clientes')->select('id', 'email', 'id_cliente_canonico')->whereNotNull('email')->orderBy('id')->cursor() as $cliente) {
            if (trim((string) $cliente->email) === '') {
                continue;
            }
            $total++;
            $email = $this->normalizar($cliente->email);
            if ($email === null) {
                $invalidos++;
                continue;
            }
            $direcciones[$email][] = (int) $cliente->id;
            if ($cliente->id_cliente_canonico) {
                $direcciones[$email][] = (int) $cliente->id_cliente_canonico;
            }
        }
        $excluidos = count(array_intersect_key($direcciones, $excluir));
        $conteos = [
            'clientes_con_email' => $total,
            'emails_invalidos' => $invalidos,
            'direcciones_duplicadas' => $total - $invalidos - count($direcciones),
            'destinatarios_unicos' => count($direcciones),
            'destinatarios_excluidos' => $excluidos,
        ];
        if ($simular) {
            return ['simulacion' => true, 'codigo' => $codigo] + $conteos + ['destinatarios_a_enviar' => count($direcciones) - $excluidos];
        }
        $base = rtrim((string) config('portal.base_url'), '/');
        $partes = parse_url($base);
        if (! filter_var($base, FILTER_VALIDATE_URL) || ! $partes || ! in_array($partes['scheme'] ?? '', ['http', 'https'], true)
            || isset($partes['user']) || isset($partes['pass']) || isset($partes['query']) || isset($partes['fragment'])) {
            throw new RuntimeException('PORTAL_URL inválida.');
        }
        $gif = public_path('autogestion-media/gei-autogestion-vista-previa.gif');
        if (! is_file($gif)) {
            throw new RuntimeException('No existe el GIF de campaña.');
        }
        $mail = new PortalCampanaAutogestionMail(
            $base.route('portal.video', [], false),
            $base.'/autogestion-media/gei-autogestion-vista-previa.gif',
            $base.route('portal.activacion.solicitar', [], false),
            $base.route('portal.login', [], false),
        );
        $html = $mail->render();
        $texto = view('emails.campana-autogestion-texto', [
            'urlVideo' => $mail->urlVideo,
            'urlActivacion' => $mail->urlActivacion,
            'urlIngreso' => $mail->urlIngreso,
        ])->render();
        if (! str_contains($html, 'guastavinoeimbertycia@gmail.com') || ! str_contains($html, 'S3000FSG')) {
            throw new RuntimeException('La plantilla no contiene la firma institucional aprobada.');
        }
        $ahora = now();
        return DB::transaction(function () use ($codigo, $conteos, $direcciones, $excluir, $base, $gif, $mail, $html, $texto, $ahora) {
            // Clave fija: serializa la creación de los universos de destinatarios.
            DB::select('SELECT pg_advisory_xact_lock(?)', [77925021]);
            if (DB::table(self::CAMP)->where('codigo', $codigo)->exists()) {
                throw new RuntimeException('El código ya existe: use estado; no se sobrescribe el universo.');
            }
            $id = DB::table(self::CAMP)->insertGetId([
                'codigo' => $codigo, 'asunto' => $mail->envelope()->subject, 'url_base' => $base,
                'html' => $html, 'texto' => $texto, 'gif_sha256' => hash_file('sha256', $gif),
                'created_at' => $ahora->toIso8601String(), 'updated_at' => $ahora->toIso8601String(),
            ] + $conteos);
            foreach ($direcciones as $email => $clientes) {
                $excluido = isset($excluir[$email]);
                $destino = DB::table(self::DEST)->insertGetId([
                    'campana_id' => $id, 'email' => $email, 'estado' => $excluido ? 'excluido' : 'pendiente',
                    'ultimo_error' => $excluido ? 'Lista de exclusiones revisada' : null,
                    'created_at' => $ahora->toIso8601String(), 'updated_at' => $ahora->toIso8601String(),
                ]);
                DB::table(self::VINC)->insert(array_map(fn ($cliente) => ['destinatario_id' => $destino, 'cliente_id' => $cliente], array_values(array_unique($clientes))));
            }
            return ['simulacion' => false, 'codigo' => $codigo, 'id' => $id] + $conteos + ['destinatarios_a_enviar' => count($direcciones) - $conteos['destinatarios_excluidos']];
        });
    }

    private function estado(object $campana): array
    {
        $estados = DB::table(self::DEST)->where('campana_id', $campana->id)->groupBy('estado')
            ->selectRaw('estado, count(*) AS cantidad')->pluck('cantidad', 'estado')->map(fn ($n) => (int) $n)->all();
        return ['codigo' => $campana->codigo, 'url_base' => $campana->url_base,
            'clientes_con_email' => $campana->clientes_con_email, 'emails_invalidos' => $campana->emails_invalidos,
            'direcciones_duplicadas' => $campana->direcciones_duplicadas,
            'destinatarios_unicos' => $campana->destinatarios_unicos, 'estados' => $estados];
    }

    private function contenido(object $campana): array
    {
        $gif = public_path('autogestion-media/gei-autogestion-vista-previa.gif');
        $video = public_path('autogestion-media/gei-autogestion-video.mp4');
        return [
            'codigo' => $campana->codigo, 'asunto' => $campana->asunto, 'url_base' => $campana->url_base,
            'html' => $campana->html, 'texto' => $campana->texto, 'gif_sha256' => $campana->gif_sha256,
            'base_actual' => rtrim((string) config('portal.base_url'), '/'),
            'publico_habilitado' => (bool) config('portal.solicitud_publica_enabled'),
            'rutas_ok' => Route::has('portal.video') && Route::has('portal.activacion.solicitar') && Route::has('portal.login'),
            'archivos_ok' => is_file($gif) && is_file($video) && hash_file('sha256', $gif) === $campana->gif_sha256,
        ];
    }

    private function registros(object $campana): array
    {
        return DB::table(self::DEST)->where('campana_id', $campana->id)
            ->whereNotNull('message_id')->orderBy('id')
            ->get(['id', 'email', 'estado', 'message_id', 'postfix_id', 'reservado_at', 'ultimo_evento_at'])->all();
    }

    private function reservar(object $campana): array
    {
        $limite = filter_var($this->option('max-hora'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
        if ($limite === false) {
            throw new RuntimeException('El límite por hora debe estar entre 1 y 50.');
        }
        $contenido = $this->contenido($campana);
        if (! str_starts_with($campana->url_base, 'https://') || $contenido['base_actual'] !== $campana->url_base
            || ! $contenido['publico_habilitado'] || ! $contenido['rutas_ok'] || ! $contenido['archivos_ok']) {
            throw new RuntimeException('Portal público HTTPS, rutas, bandera o multimedia no verificados.');
        }
        return DB::transaction(function () use ($campana, $limite) {
            // Una única reserva a la vez para todas las campañas, y límite persistente en ventana móvil.
            DB::select('SELECT pg_advisory_xact_lock(?)', [77925022]);
            if (DB::table(self::DEST)->where('reservado_at', '>=', now()->subHour()->toIso8601String())->count() >= $limite) {
                return ['motivo' => 'limite_horario'];
            }
            if (DB::table(self::DEST)->where('campana_id', $campana->id)->whereIn('estado', ['reservado', 'revision', 'en_cola', 'diferido'])->exists()) {
                return ['motivo' => 'envios_sin_confirmar'];
            }
            $dest = DB::table(self::DEST)->where('campana_id', $campana->id)->where('estado', 'pendiente')
                ->orderBy('id')->lockForUpdate()->first();
            if (! $dest) {
                return ['motivo' => 'sin_pendientes'];
            }
            $ahora = now();
            $correosActuales = DB::table(self::VINC.' as v')
                ->join('clientes as c', 'c.id', '=', 'v.cliente_id')
                ->where('v.destinatario_id', $dest->id)->pluck('c.email');
            if (! $correosActuales->contains(fn ($email) => $this->normalizar($email) === $dest->email)) {
                DB::table(self::DEST)->where('id', $dest->id)->update([
                    'estado' => 'excluido', 'ultimo_error' => 'Ningún cliente asociado conserva la dirección del padrón',
                    'ultimo_evento_at' => $ahora->toIso8601String(), 'updated_at' => $ahora->toIso8601String(),
                ]);
                $this->insertarEvento($dest->id, hash('sha256', 'direccion-modificada|'.$dest->id), 'excluido', null, 'Dirección modificada', $ahora);
                return ['motivo' => 'direccion_modificada_excluida'];
            }
            $mid = '<gei-campana-'.Str::uuid().'@geiycia.com.ar>';
            DB::table(self::DEST)->where('id', $dest->id)->update([
                'estado' => 'reservado', 'intentos' => $dest->intentos + 1, 'message_id' => $mid,
                'reservado_at' => $ahora->toIso8601String(), 'ultimo_evento_at' => $ahora->toIso8601String(), 'updated_at' => $ahora->toIso8601String(),
            ]);
            $this->insertarEvento($dest->id, hash('sha256', $mid.'|reservado'), 'reservado', null, null, $ahora);
            return ['id' => $dest->id, 'email' => $dest->email, 'message_id' => $mid];
        });
    }

    private function insertarEvento(int $id, string $clave, string $estado, ?string $cola, ?string $detalle, Carbon $fecha): void
    {
        DB::table(self::EVT)->insert([
            'destinatario_id' => $id, 'clave' => $clave, 'estado' => $estado, 'postfix_id' => $cola,
            'detalle' => $detalle, 'ocurrido_at' => $fecha->toIso8601String(), 'created_at' => now()->toIso8601String(),
        ]);
    }

    private function registrarEvento(object $campana): array
    {
        $id = filter_var($this->option('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $evento = (string) $this->option('evento');
        $clave = (string) $this->option('clave');
        $cola = $this->option('postfix-id') ?: null;
        $detalle = $this->option('detalle') ? Str::limit((string) $this->option('detalle'), 1000, '') : null;
        $fecha = $this->option('fecha') ? Carbon::parse($this->option('fecha')) : now();
        if (! $id || ! in_array($evento, ['en_cola', 'diferido', 'aceptado_smtp', 'rechazado', 'revision'], true)
            || ! preg_match('/\\A[a-f0-9]{64}\\z/', $clave)
            || ($cola !== null && ! preg_match('/\\A[A-Za-z0-9]{2,64}\\z/', $cola))) {
            throw new RuntimeException('Evento inválido.');
        }
        return DB::transaction(function () use ($campana, $id, $evento, $clave, $cola, $detalle, $fecha) {
            $dest = DB::table(self::DEST)->where('campana_id', $campana->id)->where('id', $id)->lockForUpdate()->first();
            if (! $dest || ! $dest->message_id || in_array($dest->estado, ['pendiente', 'excluido'], true)) {
                throw new RuntimeException('Destinatario no reservado.');
            }
            if (DB::table(self::EVT)->where('clave', $clave)->exists()) {
                return ['id' => $id, 'estado' => $dest->estado, 'duplicado' => true];
            }
            $this->insertarEvento($id, $clave, $evento, $cola, $detalle, $fecha);
            $actualizar = ['updated_at' => now()->toIso8601String()];
            if ($cola && ! $dest->postfix_id) {
                $actualizar['postfix_id'] = $cola;
            }
            if ($evento === 'en_cola' && ! $dest->en_cola_at) {
                $actualizar['en_cola_at'] = $fecha->toIso8601String();
            }
            if ($evento === 'aceptado_smtp' && ! $dest->aceptado_at) {
                $actualizar['aceptado_at'] = $fecha->toIso8601String();
            }
            // Los eventos históricos se conservan, pero no revierten un estado terminal ni una entrega más reciente.
            $terminal = in_array($dest->estado, ['aceptado_smtp', 'rechazado'], true);
            $reciente = ! $dest->ultimo_evento_at || $fecha->gte(Carbon::parse($dest->ultimo_evento_at));
            if (! $terminal && ($reciente || in_array($evento, ['aceptado_smtp', 'rechazado'], true))) {
                $actualizar += ['estado' => $evento, 'ultimo_evento_at' => $fecha->toIso8601String(),
                    'ultimo_error' => in_array($evento, ['diferido', 'rechazado', 'revision'], true) ? $detalle : null];
            }
            DB::table(self::DEST)->where('id', $id)->update($actualizar);
            return ['id' => $id, 'estado' => $actualizar['estado'] ?? $dest->estado];
        });
    }

    private function excluirPendientes(object $campana): array
    {
        $excluir = $this->leerExclusiones(false);
        return DB::transaction(function () use ($campana, $excluir) {
            $cantidad = 0;
            foreach (array_keys($excluir) as $email) {
                $dest = DB::table(self::DEST)->where('campana_id', $campana->id)
                    ->where('email', $email)->where('estado', 'pendiente')->lockForUpdate()->first();
                if (! $dest) {
                    continue;
                }
                $fecha = now();
                DB::table(self::DEST)->where('id', $dest->id)->update([
                    'estado' => 'excluido', 'ultimo_error' => 'Exclusión posterior al cierre del padrón',
                    'ultimo_evento_at' => $fecha->toIso8601String(), 'updated_at' => $fecha->toIso8601String(),
                ]);
                $this->insertarEvento($dest->id, hash('sha256', 'excluido|'.$dest->id), 'excluido', null, 'Exclusión posterior', $fecha);
                $cantidad++;
            }
            return ['exclusiones_nuevas' => $cantidad];
        });
    }

    private function historialCliente(): array
    {
        $id = filter_var($this->option('cliente'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $id) {
            throw new RuntimeException('Indique --cliente con el ID del cliente.');
        }
        return app(\App\Services\Portal\PortalCampanaHistorial::class)->paraCliente($id)->all();
    }
}
