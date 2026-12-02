{{-- GEI_IMPUESTOS_PERIODOS_V7_CLIENTES: evidencia de cada rol y cuenta COBOL. --}}
{{-- Recibe únicamente las evidencias de la partida consultada. --}}
{{-- GEI_FISCAL_UI_V8 --}}
<section class="mt-2">
    <div class="card-body">
        <p class="small text-muted mb-2">Datos de las cuentas COBOL de esta ficha. No representan deuda ni pago confirmado. Los porcentajes y los importes estimados son referencias documentales, pendientes del cálculo definitivo de GIMB98. El remanente estimado de propietario no equivale a su responsabilidad total si hay varias distribuciones.</p>
        <details class="small mb-3">
            <summary class="fw-semibold">¿Qué significa «copia COBOL»?</summary>
            <p class="text-muted mt-2 mb-0">Es una copia de los archivos del sistema anterior importada para contrastar datos. Su fecha corresponde al lote de archivos; no demuestra un pago ni constituye otra boleta.</p>
        </details>
        <div class="small">
                @forelse($evidenciasClienteV7 as $e)
                    @php
                        $coincide = $e->estado_conciliacion === 'EVIDENCIA_CONTRACTUAL_CONCORDANTE';
                        $pct = $coincide && $e->porcentaje_inquilino_foto !== null ? (float) $e->porcentaje_inquilino_foto : null;
                        $monto = (float) $e->importe_nominal;
                        $refInq = $pct === null ? null : round($monto * $pct / 100, 2);
                        $refProp = $refInq === null ? null : round($monto - $refInq, 2);
                        $refFicha = $e->rol_consulta === 'INQUILINO' ? $refInq : $refProp;
                        $ctaFicha = $e->rol_consulta === 'INQUILINO' ? $e->cuenta_inquilino_contrato : $e->cuenta_propietario_foto;
                        $tipoVisible = app(\App\Services\CatalogoImpuestosService::class)->nombre($e->tipo);
                        $cuentaInq = \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($coincide ? $e->cuenta_inquilino_contrato : null);
                        $cuentaProp = \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($e->cuenta_propietario_foto);
                        $origen = \App\Services\ImpuestosCobolEvidenciasPeriodoV7::descripcionCopia($e->fotografia);
                    @endphp
                    <div class="border rounded p-2 mb-2">
                        <strong>{{ $tipoVisible }} · {{ $e->partida }}</strong>
                        <div>{{ $e->rol_consulta === 'INQUILINO' ? 'Inquilino' : 'Propietario' }} · {{ \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($ctaFicha) }}</div>
                        <div>Copia: {{ $origen }}</div>
                        <div>Inmueble: {{ $e->domicilio }} · #{{ $e->inmueble_id }}</div>
                        <div>Período: {{ $e->periodo_desde ? \Illuminate\Support\Carbon::parse($e->periodo_desde)->format('d/m/Y') : '—' }} al {{ $e->periodo_hasta ? \Illuminate\Support\Carbon::parse($e->periodo_hasta)->format('d/m/Y') : '—' }}</div>
                        <div>Importe informado: $ {{ number_format($monto, 2, ',', '.') }}</div>
                        <div>Porcentaje inquilino según copia: {{ $pct === null ? '—' : number_format($pct, 2, ',', '.').' %' }}</div>
                        <div>Importe estimado de esta ficha: {{ $refFicha === null ? 'Sin atribución' : '$ '.number_format($refFicha, 2, ',', '.') }}</div>
                        <div>Inquilino:
                            @if($coincide && $e->cliente_inquilino_id)
                                <a href="{{ route('clientes-maestro.show', ['cliente' => $e->cliente_inquilino_id, 'tab' => 'inmuebles']) }}">{{ $cuentaInq }} ↗</a>
                            @else
                                {{ $cuentaInq }}
                            @endif
                        </div>
                        <div>Propietario:
                            @if($e->cliente_propietario_id)
                                <a href="{{ route('clientes-maestro.show', ['cliente' => $e->cliente_propietario_id, 'tab' => 'inmuebles']) }}">{{ $cuentaProp }} ↗</a>
                            @else
                                {{ $cuentaProp }}
                            @endif
                        </div>
                        <span class="badge text-bg-secondary">{{ $coincide ? 'Contrato concordante' : 'Correspondencia contractual no corroborada' }}</span>
                        <div>Pago al prestador: sin verificar</div>
                    </div>
                @empty
                    <p class="text-muted">Sin evidencias de períodos.</p>
                @endforelse
        </div>
    </div>
</section>
