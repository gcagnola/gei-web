{{-- GEI_IMPUESTOS_PERIODOS_V7: consulta de evidencias, NO deuda ni boleta operativa. --}}
@inject('impuestosPeriodosV7', 'App\Services\ImpuestosCobolEvidenciasPeriodoV7')
@php
    $evidenciasPeriodoV7 = $impuestosPeriodosV7->paraInmueble(
        (int) $detalle->id
    );
@endphp
{{-- GEI_FISCAL_UI_V8 --}}
<section class="card shadow-sm mt-3">
    <div class="card-body">
        <h2 class="h6">Impuestos y servicios: importes registrados por período</h2>
        <p class="small text-muted mb-2">
            Importes provenientes de los archivos COBOL. El inmueble y el contrato fueron contrastados cuando figura
            <strong>«Contrato concordante»</strong>. Esto <strong>no confirma deuda, pago ni saldo</strong>.
            Los importes asignados a cada parte son <strong>orientativos</strong>: falta validar las reglas de prorrateo,
            bajas y redondeos del sistema original.
        </p>
        <details class="small mb-3">
            <summary class="fw-semibold">¿Qué significa «copia COBOL»?</summary>
            <p class="text-muted mt-2 mb-0">
                Es un conjunto de archivos del sistema anterior conservado para consultar qué datos estaban registrados
                en ese origen. Por ejemplo, «Santa Fe · respaldo · 19/11/2026» identifica la <strong>procedencia de los datos</strong>,
                no el período del impuesto ni su fecha de pago. Un mismo concepto puede aparecer en varias copias:
                <strong>no equivale a varias boletas</strong>.
            </p>
        </details>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle">
                <thead class="table-light"><tr>
                    <th>Servicio / partida</th>
                    <th>Período fiscal</th>
                    <th>Cuota</th>
                    <th>Importe informado</th>
                    <th>Vencimiento</th>
                    <th>Inquilino / ficha</th>
                    <th>Propietario / ficha</th>
                    <th>% inquilino según copia</th>
                    <th>Inquilino estimado</th>
                    <th>Propietario estimado</th>
                    <th>Verificación</th>
                </tr></thead>
                <tbody>
                @forelse($evidenciasPeriodoV7 as $e)
                    @php
                        $coincide = $e->estado_conciliacion === 'EVIDENCIA_CONTRACTUAL_CONCORDANTE';
                        $pct = $coincide && $e->porcentaje_inquilino_foto !== null ? (float) $e->porcentaje_inquilino_foto : null;
                        $monto = (float) $e->importe_nominal;
                        $refInq = $pct === null ? null : round($monto * $pct / 100, 2);
                        $refProp = $refInq === null ? null : round($monto - $refInq, 2);
                        $tipoVisible = ['II' => 'Inmobiliario', 'SS' => 'Aguas Santafesinas', 'TM' => 'Tasa municipal'][$e->tipo] ?? $e->tipo;
                        $cuentaInq = \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($coincide ? $e->cuenta_inquilino_contrato : null);
                        $cuentaProp = \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($e->cuenta_propietario_foto);
                        $origen = \App\Services\ImpuestosCobolEvidenciasPeriodoV7::descripcionCopia($e->fotografia);
                    @endphp
                    <tr>
                        <td>
                            <strong>{{ $tipoVisible }}</strong><br>
                            <span class="small">Partida: {{ $e->partida }}</span><br>
                            <span class="small text-muted">Copia COBOL: {{ $origen }}</span>
                        </td>
                        <td>
                            {{ $e->periodo_desde ? \Illuminate\Support\Carbon::parse($e->periodo_desde)->format('d/m/Y') : '—' }}<br>
                            <span class="small text-muted">al</span>
                            {{ $e->periodo_hasta ? \Illuminate\Support\Carbon::parse($e->periodo_hasta)->format('d/m/Y') : '—' }}
                        </td>
                        <td>{{ $e->cuota }}</td>
                        <td>$ {{ number_format($monto, 2, ',', '.') }}</td>
                        <td>{{ $e->vencimiento ? \Illuminate\Support\Carbon::parse($e->vencimiento)->format('d/m/Y') : '—' }}</td>
                        <td>
                            @if($coincide && $e->cliente_inquilino_id)
                                <a href="{{ route('clientes-maestro.show', ['cliente' => $e->cliente_inquilino_id, 'tab' => 'inmuebles']) }}" class="fw-semibold">{{ $cuentaInq }} ↗</a>
                            @else
                                {{ $cuentaInq }}
                            @endif
                            @if($coincide && $e->contrato_id)
                                <br><span class="small text-muted">Contrato #{{ $e->contrato_id }}</span>
                            @endif
                            @if($coincide && !$e->cliente_inquilino_id)
                                <br><span class="small text-muted">Sin ficha única vinculada</span>
                            @endif
                        </td>
                        <td>
                            @if($e->cliente_propietario_id)
                                <a href="{{ route('clientes-maestro.show', ['cliente' => $e->cliente_propietario_id, 'tab' => 'inmuebles']) }}" class="fw-semibold">{{ $cuentaProp }} ↗</a>
                            @else
                                {{ $cuentaProp }}
                            @endif
                            @if($cuentaProp !== '—')
                                <br><span class="small text-muted">Registrado en copia COBOL</span>
                            @endif
                        </td>
                        <td>{{ $pct === null ? '—' : number_format($pct, 2, ',', '.').' %' }}</td>
                        <td>{{ $refInq === null ? '—' : '$ '.number_format($refInq, 2, ',', '.') }}</td>
                        <td>{{ $refProp === null ? '—' : '$ '.number_format($refProp, 2, ',', '.') }}</td>
                        <td>
                            <span class="badge {{ $coincide ? 'text-bg-info' : 'text-bg-warning' }}">{{ $coincide ? 'Contrato concordante' : 'Revisar período' }}</span><br>
                            <span class="small text-muted">Pago al prestador: sin verificar</span>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="11" class="text-muted">No hay importes recuperados de COBOL para este inmueble. Puede tener partidas sin novedades importadas.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <p class="small text-muted mb-0">Los 43 casos sin contrato que cubra todo el período y los 3 con cambios contractuales se muestran para revisión, sin asignar importes al inquilino. Ninguno de estos registros genera boletas, deuda ni movimientos.</p>
    </div>
</section>
