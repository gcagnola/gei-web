@php
    $gruposAgenda = ['PROXIMOS'=>'Próximos vencimientos (incluye hoy)','VENCIDOS'=>'Vencidos con saldo registrado','ANTERIORES_SIN_VERIFICAR'=>'Vencimientos anteriores sin pago verificado','SIN_FECHA'=>'Sin fecha informada','PAGADOS'=>'Pagados'];
    $estadoAgenda = ['NO_VERIFICADO'=>'Sin verificar','PENDIENTE'=>'Pendiente confirmado','PAGO_PARCIAL'=>'Pago parcial registrado','PAGADO'=>'Pagado'];
    $anteriorAgenda = null;
@endphp
<div class="table-responsive">
    <table class="table table-sm table-hover align-middle">
        <thead><tr><th>Impuesto / partida</th><th>Vencimiento</th><th>Cuota / período</th><th>Importe nominal</th><th>Pago registrado</th><th>Estado ante prestador</th><th>Fuente</th>@if($agendaGestion ?? false)<th>Gestión</th>@endif</tr></thead>
        <tbody>
        @forelse($agenda as $a)
            @php($grupoAgenda = \App\Services\AgendaFiscalService::grupo($a->vencimiento,$a->estado,$hoy))
            @if($grupoAgenda !== $anteriorAgenda)
                <tr class="table-light"><th colspan="{{ ($agendaGestion ?? false) ? 8 : 7 }}">{{ $gruposAgenda[$grupoAgenda] }}</th></tr>
                @php($anteriorAgenda = $grupoAgenda)
            @endif
            <tr>
                <td><strong>{{ $a->nombre }}</strong> · {{ $a->identificador_externo }}<div class="small text-muted">{{ $a->domicilio ?? '' }} · {{ [1=>'Santa Fe',2=>'Santo Tomé'][$a->sucursal_cobol] ?? 'Sede no informada' }}</div></td>
                <td>{{ $a->vencimiento ? \Illuminate\Support\Carbon::parse($a->vencimiento)->format('d/m/Y') : '—' }} @if($a->vencimiento === $hoy && $a->estado !== 'PAGADO')<span class="badge text-bg-info">Hoy</span>@endif</td>
                <td>{{ $a->cuota }} · {{ $a->periodo ?? 'Ver antecedente' }}</td>
                <td>$ {{ number_format((float)$a->importe,2,',','.') }}</td>
                <td>{{ $a->pagado === null ? '—' : '$ '.number_format((float)$a->pagado,2,',','.') }}</td>
                <td>{{ $estadoAgenda[$a->estado] ?? $a->estado }}</td>
                <td>{{ $a->fuente === 'NOVPART' ? 'Novedad COBOL' : 'Boleta GeI-Web' }}</td>
                @if($agendaGestion ?? false)<td><a href="{{ route('inmuebles.impuestos.inventario',['vista'=>'servicios','servicio'=>$a->servicio_id]) }}">Servicio / boletas</a></td>@endif
            </tr>
        @empty
            <tr><td colspan="{{ ($agendaGestion ?? false) ? 8 : 7 }}" class="text-muted">Sin vencimientos o boletas registrados para esta consulta.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
