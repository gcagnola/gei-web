@inject('catalogoFiscal', 'App\Services\CatalogoImpuestosService')
<details class="border rounded p-2 mt-3">
    <summary class="fw-semibold">Historial fiscal en cuenta corriente (COBOL) <span class="badge text-bg-secondary">{{ $historialFiscal->sum(fn($g)=>$g->count()) }}</span></summary>
    <p class="small text-muted mt-2">Movimientos originales de las cuentas visibles: código 03 de inquilinos y código 31 de propietarios. Los importes abonados son los registrados en cuenta corriente; no acreditan el pago al prestador. La clasificación por descripción y la partida candidata son referencias históricas, no una asociación documental confirmada.</p>
    @forelse($historialFiscal as $grupoHistorial)
        @php($mh = $grupoHistorial->first())
        <details class="border rounded p-2 mb-2">
            <summary>{{ $mh->dominio }} · {{ $mh->cuenta }} · <strong>{{ ['AGRUPADO'=>'Movimientos agrupados del propietario (código 31)','OTRO'=>'Otros conceptos (sin clasificar)'][$mh->tipo] ?? $catalogoFiscal->nombre($mh->tipo) }}</strong> · {{ $grupoHistorial->count() }} movimientos</summary>
            @if($mh->dominio === 'INQUILINO' && $mh->tipo !== 'OTRO')
                <div class="small text-muted mt-2">
                    @if($mh->candidatas->count() === 1)
                        Partida candidata única por cuenta y tipo: {{ $mh->candidatas->first()->partida }} (sede COBOL {{ $mh->candidatas->first()->sucursal_cobol }}). Correspondencia histórica no confirmada.
                    @elseif($mh->candidatas->count() > 1)
                        Varias partidas posibles: {{ $mh->candidatas->map(fn($p)=>$p->partida.' ('.$p->sucursal_cobol.')')->implode(', ') }}. Movimientos sin atribuir a una partida concreta.
                    @else
                        Sin partida de este tipo en IMPACAR importado.
                    @endif
                </div>
            @endif
            <div class="table-responsive mt-2"><table class="table table-sm align-middle">
                <thead><tr><th>Fecha</th><th>Vencimiento CC</th><th>Descripción original</th><th>Número</th><th>Importe</th><th>Debe</th><th>Haber</th><th>Abonado registrado</th><th>Movimiento</th></tr></thead>
                <tbody>@foreach($grupoHistorial as $m)
                    <tr><td>{{ $m->fecha ? \Illuminate\Support\Carbon::parse($m->fecha)->format('d/m/Y') : '—' }}</td><td>{{ $m->fecha_vencimiento ? \Illuminate\Support\Carbon::parse($m->fecha_vencimiento)->format('d/m/Y') : '—' }}</td><td>{{ $m->descripcion }}</td><td>{{ $m->numero }}</td><td>$ {{ number_format((float)$m->importe,2,',','.') }}</td><td>{{ number_format((float)$m->debe,2,',','.') }}</td><td>{{ number_format((float)$m->haber,2,',','.') }}</td><td>{{ $m->importe_abonado === null ? '—' : '$ '.number_format((float)$m->importe_abonado,2,',','.') }}</td><td>#{{ $m->id }} @if(!$m->afecta_saldo)<small class="text-muted">No afecta saldo</small>@endif</td></tr>
                @endforeach</tbody>
            </table></div>
        </details>
    @empty
        <p class="text-muted mb-0">Sin movimientos fiscales de esos códigos para las cuentas visibles.</p>
    @endforelse
</details>
