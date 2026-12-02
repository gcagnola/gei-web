@php
    $pagoTotalNominal = $pagos->whereNull('anulado_at')->sum('importe');
    $saldoNominal = max(0,round((float)$b->importe-(float)$pagoTotalNominal,2));
@endphp
<details class="border rounded p-2 my-2">
    <summary>Pagos al prestador · $ {{ number_format($pagoTotalNominal,2,',','.') }} registrados</summary>
    <p class="small text-muted mt-2">Registro documental, no genera débitos ni pagos bancarios. Saldo nominal calculado: $ {{ number_format($saldoNominal,2,',','.') }}. No incluye recargos ni acredita ausencia de otros pagos.</p>
    @if($b->verificacion_prestador)<p class="small">Última verificación: {{ $b->verificacion_prestador }} · {{ $b->verificado_prestador_at ? \Illuminate\Support\Carbon::parse($b->verificado_prestador_at)->format('d/m/Y') : '—' }}</p>@endif
    @foreach($pagos as $pg)
        <div class="border-top py-2">{{ $pg->fecha_pago ? \Illuminate\Support\Carbon::parse($pg->fecha_pago)->format('d/m/Y') : '—' }} · $ {{ number_format((float)$pg->importe,2,',','.') }} · Ref. {{ $pg->referencia }} · Usuario #{{ $pg->registrado_por_usuario_id }}
            @if($pg->observaciones)<div class="small">{{ $pg->observaciones }}</div>@endif
            @if($pg->anulado_at)<div class="text-muted">Anulado: {{ $pg->motivo_anulacion }} · {{ $pg->anulado_at ? \Illuminate\Support\Carbon::parse($pg->anulado_at)->format('d/m/Y') : '—' }}</div>
            @elseif(config('fiscal.operaciones_autonomas',false))
                <details><summary class="small">Anular registro erróneo</summary>
                    <form method="POST" action="{{ route('inmuebles.impuestos.inventario.pagos.anular',['servicio'=>$s->id,'boleta'=>$b->id,'pago'=>$pg->id]) }}" class="mt-1">
                        @csrf
                        <label class="form-label">Motivo de anulación</label><input name="motivo" required minlength="10" maxlength="2000" class="form-control">
                        <label><input type="checkbox" name="confirmo" value="1" required> Confirmo la corrección del registro, no una devolución bancaria.</label><br><button class="btn btn-outline-danger btn-sm">Anular registro</button>
                    </form>
                </details>
            @endif
        </div>
    @endforeach
    @if(config('fiscal.operaciones_autonomas',false) && in_array($b->estado_prestador,['NO_VERIFICADO','PENDIENTE','PAGO_PARCIAL'],true) && $saldoNominal > 0)
        <form method="POST" action="{{ route('inmuebles.impuestos.inventario.pagos.store',['servicio'=>$s->id,'boleta'=>$b->id]) }}" class="mt-2 border-top pt-2">
            @csrf
            <div class="row g-2"><div class="col-md-4"><label class="form-label">Fecha de pago</label><input type="date" name="fecha_pago" required max="{{ now()->toDateString() }}" value="{{ now()->toDateString() }}" class="form-control"></div>
            <div class="col-md-4"><label class="form-label">Importe abonado</label><input type="number" step="0.01" min="0.01" max="{{ $saldoNominal }}" name="importe" required class="form-control"></div>
            <div class="col-md-4"><label class="form-label">Referencia del comprobante</label><input name="referencia" required maxlength="160" class="form-control"></div>
            <div class="col-12"><label class="form-label">Observaciones</label><input name="observaciones" maxlength="2000" class="form-control"></div></div>
            <label class="mt-2"><input type="checkbox" name="confirmo" value="1" required> Verifiqué el pago al prestador.</label><br>
            <button class="btn btn-primary btn-sm mt-2">Registrar pago total o parcial</button>
        </form>
    @endif
    @if(config('fiscal.operaciones_autonomas',false) && in_array($b->estado_prestador,['NO_VERIFICADO','PENDIENTE'],true) && $pagoTotalNominal == 0 && $saldoNominal > 0)
        <form method="POST" class="border-top mt-3 pt-2" action="{{ route('inmuebles.impuestos.inventario.pendiente',['servicio'=>$s->id,'boleta'=>$b->id]) }}">
            @csrf
            <label class="form-label">Evidencia de saldo pendiente ante el prestador</label><input name="evidencia" minlength="10" maxlength="2000" required class="form-control">
            <label><input type="checkbox" name="confirmo" value="1" required> Confirmo que verifiqué el importe pendiente completo.</label><br><button class="btn btn-outline-secondary btn-sm mt-2">Confirmar pendiente</button>
        </form>
    @endif
</details>
