{{-- GEI_FISCAL_V16_VISTA_UNICA: consulta documental, sin afirmar pagos no comprobados. --}}
@inject('geiFiscalV16', 'App\Services\ImpuestosCobolEvidenciasPeriodoV7')
@php
    $hoyFiscalV16 = now()->toDateString();
    $registrosFiscalV16 = $geiFiscalV16->paraInmueble((int) $detalle->id);
    $proximosFiscalV16 = $registrosFiscalV16->filter(fn ($r) => $r->vencimiento !== null && (string) $r->vencimiento >= $hoyFiscalV16)->sortBy('vencimiento')->values();
    $vencidosFiscalV16 = $registrosFiscalV16->filter(fn ($r) => $r->vencimiento !== null && (string) $r->vencimiento < $hoyFiscalV16)->sortByDesc('vencimiento')->values();
    $sinVencimientoFiscalV16 = $registrosFiscalV16->filter(fn ($r) => $r->vencimiento === null)->values();
    $identidadesConNovedadFiscalV16 = [];
    foreach ($registrosFiscalV16 as $r) {
        $identidadesConNovedadFiscalV16[$r->tipo.'|'.$r->partida.'|'.$r->sucursal_cobol] = true;
    }
    $vinculosSinImporteFiscalV16 = collect($datosCobol['vinculos'] ?? [])->filter(
        fn ($v) => !isset($identidadesConNovedadFiscalV16[$v->tipo.'|'.$v->partida.'|'.$v->sucursal_cobol])
    )->values();
    $boletasManualesFiscalV16 = collect($boletas ?? []);
    $mesAnteriorFiscalV16 = null;
