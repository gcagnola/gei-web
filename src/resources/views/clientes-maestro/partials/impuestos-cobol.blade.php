{{-- Inventario fiscal completo por cuenta COBOL --}}
@inject('impuestosCobol', 'App\\Services\\ImpuestosCobolFichaConsultaService')

@inject('impuestosPeriodosV7', 'App\Services\ImpuestosCobolEvidenciasPeriodoV7')

@php
    $registros = $impuestosCobol->paraCuentas(
        $cuentas, $filtroRol ?? 'TODOS'
    );

    $gruposFiscales = $registros->groupBy(
        fn($r) => implode('|', [
            $r->rol, $r->cuenta, $r->tipo,
            $r->partida, $r->sucursal_cobol
        ])
    );

    // Asociar evidencias únicamente por rol, cuenta exacta, partida y NOVPART.
    $claveEvidenciaFiscal = static fn ($rol, $cuenta, $tipo, $partida, $novedad) =>
        json_encode([$rol, trim((string)$cuenta), $tipo, $partida, (string)$novedad]);
    $evidenciasPorPartida = $impuestosPeriodosV7->paraCuentas($cuentas, $filtroRol ?? 'TODOS')
        ->groupBy(fn($e) => $claveEvidenciaFiscal($e->rol_consulta,
            $e->rol_consulta === 'INQUILINO' ? $e->cuenta_inquilino_contrato : $e->cuenta_propietario_foto,
            $e->tipo, $e->partida, $e->novedad_id));
    $clavesVisibles = $registros->filter(fn($r) => $r->novedad_id)->map(fn($r) =>
        $claveEvidenciaFiscal($r->rol, $r->cuenta, $r->tipo, $r->partida, $r->novedad_id))->unique();
    $evidenciasSinFila = $evidenciasPorPartida->except($clavesVisibles->all())->flatten(1);

    $catalogoFiscal = app(\App\Services\CatalogoImpuestosService::class);
    $historialFiscal = app(\App\Services\HistorialFiscalCuentaService::class)->paraCuentas($cuentas,$filtroRol ?? 'TODOS');
    $puedeConsultarAgendaFiscal = auth()->user()?->activo && auth()->user()?->perfil?->puedeVerModulo('ARCHIVO_INMUEBLES')
        && auth()->user()?->perfil?->puedeVerModulo('ARCHIVO_CLIENTES')
        && auth()->user()?->can('administrar-unificaciones')
        && count(array_intersect(['SF','ST'], array_map('strtoupper', auth()->user()->codigosSucursales()))) === 2;
    if ($puedeConsultarAgendaFiscal) {
        $contextoServicios = $impuestosCobol->serviciosParaCuentas($cuentas,$registros,$filtroRol ?? 'TODOS');
        $agendaFiscalServicio = app(\App\Services\AgendaFiscalService::class);
        $hoyAgendaFiscal = now()->toDateString();
        $agendaFichaFiscal = $agendaFiscalServicio->ordenar($agendaFiscalServicio->consulta(
            $contextoServicios['servicios']->pluck('id'),$registros->pluck('novedad_id')->filter()),$hoyAgendaFiscal)->get();
    }

    $porDomicilio = app(\App\Services\AgrupadorFiscalFichaService::class)->agrupar($gruposFiscales);
    $fechaFiscal = static function ($fecha) {
        $f = trim((string)$fecha);
        if (!preg_match('/^[0-9]{8}$/', $f) || $f === '00000000') {
            return '—';
        }
        if (!checkdate((int)substr($f,2,2), (int)substr($f,0,2), (int)substr($f,4,4))) {
            return $f;
        }
        return substr($f,0,2).'/'.substr($f,2,2).'/'.substr($f,4,4);
    };
@endphp

