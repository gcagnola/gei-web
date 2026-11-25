{{-- GEI_FISCAL_COBOL_V4_CLIENTES: consultar por cuentas propias, sin inferir deuda. --}}
@inject('impuestosCobol', 'App\Services\ImpuestosCobolFichaConsultaService')
@php
    $impuestosCobolCliente = $impuestosCobol->paraCuentas($cuentas, $filtroRol ?? 'TODOS');
@endphp
<section class="card border-0 shadow-sm mb-3">
    <div class="card-header bg-white fw-semibold">Impuestos recuperados de COBOL (inmuebles corroborados)</div>
    <div class="card-body">
        <p class="small text-muted mb-2">Relaciones históricas por cuenta COBOL de propietario o inquilino. El porcentaje mostrado es el registrado en esa copia de archivos COBOL, NO implica porcentaje vigente, deuda, pago ni cargo liquidado.</p>
        <div class="table-responsive"><table class="table table-sm table-hover align-middle">
            <thead class="table-light"><tr><th>Rol</th><th>Cuenta COBOL</th><th>Inmueble</th><th>Tipo / partida</th><th>Copia COBOL</th><th>% COBOL inquilino</th></tr></thead><tbody>
            @forelse($impuestosCobolCliente as $r)
                <tr>
                    <td>{{ $r->rol }}</td><td>{{ \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($r->cuenta) }}</td><td>{{ $r->domicilio }}</td>
                    <td>{{ $r->tipo }} · {{ $r->partida }} ({{ $r->sucursal_cobol }}) @if($r->baja)<span class="badge text-bg-secondary">Baja en copia</span>@endif</td>
                    <td>{{ \App\Services\ImpuestosCobolEvidenciasPeriodoV7::descripcionCopia($r->fotografia) }}</td>
                    <td>{{ $r->rol === 'INQUILINO' && $r->porcentaje_cobol !== null ? number_format((float)$r->porcentaje_cobol, 2, ',', '.').' %' : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-muted">Sin partidas COBOL corroboradas para las cuentas de esta ficha. Otras partidas pueden estar pendientes de conciliación.</td></tr>
            @endforelse
            </tbody></table></div>
    </div>
</section>
{{-- GEI_IMPUESTOS_PERIODOS_V7_INCLUDE --}}
@include('clientes-maestro.partials.impuestos-periodos-v7')
{{-- GEI_FISCAL_UI_V8 --}}
