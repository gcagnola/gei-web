{{-- Inventario fiscal completo por cuenta COBOL --}}
@inject('impuestosCobol', 'App\\Services\\ImpuestosCobolFichaConsultaService')

@inject('impuestosPeriodosV7', 'App\Services\ImpuestosCobolEvidenciasPeriodoV7')

@php
    $registros = $impuestosCobol->paraCuentas(
        $cuentas, $filtroRol ?? 'TODOS', $prefijosVisibles ?? []
    );

    $historialComun = app(\App\Services\HistorialPartidaFiscalService::class)->paraPartidas(
        $registros, $registros->filter(fn($r)=>$r->novedad_id !== null)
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

    // Sólo se recupera documentación con los permisos existentes. La identidad
    // fiscal es tipo + partida + sede; una coincidencia no imputa deuda ni pago.
    $claveServicioFiscal = static fn($v) => json_encode([(string)$v->tipo, (string)$v->partida, (string)$v->sucursal_cobol]);
    $serviciosPorClave = $puedeConsultarAgendaFiscal
        ? $contextoServicios['servicios']->where('coincide_partida', true)->groupBy($claveServicioFiscal)
        : collect();
    $serviciosMostrados = [];
    $porDomicilio = app(\App\Services\AgrupadorFiscalFichaService::class)->agrupar($gruposFiscales, app(\App\Services\UnificacionDocumentalFiscalService::class)->paraFicha($gruposFiscales));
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
            Histórico nominal desde junio de 2026 (NOVPART y DAILOC). No acredita deuda, pago ni responsabilidad histórica del cliente.
            Las boletas se muestran una sola vez por servicio y no acreditan responsabilidad, deuda ni pago del cliente.
            Los porcentajes de IMPACAR corresponden al inquilino identificado, no al propietario.
            El domicilio y estado del inquilino corresponden al maestro COBOL importado disponible, no necesariamente al momento de cada fotografía.
            Para la agrupación del inquilino se utiliza el domicilio de su cuenta IMPACAR según INQUILINO cuando está disponible; el domicilio fiscal original se conserva en antecedentes.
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
            @if($idFiscal)<small class="text-muted"> · referencia física #{{ $idFiscal }} (ver cada partida)</small>@else<small class="text-muted"> · agrupación documental, sin vínculo físico</small>@endif
            <span class="badge text-bg-secondary ms-2">{{ $partidasDomicilio->count() }} {{ $partidasDomicilio->count() === 1 ? 'partida' : 'partidas' }}</span>
        </summary>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Cuenta COBOL</th>
                        <th>Tipo / partida</th>
                        <th>Garantía registrada</th>
                        <th>A cargo del inquilino (COBOL)</th><th>Importe nominal / vencimiento</th><th>Antecedentes</th>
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
                            @php
                                $idsPartidaFiscal = $grupo
                                    ->map(fn($v) => $v->inmueble_canonico_id ?? $v->inmueble_id)
                                    ->filter()
                                    ->unique();
                            @endphp
                            @if($idsPartidaFiscal->isEmpty())
                                <div class="small text-muted">Sin vínculo físico confirmado</div>
                            @elseif($idsPartidaFiscal->count() > 1)
                                <div class="small text-warning">Vínculos físicos distintos: {{ $idsPartidaFiscal->implode(', ') }}</div>
                            @else
                                <div class="small text-muted">Vínculo #{{ $idsPartidaFiscal->first() }}@if($grupo->contains(fn($v)=>!$v->inmueble_id)) · antecedentes también sin vínculo @endif</div>
                            @endif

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
                            @forelse($grupo->filter(fn($v)=>$v->distribucion_id)->unique(fn($v)=>json_encode([$v->cuenta_inquilino_cobol,$v->porcentaje_cobol,$v->garantia_cobol]))->sortBy(fn($v)=>[$v->estado_inquilino === 'ACTIVO' ? 0 : ($v->estado_inquilino === 'BAJA' ? 2 : 1), $v->cuenta_inquilino_cobol]) as $cargo)
                                <div class="small mb-1">
                                    <strong>{{ \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($cargo->cuenta_inquilino_cobol) }}</strong>
                                    {{ $cargo->nombre_inquilino ?? 'Nombre no disponible en origen' }}
                                    @if($cargo->porcentaje_cobol !== null) · {{ number_format((float)$cargo->porcentaje_cobol,2,',','.') }} % @endif
                                    · {{ ['G'=>'Garantizado','N'=>'No garantizado'][$cargo->garantia_cobol] ?? ($cargo->garantia_cobol ?: 'Garantía sin informar') }}
                                    @if($cargo->estado_inquilino === 'BAJA') <span class="badge text-bg-secondary">Baja</span> @elseif($cargo->estado_inquilino === 'ACTIVO') <span class="badge text-bg-light">Activo en maestro</span> @endif
                                    @if($cargo->domicilio_inquilino)<div class="text-muted">Domicilio según INQUILINO: {{ $cargo->domicilio_inquilino }}</div>@endif
                                    @if($cargo->fecha_juicio_inquilino) <span class="badge text-bg-warning">Juicio</span> @endif
                                </div>
                            @empty <span class="text-muted">Sin distribución de inquilinos visible</span> @endforelse
                        </td>
                        <td>
                            @include('fiscal.partials.historial-nominal', ['historialPartida'=>$historialComun->get(\App\Services\HistorialPartidaFiscalService::clave($r),collect()), 'verDistribucionDailoc'=>$r->rol === 'PROPIETARIO', 'cuentaDailoc'=>$r->cuenta])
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
                                        @if($foto->distribucion_id)
                                            <div>Cuenta inquilino: {{ \App\Services\ImpuestosCobolEvidenciasPeriodoV7::formatearCuenta($foto->cuenta_inquilino_cobol) }} · {{ $foto->nombre_inquilino ?? 'Nombre no disponible en origen' }}</div>
                                            <div>Domicilio según INQUILINO: {{ $foto->domicilio_inquilino ?: 'Sin domicilio informado' }}</div>
                                            <div>Estado según maestro: {{ $foto->estado_inquilino ?? 'Sin informar' }} @if($foto->fecha_juicio_inquilino) · Juicio @endif</div>
                                            @if($foto->via_consulta === 'INQUILINO_IMPACAR')
                                                <div class="text-muted">CONIMP: impuesto a cargo del inquilino, recuperado por cuenta de propietario en INQUILINO.</div>
                                            @endif
                                        @endif
                                        @if(!$foto->inmueble_id)<div class="text-muted">Sin vínculo físico corroborado para esta evidencia.</div>@endif

                                        @if($foto->baja)
                                            <span class="badge text-bg-secondary">
                                                Baja en copia
                                            </span>
                                        @endif

                                        @if(!$foto->maestro_id)
                                            <div class="text-muted">
                                                {{ $foto->maestro_otra_cuenta_id ? 'MAEPART de otra cuenta en esta copia' : 'Sin MAEPART en esta copia' }}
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

                                        @if($foto->novedad_id && \App\Services\HistorialPartidaFiscalService::novpartVisible($foto))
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
                                                Sin novedad visible desde junio de 2026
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

                    @if($puedeConsultarAgendaFiscal)
                        @foreach($serviciosPorClave->get($claveServicioFiscal($r), collect()) as $servicioFiscal)
                            @if(!isset($serviciosMostrados[$servicioFiscal->id]))
                                @php
                                    $serviciosMostrados[$servicioFiscal->id] = true;
                                @endphp
                                <tr><td colspan="6" class="pt-0 border-0">
                                    @include('clientes-maestro.partials.documentacion-partida-fiscal')
                                </td></tr>
                            @else
                                <tr><td colspan="6" class="small text-muted pt-0">Documentación de esta misma partida ya mostrada en otra cuenta de la ficha (no se duplica).</td></tr>
                            @endif
                        @endforeach
                    @endif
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

{{-- Mantener servicios manuales u otros documentos no mostrados en una fila fiscal. --}}
@if($puedeConsultarAgendaFiscal)
    @php
        $serviciosAdicionales = $contextoServicios['servicios']->reject(fn($v)=>isset($serviciosMostrados[$v->id]));
    @endphp
    @if($serviciosAdicionales->isNotEmpty())
        <details class="border rounded p-2 mt-3">
            <summary class="fw-semibold">Otros servicios y documentos del inmueble ({{ $serviciosAdicionales->count() }})</summary>
            <p class="small text-muted mt-2">Contexto del inmueble, sin imputación de deuda, responsabilidad ni pago a este cliente.</p>
            @foreach($serviciosAdicionales->groupBy('inmueble_id') as $idServicioInmueble => $grupoServicios)
                <h3 class="h6 bg-light border rounded p-2 mt-3">
                    @if($idServicioInmueble)<a href="{{ route('inmuebles.impuestos.index', ['inmueble'=>$idServicioInmueble]) }}">{{ $grupoServicios->first()->domicilio }} · #{{ $idServicioInmueble }}</a>@else Sin vínculo físico @endif
                </h3>
                @foreach($grupoServicios as $servicioFiscal)
                    @include('clientes-maestro.partials.documentacion-partida-fiscal')
                @endforeach
            @endforeach
        </details>
    @endif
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
