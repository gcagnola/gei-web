@extends('layouts.app')
@section('title','Impuestos y servicios')
@section('page-title','Impuestos y servicios')
@section('content')
<div class="container-fluid py-3">
    <h1 class="h4">Impuestos y servicios — Vencimientos y pagos</h1>
    <p class="small text-muted">Primero los próximos vencimientos, luego las demás situaciones, incluidos los pagos registrados. NOVPART y boletas se muestran como fuentes diferentes: no sumar ni interpretar novedades como deuda confirmada. Todas las partidas, incluso sin importes, permanecen en el inventario.</p>
    <div class="d-flex flex-wrap gap-2 mb-3">
        <a class="btn btn-primary" href="{{ route('inmuebles.impuestos.inventario') }}">Vencimientos y pagos</a>
        <a class="btn btn-outline-primary" href="{{ route('inmuebles.impuestos.inventario',['vista'=>'cobol']) }}">Partidas fiscales ({{ number_format($resumen['claves'],0,',','.') }})</a>
        <a class="btn btn-outline-primary" href="{{ route('inmuebles.impuestos.inventario',['vista'=>'servicios']) }}">Servicios y boletas registrados ({{ number_format($resumen['servicios'],0,',','.') }})</a>
    </div>
    <form method="GET" class="card card-body mb-3">
        <input type="hidden" name="vista" value="agenda">
        <div class="row g-2 align-items-end">
            <div class="col-md-4"><label class="form-label">Buscar</label><input class="form-control" name="buscar" value="{{ $f['buscar'] ?? '' }}" placeholder="Partida, cuenta, impuesto o domicilio"></div>
            <div class="col-md-2"><label class="form-label">Sede</label><select class="form-select" name="sede"><option value="">Todas</option>@foreach(['1'=>'Santa Fe','2'=>'Santo Tomé'] as $v=>$n)<option value="{{ $v }}" @selected((string)($f['sede']??'')===(string)$v)>{{ $n }}</option>@endforeach</select></div>
            <div class="col-md-2"><label class="form-label">Tipo</label><select class="form-select" name="tipo"><option value="">Todos</option>@foreach($tipos->mapWithKeys(fn($t)=>[$t=>app(\App\Services\CatalogoImpuestosService::class)->nombre($t)])->sort() as $v=>$n)<option value="{{ $v }}" @selected(($f['tipo']??'')===$v)>{{ $n }}</option>@endforeach</select></div>
            <div class="col-md-3"><label class="form-label">Situación</label><select class="form-select" name="estado_agenda"><option value="">Todos · próximos primero</option>@foreach(['PROXIMOS'=>'Próximos vencimientos','VENCIDOS'=>'Vencidos con saldo','PAGO_PARCIAL'=>'Pagos parciales','PAGADOS'=>'Pagados','NO_VERIFICADO'=>'Sin verificar','ANTERIORES_SIN_VERIFICAR'=>'Anteriores sin verificar','SIN_FECHA'=>'Sin fecha'] as $v=>$n)<option value="{{ $v }}" @selected(($f['estado_agenda']??'')===$v)>{{ $n }}</option>@endforeach</select></div>
            <div class="col-auto"><button class="btn btn-primary">Buscar</button></div>
        </div>
    </form>
    <div class="card card-body">
        @include('inventario-fiscal.partials.agenda-tabla',['agendaGestion'=>true])
        {{ $agenda->links('components.paginacion-fiscal') }}
    </div>
</div>
@endsection
