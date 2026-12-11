@extends('layouts.app')
@section('title', 'Impuestos y servicios del inmueble')
@section('page-title', 'Impuestos y servicios')
@section('content')
<div class="container-fluid py-3">
    <div class="d-flex justify-content-between flex-wrap gap-2 align-items-center mb-3">
        <div>
            <h1 class="h4 mb-1">Impuestos y servicios del inmueble #{{ $detalle->id }}</h1>
            <div class="text-muted">{{ $detalle->domicilio }} — Sede: {{ $sede }}</div>
        </div>
        <a class="btn btn-outline-secondary btn-sm" href="{{ url('/archivo/inmuebles') }}?seleccionar={{ $detalle->id }}&amp;sede={{ $sede }}&amp;estado=TODOS">Volver al inmueble</a>
    </div>
    <div class="alert alert-info py-2">Consulta de partidas con vínculo físico o asociadas documentalmente por cuenta COBOL. La asociación documental no confirma identidad física ni habilita operaciones sobre boletas. Consulta de solo lectura durante la convivencia con COBOL.</div>
    @if(session('success')) <div class="alert alert-success">{{ session('success') }}</div> @endif
    @if($errors->any())
        <div class="alert alert-danger"><strong>Revisá los datos:</strong><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    {{-- GEI_FISCAL_V16_VISTA_UNICA: el historial manual está integrado en la tabla única --}}
{{-- GEI_FISCAL_COBOL_V4 --}}
    <div class="card card-body mb-3">
        @include('inventario-fiscal.partials.agenda-ficha', ['agenda'=>$agenda,'hoy'=>$hoyFiscal])
    </div>
    @include('inmuebles-maestro.partials.partidas-fiscales-consulta')
    <details class="card shadow-sm p-3 mt-3 mb-3">
        <summary class="fw-semibold">Servicios y boletas de inmuebles relacionados ({{ $servicios->count() }})</summary>
        <p class="small text-muted mt-2">Permite consultar los servicios, suministros y boletas registrados en GeI-Web para este inmueble, incluyendo importes, vencimientos y documentación disponible.</p>
        @forelse($servicios as $s)
            @php($bs = $boletas->where('inmueble_servicio_id',$s->id))
            <details class="border rounded p-2 mb-2">
                <summary><strong>{{ $s->prestador_nombre }}</strong> · {{ $s->identificador_externo }} · {{ $bs->count() }} boletas</summary>
                @forelse($bs as $b)
                    <div class="border-top py-2">{{ $b->periodo }} · Cuota {{ $b->cuota }} · $ {{ number_format((float)$b->importe,2,',','.') }} · Vto. {{ $b->vencimiento ? \Illuminate\Support\Carbon::parse($b->vencimiento)->format('d/m/Y') : '—' }} · {{ $b->estado_prestador }}
                        @if($b->ruta_pdf)<a target="_blank" rel="noopener" href="{{ route('inmuebles.impuestos.pdf',['inmueble'=>$detalle->id,'boleta'=>$b->id,'sede'=>$sede]) }}">PDF</a>@endif
                    </div>
                @empty <p class="small text-muted mb-0">Sin boletas registradas.</p> @endforelse
            </details>
        @empty <p class="text-muted">Sin servicios registrados para este inmueble.</p> @endforelse
    </details>
    @if($puedeVerAntecedentes)
        <p class="small text-muted">Historial de las cuentas relacionadas: puede incluir otros inmuebles y no constituye imputación confirmada a este inmueble.</p>
        @include('clientes-maestro.partials.historial-fiscal-cuenta', ['historialFiscal'=>$historialFiscal])
    @endif
</div>
@endsection
