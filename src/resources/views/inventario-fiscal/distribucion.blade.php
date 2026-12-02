@extends('layouts.app')
@section('title','Distribución fiscal')
@section('page-title','Distribución fiscal')
@section('content')
<div class="container-fluid py-3">
    <a href="{{ route('inmuebles.impuestos.inventario',['vista'=>'servicios','servicio'=>$s->id]) }}">Volver al servicio</a>
    <h1 class="h4 mt-2">Distribución de boleta #{{ $b->id }}</h1>
    <p>{{ app(\App\Services\CatalogoImpuestosService::class)->nombre($s->tipo_cobol) }} · {{ $s->identificador_externo }} · período {{ $b->periodo }} · $ {{ number_format((float)$b->importe,2,',','.') }} · Vto. {{ $b->vencimiento ? \Illuminate\Support\Carbon::parse($b->vencimiento)->format('d/m/Y') : '—' }}</p>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    <div class="alert alert-secondary">La distribución no acredita pago ni genera débitos. Las cuentas y porcentajes COBOL son antecedentes históricos: verificá el período y la responsabilidad real antes de confirmar.</div>
    @if($distribuciones->isNotEmpty())
        <table class="table table-sm"><thead><tr><th>Cuenta</th><th>Rol</th><th>Porcentaje</th><th>Importe</th><th>Estado</th></tr></thead><tbody>
        @foreach($distribuciones as $d)<tr><td>{{ $d->cuenta }}</td><td>{{ $d->rol }}</td><td>{{ number_format((float)$d->porcentaje,2,',','.') }} %</td><td>$ {{ number_format((float)$d->importe,2,',','.') }}</td><td>{{ $d->estado }}</td></tr>@endforeach
        </tbody></table>
    @elseif($candidatos->isNotEmpty() && $b->estado_gei === 'SIN_DISTRIBUIR')
        <form method="POST" action="{{ route('inmuebles.impuestos.inventario.distribucion.store',['servicio'=>$s->id,'boleta'=>$b->id]) }}">
        @csrf
        <table class="table table-sm align-middle"><thead><tr><th>Cuenta</th><th>Rol</th><th>Antecedentes COBOL</th><th>Porcentaje a confirmar (%)</th></tr></thead><tbody>
        @foreach($candidatos as $c)<tr><td>{{ $c->cuenta }}</td><td>{{ $c->rol }}</td><td>@foreach($c->evidencias as $e)<div>Captura #{{ $e->fotografia_id }} @if($c->rol==='INQUILINO') · {{ $e->porcentaje_cobol }} % · Garantía {{ $e->garantia_cobol }} @else · {{ $e->baja ? 'Baja' : 'Sin marca de baja' }} @endif</div>@endforeach</td><td><input aria-label="Porcentaje de {{ $c->cuenta }}" type="number" name="porcentajes[{{ $c->id }}]" min="0" max="100" step="0.01" value="{{ old('porcentajes.'.$c->id,0) }}" class="form-control"></td></tr>@endforeach
        </tbody></table>
        <label class="form-label">Fundamento documental de la distribución</label><textarea class="form-control" name="fundamento" minlength="15" maxlength="2000" required>{{ old('fundamento') }}</textarea>
        <p class="small mt-2">El total debe sumar 100 %. Los centavos se distribuyen por mayor resto; no se alterará el importe de la boleta.</p>
        <label><input type="checkbox" name="confirmo" value="1" required> Confirmo que verifiqué las cuentas, período y porcentajes aplicables.</label><br>
        <button class="btn btn-primary mt-2">Confirmar distribución sin contabilizar</button>
        </form>
    @else<p>No hay cuentas fiscales candidatas o el estado de la boleta no permite distribuir. No se inventarán asociaciones.</p>@endif
    <p class="text-muted mt-3">Débitos autónomos: deshabilitados durante esta etapa de transición.</p>
</div>
@endsection
