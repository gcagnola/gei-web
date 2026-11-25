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
    <div class="alert alert-info py-2">Etapa 1: carga manual y consulta. Estado de pago no verificado. No genera débitos, cobros ni liquidaciones.</div>
    @if(session('success')) <div class="alert alert-success">{{ session('success') }}</div> @endif
    @if($errors->any())
        <div class="alert alert-danger"><strong>Revisá los datos:</strong><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <details class="mb-3">
        <summary class="small fw-semibold">Administración: cuentas y carga manual de boletas</summary>
    <div class="row g-3">
        <div class="col-lg-6">
            <div class="card shadow-sm h-100"><div class="card-body">
                <h2 class="h6">Cuentas y suministros vinculados</h2>
                @forelse($servicios as $s)
                    <div class="border-bottom py-2"><strong>{{ $s->prestador_nombre }}</strong><br><span class="small">Cuenta / partida: {{ $s->identificador_externo }}</span></div>
                @empty <p class="text-muted">Este inmueble todavía no tiene cuentas de servicios vinculadas.</p> @endforelse
                @if($puedeEditar)
                <form method="POST" class="mt-3" action="{{ route('inmuebles.impuestos.servicios.store', ['inmueble'=>$detalle->id,'sede'=>$sede]) }}">
                    @csrf
                    <label class="form-label">Prestador</label>
                    <select class="form-select mb-2" name="prestador_id" required>
                        <option value="">Seleccionar</option>
                        @foreach($prestadores as $p)<option value="{{ $p->id }}">{{ $p->nombre }}</option>@endforeach
                    </select>
                    <label class="form-label">Número de cliente, suministro o partida</label>
                    <input name="identificador_externo" class="form-control mb-2" required maxlength="100" placeholder="Ej.: cuenta de ASSA, Litoral Gas, API...">
                    <button class="btn btn-primary btn-sm">Vincular servicio</button>
                </form>
                @endif
            </div></div>
        </div>
        <div class="col-lg-6">
            <div class="card shadow-sm h-100"><div class="card-body">
                <h2 class="h6">Cargar boleta</h2>
                @if(! $puedeEditar)
                    <p class="text-muted">Sólo lectura. La carga piloto está reservada al administrador.</p>
                @elseif($servicios->isEmpty())
                    <p class="text-muted">Primero vinculá un servicio del inmueble.</p>
                @else
                <form method="POST" enctype="multipart/form-data" action="{{ route('inmuebles.impuestos.boletas.store', ['inmueble'=>$detalle->id,'sede'=>$sede]) }}">
                    @csrf
                    <div class="row g-2">
                        <div class="col-12"><label class="form-label">Servicio</label><select name="servicio_id" required class="form-select"><option value="">Seleccionar</option>@foreach($servicios as $s)<option value="{{ $s->id }}">{{ $s->prestador_nombre }} · {{ $s->identificador_externo }}</option>@endforeach</select></div>
                        <div class="col-6"><label class="form-label">Período fiscal (AAAAMM)</label><input name="periodo" class="form-control" required maxlength="6" placeholder="202611"></div>
                        <div class="col-6"><label class="form-label">Cuota (0 si no aplica)</label><input name="cuota" class="form-control" type="number" min="0" max="99" value="0" required></div>
                        <div class="col-6"><label class="form-label">Importe ($)</label><input name="importe" class="form-control" type="number" min="0" step="0.01" required></div>
                        <div class="col-6"><label class="form-label">Vencimiento</label><input name="vencimiento" class="form-control" type="date"></div>
                        <div class="col-12"><label class="form-label">Número de boleta (si figura)</label><input name="numero_boleta" class="form-control" maxlength="100"></div>
                        <div class="col-6"><label class="form-label">Período desde</label><input name="periodo_desde" class="form-control" type="date"></div>
                        <div class="col-6"><label class="form-label">Período hasta</label><input name="periodo_hasta" class="form-control" type="date"></div>
                        <div class="col-12"><label class="form-label">PDF de la boleta (opcional)</label><input name="pdf" type="file" accept="application/pdf" class="form-control"></div>
                        <div class="col-12"><label class="form-label">Observaciones</label><textarea name="observaciones" rows="2" class="form-control"></textarea></div>
                    </div>
                    <button class="btn btn-primary btn-sm mt-3">Guardar boleta sin contabilizar</button>
                </form>
                @endif
            </div></div>
        </div>
    </div>
    </details>
    {{-- GEI_FISCAL_V16_VISTA_UNICA: el historial manual está integrado en la tabla única --}}
{{-- GEI_FISCAL_COBOL_V4 --}}
    @include('inmuebles-maestro.partials.impuestos-unificados-v16')
</div>
@endsection