<section class="card border-0 shadow-sm mb-3">
    <div class="card-header bg-white fw-semibold">
        Impuestos y servicios
        <span class="badge text-bg-primary">
            {{ $gruposFiscales->count() }} partidas por cuenta
        </span>
    </div>

    <div class="card-body">

        <p class="small text-muted">
            Inventario fiscal recuperado de COBOL.
            Incluye partidas garantizadas, no garantizadas,
            históricas y sin vínculo físico complementario.
            Los importes son nominales y no acreditan deuda ni pago.
        </p>

        @if($puedeConsultarAgendaFiscal)
            @include('inventario-fiscal.partials.agenda-ficha', ['agenda'=>$agendaFichaFiscal,'hoy'=>$hoyAgendaFiscal])
        @endif

        @foreach($porDomicilio as $claveDomicilio => $partidasDomicilio)
        @php
            [$sedeFiscal, $idFiscal, $tituloFiscal] = json_decode($claveDomicilio, true);
        @endphp
        <details class="border rounded mb-2" @if($porDomicilio->count() <= 3) open @endif>
        <summary class="fw-semibold bg-light p-2">
            {{ $tituloFiscal }} · {{ [1=>'Santa Fe',2=>'Santo Tomé'][$sedeFiscal] ?? $sedeFiscal }}
            @if($idFiscal)<small class="text-muted">#{{ $idFiscal }}</small>@else<small class="text-muted"> · agrupación documental, sin vínculo físico</small>@endif
            <span class="badge text-bg-secondary ms-2">{{ $partidasDomicilio->count() }} {{ $partidasDomicilio->count() === 1 ? 'partida' : 'partidas' }}</span>
        </summary>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Cuenta COBOL</th>
                        <th>Tipo / partida</th>
                        <th>Garantía registrada</th>
                        <th>Porcentaje COBOL</th><th>Importe nominal / vencimiento</th><th>Antecedentes</th>
                    </tr>
                </thead>
                <tbody>

                @forelse($partidasDomicilio->sortBy(fn($g) => $catalogoFiscal->ordenar($g->first()->tipo, $g->first()->partida)) as $grupo)

                    @php
                        $r = $grupo->first();
                        $garantias = $grupo->pluck('garantia_cobol')
                            ->filter()->unique();
                        $evidenciasDePartida = $grupo->filter(fn($x) => $x->novedad_id)
                            ->map(fn($x) => $claveEvidenciaFiscal($x->rol, $x->cuenta, $x->tipo, $x->partida, $x->novedad_id))
                            ->unique()->flatMap(fn($k) => $evidenciasPorPartida->get($k, collect()));
                    @endphp

                    <tr>
                        <td>
                            {{ \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($r->cuenta) }}
                            <br>
                            <small class="text-muted">{{ $r->rol }}</small>

                            @if(in_array($r->cuenta, ['12020010006','22020010004']))
                                <br>
                                <span class="badge text-bg-info">
                                    LOCADORES VARIOS
                                </span>
                            @endif
                        </td>

                        <td>
                            <strong>{{ $catalogoFiscal->nombre($r->tipo) }}</strong>
                            {{ $r->partida }}

                        </td>

                        <td>
                            @foreach($garantias as $garantia)
                                @if($garantia === 'G')
                                    <span class="badge text-bg-success">
                                        Garantizado
                                    </span>
                                @elseif($garantia === 'N')
                                    <span class="badge text-bg-secondary">
                                        No garantizado
                                    </span>
                                @else
                                    <span class="badge text-bg-warning">
                                        {{ $garantia }}
                                    </span>
                                @endif
                            @endforeach

                            @if($garantias->isEmpty())
                                —
                            @endif
                        </td>

                        <td>
                            @forelse($grupo->pluck('porcentaje_cobol')->filter(fn($v)=>$v !== null)->unique() as $pct)
                                <div>{{ number_format((float)$pct,2,',','.') }} %</div>
                            @empty — @endforelse
                        </td>
                        <td>
                            @forelse($grupo->filter(fn($v)=>$v->novedad_id)->unique('novedad_id') as $n)
                                <div>$ {{ number_format((float)$n->importe,2,',','.') }} · {{ $fechaFiscal($n->fecha_vencimiento_cobol) }}</div>
                                <small class="text-muted">Cuota {{ $n->cuota }} · antecedente, no sumar</small>
                            @empty <span class="text-muted">Sin importe informado</span> @endforelse
                        </td>
                        <td>
                            <details>
                                <summary>
                                    {{ $grupo->count() }} {{ $grupo->count() === 1 ? 'antecedente' : 'antecedentes' }}
                                </summary>

                                @foreach($grupo as $foto)
                                    <div class="border rounded p-2 mt-2 small">

                                        <strong>
                                            {{ \App\Services\ImpuestosCobolEvidenciasPeriodoV7::descripcionCopia($foto->fotografia) }}
                                        </strong>

                                        <div>Domicilio fiscal original: {{ $foto->domicilio_fiscal ?: 'Sin domicilio informado' }}</div>

                                        @if($foto->baja)
                                            <span class="badge text-bg-secondary">
                                                Baja en copia
                                            </span>
                                        @endif

                                        @if(!$foto->maestro_id)
                                            <div class="text-muted">
                                                Sin MAEPART en esta copia
                                            </div>
                                        @endif

                                        @if($foto->porcentaje_cobol !== null)
                                            <div>
                                                Porcentaje COBOL:
                                                {{ number_format((float)$foto->porcentaje_cobol,2,',','.') }} %
                                            </div>
                                        @endif

                                        @if($foto->garantia_cobol !== null)
                                            <div>
                                                Garantía COBOL:
                                                {{ $foto->garantia_cobol }}
                                            </div>
                                        @endif

                                        @if($foto->novedad_id)
                                            <div>
                                                Importe nominal:
                                                <strong>
                                                    $ {{ number_format((float)$foto->importe,2,',','.') }}
                                                </strong>
                                            </div>

                                            <div>Cuota: {{ $foto->cuota }}</div>

                                            <div>
                                                Vencimiento:
                                                {{ $fechaFiscal($foto->fecha_vencimiento_cobol) }}
                                            </div>

                                            <div>
                                                Período:
                                                {{ $fechaFiscal($foto->fecha_desde_cobol) }}
                                                al
                                                {{ $fechaFiscal($foto->fecha_hasta_cobol) }}
                                            </div>
                                        @else
                                            <div class="text-muted">
                                                Sin importe informado (NOVPART)
                                            </div>
                                        @endif
                                    </div>
                                @endforeach
                                @if($evidenciasDePartida->isNotEmpty())
                                    @include('clientes-maestro.partials.impuestos-periodos-v7', ['evidenciasClienteV7' => $evidenciasDePartida])
                                @endif

                            </details>
                        </td>
                    </tr>

                @empty
                    <tr>
                        <td colspan="6" class="text-muted">
                            Sin impuestos registrados para estas cuentas.
                        </td>
                    </tr>
                @endforelse

                </tbody>
            </table>
        </div>
        </details>
        @endforeach
        @if($gruposFiscales->isEmpty())<p class="text-muted">Sin impuestos registrados para estas cuentas.</p>@endif

