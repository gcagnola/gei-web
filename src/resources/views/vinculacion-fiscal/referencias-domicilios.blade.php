@php
    $activas = $domiciliosReferencia->where('activo',true);
    $historicas = $domiciliosReferencia->where('activo',false);
    $cantidadActivas = $activas->pluck('inmueble_id')->unique()->count();
    $haySeleccionables = $resumenes->contains(fn($e,$k)=>!$e['inmuebles'] && !isset($ocupadas[$k]));
@endphp
<section class="card p-3 mb-3">
<h3 class="h6">Domicilios de referencia del maestro · {{ $cantidadActivas }} inmuebles activos</h3>
<p class="small text-muted mb-2">Referencias de esta cuenta y sede. Elegir un domicilio sólo completa el texto de la decisión documental; no selecciona partidas ni crea vínculos físicos.</p>
@if($cantidadActivas > 1)<div class="alert alert-warning py-2">Hay varios inmuebles activos. Revise las partidas y unidades antes de elegir.</div>@endif
@foreach([['Activos',$activas,true],['Históricos o sin vigencia confirmada',$historicas,false]] as [$titulo,$filas,$esActivo])
<details class="mb-2" @if($esActivo) open @endif><summary class="fw-semibold {{ $esActivo?'text-success':'text-muted' }}">{{ $titulo }} ({{ $filas->count() }} referencias)</summary>
<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Domicilio del maestro</th><th>Fuente / inmueble</th><th>Inquilino</th><th>Vigencia registrada</th><th></th></tr></thead><tbody>
@forelse($filas as $ref)
<tr><td>{{ $ref->domicilio }}</td><td>{{ $ref->fuente }} · <a target="_blank" rel="noopener" href="{{ route('inmuebles.show',['inmueble'=>$ref->inmueble_id]) }}">#{{ $ref->inmueble_id }}</a>@if($ref->contrato_id)<small class="d-block">Contrato #{{ $ref->contrato_id }}</small>@endif</td><td>{{ $ref->cuenta_inquilino ? $formatoCuenta($ref->cuenta_inquilino) : '—' }}<div>{{ $ref->nombre_inquilino }}</div></td><td>{{ $ref->desde ? \Illuminate\Support\Carbon::parse($ref->desde)->format('d/m/Y') : '—' }} / {{ $ref->hasta ? \Illuminate\Support\Carbon::parse($ref->hasta)->format('d/m/Y') : '—' }}</td><td>@if($haySeleccionables)<button type="button" class="btn btn-sm btn-outline-primary doc-referencia" data-dom="{{ $ref->domicilio }}" data-inmueble="{{ $ref->inmueble_id }}" data-contrato="{{ $ref->contrato_id }}">Utilizar este domicilio</button>@endif</td></tr>
@empty<tr><td colspan="5" class="text-muted">Sin referencias en esta categoría.</td></tr>@endforelse
</tbody></table></div></details>
@endforeach
</section>
