@if($historialPartida->isEmpty())
    <span class="small text-muted">Sin antecedentes</span>
@else
    <details>
        <summary class="small fw-semibold text-primary" style="cursor:pointer">Ver {{ $historialPartida->count() }} {{ $historialPartida->count() === 1 ? 'cuota' : 'cuotas' }}</summary>
        <div class="small mt-2">
            <div class="d-flex justify-content-between gap-2 text-muted fw-semibold border-bottom pb-1">
                <span>Cuota</span><span>Importe total</span><span>Vencimiento</span>
            </div>
            @foreach($historialPartida as $cuotaFiscal)
                @php($presentacion = \App\Services\Portal\PortalHistorialFiscalPresenter::cuota($cuotaFiscal))
                <div class="d-flex justify-content-between align-items-baseline gap-2 border-bottom py-1">
                    <span class="text-nowrap">{{ sprintf('%02d/%04d',$cuotaFiscal->cuota,$cuotaFiscal->anio) }}</span>
                    <span class="text-end">{{ $presentacion['importe'] === null ? 'A confirmar' : '$ '.number_format((float)$presentacion['importe'],2,',','.') }}</span>
                    <span class="text-nowrap text-muted">{{ $presentacion['vencimiento'] ? \Illuminate\Support\Carbon::parse($presentacion['vencimiento'])->format('d/m/Y') : '—' }}</span>
                </div>
            @endforeach
        </div>
    </details>
@endif
