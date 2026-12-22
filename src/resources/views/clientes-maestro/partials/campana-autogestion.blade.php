@php
    $campanaTitulos = [
        'pendiente' => 'Pendiente',
        'reservado' => 'En preparación',
        'en_cola' => 'En cola de correo',
        'aceptado_smtp' => 'Aceptada por el servidor de correo',
        'diferido' => 'Entrega diferida',
        'rechazado' => 'Rechazada',
        'revision' => 'Requiere revisión',
        'excluido' => 'Excluida del envío',
    ];
@endphp

<div class="mt-3">
    <h3 class="h6 mb-2">Invitaciones a Autogestión</h3>
    @forelse($campanaHistorial as $invitacion)
        <div class="border rounded p-2 mb-2">
            <div class="fw-semibold">{{ $invitacion->asunto }}</div>
            <div class="small">{{ $invitacion->email }}</div>
            <div>
                <span class="badge {{ $invitacion->estado === 'aceptado_smtp' ? 'text-bg-success' : 'text-bg-secondary' }}">
                    {{ $campanaTitulos[$invitacion->estado] ?? $invitacion->estado }}
                </span>
            </div>
            @if($invitacion->en_cola_at)
                <div class="small">En cola: {{ \Illuminate\Support\Carbon::parse($invitacion->en_cola_at)->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</div>
            @endif
            @if($invitacion->aceptado_at)
                <div class="small">Aceptación SMTP: {{ \Illuminate\Support\Carbon::parse($invitacion->aceptado_at)->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</div>
            @endif
            @if($invitacion->postfix_id)
                <div class="small text-muted">ID Postfix: {{ $invitacion->postfix_id }}</div>
            @endif
        </div>
    @empty
        <p class="small text-muted mb-0">No hay invitaciones institucionales registradas para este cliente.</p>
    @endforelse
</div>
