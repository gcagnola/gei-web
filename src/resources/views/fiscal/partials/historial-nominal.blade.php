{{-- Contexto nominal; no es cuenta corriente ni estado de deuda. --}}
@if($historialPartida->isEmpty())
    <span class="text-muted">Sin importe informado desde junio de 2026</span>
@else
    <details open>
        <summary class="small fw-semibold">{{ $historialPartida->count() }} cuotas documentadas</summary>
        @foreach($historialPartida as $cuotaFiscal)
            <div class="small border-top pt-1 mt-1">
                <strong>Cuota {{ sprintf('%02d/%04d',$cuotaFiscal->cuota,$cuotaFiscal->anio) }}</strong>
                @if($cuotaFiscal->variantes->count()>1)<span class="text-warning"> · Importes distintos documentados</span>@endif
                @foreach($cuotaFiscal->variantes as $varianteFiscal)
                    <div>$ {{ number_format((float)$varianteFiscal->importe,2,',','.') }} · {{ $varianteFiscal->fuentes->implode(' + ') }}</div>
                    @foreach($varianteFiscal->periodos as [$desdeFiscal,$hastaFiscal,$vtoFiscal])
                        <div class="text-muted">Período {{ $desdeFiscal ? \Illuminate\Support\Carbon::parse($desdeFiscal)->format('d/m/Y') : '—' }} al {{ $hastaFiscal ? \Illuminate\Support\Carbon::parse($hastaFiscal)->format('d/m/Y') : '—' }} · Vto. {{ $vtoFiscal ? \Illuminate\Support\Carbon::parse($vtoFiscal)->format('d/m/Y') : 'no informado' }}</div>
                    @endforeach
                    @if($varianteFiscal->liquidaciones->isNotEmpty())
                        <div class="text-muted">Liquidación {{ $varianteFiscal->liquidaciones->map(fn($p)=>substr($p,4,2).'/'.substr($p,0,4))->implode(', ') }} @if($varianteFiscal->periodos->isEmpty()) · Vto. no informado @endif</div>
                    @endif
                    @if($verDistribucionDailoc ?? false)
                        @foreach($varianteFiscal->distribuciones->filter(fn($d)=>!isset($cuentaDailoc) || $d->cuenta === $cuentaDailoc) as $dFiscal)
                            <div class="text-muted">DAILOC · {{ $dFiscal->cuenta }} · N.º {{ $dFiscal->numero }} · {{ substr($dFiscal->periodo,4,2) }}/{{ substr($dFiscal->periodo,0,4) }} · Distribución al propietario: $ {{ number_format((float)$dFiscal->importe,2,',','.') }} ({{ number_format((float)$dFiscal->porcentaje,2,',','.') }} %) · No acredita pago</div>
                        @endforeach
                    @endif
                @endforeach
            </div>
        @endforeach
    </details>
@endif
