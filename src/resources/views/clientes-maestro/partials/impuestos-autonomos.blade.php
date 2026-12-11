{{-- GEI_IG_AUTONOMO_FICHA: documentos internos no publicados. --}}
@foreach($pdfsAutonomos as $auto)
    <div class="mt-2">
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

        <div class="small text-muted mt-1">
            {{ sprintf('IG-%s-%s-%08d', $auto->sede, $auto->periodo, $auto->numero_comprobante) }}
            · Proceso {{ $auto->proceso_id }}
            · PDF {{ $auto->pdf_id }}
        </div>

        <div class="small text-muted">
            No publicado · {{ $auto->origen === 'RECONSTRUIDA' ? 'Fotografía reconstruida' : $auto->origen }}
        </div>
    </div>
@endforeach
