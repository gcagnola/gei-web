@php
    $claveFiscal = fn($r) => json_encode([$r->tipo,$r->partida,$r->sucursal_cobol]);
    $maestrosFiscal = $datosCobol['fotografias']->groupBy($claveFiscal);
    $novedadesFiscal = $datosCobol['novedades']->groupBy($claveFiscal);
    $distribucionesFiscal = $datosCobol['distribuciones']->groupBy($claveFiscal);
    $fechaFiscalInmueble = static function ($v) {
        $s = trim((string)$v);
        return preg_match('/^[0-9]{8}$/',$s) && checkdate((int)substr($s,2,2),(int)substr($s,0,2),(int)substr($s,4,4))
            ? substr($s,0,2).'/'.substr($s,2,2).'/'.substr($s,4,4) : ($s === '00000000' || $s === '' ? '—' : $s);
    };
@endphp
<details class="card shadow-sm p-3 mt-3">
    <summary class="fw-semibold">Inventario documental COBOL: {{ $datosCobol['vinculos']->count() }} partidas vinculadas</summary>
    <p class="small text-muted mt-2">Antecedentes de todas las fotografías disponibles. No sumar entre copias. El vínculo fiscal no confirma responsabilidad contractual ni pago.</p>
    @forelse($datosCobol['vinculos'] as $v)
        @php($k = $claveFiscal($v))
        <details class="border rounded p-2 mb-2">
            <summary>{{ $v->tipo }} · {{ $v->partida }} · {{ [1=>'Santa Fe',2=>'Santo Tomé'][$v->sucursal_cobol] ?? $v->sucursal_cobol }} — {{ $maestrosFiscal->get($k,collect())->count() }} MAEPART / {{ $distribucionesFiscal->get($k,collect())->count() }} IMPACAR / {{ $novedadesFiscal->get($k,collect())->count() }} NOVPART</summary>
            <div class="table-responsive mt-2"><table class="table table-sm align-middle">
                <thead><tr><th>Fuente</th><th>Fotografía</th><th>Cuenta / cuota</th><th>Detalle original</th></tr></thead>
                <tbody>
                @foreach($maestrosFiscal->get($k,collect()) as $m)
                    <tr><td>MAEPART</td><td>{{ $m->fotografia }}</td><td>{{ $m->cuenta_propietario_cobol }}</td><td>{{ $m->domicilio_fiscal }} · Baja: {{ $m->baja }}</td></tr>
                @endforeach
                @foreach($distribucionesFiscal->get($k,collect()) as $d)
                    <tr><td>IMPACAR</td><td>{{ $d->fotografia }}</td><td>{{ $d->cuenta_inquilino_cobol }}</td><td>{{ $d->porcentaje_cobol }} % · Garantía: {{ $d->garantia_cobol }}</td></tr>
                @endforeach
                @foreach($novedadesFiscal->get($k,collect()) as $n)
                    <tr><td>NOVPART</td><td>{{ $n->fotografia }}</td><td>Cuota {{ $n->cuota }}</td><td>$ {{ number_format((float)$n->importe,2,',','.') }} · Vto. {{ $fechaFiscalInmueble($n->fecha_vencimiento_cobol) }} · {{ $fechaFiscalInmueble($n->fecha_desde_cobol) }} al {{ $fechaFiscalInmueble($n->fecha_hasta_cobol) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        </details>
    @empty <p class="text-muted">Sin partidas con vínculo físico registrado.</p> @endforelse
</details>
