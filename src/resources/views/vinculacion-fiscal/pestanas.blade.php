<nav class="nav nav-tabs mb-3" aria-label="Modalidades de vinculación fiscal">
    <a class="nav-link @if($modoFiscal==='fisica') active @endif" href="{{ route('archivo.unificacion.impuestos.index') }}">Vinculación física</a>
    <a class="nav-link @if($modoFiscal==='documental') active @endif" href="{{ route('archivo.unificacion.impuestos.index',['modo'=>'documental']) }}">Unificación documental</a>
</nav>
