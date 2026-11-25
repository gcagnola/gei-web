@php
    $concuerdaFiscalV16 = $e->estado_conciliacion === 'EVIDENCIA_CONTRACTUAL_CONCORDANTE';
    $porcentajeFiscalV16 = $concuerdaFiscalV16 && $e->porcentaje_inquilino_foto !== null ? (float) $e->porcentaje_inquilino_foto : null;
    $importeFiscalV16 = (float) $e->importe_nominal;
    $inqRefFiscalV16 = $porcentajeFiscalV16 === null ? null : round($importeFiscalV16 * $porcentajeFiscalV16 / 100, 2);
    $propRefFiscalV16 = $inqRefFiscalV16 === null ? null : round($importeFiscalV16 - $inqRefFiscalV16, 2);
    $ctaInqFiscalV16 = \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($concuerdaFiscalV16 ? $e->cuenta_inquilino_contrato : null);
    $ctaPropFiscalV16 = \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($e->cuenta_propietario_foto);
    $tipoFiscalV16 = ['II' => 'Inmobiliario', 'SS' => 'Aguas Santafesinas', 'TM' => 'Tasa municipal'][$e->tipo] ?? $e->tipo;
@endphp
<tr>
    <td><strong>{{ $tipoFiscalV16 }}</strong><br><span class="small text-muted">Partida: {{ $e->partida }}</span></td>
    <td>{{ $e->periodo_desde ? \Illuminate\Support\Carbon::parse($e->periodo_desde)->format('d/m/Y') : '—' }}<br>
        <span class="small text-muted">al {{ $e->periodo_hasta ? \Illuminate\Support\Carbon::parse($e->periodo_hasta)->format('d/m/Y') : '—' }}</span></td>
    <td>{{ $e->cuota }}</td>
    <td>$ {{ number_format($importeFiscalV16, 2, ',', '.') }}</td>
    <td>{{ $e->vencimiento ? \Illuminate\Support\Carbon::parse($e->vencimiento)->format('d/m/Y') : '—' }}</td>
    <td>
        @if($concuerdaFiscalV16 && $e->cliente_inquilino_id)
            <a href="{{ route('clientes-maestro.show', ['cliente' => $e->cliente_inquilino_id, 'tab' => 'inmuebles']) }}">{{ $ctaInqFiscalV16 }} ↗</a>
        @else {{ $ctaInqFiscalV16 }} @endif
        @if($concuerdaFiscalV16 && $e->contrato_id)
            <br><span class="small text-muted">Contrato #{{ $e->contrato_id }}</span>
        @endif
    </td>
    <td>
        @if($e->cliente_propietario_id)
            <a href="{{ route('clientes-maestro.show', ['cliente' => $e->cliente_propietario_id, 'tab' => 'inmuebles']) }}">{{ $ctaPropFiscalV16 }} ↗</a>
        @else {{ $ctaPropFiscalV16 }} @endif
    </td>
    <td>{{ $porcentajeFiscalV16 === null ? '—' : number_format($porcentajeFiscalV16, 2, ',', '.').' %' }}</td>
    <td>{{ $inqRefFiscalV16 === null ? '—' : '$ '.number_format($inqRefFiscalV16, 2, ',', '.') }}</td>
    <td>{{ $propRefFiscalV16 === null ? '—' : '$ '.number_format($propRefFiscalV16, 2, ',', '.') }}</td>
    <td><span class="badge {{ $concuerdaFiscalV16 ? 'text-bg-info' : 'text-bg-warning' }}">{{ $concuerdaFiscalV16 ? 'Contrato concordante' : 'Revisión contractual' }}</span><br>
        <span class="small text-muted">{{ $situacionFiscalV16 }}.</span>
    </td>
</tr>
