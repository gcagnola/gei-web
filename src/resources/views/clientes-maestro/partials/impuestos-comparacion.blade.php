{{-- Consulta comparativa reservada al usuario de prueba. --}}
<div class="table-responsive">

    <table class="table table-hover align-middle mb-0">

        <thead class="table-light">
            <tr>
                <th>Período</th>
                <th>Cuenta COBOL</th>
                <th>Propietario</th>
                <th>COBOL / DAILOC</th>
                <th>GeI-Web</th>
            </tr>
        </thead>

        <tbody>

        @forelse($comparacionImpuestos as $fila)

            <tr>

                <td>
                    {{ substr($fila->periodo,4,2) }}-{{ substr($fila->periodo,0,4) }}
                </td>

                <td class="fw-semibold">
                    {{ $formatearCuentaCobol($fila->cuenta) }}
                </td>

                <td>{{ $fila->propietario }}</td>

                <td>

                    @if($fila->dailoc)

                        <a target="_blank"
                           rel="noopener noreferrer"
                           class="btn btn-sm btn-outline-primary"
                           href="{{ route('clientes-maestro.impuestos-dailoc.pdf', [
                               'cliente' => $operativo->id,
                               'periodo' => $fila->periodo,
                               'cuenta' => $fila->cuenta,
                           ]) }}">
                            PDF DAILOC
                        </a>

                        <span class="small text-muted">
                            Nº {{ $fila->dailoc->numero }}
                        </span>

                        <div class="small mt-2">
                            Impuestos: {{ $pesos($fila->dailoc->total_impuestos) }}
                        </div>

                        <div class="small">
                            Comisión: {{ $pesos($fila->dailoc->total_comision) }}
                        </div>

                        <div class="small fw-semibold">
                            Propietario: {{ $pesos($fila->dailoc->total_propietario) }}
                        </div>

                    @elseif($fila->liquidacion_alternativa)

                        <a target="_blank"
                           rel="noopener noreferrer"
                           class="btn btn-sm btn-outline-primary"
                           href="{{ route('clientes-maestro.liquidacion.pdf', [
                               'cliente' => $operativo->id,
                               'liquidacion' => $fila->liquidacion_alternativa->id,
                               'tipo' => 'impuestos',
                           ]) }}">
                            PDF DAILOC
                        </a>

                        <div class="small text-muted">
                            Sin detalle estructurado para comparar.
                        </div>

                    @else

                        <span class="small text-muted">
                            Sin PDF DAILOC
                        </span>

                    @endif

                </td>

                <td>

                    @forelse($fila->autonomos as $auto)

                        <a target="_blank"
                           rel="noopener noreferrer"
                           class="btn btn-sm btn-outline-success"
                           href="{{ route('clientes-maestro.impuestos-autonomos.pdf', [
                               'cliente' => $operativo->id,
                               'pdf' => $auto->pdf_id,
                           ]) }}">
                            PDF GeI-Web
                        </a>

                        <span class="badge bg-warning text-dark">
                            Simulación
                        </span>

                        <div class="small text-muted">
                            {{ sprintf('IG-%08d', $auto->numero_comprobante) }}
                            · Proceso {{ $auto->proceso_id }}
                            · PDF {{ $auto->pdf_id }}
                        </div>

                        <div class="small mt-1">
                            Impuestos: {{ $pesos($auto->total_impuestos) }}
                        </div>

                        <div class="small">
                            Comisión: {{ $pesos($auto->total_comision_impresa) }}
                        </div>

                        <div class="small fw-semibold">
                            Propietario: {{ $pesos($auto->total_propietario) }}
                        </div>

                        <div class="small text-muted mb-2">
                            No publicado · {{ $auto->origen }}
                        </div>

                        @if(!$loop->last)
                            <hr>
                        @endif

                    @empty

                        @if($fila->reconstrucciones->isEmpty())
                            <span class="small text-muted">
                                Sin PDF autónomo
                            </span>
                        @endif

                    @endforelse

                    @foreach($fila->reconstrucciones as $rh)

                        <div class="mt-2 mb-2">

                            <a target="_blank"
                               rel="noopener noreferrer"
                               class="btn btn-sm btn-outline-success"
                               href="{{ route('clientes-maestro.impuestos-reconstruidos.pdf', [
                                   'cliente' => $operativo->id,
                                   'documento' => $rh->id,
                               ]) }}">
                                PDF GeI-Web
                            </a>

                            <span class="badge bg-warning text-dark">
                                {{ $rh->modalidad === 'PARCIAL'
                                    ? 'Reconstrucción parcial'
                                    : 'Reconstrucción histórica' }}
                            </span>

                            <div class="small mt-2">
                                Impuestos:
                                {{ $rh->total_impuestos === null
                                    ? 'No disponible'
                                    : $pesos($rh->total_impuestos) }}
                            </div>

                            <div class="small">
                                Comisión contabilizada:
                                {{ $pesos($rh->comision_contabilizada) }}
                            </div>

                            <div class="small fw-semibold">
                                Propietario:
                                {{ $pesos($rh->total_propietario) }}
                            </div>

                            <div class="small text-muted">
                                Corte:
                                {{ \Illuminate\Support\Carbon::parse($rh->fecha_corte)->format('d/m/Y') }}
                            </div>

                            <div class="small text-muted">
                                Simulación · No publicado
                            </div>

                        </div>

                    @endforeach

                </td>

            </tr>

        @empty

            <tr>
                <td colspan="5" class="text-center text-muted py-4">
                    Sin comprobantes para el período seleccionado.
                </td>
            </tr>

        @endforelse

        </tbody>

    </table>

</div>
