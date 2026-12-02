@if ($paginator->total() > 0)
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 py-2">
        <small class="text-muted">Mostrando {{ $paginator->firstItem() }} a {{ $paginator->lastItem() }} de {{ number_format($paginator->total(), 0, ',', '.') }} resultados</small>
        @if ($paginator->hasPages())
            <nav aria-label="Paginación"><ul class="pagination pagination-sm flex-wrap mb-0">
                <li class="page-item {{ $paginator->onFirstPage() ? 'disabled' : '' }}">
                    @if ($paginator->onFirstPage())<span class="page-link">Anterior</span>@else<a class="page-link" href="{{ $paginator->previousPageUrl() }}" rel="prev">Anterior</a>@endif
                </li>
                @foreach ($elements as $element)
                    @if (is_string($element))<li class="page-item disabled"><span class="page-link">{{ $element }}</span></li>@endif
                    @if (is_array($element))
                        @foreach ($element as $page => $url)
                            @if ($page == $paginator->currentPage())<li class="page-item active" aria-current="page"><span class="page-link">{{ $page }}</span></li>@else<li class="page-item"><a class="page-link" href="{{ $url }}">{{ $page }}</a></li>@endif
                        @endforeach
                    @endif
                @endforeach
                <li class="page-item {{ $paginator->hasMorePages() ? '' : 'disabled' }}">
                    @if ($paginator->hasMorePages())<a class="page-link" href="{{ $paginator->nextPageUrl() }}" rel="next">Siguiente</a>@else<span class="page-link">Siguiente</span>@endif
                </li>
            </ul></nav>
        @endif
    </div>
@endif
