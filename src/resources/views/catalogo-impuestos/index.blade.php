@extends('layouts.app')
@section('title','Catálogo de impuestos y servicios')
@section('page-title','Catálogo de impuestos y servicios')
@section('content')
<div class="container-fluid py-3">
    <h1 class="h4">Catálogo de impuestos y servicios</h1>
    <p class="text-muted small">Denominaciones de los tipos fiscales COBOL. El código original no se modifica. La baja es lógica y no oculta las partidas históricas ni cambia importaciones o cálculos.</p>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    <div class="card card-body mb-3">
        <h2 class="h6">Agregar denominación</h2>
        <form method="POST" action="{{ route('catalogo-impuestos.store') }}" class="row g-2 align-items-end">
            @csrf
            <div class="col-md-2"><label class="form-label">Código COBOL</label><input name="codigo_cobol" maxlength="2" class="form-control" required></div>
            <div class="col-md-5"><label class="form-label">Nombre</label><input name="nombre" maxlength="100" class="form-control" required></div>
            <div class="col-md-3"><label class="form-label">Sigla</label><input name="sigla" maxlength="20" class="form-control" required></div>
            <div class="col-auto"><button class="btn btn-primary">Agregar</button></div>
        </form>
    </div>
    <div class="card card-body">
        <div class="row g-2 small fw-semibold mb-2"><div class="col-2">Código COBOL</div><div class="col-4">Nombre</div><div class="col-2">Sigla</div><div class="col-2">Estado</div></div>
        @foreach($tipos as $t)
            <form method="POST" action="{{ route('catalogo-impuestos.update',$t->codigo_cobol) }}" class="row g-2 align-items-center border-top py-2">
                @csrf @method('PUT')
                <div class="col-2 fw-semibold">{{ $t->codigo_cobol }}</div>
                <div class="col-4"><input aria-label="Nombre {{ $t->codigo_cobol }}" class="form-control" name="nombre" maxlength="100" value="{{ $t->nombre }}" required></div>
                <div class="col-2"><input aria-label="Sigla {{ $t->codigo_cobol }}" class="form-control" name="sigla" maxlength="20" value="{{ $t->sigla }}" required></div>
                <div class="col-2"><select aria-label="Estado {{ $t->codigo_cobol }}" class="form-select" name="activo"><option value="1" @selected($t->activo)>Activo</option><option value="0" @selected(!$t->activo)>Inactivo</option></select></div>
                <div class="col-2"><button class="btn btn-outline-primary">Guardar</button></div>
            </form>
        @endforeach
    </div>
</div>
@endsection
