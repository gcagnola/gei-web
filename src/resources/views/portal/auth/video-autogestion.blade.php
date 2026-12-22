@extends('layouts.portal')
@section('title', 'Conocé Autogestión')
@section('content')
<div class="row justify-content-center">
    <div class="col-lg-9">
        <div class="card shadow-sm border-0">
            <div class="card-body p-4">
                <h1 class="h4 mb-3">Conocé nuestro Portal de Autogestión</h1>
                <video controls playsinline preload="metadata" style="display:block;width:100%;height:auto;border-radius:6px;background:#211923;"
                    poster="{{ asset('autogestion-media/gei-autogestion-vista-previa.gif') }}">
                    <source src="{{ asset('autogestion-media/gei-autogestion-video.mp4') }}" type="video/mp4">
                    Tu navegador no puede reproducir el video.
                </video>
                <p class="mt-2"><a href="{{ asset('autogestion-media/gei-autogestion-video.mp4') }}">Abrir el video directamente</a></p>
                <p>Podés solicitar tu acceso cuando quieras y elegir tu contraseña personal.</p>
                @if(config('portal.solicitud_publica_enabled'))
                    <a class="btn gei-button gei-button--primary" href="{{ route('portal.activacion.solicitar') }}">Activar mi cuenta</a>
                @endif
                <a class="btn btn-link" href="{{ route('portal.login') }}">Ingresar a Autogestión</a>
            </div>
        </div>
    </div>
</div>
@endsection
