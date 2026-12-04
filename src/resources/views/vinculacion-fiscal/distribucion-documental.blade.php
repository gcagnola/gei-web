@if(!($detalleTecnico ?? true))
<div class="mb-2">
<div><strong>{{ $formatoCuenta($x->cuenta_inquilino_cobol) }} · {{ $x->nombre_inquilino }}</strong>
@foreach($referencias['INQUILINO|'.$x->cuenta_inquilino_cobol]??[] as $ref)<a class="small" href="{{ route('clientes-maestro.show',['cliente'=>$ref->cliente_id]) }}" target="_blank" rel="noopener">Ver ficha</a> @endforeach</div>
<div class="small">{{ is_numeric($x->porcentaje_cobol) ? number_format((float)$x->porcentaje_cobol,2,',','.').'%' : 'Porcentaje no confirmado' }} · {{ $x->garantia_cobol==='G'?'Garantizado':($x->garantia_cobol==='N'?'No garantizado':'Garantía no confirmada') }} <span class="badge text-bg-success">Vigente</span></div>
@foreach($contratosActividad->get($x->cuenta_inquilino_cobol,collect())->filter(fn($c)=>\App\Services\ActividadUnificadorFiscalService::estadoInquilino([true],collect([$c]),now()->toDateString())==='activos')->unique('contrato_id') as $contrato)
<div class="small text-muted">Contrato: {{ \Illuminate\Support\Carbon::parse($contrato->vigencia_desde)->format('d/m/Y') }} al {{ \Illuminate\Support\Carbon::parse($contrato->vigencia_hasta)->format('d/m/Y') }}</div>
@endforeach
</div>
@else
@php $estadoInq = $estadosActividad->get($x->cuenta_inquilino_cobol,'desconocidos'); @endphp
<div>{{ $formatoCuenta($x->cuenta_inquilino_cobol) }} {{ $x->nombre_inquilino }}
@foreach($referencias['INQUILINO|'.$x->cuenta_inquilino_cobol]??[] as $ref)<a href="{{ route('clientes-maestro.show',['cliente'=>$ref->cliente_id]) }}" target="_blank" rel="noopener">Ver ficha #{{ $ref->cliente_id }}</a> @endforeach
· {{ $x->porcentaje_cobol }}% · {{ $x->garantia_cobol }}
<span class="badge {{ $estadoInq==='activos'?'text-bg-success':'text-bg-secondary' }}">{{ $estadoInq==='activos'?'Vigente en maestro':($estadoInq==='historicos'?'Histórico':'Sin vigencia confirmada') }}</span></div>
<div class="small">INQUILINO: {{ $x->domicilio_inquilino }}</div>
@foreach($contratosActividad->get($x->cuenta_inquilino_cobol,collect())->unique('contrato_id') as $contrato)
<div class="small text-muted">Contrato #{{ $contrato->contrato_id }} · {{ $contrato->vigencia_desde ? \Illuminate\Support\Carbon::parse($contrato->vigencia_desde)->format('d/m/Y') : '—' }} a {{ $contrato->vigencia_hasta ? \Illuminate\Support\Carbon::parse($contrato->vigencia_hasta)->format('d/m/Y') : '—' }} · {{ $contrato->activo?'Activo en relación':'Baja en relación' }}</div>
@endforeach
@endif