{{-- Servicios operativos: acceso global hasta validar permisos por sede. --}}
@if($puedeConsultarAgendaFiscal)
    @php
        $titulosServicios = []; $titulosInmuebles = [];
        foreach ($porDomicilio as $grupoId => $partidasGrupo) {
            $idGrupo = json_decode($grupoId,true)[1];
            if ($idGrupo) $titulosInmuebles[$idGrupo] ??= $grupoId;
            foreach ($partidasGrupo as $partidaGrupo) {
                $r = $partidaGrupo->first();
                $k = json_encode([$r->tipo, $r->partida, (string)$r->sucursal_cobol]);
                $titulosServicios[$k] ??= $grupoId;
            }
        }
        $gruposServicios = $contextoServicios['servicios']->groupBy(function($s) use ($titulosServicios, $titulosInmuebles) {
            $k = json_encode([$s->tipo, $s->partida, (string)$s->sucursal_cobol]);
            return $titulosServicios[$k] ?? $titulosInmuebles[$s->inmueble_id] ?? json_encode([$s->sucursal_cobol, $s->inmueble_id, $s->domicilio ?? 'Sin vínculo físico', 'contexto']);
        })->sortBy(fn($g,$k) => mb_strtoupper(json_decode($k,true)[2], 'UTF-8'), SORT_NATURAL);
    @endphp
    <details class="border rounded p-2 mt-3">
        <summary class="fw-semibold">
            Servicios y boletas de inmuebles relacionados
            <span class="badge text-bg-primary">{{ $contextoServicios['servicios']->count() }}</span>
        </summary>
        <p class="small text-muted mt-2 mb-1">Permite consultar los servicios, suministros y boletas registrados en GeI-Web por cuenta COBOL y por inmueble relacionado, incluyendo importes, vencimientos y documentación disponible.</p>
        <div class="card-body">
            <p class="small text-muted">Incluye las partidas de esta cuenta y, cuando corresponde, servicios manuales adicionales del inmueble, identificados como contexto. Una boleta del inmueble no acredita responsabilidad, deuda ni pago de este cliente.</p>
            @forelse($gruposServicios as $grupoId => $grupoServicios)
                @php [$sedeServicio, $idServicioInmueble, $tituloServicio] = json_decode($grupoId,true); @endphp
                <h3 class="h6 bg-light border rounded p-2 mt-3">
                    @if($idServicioInmueble)<a href="{{ route('inmuebles.impuestos.index', ['inmueble'=>$idServicioInmueble]) }}">{{ $tituloServicio }} · #{{ $idServicioInmueble }}</a>@else{{ $tituloServicio }} · Sin vínculo físico @endif · {{ [1=>'Santa Fe',2=>'Santo Tomé'][$sedeServicio] ?? '' }}
                </h3>
                @foreach($grupoServicios->sortBy(fn($s) => $catalogoFiscal->ordenar($s->tipo, $s->identificador_externo, $s->prestador)) as $servicioFiscal)
                    @php $boletasFiscal = $contextoServicios['boletas']->get($servicioFiscal->id, collect()); @endphp
                    <details class="border rounded p-2 mb-2">
                        <summary>
                            <strong>{{ $catalogoFiscal->nombre($servicioFiscal->tipo, $servicioFiscal->prestador) }}</strong> · {{ $servicioFiscal->identificador_externo }}
                            <span class="badge text-bg-{{ $servicioFiscal->coincide_partida ? 'primary' : 'secondary' }}">{{ $servicioFiscal->coincide_partida ? 'Partida de esta cuenta' : 'Contexto del inmueble' }}</span>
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
                @endforeach
            @empty
                <p class="text-muted mb-0">Sin servicios registrados para los inmuebles relacionados.</p>
            @endforelse
        </div>
    </details>
@endif

@include('clientes-maestro.partials.historial-fiscal-cuenta', ['historialFiscal'=>$historialFiscal])

{{-- Conservar evidencias históricas que no tengan una fila documental exacta. --}}
@if($evidenciasSinFila->isNotEmpty())
    <details class="border rounded p-2 mt-3">
        <summary class="fw-semibold">Antecedentes de períodos sin partida coincidente</summary>
        @include('clientes-maestro.partials.impuestos-periodos-v7', ['evidenciasClienteV7' => $evidenciasSinFila])
    </details>
@endif
    </div>
</section>
{{-- GEI_FISCAL_UI_V8 --}}