@endphp
<section class="card shadow-sm mt-3">
    <div class="card-body">
        <h2 class="h6 mb-2">Impuestos y servicios del inmueble — listado único</h2>
        <div class="d-flex flex-wrap gap-2 mb-2">
            <span class="badge text-bg-info">Por vencer: {{ $proximosFiscalV16->count() }}</span>
            <span class="badge text-bg-secondary">Vencidos, pago sin verificar: {{ $vencidosFiscalV16->count() }}</span>
            <span class="badge text-bg-light">Sin vencimiento: {{ $sinVencimientoFiscalV16->count() }}</span>
            <span class="badge text-bg-light">Partidas sin importe: {{ $vinculosSinImporteFiscalV16->count() }}</span>
        </div>
        <p class="small text-muted mb-3">
            Los vencimientos proceden de las copias COBOL. <strong>Vencido no significa impago y por vencer no significa saldo pendiente.</strong>
            Por ahora los pagos al prestador no están conciliados; solo podrán mostrarse como «Pagados» al incorporar comprobantes o confirmación verificable.
            Los importes por inquilino y propietario son orientativos y no sustituyen el cálculo original de GIMB98.
        </p>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle">
                <thead class="table-light"><tr>
                    <th>Servicio / partida</th><th>Período fiscal</th><th>Cuota</th><th>Importe informado</th>
                    <th>Vencimiento</th><th>Inquilino / ficha</th><th>Propietario / ficha</th>
                    <th>% inquilino según copia</th><th>Inquilino estimado</th><th>Propietario estimado</th><th>Verificación</th>
                </tr></thead>
                <tbody>
                    <tr class="table-info"><th colspan="11">Por vencer — pago no verificado</th></tr>
                    @forelse($proximosFiscalV16 as $e)
                        @include('inmuebles-maestro.partials.impuestos-unificados-v16-fila', ['e' => $e, 'situacionFiscalV16' => 'A vencer; pago sin verificar'])
                    @empty
                        <tr><td colspan="11" class="small text-muted">No hay vencimientos futuros registrados en las evidencias actuales.</td></tr>
                    @endforelse
                    <tr class="table-secondary"><th colspan="11">Vencidos — agrupados por mes de vencimiento (pago no verificado)</th></tr>
                    @forelse($vencidosFiscalV16 as $e)
                        @php($mesFiscalV16 = \Illuminate\Support\Carbon::parse($e->vencimiento)->format('m/Y'))
                        @if($mesFiscalV16 !== $mesAnteriorFiscalV16)
                            <tr><th colspan="11" class="small">Vencimientos de {{ $mesFiscalV16 }}</th></tr>
                            @php($mesAnteriorFiscalV16 = $mesFiscalV16)
                        @endif
                        @include('inmuebles-maestro.partials.impuestos-unificados-v16-fila', ['e' => $e, 'situacionFiscalV16' => 'Vencido; pago sin verificar'])
                    @empty
                        <tr><td colspan="11" class="small text-muted">No hay vencimientos pasados registrados en las evidencias actuales.</td></tr>
                    @endforelse
                    @if($sinVencimientoFiscalV16->isNotEmpty())
                        <tr class="table-light"><th colspan="11">Sin fecha de vencimiento validada</th></tr>
                        @foreach($sinVencimientoFiscalV16 as $e)
                            @include('inmuebles-maestro.partials.impuestos-unificados-v16-fila', ['e' => $e, 'situacionFiscalV16' => 'Sin vencimiento; pago sin verificar'])
                        @endforeach
                    @endif
                    @if($vinculosSinImporteFiscalV16->isNotEmpty())
                        <tr class="table-light"><th colspan="11">Partidas vinculadas sin importe NOVPART</th></tr>
                        @foreach($vinculosSinImporteFiscalV16 as $v)
                            <tr>
                                <td><strong>{{ ['II' => 'Inmobiliario', 'SS' => 'Aguas Santafesinas', 'TM' => 'Tasa municipal'][$v->tipo] ?? $v->tipo }}</strong><br>
                                    <span class="small text-muted">Partida: {{ $v->partida }}</span></td>
                                <td>—</td><td>—</td><td>—</td><td>—</td><td>—</td><td>—</td><td>—</td><td>—</td><td>—</td>
                                <td><span class="badge text-bg-secondary">Partida corroborada</span><br><span class="small text-muted">Sin importe ni vencimiento publicado.</span></td>
                            </tr>
                        @endforeach
                    @endif
                    @if($boletasManualesFiscalV16->isNotEmpty())
                        <tr class="table-light"><th colspan="11">Boletas cargadas manualmente — documentos independientes (sin conciliación automática con COBOL)</th></tr>
                        @foreach($boletasManualesFiscalV16 as $b)
                            <tr>
                                <td><strong>{{ $b->prestador_nombre }}</strong><br><span class="small">Cuenta: {{ $b->identificador_externo }}</span></td>
                                <td>{{ substr((string) $b->periodo, 4, 2) }}/{{ substr((string) $b->periodo, 0, 4) }}</td>
                                <td>{{ $b->cuota }}</td><td>$ {{ number_format((float) $b->importe, 2, ',', '.') }}</td>
                                <td>{{ $b->vencimiento ? \Illuminate\Support\Carbon::parse($b->vencimiento)->format('d/m/Y') : '—' }}</td>
                                <td>—</td><td>—</td><td>—</td><td>—</td><td>—</td>
                                <td><span class="badge text-bg-secondary">Documento manual; pago no verificado</span>
                                    @if($b->ruta_pdf)
                                        <br><a target="_blank" rel="noopener noreferrer" href="{{ route('inmuebles.impuestos.pdf', ['inmueble' => $detalle->id, 'boleta' => $b->id, 'sede' => $sede]) }}">Ver boleta PDF</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    @endif
                    <tr class="table-success"><th colspan="11">Pagados — agrupación mensual pendiente de integrar comprobantes de pago</th></tr>
                    <tr><td colspan="11" class="small text-muted">Todavía no hay pagos al prestador confirmados en este módulo. No se clasifican como pagados por su fecha de vencimiento, ni por estar incluidos en un PDF de impuestos garantizados.</td></tr>
                </tbody>
            </table>
        </div>
        <p class="small text-muted mb-0">Detalles históricos de MAEPART/IMPACAR y sus copias siguen conservados en PostgreSQL; no se repiten aquí. El PDF de «impuestos garantizados» pertenece al circuito mensual de liquidación del propietario, no acredita el pago de esta boleta.</p>
    </div>
</section>
