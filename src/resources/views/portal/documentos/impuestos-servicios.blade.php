@extends('layouts.portal')
@section('title', 'Impuestos y servicios')
@section('page-title', 'Autogestión')
@section('content')
@php
    $garantia = fn($g) => ['G'=>'Garantizado','N'=>'No garantizado'][$g ?? ''] ?? 'Sin informar';
    $sede = fn($s) => ['1'=>'Santa Fe','2'=>'Santo Tomé'][(string)$s] ?? '';
    $fecha = fn($f) => $f ? \Illuminate\Support\Carbon::parse($f)->format('d/m/Y') : '—';
    $estado = fn($e) => ['PENDIENTE'=>'Pendiente','PAGO_PARCIAL'=>'Pago parcial','PAGADO'=>'Pagado'][$e] ?? 'Sin información de pago';
@endphp
<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div><h1 class="h3 mb-1">Impuestos y servicios</h1><p class="text-muted mb-0">Consultá las partidas a tu cargo y sus vencimientos conocidos.</p></div>
    <a href="{{ route('portal.inicio') }}" class="btn btn-outline-secondary">Volver</a>
</div>
@foreach(['Próximos vencimientos'=>$proximos,'Vencimientos anteriores con pago pendiente informado'=>$vencidos] as $titulo=>$eventos)
    @if($loop->first || $eventos->isNotEmpty())
    <section class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-white fw-semibold">{{ $titulo }}</div>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th>Vencimiento</th><th>Tipo / partida</th><th>Cuota</th><th>Importe a cargo</th><th>Garantía registrada</th><th>Estado de pago</th><th>Boleta</th></tr></thead>
                <tbody>
                @forelse($eventos as $e)
                    <tr>
                        <td><span class="{{ $e->grupo === 'VENCIDOS' ? 'text-danger fw-semibold' : ($e->vencimiento <= \Illuminate\Support\Carbon::parse($hoy)->addDays(7)->toDateString() ? 'text-warning-emphasis fw-semibold' : '') }}">{{ $fecha($e->vencimiento) }}</span></td>
                        <td><strong>{{ $e->nombre }}</strong><div>{{ $e->partida }}</div><small class="text-muted">{{ $e->domicilio }} @if($sede($e->sede)) · {{ $sede($e->sede) }} @endif</small></td>
                        <td>{{ $e->cuota ?? '—' }}</td>
                        <td class="text-nowrap">@if($e->importe !== null)$ {{ number_format((float)$e->importe,2,',','.') }}  @else Sin importe informado @endif</td>
                        <td>{{ $garantia($e->garantia) }}</td><td>{{ $estado($e->estado) }}</td>
                        <td>@if($e->pdf)<a href="{{ route('portal.impuestos-servicios.ver',$e->id) }}" class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener">Ver PDF</a>@else — @endif</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted py-4">No hay próximos vencimientos informados para tus cuentas.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer bg-white small text-muted">Los importes corresponden a las obligaciones fiscales registradas y al porcentaje a cargo del inquilino.</div>
    </section>
    @endif
@endforeach
<h2 class="h5 mb-3">Partidas y servicios</h2>
@forelse($grupos as $grupo)
    <section class="card border-0 shadow-sm mb-3">
        <div class="card-header bg-white fw-semibold">{{ $grupo->first()->domicilio }} · {{ $sede($grupo->first()->sede) }}</div>
        <div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th>Tipo / partida</th><th>Garantía registrada</th><th class="text-end">A cargo del inquilino</th><th>Histórico de impuestos</th></tr></thead>
            <tbody>@foreach($grupo as $p)
                <tr><td><strong>{{ $p->nombre }}</strong><div>{{ $p->partida }}</div></td>
                    <td><span class="badge {{ $p->garantia === 'G' ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $garantia($p->garantia) }}</span></td>
                    <td class="text-end">{{ $p->porcentaje === null ? 'Sin informar' : number_format((float)$p->porcentaje,2,',','.').' %' }}</td><td>@include('portal.documentos.partials.historial-impuestos', ['historialPartida'=>($historialPartidas ?? collect())->get(\App\Services\Portal\PortalImpuestosService::clave($p->cuenta,$p->tipo,$p->partida,$p->sede),collect())])</td></tr>
            @endforeach</tbody>
        </table></div>
    </section>
@empty
    <div class="card border-0 shadow-sm"><div class="card-body text-muted">No hay partidas actuales informadas para tus cuentas.</div></div>
@endforelse
<p class="small text-muted">El porcentaje a cargo del inquilino corresponde a la distribución actual. El histórico muestra importes totales del impuesto desde junio de 2026; no indica deuda ni confirma pagos.</p>
@endsection
