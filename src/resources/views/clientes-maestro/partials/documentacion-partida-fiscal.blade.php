@php $boletasFiscal = $contextoServicios['boletas']->get($servicioFiscal->id, collect()); @endphp
<details class="border rounded p-2 mb-2">
    <summary>
        @if($servicioFiscal->coincide_partida)
            <strong>Boletas y documentación</strong>
        @else
            <strong>{{ $catalogoFiscal->nombre($servicioFiscal->tipo, $servicioFiscal->prestador) }}</strong> · {{ $servicioFiscal->identificador_externo }}
        @endif
        <span class="badge text-bg-{{ $servicioFiscal->coincide_partida ? 'primary' : 'secondary' }}">{{ $servicioFiscal->coincide_partida ? 'Documentación de la partida' : 'Contexto del inmueble' }}</span>
        <small>{{ $servicioFiscal->activo ? 'Registro habilitado' : 'Registro inactivo' }} · {{ $boletasFiscal->count() }} boletas</small>
    </summary>
    <div class="small mt-2">@if($servicioFiscal->prestador_id === null)Prestador sin homologar · @endif Origen: {{ $servicioFiscal->origen }} · Vigencia: {{ $servicioFiscal->vigencia_desde ? \Illuminate\Support\Carbon::parse($servicioFiscal->vigencia_desde)->format('d/m/Y') : '—' }} a {{ $servicioFiscal->vigencia_hasta ? \Illuminate\Support\Carbon::parse($servicioFiscal->vigencia_hasta)->format('d/m/Y') : '—' }}</div>
    @if($boletasFiscal->isEmpty())
        <p class="small text-muted mb-0">Sin boletas registradas.</p>
    @else
        <div class="table-responsive mt-2"><table class="table table-sm align-middle">
            <thead><tr><th>Período</th><th>Cuota</th><th>Número</th><th>Importe</th><th>Vencimiento</th><th>Estado prestador</th><th>Estado GeI</th><th>PDF</th></tr></thead>
            <tbody>
            @foreach($boletasFiscal as $boletaFiscal)
                <tr>
                    <td>{{ $boletaFiscal->periodo }}</td><td>{{ $boletaFiscal->cuota }}</td><td>{{ $boletaFiscal->numero_boleta ?? '—' }}</td>
                    <td>$ {{ number_format((float)$boletaFiscal->importe,2,',','.') }}</td><td>{{ $boletaFiscal->vencimiento ? \Illuminate\Support\Carbon::parse($boletaFiscal->vencimiento)->format('d/m/Y') : '—' }}</td>
                    <td>{{ $boletaFiscal->estado_prestador }}</td><td>{{ $boletaFiscal->estado_gei }}</td>
                    <td>@if($boletaFiscal->ruta_pdf)<a target="_blank" rel="noopener" href="{{ route('inmuebles.impuestos.inventario.boletas.pdf',['servicio'=>$servicioFiscal->id,'boleta'=>$boletaFiscal->id]) }}">Ver PDF</a>@else — @endif</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    @endif
</details>
