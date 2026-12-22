@extends('layouts.portal')
@section('title', 'Solicitar acceso a Autogestión')
@section('content')
<div class="row justify-content-center">
    <div class="col-md-6">
        <div class="card shadow-sm border-0">
            <div class="card-body p-4">
                <h1 class="h4">Activar mi cuenta</h1>
                <p class="text-muted">
                    Ingresá tu CUIT o, si no tenés CUIT registrado, tu número de documento,
                    y el correo electrónico registrado en Guastavino e Imbert.
                    Te enviaremos un enlace para que elijas tu contraseña.
                </p>
                <form method="POST" action="{{ route('portal.activacion.solicitar.enviar') }}">
                    @csrf
                    <div class="mb-3">
                        <label class="form-label" for="identificador">CUIT / Documento</label>
                        <input class="form-control @error('identificador') is-invalid @enderror"
                            id="identificador" name="identificador" type="text" inputmode="numeric"
                            value="{{ old('identificador') }}" maxlength="30" required>
                        @error('identificador')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="email">Correo electrónico registrado</label>
                        <input class="form-control @error('email') is-invalid @enderror"
                            id="email" name="email" type="email" autocomplete="email"
                            value="{{ old('email') }}" maxlength="254" required>
                        @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <button class="btn gei-button gei-button--primary" type="submit">Enviar enlace de activación</button>
                </form>
                <hr>
                <p class="mb-2">¿Ya activaste tu cuenta?</p>
                <a class="btn btn-link p-0 me-3" href="{{ route('portal.login') }}">Ingresar</a>
                <a class="btn btn-link p-0" href="{{ url('/autogestion/clave-olvidada') }}">Recuperar contraseña</a>
            </div>
        </div>
    </div>
</div>
@endsection
