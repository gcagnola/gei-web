{{-- GEI_IMPUESTOS_PERIODOS_V7_CLIENTES: evidencia de cada rol y cuenta COBOL. --}}
@inject('impuestosPeriodosV7', 'App\Services\ImpuestosCobolEvidenciasPeriodoV7')
@php
    $evidenciasClienteV7 = $impuestosPeriodosV7->paraCuentas(
        $cuentas,
        $filtroRol ?? 'TODOS'
    );
@endphp
{{-- GEI_FISCAL_UI_V8 --}}
<section class="card border-0 shadow-sm mb-3">
    <div class="card-header bg-white fw-semibold">Impuestos de inmuebles relacionados: importes por período (COBOL)</div>
    <div class="card-body">
        <p class="small text-muted mb-2">Datos de las cuentas COBOL de esta ficha. No representan deuda ni pago confirmado. Los porcentajes y los importes estimados son referencias documentales, pendientes del cálculo definitivo de GIMB98.</p>
        <details class="small mb-3">
            <summary class="fw-semibold">¿Qué significa «copia COBOL»?</summary>
            <p class="text-muted mt-2 mb-0">Es una copia de los archivos del sistema anterior importada para contrastar datos. Su fecha corresponde al lote de archivos; no demuestra un pago ni constituye otra boleta.</p>
        </details>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle">
                <thead class="table-light"><tr>
                    <th>Rol</th><th>Cuenta COBOL</th><th>Inmueble</th><th>Servicio / partida</th>
                    <th>Período fiscal</th><th>Importe informado</th><th>% inquilino según copia</th>
                    <th>Importe estimado de esta ficha</th><th>Fichas vinculadas</th><th>Verificación</th>
                </tr></thead>
                <tbody>
                @forelse($evidenciasClienteV7 as $e)
                    @php
                        $coincide = $e->estado_conciliacion === 'EVIDENCIA_CONTRACTUAL_CONCORDANTE';
                        $pct = $coincide && $e->porcentaje_inquilino_foto !== null ? (float) $e->porcentaje_inquilino_foto : null;
                        $monto = (float) $e->importe_nominal;
                        $refInq = $pct === null ? null : round($monto * $pct / 100, 2);
                        $refProp = $refInq === null ? null : round($monto - $refInq, 2);
                        $refFicha = $e->rol_consulta === 'INQUILINO' ? $refInq : $refProp;
                        $ctaFicha = $e->rol_consulta === 'INQUILINO' ? $e->cuenta_inquilino_contrato : $e->cuenta_propietario_foto;
                        $tipoVisible = ['II' => 'Inmobiliario', 'SS' => 'Aguas Santafesinas', 'TM' => 'Tasa municipal'][$e->tipo] ?? $e->tipo;
                        $cuentaInq = \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($coincide ? $e->cuenta_inquilino_contrato : null);
                        $cuentaProp = \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($e->cuenta_propietario_foto);
                        $origen = \App\Services\ImpuestosCobolEvidenciasPeriodoV7::descripcionCopia($e->fotografia);
                    @endphp
                    <tr>
                        <td>{{ $e->rol_consulta === 'INQUILINO' ? 'Inquilino' : 'Propietario' }}</td>
                        <td>{{ \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($ctaFicha) }}</td>
                        <td>{{ $e->domicilio }} <span class="small text-muted">#{{ $e->inmueble_id }}</span></td>
                        <td><strong>{{ $tipoVisible }}</strong><br>Partida {{ $e->partida }}<br><span class="small text-muted">Copia: {{ $origen }}</span></td>
                        <td>
                            {{ $e->periodo_desde ? \Illuminate\Support\Carbon::parse($e->periodo_desde)->format('d/m/Y') : '—' }}<br>
                            <span class="small text-muted">al</span>
                            {{ $e->periodo_hasta ? \Illuminate\Support\Carbon::parse($e->periodo_hasta)->format('d/m/Y') : '—' }}
                        </td>
                        <td>$ {{ number_format($monto, 2, ',', '.') }}</td>
                        <td>{{ $pct === null ? '—' : number_format($pct, 2, ',', '.').' %' }}</td>
                        <td>{{ $refFicha === null ? 'Sin atribución' : '$ '.number_format($refFicha, 2, ',', '.') }}</td>
                        <td>
                            Inquilino:
                            @if($coincide && $e->cliente_inquilino_id)
                                <a href="{{ route('clientes-maestro.show', ['cliente' => $e->cliente_inquilino_id, 'tab' => 'inmuebles']) }}">{{ $cuentaInq }} ↗</a>
                            @else
                                {{ $cuentaInq }}
                            @endif
                            <br>Propietario:
                            @if($e->cliente_propietario_id)
                                <a href="{{ route('clientes-maestro.show', ['cliente' => $e->cliente_propietario_id, 'tab' => 'inmuebles']) }}">{{ $cuentaProp }} ↗</a>
                            @else
                                {{ $cuentaProp }}
                            @endif
                        </td>
                        <td>
                            <span class="badge {{ $coincide ? 'text-bg-info' : 'text-bg-warning' }}">{{ $coincide ? 'Contrato concordante' : 'Revisar período' }}</span><br>
                            <span class="small text-muted">Pago al prestador: sin verificar</span>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="10" class="text-muted">No hay importes de COBOL asociados a las cuentas de esta ficha.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</section>
