@extends('layouts.app')
@section('title','Inventario de impuestos y servicios')
@section('page-title','Impuestos y servicios')
@section('content')
@php
    $ruta = 'inmuebles.impuestos.inventario';
    $num = fn($n) => number_format($n,0,',','.');
    $importe = fn($n) => $n === null ? '—' : '$ '.number_format((float)$n,2,',','.');
    $fecha = static function($v) { $s=trim((string)$v); return preg_match('/^[0-9]{8}$/',$s) && checkdate((int)substr($s,2,2),(int)substr($s,0,2),(int)substr($s,4,4)) ? substr($s,0,2).'/'.substr($s,2,2).'/'.substr($s,4,4) : ($s === '00000000' || $s === '' ? '—' : $s); };
    $key = fn($r) => json_encode([$r->tipo,$r->partida,(string)$r->sucursal_cobol]);
    $catalogoFiscal = app(\App\Services\CatalogoImpuestosService::class);
    $nombreTipo = fn($t) => $catalogoFiscal->nombre($t);
    $manual = ($f['vista'] ?? '') === 'servicios';
@endphp
<div class="container-fluid py-3">
    <h1 class="h4">Inventario de impuestos y servicios</h1>
    <p class="text-muted small">Consulta documental de todas las fuentes COBOL y servicios registrados. No acredita deuda, pago ni responsabilidad contractual. Indicadores globales, sin filtros.</p>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <div class="row g-2 mb-3">
        @foreach(['claves'=>'Partidas fiscales','asociadas'=>'Asociadas por cuenta COBOL','servicios'=>'Servicios registrados','boletas'=>'Boletas registradas'] as $k=>$label)
            <div class="col-6 col-lg"><div class="card shadow-sm border-0"><div class="card-body py-2"><div class="small text-muted">{{ $label }}</div><div class="fs-5 fw-semibold">{{ $num($resumen[$k]) }}</div></div></div></div>
        @endforeach
    </div>
    <details class="mb-3 small"><summary>Indicadores técnicos de importación</summary>
        <div class="d-flex flex-wrap gap-3 mt-2">
            @foreach(['sin_cuenta'=>'Sin cuenta en origen','no_identificadas'=>'Cuenta no identificada','vinculadas'=>'Con inmueble identificado','maepart'=>'MAEPART','impacar'=>'IMPACAR','novpart'=>'NOVPART','servicios_fiscales'=>'Servicios fiscales'] as $k=>$label)
                <span>{{ $label }}: <strong>{{ $num($resumen[$k]) }}</strong></span>
            @endforeach
        </div>
    </details>
    <div class="mb-3 d-flex gap-2">
        <a class="btn btn-outline-primary" href="{{ route($ruta,['vista'=>'agenda']) }}">Vencimientos y pagos</a>
        <a class="btn {{ !$manual?'btn-primary':'btn-outline-primary' }}" href="{{ route($ruta,['vista'=>'cobol']) }}">Partidas fiscales</a>
        <a class="btn {{ $manual?'btn-primary':'btn-outline-primary' }}" href="{{ route($ruta,['vista'=>'servicios']) }}">Servicios y boletas registrados</a>
        <a class="btn btn-outline-secondary" href="{{ route('inmuebles.maestro.index') }}">Inmuebles</a>
        <a class="btn btn-outline-secondary" href="{{ route('archivo.unificacion.impuestos.index') }}">Vinculación física (administración)</a>
    </div>
    <form method="GET" action="{{ route($ruta) }}" class="card card-body border-0 shadow-sm mb-3">
        <div class="row g-2 align-items-end">
            <div class="col-md-4"><label class="form-label">Buscar</label><input class="form-control" name="buscar" value="{{ $f['buscar'] ?? '' }}" placeholder="{{ $manual?'Partida, cuenta, prestador o domicilio':'Partida, cuenta, nombre o domicilio fiscal' }}"></div>
            @if($manual)<input type="hidden" name="vista" value="servicios">
            @foreach(['sede'=>['1'=>'Santa Fe','2'=>'Santo Tomé'],'tipo'=>$tipos->mapWithKeys(fn($t)=>[$t=>$nombreTipo($t)])->sort()->all()] as $campo=>$opciones)
                <div class="col-6 col-md"><label class="form-label">{{ ucfirst($campo) }}</label><select class="form-select" name="{{ $campo }}"><option value="">Todas/os</option>@foreach($opciones as $v=>$label)<option value="{{ $v }}" @selected((string)($f[$campo]??'')===(string)$v)>{{ $label }}</option>@endforeach</select></div>
            @endforeach
            @else
            <input type="hidden" name="vista" value="cobol">
            @foreach(['sede'=>['1'=>'Santa Fe','2'=>'Santo Tomé'],'tipo'=>$tipos->mapWithKeys(fn($t)=>[$t=>$nombreTipo($t)])->sort()->all(),'garantia'=>['G'=>'Garantizado','N'=>'No garantizado'],'vinculo'=>['SI'=>'Con vínculo','NO'=>'Sin vínculo'],'locadores'=>['SI'=>'Solo LOCADORES VARIOS','NO'=>'Excluir LOCADORES VARIOS'],'fuente'=>['maepart'=>'MAEPART','impacar'=>'IMPACAR','novpart'=>'NOVPART']] as $campo=>$opciones)
                <div class="col-6 col-md"><label class="form-label">{{ $campo === 'locadores' ? 'Locadores varios' : ucfirst($campo) }}</label><select class="form-select" name="{{ $campo }}"><option value="">Todas/os</option>@foreach($opciones as $v=>$label)<option value="{{ $v }}" @selected((string)($f[$campo]??'')===(string)$v)>{{ $label }}</option>@endforeach</select></div>
            @endforeach
            @endif
            <div class="col-auto"><button class="btn btn-primary">Buscar</button> <a class="btn btn-outline-secondary" href="{{ route($ruta,$manual?['vista'=>'servicios']:['vista'=>'cobol']) }}">Limpiar</a></div>
        </div>
    </form>
    @if($manual)
        <div class="small mb-2">{{ $num($servicios->total()) }} servicios encontrados</div>
        @forelse($servicios as $s)
            <div class="card mb-2"><div class="card-body"><strong>{{ $catalogoFiscal->nombre($s->tipo ?? null, $s->prestador) }} · {{ $s->identificador_externo }}</strong> · {{ $s->domicilio ?? $s->domicilios_fiscales ?? 'Sin domicilio informado' }} · {{ [1=>'Santa Fe',2=>'Santo Tomé'][$s->sucursal_cobol] ?? 'Servicio manual' }} · {{ $s->origen }} · {{ $s->activo?'Registro habilitado':'Registro inactivo' }} @if($s->prestador_id === null)<span class="badge text-bg-secondary">Prestador sin homologar</span>@endif
            @if($s->inmueble_id)<a href="{{ route('inmuebles.impuestos.index',['inmueble'=>$s->inmueble_id]) }}">Ficha inmueble #{{ $s->inmueble_id }}</a>@else<span class="text-muted">Sin vínculo físico</span>@endif
            <details class="mt-2" @if(!empty($f['servicio'])) open @endif><summary>{{ $s->cantidad_boletas }} boletas registradas</summary>
            @foreach($boletas->get($s->id,collect()) as $b)<div class="border-top py-1">{{ $b->periodo }} · cuota {{ $b->cuota }} · {{ $importe($b->importe) }} · vencimiento {{ $b->vencimiento ? \Illuminate\Support\Carbon::parse($b->vencimiento)->format('d/m/Y') : '—' }} · Prestador: {{ $b->estado_prestador }} · GeI: {{ $b->estado_gei }} @if($b->ruta_pdf)<a target="_blank" rel="noopener" href="{{ route('inmuebles.impuestos.inventario.boletas.pdf',['servicio'=>$s->id,'boleta'=>$b->id]) }}">PDF</a>@endif
                @if(config('fiscal.operaciones_autonomas',false))
                <div class="my-2"><a class="btn btn-outline-primary btn-sm" href="{{ route('inmuebles.impuestos.inventario.distribucion',['servicio'=>$s->id,'boleta'=>$b->id]) }}">Distribución de la boleta</a></div>
                @endif
                @include('inventario-fiscal.partials.pagos-boleta', ['b'=>$b,'s'=>$s,'pagos'=>$pagosPorBoleta->get($b->id,collect())])
            </div>@endforeach
            </details>
            @if(config('fiscal.operaciones_autonomas',false) || config('fiscal.impuestos_garantizados_autonomos',false))
            <details class="mt-2"><summary>Cargar boleta</summary>
                <form method="POST" class="mt-2" enctype="multipart/form-data" action="{{ route('inmuebles.impuestos.inventario.boletas.store',['servicio'=>$s->id]) }}">
                    @csrf
                    <div class="row g-2">
                        <div class="col-6"><label class="form-label">Período fiscal (AAAAMM)</label><input name="periodo" class="form-control" required maxlength="6" placeholder="202611"></div>
                        <div class="col-6"><label class="form-label">Cuota (0 si no aplica)</label><input name="cuota" class="form-control" type="number" min="0" max="99" value="0" required></div>
                        <div class="col-6"><label class="form-label">Importe ($)</label><input name="importe" class="form-control" type="number" min="0" step="0.01" required></div>
                        <div class="col-6"><label class="form-label">Vencimiento</label><input name="vencimiento" class="form-control" type="date"></div>
                        <div class="col-12"><label class="form-label">Número de boleta (si figura)</label><input name="numero_boleta" class="form-control" maxlength="100"></div>
                        <div class="col-6"><label class="form-label">Período desde</label><input name="periodo_desde" class="form-control" type="date"></div>
                        <div class="col-6"><label class="form-label">Período hasta</label><input name="periodo_hasta" class="form-control" type="date"></div>
                        <div class="col-12"><label class="form-label">PDF de la boleta (opcional)</label><input name="pdf" type="file" accept="application/pdf" class="form-control"></div>
                        <div class="col-12"><label class="form-label">Observaciones</label><textarea name="observaciones" rows="2" class="form-control"></textarea></div>
                    </div>
                    <button class="btn btn-primary btn-sm mt-3">Guardar boleta sin contabilizar</button>
                </form>
            </details>
            @endif
            </div></div>
        @empty<p>Sin servicios para esta búsqueda.</p>@endforelse
        {{ $servicios->links('components.paginacion-fiscal') }}
    @else
        @if(!empty($f['detalle']))<div class="mb-2"><a href="{{ route($ruta) }}">Volver al inventario</a></div>@endif
        <div class="small mb-2">{{ $num($filas->total()) }} claves fiscales encontradas. Los antecedentes no se suman entre fotografías.</div>
        <div class="table-responsive bg-white rounded shadow-sm mb-3">
        <table class="table table-sm table-hover align-middle small mb-0">
            <thead class="table-light"><tr><th>Sede</th><th>Impuesto / partida</th><th>Domicilio fiscal</th><th>Propietarios registrados</th><th>Inquilinos / garantía</th><th>Importe nominal / vencimiento</th><th>Inmueble</th><th>Detalle</th></tr></thead>
            <tbody>
        @forelse($filas as $r)
            @php
                $p = $datos['maepart']->get($key($r),collect()); $d = $datos['impacar']->get($key($r),collect()); $n = $datos['novpart']->get($key($r),collect());
                $propietarios = $p->pluck('cuenta_propietario_cobol')->filter()->unique();
                $locadores = $propietarios->intersect(['12020010006','22020010004'])->isNotEmpty();
                $detalleId = 'fiscal-detalle-'.$loop->index;
            @endphp
            <tr>
                <td>{{ [1=>'SF',2=>'ST'][$r->sucursal_cobol] ?? $r->sucursal_cobol }}</td>
                <td><strong>{{ $nombreTipo($r->tipo) }}</strong><div>{{ $r->tipo }} · {{ $r->partida }}</div>@if($p->isEmpty())<span class="badge text-bg-secondary">Sin MAEPART</span>@endif</td>
                <td>{{ $p->pluck('domicilio_fiscal')->filter()->unique()->implode(' / ') ?: '—' }}</td>
                <td>@forelse($propietarios as $cuenta)
                    <div>@forelse($personas->get('PROPIETARIO|'.$cuenta,collect()) as $c)<a href="{{ route('clientes-maestro.show',['cliente'=>$c->id]) }}">{{ $c->nombre }}</a> @empty<span>Sin nombre asociado</span>@endforelse</div>
                    <div class="text-muted">{{ $cuenta }}</div>
                @empty — @endforelse
                @if($locadores)<span class="badge text-bg-info">LOCADORES VARIOS</span>@endif</td>
                <td>{{ $d->pluck('cuenta_inquilino_cobol')->filter()->unique()->count() }} registrados
                @foreach($d->pluck('garantia_cobol')->filter()->unique() as $g)<div>{{ ['G'=>'Garantizado','N'=>'No garantizado'][$g] ?? $g }}</div>@endforeach</td>
                <td>@forelse($n as $x)<div>{{ $importe($x->importe) }} · {{ $fecha($x->fecha_vencimiento_cobol) }}</div><div class="text-muted"><span title="{{ $x->fotografia }}">Captura #{{ $x->fotografia_id }}</span> · cuota {{ $x->cuota }}</div>@empty — @endforelse</td>
                <td>@if($r->inmueble_id)<a href="{{ route('inmuebles.impuestos.index',['inmueble'=>$r->inmueble_id]) }}">#{{ $r->inmueble_id }}</a>@else<span class="badge text-bg-secondary">Sin vínculo físico</span>@endif</td>
                <td><button type="button" class="btn btn-sm btn-outline-secondary" data-fiscal-detalle="{{ $detalleId }}">Ver detalle</button>
                    <template id="{{ $detalleId }}">
                        <h3 class="h5">{{ $nombreTipo($r->tipo) }} · {{ $r->partida }}</h3>
                        <p class="mb-1">Sede: {{ [1=>'Santa Fe',2=>'Santo Tomé'][$r->sucursal_cobol] ?? $r->sucursal_cobol }}</p>
                        <p class="mb-1">Domicilio fiscal: {{ $p->pluck('domicilio_fiscal')->filter()->unique()->implode(' / ') ?: 'Sin datos' }}</p>
                        <p>@if($r->inmueble_id) Inmueble: <a href="{{ route('inmuebles.impuestos.index',['inmueble'=>$r->inmueble_id]) }}">#{{ $r->inmueble_id }}</a> @else Sin vínculo físico @endif</p>
                        <h4 class="h6">Antecedentes: {{ $p->count() }} MAEPART / {{ $d->count() }} IMPACAR / {{ $n->count() }} NOVPART</h4>
                <div class="table-responsive"><table class="table table-sm small mb-2"><thead><tr><th>Fuente / ID</th><th>Fotografía</th><th>Cuenta / cliente</th><th>Detalle original</th></tr></thead><tbody>
                @foreach($p as $x)<tr><td>MAEPART #{{ $x->id }}</td><td><span title="{{ $x->fotografia }}">Captura #{{ $x->fotografia_id }}</span></td><td>{{ $x->cuenta_propietario_cobol }} @foreach($personas->get('PROPIETARIO|'.$x->cuenta_propietario_cobol,collect()) as $c)<a href="{{ route('clientes-maestro.show',['cliente'=>$c->id]) }}">{{ $c->nombre }}</a> @endforeach</td><td>{{ $x->domicilio_fiscal }} · Baja: {{ $x->baja }}</td></tr>@endforeach
                @foreach($d as $x)<tr><td>IMPACAR #{{ $x->id }}</td><td><span title="{{ $x->fotografia }}">Captura #{{ $x->fotografia_id }}</span></td><td>{{ $x->cuenta_inquilino_cobol }} @foreach($personas->get('INQUILINO|'.$x->cuenta_inquilino_cobol,collect()) as $c)<a href="{{ route('clientes-maestro.show',['cliente'=>$c->id]) }}">{{ $c->nombre }}</a> @endforeach</td><td>Porcentaje COBOL: {{ $x->porcentaje_cobol }} % · Garantía: {{ ['G'=>'Garantizado','N'=>'No garantizado'][$x->garantia_cobol] ?? $x->garantia_cobol }}</td></tr>@endforeach
                @foreach($n as $x)<tr><td>NOVPART #{{ $x->id }}</td><td><span title="{{ $x->fotografia }}">Captura #{{ $x->fotografia_id }}</span></td><td>Cuota {{ $x->cuota }}</td><td>{{ $importe($x->importe) }} · {{ $fecha($x->fecha_desde_cobol) }} al {{ $fecha($x->fecha_hasta_cobol) }} · Vto. {{ $fecha($x->fecha_vencimiento_cobol) }} @if(!$p->contains('fotografia_id',$x->fotografia_id)) · Sin MAEPART en esta fotografía @endif</td></tr>@endforeach
                </tbody></table></div>
                        <h4 class="h6 mt-3">Servicios y boletas vinculados a esta partida</h4>
                        @forelse($serviciosDetalle->get($key($r),collect()) as $s)
                            <div class="border rounded p-2 mb-2"><strong>{{ $catalogoFiscal->nombre($s->tipo ?? null, $s->prestador) }} · {{ $s->identificador_externo }}</strong> · {{ $s->activo?'Activo':'Inactivo' }}
                            @forelse($boletas->get($s->id,collect()) as $b)
                                <div class="border-top py-1">{{ $b->periodo }} · cuota {{ $b->cuota }} · {{ $importe($b->importe) }} · vencimiento {{ $b->vencimiento ? \Illuminate\Support\Carbon::parse($b->vencimiento)->format('d/m/Y') : '—' }} · Prestador: {{ $b->estado_prestador }} · GeI: {{ $b->estado_gei }} @if($b->ruta_pdf)<a target="_blank" rel="noopener" href="{{ route('inmuebles.impuestos.inventario.boletas.pdf',['servicio'=>$s->id,'boleta'=>$b->id]) }}">PDF</a>@endif</div>
                            @empty<div class="text-muted">Sin boletas registradas.</div>@endforelse
                            </div>
                        @empty<p class="text-muted">Sin servicios registrados con vínculo a esta partida.</p>@endforelse
                        <p class="small text-muted mb-0">Importes nominales. Los antecedentes no acreditan deuda, pago ni responsabilidad contractual.</p>
                    </template>
                </td>
            </tr>
        @empty<tr><td colspan="8" class="text-muted py-3">Sin partidas para esta búsqueda.</td></tr>@endforelse
            </tbody>
        </table></div>
        {{ $filas->links('components.paginacion-fiscal') }}
        <dialog id="fiscal-modal" aria-labelledby="fiscal-modal-title" class="border-0 rounded shadow p-0" style="width:min(1200px,95vw);max-height:90vh;overflow:auto;background:var(--bs-body-bg,#fff);color:var(--bs-body-color,#212529)">
            <div class="d-flex justify-content-between align-items-center border-bottom p-3">
                <h2 class="h5 mb-0" id="fiscal-modal-title">Detalle fiscal</h2>
                <form method="dialog" class="m-0"><button type="submit" class="btn btn-sm btn-outline-secondary">Cerrar</button></form>
            </div>
            <div id="fiscal-modal-contenido" class="p-3"></div>
        </dialog>
        <style>#fiscal-modal::backdrop { background: rgba(0,0,0,.55); }</style>
        <script>
        (() => {
            const modal = document.getElementById('fiscal-modal');
            const contenido = document.getElementById('fiscal-modal-contenido');
            document.addEventListener('click', event => {
                const boton = event.target.closest('[data-fiscal-detalle]');
                if (!boton) return;
                const plantilla = document.getElementById(boton.dataset.fiscalDetalle);
                if (!plantilla) return;
                contenido.replaceChildren(plantilla.content.cloneNode(true));
                modal.showModal();
                modal.scrollTop = 0;
            });
            modal.addEventListener('close', () => contenido.replaceChildren());
        })();
        </script>
    @endif
</div>
@endsection
