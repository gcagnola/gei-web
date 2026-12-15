@extends('layouts.portal')
@section('title', 'Cuenta corriente')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div><h1 class="h3 mb-1">Cuenta corriente</h1><p class="text-muted mb-0">Movimientos operativos del cierre COBOL publicado.</p></div>
    <a href="{{ route('portal.inicio') }}" class="btn btn-outline-secondary">Volver al inicio</a>
</div>
@if($cuentas->isEmpty())
    <div class="alert alert-info">No tenés cuentas COBOL habilitadas para consultar.</div>
@else
    <form method="GET" class="card card-body mb-3">
        <div class="row g-3 align-items-end">
            <div class="col-md-5">
                <label for="seleccion" class="form-label">Cuenta</label>
                <select id="seleccion" name="seleccion" class="form-select">
                    @foreach($cuentas as $fila)
                        <option value="{{ $fila['rol'] }}|{{ $fila['cuenta'] }}" @selected($seleccionada && $seleccionada['cuenta']===$fila['cuenta'] && $seleccionada['rol']===$fila['rol'])>
                            {{ $fila['rol'] }} · {{ substr($fila['cuenta'],0,4) }}/{{ substr($fila['cuenta'],4,5) }}/{{ substr($fila['cuenta'],9,2) }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3"><button type="submit" class="btn btn-primary w-100">Ver cuenta</button></div>
        </div>
    </form>
    @if($seleccionada && $seleccionada['rol'] === 'INQUILINO')
        {{-- GEI_PORTAL_CTACTE_LIBRO_20261110 --}}
        @include('cuentas-corrientes.partials.lccinq')

        <div class="border rounded bg-white p-3 mb-3">
            @include('portal.partials.aviso-cuenta-corriente', [
                'fechaCorteAutogestion' => $snapshot['cierre'] ?? null,
            ])
        </div>

        <details class="border rounded mt-3"
                 id="gei-historial-gimb68"
                 @if(request()->has('mes') || request()->has('fecha_desde_historial') || request()->has('pagina_historial')) open @endif>
            <summary class="p-3 fw-semibold bg-light" style="cursor:pointer">
                Historial de cuenta corriente
            </summary>
            <div class="p-3">
                @include('clientes-maestro.partials.historial-cuenta-desde', [
                    'historialAction' => request()->url(),
                    'historialQuery' => [
                        'seleccion' => $seleccionada['rol'].'|'.$seleccionada['cuenta'],
                    ],
                    'historialIncluirTab' => false,
                ])
            </div>
        </details>
    @endif
@endif
@endsection
