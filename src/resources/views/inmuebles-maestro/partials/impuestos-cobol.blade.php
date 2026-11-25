{{-- GEI_FISCAL_COBOL_V4: partidas y fotografias sin generar boletas ni deuda --}}
<section class="card shadow-sm mt-3">
    <div class="card-body">
        <h2 class="h6">Impuestos recuperados de COBOL (vinculación corroborada)</h2>
        <p class="text-muted small">Se identificó la partida fiscal con este inmueble usando cuentas COBOL de propietario e inquilino. Las novedades y porcentajes provienen de copias históricas de archivos COBOL; no certifican pagos, deudas ni porcentajes vigentes.</p>
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead><tr><th>Tipo COBOL</th><th>Partida / cuenta fiscal</th><th>Sucursal COBOL</th></tr></thead>
                <tbody>
                @forelse($datosCobol['vinculos'] as $v)
                    <tr><td>{{ $v->tipo }}</td><td>{{ $v->partida }}</td><td>{{ $v->sucursal_cobol }}</td></tr>
                @empty
                    <tr><td colspan="3" class="text-muted">Todavía no hay partidas COBOL corroboradas para este inmueble; puede tener partidas pendientes de conciliación.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if($datosCobol['fotografias']->isNotEmpty())
            <details class="mb-3"><summary class="small fw-semibold">Propietarios y domicilios que constan en las copias de archivos COBOL ({{ $datosCobol['fotografias']->count() }})</summary>
                <div class="table-responsive mt-2"><table class="table table-sm"><thead><tr><th>Tipo</th><th>Partida</th><th>Copia COBOL</th><th>Cuenta propietario</th><th>Dirección fiscal</th><th>Estado en copia</th></tr></thead><tbody>
                @foreach($datosCobol['fotografias'] as $r)<tr><td>{{ $r->tipo }}</td><td>{{ $r->partida }}</td><td>{{ \App\Services\ImpuestosCobolEvidenciasPeriodoV7::descripcionCopia($r->fotografia) }}</td><td>{{ \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($r->cuenta_propietario_cobol) }}</td><td>{{ $r->domicilio_fiscal }}</td><td>{{ $r->baja ? 'Baja' : 'Activa' }}</td></tr>@endforeach
                </tbody></table></div>
            </details>
        @endif
        @if($datosCobol['novedades']->isNotEmpty())
            <h3 class="h6 mt-3">Importes registrados en las copias de archivos COBOL</h3>
            <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Tipo</th><th>Partida</th><th>Copia COBOL</th><th>Cuota</th><th>Importe nominal</th><th>Fecha vencimiento COBOL</th></tr></thead><tbody>
            @foreach($datosCobol['novedades'] as $n)
                <tr><td>{{ $n->tipo }}</td><td>{{ $n->partida }}</td><td>{{ \App\Services\ImpuestosCobolEvidenciasPeriodoV7::descripcionCopia($n->fotografia) }}</td><td>{{ $n->cuota }}</td><td>$ {{ number_format((float)$n->importe,2,',','.') }}</td><td>{{ \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearFechaCobol($n->fecha_vencimiento_cobol) }}</td></tr>
            @endforeach
            </tbody></table></div>
            <p class="small text-muted">Son estados de distintos archivos COBOL, no comprobantes únicos ni deudas verificadas. Las fechas válidas se muestran como dd/mm/aaaa; las inválidas se señalan para revisión.</p>
        @endif
        @if($datosCobol['distribuciones']->isNotEmpty())
            <details><summary class="small fw-semibold">Porcentajes vinculados a inquilinos en COBOL ({{ $datosCobol['distribuciones']->count() }})</summary>
                <div class="table-responsive mt-2"><table class="table table-sm"><thead><tr><th>Partida</th><th>Copia COBOL</th><th>Cuenta inquilino</th><th>% COBOL</th><th>Garantía COBOL</th></tr></thead><tbody>
                @foreach($datosCobol['distribuciones'] as $d)
                    <tr><td>{{ $d->tipo }} · {{ $d->partida }}</td><td>{{ \App\Services\ImpuestosCobolEvidenciasPeriodoV7::descripcionCopia($d->fotografia) }}</td><td>{{ \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($d->cuenta_inquilino_cobol) }}</td><td>{{ number_format((float)$d->porcentaje_cobol,2,',','.') }} %</td><td>{{ $d->garantia_cobol }}</td></tr>
                @endforeach
                </tbody></table></div>
            </details>
        @endif
    </div>
</section>
{{-- GEI_IMPUESTOS_PERIODOS_V7_INCLUDE --}}
@include('inmuebles-maestro.partials.impuestos-periodos-v7')
{{-- GEI_FISCAL_UI_V8 --}}
