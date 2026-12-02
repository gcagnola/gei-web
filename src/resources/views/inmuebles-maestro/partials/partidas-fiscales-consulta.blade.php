@php
    $catalogoFiscal = app(\App\Services\CatalogoImpuestosService::class);
    $claveFiscal = fn($r)=>json_encode([$r->tipo,$r->partida,(string)$r->sucursal_cobol]);
    $maestrosFiscal = $datosCobol['fotografias']->groupBy($claveFiscal);
    $distribucionesFiscal = $datosCobol['distribuciones']->groupBy($claveFiscal);
    $novedadesFiscal = $datosCobol['novedades']->groupBy($claveFiscal);
    $fechaFiscal = static function($v) {
        $s=trim((string)$v);
        return preg_match('/^[0-9]{8}$/D',$s) && checkdate((int)substr($s,2,2),(int)substr($s,0,2),(int)substr($s,4,4))
            ? substr($s,0,2).'/'.substr($s,2,2).'/'.substr($s,4,4) : '—';
    };
@endphp
<section class="card card-body mb-3">
    <h2 class="h6">Impuestos y servicios <span class="badge text-bg-secondary">{{ $datosCobol['vinculos']->count() }} partidas</span></h2>
    <p class="small text-muted">Importes nominales de NOVPART, sin sumar copias. Cuentas y porcentajes documentales, no acreditan deuda, pago ni responsabilidad vigente.</p>
    <div class="table-responsive"><table class="table table-sm table-hover align-middle">
        <thead><tr><th>Tipo / partida</th><th>Sede</th>@if($puedeVerAntecedentes)<th>Cuenta COBOL</th><th>Garantía registrada / porcentaje</th>@endif<th>Importe nominal / vencimiento</th><th>Antecedentes</th></tr></thead>
        <tbody>
        @forelse($datosCobol['vinculos']->sortBy(fn($v)=>$catalogoFiscal->ordenar($v->tipo,$v->partida)) as $v)
            @php
                $k=$claveFiscal($v);
                $ms=$maestrosFiscal->get($k,collect()); $ds=$distribucionesFiscal->get($k,collect()); $ns=$novedadesFiscal->get($k,collect());
                $eventos=$ns->unique(fn($n)=>json_encode([$n->cuota,$n->importe,$n->fecha_vencimiento_cobol,$n->fecha_desde_cobol,$n->fecha_hasta_cobol]));
            @endphp
            <tr>
                <td><strong>{{ $catalogoFiscal->nombre($v->tipo) }}</strong> {{ $v->partida }}</td>
                <td>{{ [1=>'Santa Fe',2=>'Santo Tomé'][$v->sucursal_cobol] ?? $v->sucursal_cobol }}</td>
                @if($puedeVerAntecedentes)
                <td>@foreach($ms->pluck('cuenta_propietario_cobol')->unique() as $c)<div>{{ $c }} <small class="text-muted">Propietario</small></div>@endforeach
                    @foreach($ds->pluck('cuenta_inquilino_cobol')->unique() as $c)<div>{{ $c }} <small class="text-muted">Inquilino</small></div>@endforeach</td>
                <td>@forelse($ds->unique(fn($d)=>json_encode([$d->cuenta_inquilino_cobol,$d->garantia_cobol,$d->porcentaje_cobol])) as $d)
                    <div>{{ $d->cuenta_inquilino_cobol }} · {{ ['G'=>'Garantizado','N'=>'No garantizado'][$d->garantia_cobol] ?? $d->garantia_cobol }} · {{ number_format((float)$d->porcentaje_cobol,2,',','.') }} %</div>
                    @empty — @endforelse</td>
                @endif
                <td>@forelse($eventos as $n)<div>$ {{ number_format((float)$n->importe,2,',','.') }} · {{ $fechaFiscal($n->fecha_vencimiento_cobol) }}<div class="small text-muted">Cuota {{ $n->cuota }} · antecedente, no sumar</div></div>@empty<span class="text-muted">Sin importe informado</span>@endforelse</td>
                <td><details><summary>{{ $puedeVerAntecedentes ? $ms->count()+$ds->count()+$ns->count() : $ns->count() }} antecedentes</summary>
                    @if($puedeVerAntecedentes)
                        @foreach($ms as $m)<div class="small border-top py-1">MAEPART · {{ $m->fotografia }} · {{ $m->cuenta_propietario_cobol }} · {{ $m->domicilio_fiscal }} · Baja: {{ $m->baja ? 'Sí':'No' }}</div>@endforeach
                        @foreach($ds as $d)<div class="small border-top py-1">IMPACAR · {{ $d->fotografia }} · {{ $d->cuenta_inquilino_cobol }} · {{ $d->porcentaje_cobol }} % · Garantía: {{ $d->garantia_cobol }}</div>@endforeach
                    @endif
                    @foreach($ns as $n)<div class="small border-top py-1">NOVPART · {{ $n->fotografia }} · Cuota {{ $n->cuota }} · $ {{ number_format((float)$n->importe,2,',','.') }} · Vto. {{ $fechaFiscal($n->fecha_vencimiento_cobol) }} · {{ $fechaFiscal($n->fecha_desde_cobol) }} al {{ $fechaFiscal($n->fecha_hasta_cobol) }}</div>@endforeach
                </details></td>
            </tr>
        @empty <tr><td colspan="6" class="text-muted">Sin partidas con vínculo físico registrado para las sedes visibles. Consultar las fichas por cuenta COBOL.</td></tr> @endforelse
        </tbody>
    </table></div>
</section>
