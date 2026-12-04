@extends('layouts.app')
@section('title','Unificación documental fiscal')
@section('page-title','Vinculación fiscal de inmuebles')
@section('content')
@php
    $formatoCuenta = fn($c)=>\App\Services\UnificacionDocumentalFiscalService::cuentaVisible((string)$c);
@endphp
<div class="container-fluid py-3">
<h1 class="h4">Vinculación fiscal de inmuebles</h1>
@include('vinculacion-fiscal.pestanas',['modoFiscal'=>'documental'])
<p class="text-muted">Revise domicilios por cuenta COBOL completa. Las decisiones sólo afectan la presentación documental de partidas sin vínculo físico; no modifican MAEPART, IMPACAR, garantías, porcentajes, boletas ni inmuebles.</p>
@if(session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
<form method="GET" class="d-flex flex-wrap gap-2 mb-3">
<input type="hidden" name="modo" value="documental">
<select name="rol" class="form-select w-auto"><option value="AMBOS" @selected($rol==='AMBOS')>Ambos roles</option><option @selected($rol==='PROPIETARIO')>PROPIETARIO</option><option @selected($rol==='INQUILINO')>INQUILINO</option></select>
<input name="buscar" type="search" class="form-control flex-grow-1" style="min-width:260px;width:auto" value="{{ $buscar ?: $cuenta }}" placeholder="Cuenta COBOL, nombre, domicilio o partida" aria-label="Buscar cuenta, nombre, domicilio o partida">
<select name="sede" class="form-select w-auto"><option value="">Ambas sedes</option><option value="1" @selected(request('sede')==='1')>Santa Fe</option><option value="2" @selected(request('sede')==='2')>Santo Tomé</option></select>
<select name="actividad" class="form-select w-auto" aria-label="Actividad">@foreach(['activos'=>'Activos','historicos'=>'Históricos','desconocidos'=>'Sin vigencia confirmada','todos'=>'Todos'] as $a=>$label)<option value="{{ $a }}" @selected($actividad===$a)>{{ $label }}</option>@endforeach</select>
<button class="btn btn-primary">Buscar</button><a class="btn btn-outline-secondary" href="{{ route('archivo.unificacion.impuestos.index',['modo'=>'documental','rol'=>$rol,'actividad'=>$actividad]) }}">Todas las propuestas</a>
</form>
@if($resultados === null)
<div class="d-flex gap-2 flex-wrap mb-3">
@foreach(['activos'=>'Activos','historicos'=>'Históricos','desconocidos'=>'Sin vigencia confirmada','todos'=>'Todos'] as $a=>$label)
<a class="btn btn-sm {{ $actividad===$a?'btn-primary':'btn-outline-secondary' }}" href="{{ request()->fullUrlWithQuery(['actividad'=>$a,'page'=>1]) }}">{{ $label }} ({{ $a==='todos'?array_sum($conteosActividad):($conteosActividad[$a]??0) }})</a>
@endforeach
</div>
@endif
@if($resultados !== null)
<p>{{ $resultados->total() }} cuentas encontradas en el inventario fiscal, incluidas las que no tienen propuestas automáticas. La búsqueda directa incluye todas las actividades.</p>
<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Sede</th><th>Rol</th><th>Cuenta COBOL / cliente</th><th>Domicilio de referencia</th><th>Partidas coincidentes</th><th></th></tr></thead><tbody>
@forelse($resultados as $c)
<tr><td>{{ $c->sede==='1'?'SF':'ST' }}</td><td>{{ $c->rol }}</td><td><strong>{{ $formatoCuenta($c->cuenta) }}</strong><div>{{ $nombresBusqueda[$c->rol.'|'.$c->cuenta]??'' }}</div></td><td>{{ $c->domicilio ?: '—' }}</td><td>{{ $c->coincidencias }}</td><td><a class="btn btn-sm btn-outline-primary" href="{{ route('archivo.unificacion.impuestos.index',['modo'=>'documental','rol'=>$c->rol,'cuenta'=>$c->cuenta,'actividad'=>'todos']) }}">Revisar cuenta</a></td></tr>
@empty<tr><td colspan="6">No se encontraron cuentas. Pruebe con otra palabra o quite los filtros.</td></tr>@endforelse
</tbody></table></div>{{ $resultados->links('components.paginacion-fiscal') }}
@elseif($candidatas !== null)
<p>{{ $candidatas->total() }} cuentas con posibles variantes pendientes de revisión. La semejanza es orientativa y puede incluir domicilios realmente distintos.</p>
<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Sede</th><th>Cuenta COBOL</th><th>Posibles equivalencias</th><th>Revisar</th></tr></thead><tbody>
@forelse($candidatas as $c)
<tr><td>{{ $c['sede']==='1'?'SF':'ST' }}</td><td><strong>{{ $formatoCuenta($c['cuenta']) }}</strong><div>{{ $nombresCandidatas[$c['cuenta']]??'' }}</div></td><td>@foreach(array_slice($c['pares'],0,8) as $par)<div>{{ $par[0] }} <span class="text-muted">↔</span> {{ $par[1] }}</div>@endforeach @if(count($c['pares'])>8)<small>Más propuestas disponibles en la cuenta.</small>@endif</td><td><a class="btn btn-sm btn-outline-primary" href="{{ route('archivo.unificacion.impuestos.index',['modo'=>'documental','rol'=>$c['rol'],'cuenta'=>$c['cuenta'],'actividad'=>$actividad]) }}">Revisar cuenta</a></td></tr>
@empty<tr><td colspan="4">Sin propuestas para los filtros seleccionados. También puede buscar una cuenta directamente.</td></tr>@endforelse
</tbody></table></div>{{ $candidatas->links('components.paginacion-fiscal') }}
@else
<h2 class="h5">{{ $rol }} · {{ $formatoCuenta($cuenta) }} · {{ $nombre }} · {{ \App\Services\UnificacionDocumentalFiscalService::sede($rol,$cuenta)==='1'?'Santa Fe':'Santo Tomé' }}</h2>
<p>Actividad de la cuenta: <strong>{{ $estadoCuenta }}</strong>. {{ $partidas->count() }} partidas en el inventario histórico. Seleccione las partidas sin vínculo físico y sin decisión vigente. Para impuestos compartidos puede seleccionar una sola partida.</p>
<div class="d-flex gap-2 mb-2 align-items-center">
@if($anterior)<a class="btn btn-sm btn-outline-secondary" href="{{ route('archivo.unificacion.impuestos.index',['modo'=>'documental','rol'=>$rol,'cuenta'=>$anterior['cuenta'],'actividad'=>$actividad]) }}">Anterior propuesta</a>@endif
@if($siguiente)<a class="btn btn-sm btn-outline-secondary" href="{{ route('archivo.unificacion.impuestos.index',['modo'=>'documental','rol'=>$rol,'cuenta'=>$siguiente['cuenta'],'actividad'=>$actividad]) }}">Siguiente propuesta</a>@endif
<span class="text-muted">{{ $sugerencias->count() }} grupos sugeridos en esta cuenta · {{ $pendientes->count() }} cuentas candidatas sin resolver (rol y sede actuales)</span>
</div>
<div class="d-flex flex-wrap gap-2 mb-3">
@foreach(['pendientes'=>'Pendientes de unificación','coincidentes'=>'Domicilios coincidentes','todas'=>'Todas las partidas'] as $valor=>$etiqueta)
<a class="btn btn-sm {{ $filtro===$valor?'btn-primary':'btn-outline-secondary' }}" href="{{ route('archivo.unificacion.impuestos.index',['modo'=>'documental','rol'=>$rol,'cuenta'=>$cuenta,'filtro'=>$valor,'actividad'=>$actividad]) }}">{{ $etiqueta }} ({{ $valor==='pendientes'?count($clavesRevision):($valor==='coincidentes'?count($exactas):$estadoPartidas->filter(fn($a)=>$actividad==='todos'||$a===$actividad)->count()) }})</a>
@endforeach
</div>
@if($filtro==='pendientes' && $visibles->isEmpty())<div class="alert alert-success">No hay partidas pendientes para esta actividad. Puede cambiar a Históricos, Sin vigencia confirmada o Todos.</div>@endif
<form id="doc-form" method="POST" action="{{ route('archivo.unificacion.impuestos.guardar') }}">
@csrf
<input type="hidden" name="actividad" value="{{ $actividad }}"><input type="hidden" name="modo" value="documental"><input type="hidden" name="rol" value="{{ $rol }}"><input type="hidden" name="cuenta" value="{{ $cuenta }}">
@include('vinculacion-fiscal.referencias-domicilios')
<div class="d-flex gap-2 flex-wrap mb-2">
<button type="button" id="doc-todas" class="btn btn-sm btn-outline-secondary">Seleccionar todas visibles</button>
<button type="button" id="doc-ninguna" class="btn btn-sm btn-outline-secondary">Limpiar selección</button>
@foreach($sugerencias as $dom=>$claves)
<button type="button" class="btn btn-sm btn-outline-primary doc-sugerencia" data-claves="{{ json_encode($claves) }}" data-dom="{{ $dom }}">{{ $dom }} ({{ count($claves) }})</button>
@endforeach
@foreach($revision as $dom=>$claves)
@if(str_starts_with($dom,'Revisar: ') && count(array_diff($claves,$visibles->keys()->all()))===0)
<button type="button" class="btn btn-sm btn-outline-warning doc-revisar" data-claves="{{ json_encode($claves) }}">{{ $dom }}</button>
@endif
@endforeach
@foreach($compartidas as $i=>$claves)
@if(count(array_diff($claves,$visibles->keys()->all()))===0)
<button type="button" class="btn btn-sm btn-outline-info doc-compartir" data-claves="{{ json_encode($claves) }}">Impuestos compartidos: {{ collect($claves)->map(fn($k)=>$resumenes[$k]['tipo'].' '.$resumenes[$k]['partida'])->implode(' / ') }}</button>
@endif
@endforeach
<span id="doc-contador" aria-live="polite"></span>
</div>
<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Seleccionar</th><th>Tipo / partida</th><th>Propietarios</th><th>Domicilios originales / propuesta</th><th>Inquilinos y distribución</th><th>Estado</th></tr></thead><tbody>
@php $grupoAnterior = null; @endphp
@forelse($visibles as $clave=>$g)
@php
    $e = $resumenes[$clave];
    $grupoActual = implode(' / ',array_unique(array_map(fn($d)=>\App\Services\AgrupadorFiscalFichaService::domicilio($d),$resumenRevision[$clave]['domicilios']))) ?: 'Sin domicilio';
    $inq = $g->filter(fn($x)=>$x->cuenta_inquilino_cobol ?? false)->unique(fn($x)=>json_encode([$x->fotografia,$x->cuenta_inquilino_cobol,$x->domicilio_inquilino,$x->porcentaje_cobol,$x->garantia_cobol]));
    $inqActual = $inq->filter(fn($x)=>$x->fotografia===$fotoActual && $estadosActividad->get($x->cuenta_inquilino_cobol)==='activos');
    $inqOtros = $inq->reject(fn($x)=>$inqActual->containsStrict($x));
    $obs = $observaciones[$clave];
@endphp
@if($grupoAnterior !== $grupoActual)
<tr class="table-secondary"><th colspan="6">{{ $grupoActual }}</th></tr>
@php $grupoAnterior = $grupoActual; @endphp
@endif
<tr><td>@if(!$e['inmuebles'] && !isset($ocupadas[$clave]))@if(in_array($clave,$clavesCompartidas,true))<input type="hidden" name="firmas_compartidas[{{ $clave }}]" value="{{ \App\Services\UnificacionDocumentalFiscalService::firmaCompartida($g) }}">@endif<input class="doc-seleccion" data-clave="{{ $clave }}" type="checkbox" @checked(in_array($clave,array_keys((array)old('seleccion',[])),true)) name="seleccion[{{ $clave }}]" value="{{ $e['firma'] }}" data-domicilio="{{ \App\Services\AgrupadorFiscalFichaService::domicilio($resumenRevision[$clave]['domicilios'][0]??'') }}" aria-label="Seleccionar {{ $e['partida'] }}">@endif</td>
<td><strong>{{ $e['tipo'] }} {{ $e['partida'] }}</strong></td><td>@forelse($propietarios[$clave] as $prop)<div><strong>{{ $formatoCuenta($prop) }}</strong>@foreach($referencias['PROPIETARIO|'.$prop]??[] as $ref)<div><a href="{{ route('clientes-maestro.show',['cliente'=>$ref->cliente_id]) }}" target="_blank" rel="noopener">{{ $ref->nombre }}</a></div>@endforeach</div>@empty — @endforelse</td>
<td>@foreach($resumenRevision[$clave]['domicilios'] as $dom)<div>{{ $dom }}</div><small class="text-muted">→ {{ \App\Services\AgrupadorFiscalFichaService::domicilio($dom) }}</small>@endforeach
@if(array_diff($e['domicilios'],$resumenRevision[$clave]['domicilios']))<details><summary class="small">Otros domicilios documentales históricos</summary>@foreach(array_diff($e['domicilios'],$resumenRevision[$clave]['domicilios']) as $dom)<div>{{ $dom }}</div>@endforeach</details>@endif</td>
<td>
<div class="small mb-1">Distribución vigente: <strong>{{ $obs['activo']===null?'No determinada':number_format($obs['activo'],2,',','.').'%' }}</strong></div>
@if($obs['activo']!==null && $obs['activo']>100)<div class="text-danger">Revisar: distribución vigente superior al 100%.</div>@endif
@forelse($inqActual as $x)
@include('vinculacion-fiscal.distribucion-documental',['x'=>$x,'detalleTecnico'=>false])
@empty<div class="small text-muted">Sin distribución vigente confirmada.</div>@endforelse
<details class="mt-2"><summary class="small text-muted">Ver antecedentes y detalles técnicos</summary>
<div class="small text-muted">{{ $g->where('fotografia',$fotoActual)->pluck('domicilio_fiscal')->filter()->isNotEmpty()?'MAEPART presente en última foto':'Sin MAEPART en última foto' }} · {{ $fotoActual ?? 'Sin fotografía' }}</div>
<div class="small">Total IMPACAR observado (cuentas de esta consulta): <strong>{{ $obs['total']===null?'No determinado':number_format($obs['total'],2,',','.').'%' }}</strong></div>
@if($obs['incierto'])<div class="text-warning">Hay actividad o porcentajes sin confirmar.</div>@endif
@foreach($inqActual as $x)
@include('vinculacion-fiscal.distribucion-documental',['x'=>$x,'detalleTecnico'=>true])
@endforeach
@if($inqOtros->isNotEmpty())
<div class="small fw-semibold mt-2">Antecedentes y actividad no confirmada ({{ $inqOtros->count() }} observaciones)</div>
@foreach($inqOtros->groupBy('fotografia') as $foto=>$filas)<div class="small fw-semibold mt-2">{{ $foto }}</div>@foreach($filas as $x)@include('vinculacion-fiscal.distribucion-documental',['x'=>$x,'detalleTecnico'=>true])@endforeach @endforeach
@endif
</details>
</td>
<td>@if($e['inmuebles']) Física #{{ implode(' / #',$e['inmuebles']) }} @else Sin vínculo físico @endif @if(isset($reflejadas[$clave]) && $reflejadas[$clave]['decision']==='COMPARTIR')<div class="badge text-bg-info">Impuestos compartidos #{{ $reflejadas[$clave]['id'] }}</div><div>{{ $reflejadas[$clave]['domicilio'] }}</div>@if(isset($reflejadas[$clave]['cuenta_propietario']))<a href="{{ route('archivo.unificacion.impuestos.index',['modo'=>'documental','rol'=>'PROPIETARIO','cuenta'=>$reflejadas[$clave]['cuenta_propietario'],'filtro'=>'todas']) }}">Ver decisión del propietario</a>@endif @elseif(isset($ocupadas[$clave]))<div>Decisión #{{ $ocupadas[$clave] }}</div>@elseif(in_array($clave,$clavesCompartidas,true))<div class="badge text-bg-info">Posible impuesto compartido</div>@endif</td></tr>
@empty<tr><td colspan="6">Sin partidas para este filtro.</td></tr>@endforelse
</tbody></table></div>
<div class="card p-3 mb-3" id="doc-decision">
<label class="form-label" for="doc-domicilio">Domicilio común de referencia (editable; obligatorio para unificar o compartir)</label><input class="form-control mb-2" id="doc-domicilio" name="domicilio" maxlength="220" value="{{ old('domicilio') }}">
<label class="form-label">Fundamento de la decisión</label><textarea name="motivo" class="form-control mb-2" minlength="15" maxlength="2000" required>{{ old('motivo') }}</textarea>
<label class="mb-2"><input type="checkbox" name="confirmar" value="1" required> Revisé las cuentas, partidas y domicilios. Confirmo una decisión exclusivamente documental.</label>
<div class="d-flex gap-2 flex-wrap"><label><input type="checkbox" name="continuar" value="1"> Continuar a la siguiente propuesta después de guardar</label><button class="btn btn-success" name="decision" value="UNIFICAR">Unificar seleccionadas</button>@if($rol==='PROPIETARIO')<button class="btn btn-info" name="decision" value="COMPARTIR">Confirmar impuestos compartidos</button>@endif<button class="btn btn-outline-secondary" name="decision" value="SEPARAR">Mantener seleccionadas separadas</button></div>
</div></form>
<h2 class="h5 mt-4">Historial de decisiones de esta cuenta</h2>
@forelse($historial as $d)
<details class="card p-2 mb-2"><summary>#{{ $d->id }} · {{ $d->decision }} · {{ $d->domicilio }} · {{ $d->revertido_at ? 'Revertida' : ($vigentes[$d->id]?'Vigente':'Requiere revisión: evidencia modificada') }}</summary>
<p>{{ $d->created_at ? \Illuminate\Support\Carbon::parse($d->created_at)->format('d/m/Y H:i:s') : '—' }} · Usuario #{{ $d->usuario_id }} · {{ $d->motivo }}</p>
@foreach(json_decode($d->evidencia,true) as $e)<div>{{ $e['tipo'] }} {{ $e['partida'] }} — {{ implode(' / ',$e['domicilios']) }}</div>
@foreach($e['unidades']??[] as $cta=>$unidad)<div class="small ms-3">{{ $formatoCuenta($cta) }} · {{ $unidad }} · {{ number_format(($e['reparto_observado'][$cta]['centesimas']??0)/100,2,',','.') }}% · reparto observado en {{ $e['fotografia_compartida'] }}</div>@endforeach
@endforeach
@if($d->revertido_at)<p>Revertida: {{ $d->revertido_at ? \Illuminate\Support\Carbon::parse($d->revertido_at)->format('d/m/Y H:i:s') : '—' }} · Usuario #{{ $d->usuario_reversion_id }} · {{ $d->motivo_reversion }}</p>@else
<form class="mt-2" method="POST" action="{{ route('archivo.unificacion.impuestos.guardar') }}">@csrf
<input type="hidden" name="actividad" value="{{ $actividad }}"><input type="hidden" name="modo" value="documental"><input type="hidden" name="rol" value="{{ $rol }}"><input type="hidden" name="cuenta" value="{{ $cuenta }}"><input type="hidden" name="decision" value="REVERTIR"><input type="hidden" name="resolucion" value="{{ $d->id }}">
<input class="form-control mb-2" name="motivo" placeholder="Fundamento de reversión" minlength="15" maxlength="2000" required><label><input type="checkbox" name="confirmar" value="1" required> Confirmo revertir esta decisión documental.</label> <button class="btn btn-sm btn-outline-danger">Revertir</button></form>@endif
</details>
@empty<p class="text-muted">No hay decisiones registradas.</p>@endforelse
<script>
(()=>{
 const form=document.getElementById('doc-form'), input=document.getElementById('doc-domicilio');
 const motivo=form.querySelector('[name="motivo"]'), boxes=[...form.querySelectorAll('.doc-seleccion')];
 const sugerencias=[...form.querySelectorAll('.doc-sugerencia')];
 const contador=document.getElementById('doc-contador');
 const confirmar=form.querySelector('[name="confirmar"]');
 [input,motivo].forEach(x=>x.addEventListener('input',()=>confirmar.checked=false));
 const compartidas=[...form.querySelectorAll('.doc-compartir')];
 const contar=()=>{const ks=boxes.filter(b=>b.checked).map(b=>b.dataset.clave),n=ks.length;contador.textContent=n+' seleccionadas';const admite=compartidas.some(b=>ks.every(k=>JSON.parse(b.dataset.claves).includes(k)));form.querySelectorAll('button[name="decision"]').forEach(b=>b.disabled=b.value==='COMPARTIR'?n<1||!admite:n<2||(b.value==='UNIFICAR'&&compartidas.some(c=>ks.some(k=>JSON.parse(c.dataset.claves).includes(k)))));};
 compartidas.forEach(b=>b.addEventListener('click',()=>{const ks=JSON.parse(b.dataset.claves);boxes.forEach(x=>x.checked=ks.includes(x.dataset.clave));input.value='';motivo.value='Partidas compartidas por distintas unidades; reparto COBOL revisado por el usuario.';confirmar.checked=false;input.focus();contar();}));
 document.getElementById('doc-decision').hidden=boxes.length<2 && !(boxes.length===1 && compartidas.length>0);
 const sugerir=b=>{const claves=JSON.parse(b.dataset.claves);boxes.forEach(x=>x.checked=claves.includes(x.dataset.clave));input.value=b.dataset.dom;motivo.value='Coincidencia de domicilio documental normalizado, revisada por el usuario.';form.querySelector('[name="confirmar"]').checked=false;contar();};
 form.querySelectorAll('.doc-revisar').forEach(b=>b.addEventListener('click',()=>{const ks=JSON.parse(b.dataset.claves);boxes.forEach(x=>x.checked=ks.includes(x.dataset.clave));input.value='';motivo.value='';confirmar.checked=false;contar();}));
 sugerencias.forEach(b=>b.addEventListener('click',()=>sugerir(b)));
 form.querySelectorAll('.doc-referencia').forEach(b=>b.addEventListener('click',()=>{input.value=b.dataset.dom;motivo.value='Referencia documental del maestro: inmueble #'+b.dataset.inmueble+(b.dataset.contrato?' / contrato #'+b.dataset.contrato:'')+'. No implica vinculación física.';confirmar.checked=false;input.focus();}));
 boxes.forEach(b=>b.addEventListener('change',()=>{confirmar.checked=false;contar();}));
 document.getElementById('doc-todas').addEventListener('click',()=>{boxes.forEach(b=>b.checked=true);form.querySelector('[name="confirmar"]').checked=false;contar();});
 document.getElementById('doc-ninguna').addEventListener('click',()=>{boxes.forEach(b=>b.checked=false);form.querySelector('[name="confirmar"]').checked=false;contar();});
 if(sugerencias.length===1 && !boxes.some(b=>b.checked) && !input.value && !motivo.value) sugerir(sugerencias[0]);
 contar();
})();
</script>
@endif
</div>
@endsection
