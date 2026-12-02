@php
    $agendaPorGrupo = $agenda->groupBy(fn($a)=>\App\Services\AgendaFiscalService::grupo($a->vencimiento,$a->estado,$hoy));
    $agendaTitulos = ['PROXIMOS'=>'Próximos vencimientos (incluye hoy)','VENCIDOS'=>'Vencidos con saldo nominal registrado','ANTERIORES_SIN_VERIFICAR'=>'Vencimientos anteriores sin pago verificado','SIN_FECHA'=>'Sin fecha informada','PAGADOS'=>'Pagados'];
@endphp
<h3 class="h6">Vencimientos y pagos</h3>
<p class="small text-muted">Las novedades COBOL y las boletas son fuentes independientes. No sumar sus importes. Los estados de pago corresponden al prestador, no a la cuenta corriente del cliente.</p>
@foreach($agendaTitulos as $claveAgenda=>$tituloAgenda)
    @php($filasAgenda = $agendaPorGrupo->get($claveAgenda,collect()))
    @if($claveAgenda === 'PROXIMOS' || $filasAgenda->isNotEmpty())
        <details class="border rounded p-2 mb-2" @if($claveAgenda === 'PROXIMOS') open @endif>
            <summary class="fw-semibold">{{ $tituloAgenda }} <span class="badge text-bg-secondary">{{ $filasAgenda->count() }}</span></summary>
            @include('inventario-fiscal.partials.agenda-tabla',['agenda'=>$filasAgenda,'hoy'=>$hoy,'agendaGestion'=>false])
        </details>
    @endif
@endforeach
