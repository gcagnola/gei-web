@extends('layouts.app')
@section('title','Vinculación fiscal de inmuebles')
@section('page-title','Vinculación fiscal de inmuebles')
@section('content')
<div class="container-fluid py-3">
<h1 class="h4">Vinculación fiscal de inmuebles</h1>
@include('vinculacion-fiscal.pestanas', ['modoFiscal'=>'fisica'])
<p class="text-muted">La vinculación física es complementaria. Todas las partidas siguen disponibles en las consultas por cuenta COBOL.</p>
<div class="row g-2 mb-3">
@foreach(['Claves fiscales'=>$totales['total'],'Asociadas por cuenta COBOL'=>$totales['asociadas'],'Sin cuenta en origen'=>$totales['sin_cuenta'],'Cuenta no identificada'=>$totales['no_identificadas'],'Con inmueble identificado'=>$totales['total']-$totales['pendientes'],'Candidatas sugeridas'=>$totales['sugeridas']] as $label=>$n)
<div class="col"><div class="card p-2"><small>{{ $label }}</small><strong>{{ number_format($n,0,',','.') }}</strong></div></div>
@endforeach
</div>
@if(session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
<form class="d-flex flex-wrap gap-2 mb-3" method="GET">
<input class="form-control w-auto flex-grow-1" name="buscar" value="{{ $buscar['buscar']??'' }}" placeholder="Partida, cuenta, cliente o domicilio fiscal">
<select class="form-select w-auto" name="pendientes">@foreach(['3'=>'Candidatas sugeridas','1'=>'Sin vínculo físico (incluye LOCADORES VARIOS)','0'=>'Todas','2'=>'Vinculadas'] as $v=>$t)<option value="{{ $v }}" @selected((string)($buscar['pendientes']??'3')===(string)$v)>{{ $t }}</option>@endforeach</select>
<select class="form-select w-auto" name="sede"><option value="">Ambas sedes</option>@foreach(['1'=>'Santa Fe','2'=>'Santo Tomé'] as $v=>$t)<option value="{{ $v }}" @selected((string)($buscar['sede']??'')===(string)$v)>{{ $t }}</option>@endforeach</select>
<select class="form-select w-auto" name="tipo_filtro"><option value="">Todos los tipos</option>@foreach(['AL','CL','CR','II','PV','SS','TM'] as $t)<option @selected(($buscar['tipo_filtro']??'')===$t)>{{ $t }}</option>@endforeach</select>
<button class="btn btn-primary">Buscar</button><a class="btn btn-outline-secondary" href="{{ route('archivo.unificacion.impuestos.index') }}">Limpiar</a><a class="btn btn-outline-secondary" href="{{ route('inmuebles.impuestos.inventario') }}">Inventario fiscal</a>
</form>
<div class="card p-3 mb-3">
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2"><strong>Vinculación física complementaria</strong><a class="btn btn-outline-primary" href="{{ route('archivo.unificacion.impuestos.index',array_merge(request()->except('pagina_grupos'),['global'=>1])) }}">Calcular candidatos de todo el inventario</a></div>
@if($global !== null)
<p class="small text-muted mt-2">Resultado global, independiente de los filtros de la grilla inferior. Solo se incluyen en el lote las sugerencias inequívocas según las reglas de conciliación.</p>
<div class="d-flex flex-wrap gap-3 mb-2">@foreach($global['conteo'] as $estado=>$cantidad)<span>{{ $estado }}: <strong>{{ number_format($cantidad,0,',','.') }}</strong></span>@endforeach</div>
<p>{{ count($global['grupos']) }} inmuebles con partidas sugeridas.</p>
@if($gruposGlobal->count())
<form id="fiscal-masivo" method="POST" action="{{ route('archivo.unificacion.impuestos.guardar') }}">@csrf
<input type="hidden" name="masivo" value="1">
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Seleccionar grupo</th><th>Inmueble</th><th>Partidas sugeridas</th></tr></thead><tbody>
@foreach($gruposGlobal as $g)
<tr><td><input type="checkbox" class="fiscal-grupo" aria-label="Seleccionar grupo {{ $g['inmueble']->id }}"></td><td>#{{ $g['inmueble']->id }} — {{ $g['inmueble']->domicilio }} <small>{{ $g['inmueble']->estado }}</small></td><td>
@foreach($g['claves'] as $k)<label class="me-3"><input type="checkbox" name="seleccion[]" class="fiscal-masiva" value="{{ json_encode($k+['inmueble_id'=>(int)$g['inmueble']->id]) }}"> {{ $k['sucursal_cobol']==='1'?'SF':'ST' }} {{ $k['tipo'] }} · {{ $k['partida'] }}</label>@endforeach
</td></tr>
@endforeach
</tbody></table></div>
<div class="d-flex flex-wrap align-items-center gap-2"><button type="button" id="fiscal-todos" class="btn btn-outline-secondary">Seleccionar grupos de esta página</button><strong id="fiscal-cantidad">0 partidas seleccionadas</strong></div>
<label class="form-label mt-2">Fundamento documental de las partidas seleccionadas</label><textarea name="motivo" class="form-control mb-2" minlength="15" maxlength="2000" required></textarea>
<label><input type="checkbox" name="confirmar" value="1" required> Revisé los destinos, la identidad física y la sede de todas las partidas seleccionadas.</label>
<button class="btn btn-success ms-2">Registrar lote confirmado (máx. 100 partidas)</button>
</form>
{{ $gruposGlobal->links('components.paginacion-fiscal') }}
@endif
@endif
</div>
<p class="small text-muted">{{ $filas->total() }} resultados. Ordenados por cuenta de propietario. Seleccione partidas sugeridas para el mismo inmueble y confirme documentalmente.</p>
<form id="lote-fiscal" method="POST" action="{{ route('archivo.unificacion.impuestos.guardar') }}">@csrf
<input type="hidden" name="retorno_buscar" value="{{ $buscar['buscar']??'' }}">
<div class="card p-2 mb-3"><div class="d-flex flex-wrap align-items-center gap-2"><strong>Vinculación conjunta</strong><label for="lote-id">Inmueble ID</label><input class="form-control w-auto" id="lote-id" name="inmueble_id" type="number" min="1" required><input class="form-control flex-grow-1" style="min-width:240px;width:auto" name="motivo" placeholder="Fundamento documental (mín. 15 caracteres)" minlength="15" maxlength="2000" required><label><input type="checkbox" name="confirmar" value="1" required> Confirmo identidad física y sede</label><button class="btn btn-success">Vincular seleccionadas</button></div></div>
</form>
<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Seleccionar</th><th>Sede</th><th>Tipo / partida</th><th>Propietarios</th><th>Domicilio fiscal</th><th>Inquilinos</th><th>Asociación fiscal / física</th><th>Detalle</th></tr></thead><tbody>
@foreach($filas as $fila)
@php($d = $detalles[$loop->index])
@php($n = $loop->index)
<tr>
<td>@if(!$d['vinculo'] && $d['sugerido'])<input form="lote-fiscal" type="checkbox" name="lote[]" value="{{ json_encode(['tipo'=>$fila->tipo,'partida'=>$fila->partida,'sucursal_cobol'=>(string)$fila->sucursal_cobol]) }}" data-inmueble="{{ $d['sugerido'] }}" class="fiscal-seleccion" aria-label="Seleccionar {{ $fila->partida }}">@endif</td>
<td>{{ (string)$fila->sucursal_cobol==='1'?'SF':'ST' }}</td><td><strong>{{ $fila->tipo }} · {{ $fila->partida }}</strong></td>
<td>@foreach($d['mae']->pluck('cuenta_propietario_cobol')->unique() as $cta)<div>{{ $d['nombres'][$cta]??'' }} <small>{{ $cta }}</small></div>@endforeach</td>
<td>{{ $d['mae']->pluck('domicilio_fiscal')->filter()->unique()->implode(' / ') ?: '—' }}</td>
<td>{{ $d['dist']->pluck('cuenta_inquilino_cobol')->unique()->count() }}</td>
<td><div class="small">{{ $d['estadoFiscal'] }}</div><span class="badge {{ $d['vinculo']?'bg-success':($d['sugerido']?'bg-info text-dark':'bg-secondary') }}">{{ $d['clasificacion'] }}</span>@if($d['vinculo']) #{{ $d['vinculo']->inmueble_id }}@elseif($d['sugerido'] || $d['prioritario'])<div>#{{ $d['sugerido']??$d['prioritario'] }} — {{ $d['candidatos']->firstWhere('id',$d['sugerido']??$d['prioritario'])->domicilio??'' }}</div>@endif</td>
<td><button type="button" class="btn btn-sm btn-outline-primary" onclick="document.getElementById('fiscal-det-{{ $n }}').showModal()">Ver detalle</button></td></tr>
@endforeach
</tbody></table></div>{{ $filas->links('components.paginacion-fiscal') }}
@foreach($filas as $fila)
@php($d = $detalles[$loop->index])
@php($n = $loop->index)
<dialog id="fiscal-det-{{ $n }}" style="width:min(950px,94vw);max-height:85vh;overflow:auto;border:1px solid #bbb;border-radius:8px;padding:1rem">
<div class="d-flex justify-content-between"><h2 class="h5">{{ $fila->tipo }} · {{ $fila->partida }} · Sede {{ $fila->sucursal_cobol }}</h2><button type="button" class="btn btn-sm btn-outline-secondary" onclick="this.closest('dialog').close()">Cerrar</button></div>
<p>{{ $d['estadoFiscal'] }} · {{ $d['clasificacion'] }}</p>
<h3 class="h6">MAEPART</h3>@forelse($d['mae'] as $p)<div>{{ $p->cuenta_propietario_cobol }} — {{ $d['nombres'][$p->cuenta_propietario_cobol]??'' }} — {{ $p->domicilio_fiscal }} (#{{ $p->id }})</div>@empty<p>Sin MAEPART</p>@endforelse
<h3 class="h6 mt-3">IMPACAR</h3>@forelse($d['dist'] as $x)<div>{{ $x->cuenta_inquilino_cobol }} — {{ $d['nombres'][$x->cuenta_inquilino_cobol]??'' }} — {{ $x->porcentaje_cobol }}% — {{ $x->garantia_cobol }} (#{{ $x->id }})</div>@empty<p>Sin IMPACAR</p>@endforelse
<h3 class="h6 mt-3">NOVPART</h3>@forelse($d['nov'] as $x)<div>#{{ $x->id }} · Cuota {{ $x->cuota }} · $ {{ $x->importe }} · Vto. {{ $x->fecha_vencimiento_cobol }}</div>@empty<p>Sin NOVPART</p>@endforelse
@if($d['vinculo'])<div class="alert alert-info">Vinculada a #{{ $d['vinculo']->inmueble_id }}. No se sobrescriben vínculos.</div>
@elseif($d['inconsistente'] || $d['candidatos']->isEmpty())<div class="alert alert-warning">Sin candidato físico utilizable. La consulta fiscal por cuenta permanece disponible.</div>
@else
<form method="POST" action="{{ route('archivo.unificacion.impuestos.guardar') }}">@csrf
<input type="hidden" name="tipo" value="{{ $fila->tipo }}"><input type="hidden" name="partida" value="{{ $fila->partida }}"><input type="hidden" name="sucursal_cobol" value="{{ $fila->sucursal_cobol }}"><input type="hidden" name="retorno_buscar" value="{{ $buscar['buscar']??'' }}">
<label class="form-label mt-3">Inmueble candidato (verificar identidad y sede)</label>
<input class="form-control mb-2" placeholder="Filtrar candidatos por domicilio o ID" oninput="const q=this.value.toLowerCase(); for(const o of this.nextElementSibling.options){o.hidden=!!o.value &amp;&amp; !o.text.toLowerCase().includes(q)}">
<select class="form-select mb-2" name="inmueble_id" required><option value="">Seleccionar</option>@foreach($d['candidatos'] as $i)<option value="{{ $i->id }}" @selected(($d['sugerido']??$d['prioritario'])===(int)$i->id)>#{{ $i->id }} — {{ $i->domicilio }} — {{ $i->estado }} — {{ $i->motivo }}</option>@endforeach</select>
@if($d['prioritario'])<div class="alert alert-warning py-2">Existe un candidato físico no corroborado. La vinculación es opcional y no afecta la consulta fiscal por cuenta.</div>@endif
<label>Fundamento documental</label><textarea name="motivo" class="form-control mb-2" minlength="15" maxlength="2000" required></textarea><label><input type="checkbox" name="confirmar" value="1" required> Confirmo identidad física y sede</label><button class="btn btn-success ms-2">Registrar vínculo</button></form>
@endif
</dialog>
@endforeach
</div>
<script>
(()=>{const f=document.getElementById('lote-fiscal'), id=document.getElementById('lote-id'), boxes=[...document.querySelectorAll('.fiscal-seleccion')];function sync(){const selected=boxes.filter(b=>b.checked);if(selected.length){id.value=selected[0].dataset.inmueble;boxes.forEach(b=>b.disabled=!b.checked && b.dataset.inmueble!==id.value);}else{boxes.forEach(b=>b.disabled=false);id.value='';}}boxes.forEach(b=>b.addEventListener('change',sync));f.addEventListener('submit',e=>{if(!boxes.some(b=>b.checked)){e.preventDefault();alert('Seleccione al menos una partida sugerida.');}});})();
(()=>{const f=document.getElementById('fiscal-masivo');if(!f)return;const boxes=[...f.querySelectorAll('.fiscal-masiva')], groups=[...f.querySelectorAll('.fiscal-grupo')];function sync(){document.getElementById('fiscal-cantidad').textContent=boxes.filter(b=>b.checked).length+' partidas seleccionadas';groups.forEach(g=>{const a=[...g.closest('tr').querySelectorAll('.fiscal-masiva')];g.checked=a.every(b=>b.checked);g.indeterminate=!g.checked&&a.some(b=>b.checked);});}groups.forEach(g=>g.addEventListener('change',()=>{g.closest('tr').querySelectorAll('.fiscal-masiva').forEach(b=>b.checked=g.checked);sync();}));boxes.forEach(b=>b.addEventListener('change',sync));document.getElementById('fiscal-todos').addEventListener('click',()=>{const marcar=!boxes.every(b=>b.checked);boxes.forEach(b=>b.checked=marcar);sync();});f.addEventListener('submit',e=>{const n=boxes.filter(b=>b.checked).length;if(n<1||n>100){e.preventDefault();alert('Seleccione entre 1 y 100 partidas.');}});})();
</script>
@endsection
