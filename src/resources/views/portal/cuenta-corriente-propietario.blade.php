@extends('layouts.portal')
@section('title', 'Cuenta corriente')
@section('content')
@php($pesos = static fn ($n): string => $n === null ? '—' : '$ '.number_format((float) $n, 2, ',', '.'))
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div><h1 class="h3 mb-1">Cuenta corriente</h1><p class="text-muted mb-0">Movimientos de la cuenta asociada a tu perfil.</p></div>
    <a href="{{ route('portal.inicio') }}" class="btn btn-outline-secondary">Volver al inicio</a>
</div>
<form method="GET" class="card card-body mb-3">
    <div class="row g-3 align-items-end">
        <div class="col-md-5">
            <label for="seleccion" class="form-label">Cuenta</label>
            <select id="seleccion" name="seleccion" class="form-select">
                @foreach($cuentas as $fila)
                    <option value="{{ $fila['rol'] }}|{{ $fila['cuenta'] }}" @selected($seleccionada === $fila)>
                        {{ $fila['rol'] }} · {{ $formatearCuentaCobol($fila['cuenta']) }}
                    </option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3">
            <label for="mes-propietario" class="form-label">Mes/año</label>
            <select id="mes-propietario" name="mes" class="form-select">
                @for($i = 0; $i < 360; $i++)
                    @php($opcion = now('America/Argentina/Cordoba')->startOfMonth()->subMonthsNoOverflow($i)->format('Ym'))
                    <option value="{{ $opcion }}" @selected($opcion === $mes)>{{ substr($opcion, 4, 2) }}/{{ substr($opcion, 0, 4) }}</option>
                @endfor
            </select>
        </div>
        <div class="col-md-3"><button type="submit" class="btn btn-primary w-100">Consultar</button></div>
    </div>
</form>
@include('clientes-maestro.partials.saldos-e-intereses-antes-lccinq', [
    'avisoAutogestion' => true,
    'mostrarInteresesPrueba' => false,
    'cuentasInquilinasSimulables' => collect(),
])
<details class="border rounded mt-3" id="gei-historial-gimb68"
         @if(request()->has('mes') || request()->has('fecha_desde_historial') || request()->has('pagina_historial')) open @endif>
    <summary class="p-3 fw-semibold bg-light" style="cursor:pointer">Historial de cuenta corriente</summary>
    <div class="p-3">
        @include('clientes-maestro.partials.historial-cuenta-desde', [
            'historialAction' => request()->url(),
            'historialQuery' => ['seleccion' => $seleccionada['rol'].'|'.$seleccionada['cuenta']],
            'historialIncluirTab' => false,
        ])
    </div>
</details>
@endsection
