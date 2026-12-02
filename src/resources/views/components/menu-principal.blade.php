@php
    $perfilActual = auth()->user()?->perfil;
    $puedeModulo = static fn (string $codigo): bool => $perfilActual?->puedeVerModulo($codigo) ?? false;

    $puedeImportar = $puedeModulo('ARCHIVO_IMPORTAR');
    $puedeInmuebles = $puedeModulo('ARCHIVO_INMUEBLES');
    $puedeClientes = $puedeModulo('ARCHIVO_CLIENTES');
    $puedeUnificar = auth()->user()?->can('administrar-unificaciones') ?? false;
    $puedeInventarioFiscal = $puedeInmuebles && $puedeClientes && $puedeUnificar
        && (bool) auth()->user()?->activo
        && count(array_intersect(['SF','ST'], array_map('strtoupper', auth()->user()?->codigosSucursales() ?? []))) === 2;
    $puedeImpresionesCobol = $puedeModulo('ARCHIVO_IMPRESIONES_COBOL');
    $puedeLiquidacionesPropietarios = $puedeModulo('PROPIETARIOS_LIQUIDACIONES');
    $puedeContabilidad = $puedeModulo('CONTABILIDAD');
    $puedeCamaras = $puedeModulo('CAMARAS');
    $puedeReloj = $puedeModulo('RELOJ');

    $puedeUsuarios = $puedeModulo('OPCIONES_USUARIOS');
    $puedePerfiles = $puedeModulo('OPCIONES_PERFILES');
    $puedePermisos = $puedeModulo('OPCIONES_PERMISOS');
    $puedeSedes = $puedeModulo('PARAMETROS_SEDES');
    $puedeSeteos = $puedeModulo('OPCIONES_SETEOS');

    $mostrarArchivo = $puedeImportar || $puedeInmuebles || $puedeClientes || $puedeImpresionesCobol || $puedeUnificar;
    $mostrarOpciones = $puedeUsuarios || $puedePerfiles || $puedePermisos || $puedeSedes || $puedeSeteos;

    $archivoActivo =
        request()->routeIs('archivo.*')
        || request()->routeIs('inmuebles.*')
        || request()->routeIs('cuentas-corrientes.*')
        || request()->routeIs('clientes-maestro.*')
        || (config('portal.funcionalidades.transferencias', false) && request()->routeIs('transferencias-informadas.*'));

    $propietariosActivo = request()->routeIs('propietarios.*');
    $contabilidadActivo = request()->routeIs('contabilidad.*');
    $opcionesActivo = request()->routeIs('usuarios.*')
        || request()->routeIs('perfiles.*')
        || request()->routeIs('permisos.*')
        || request()->routeIs('parametros.sedes.*')
        || request()->routeIs('seteos.*')
        || request()->routeIs('catalogo-impuestos.*');
@endphp

<ul class="gei-menu">
    <li>
        <a href="{{ route('inicio') }}" class="gei-menu__link {{ request()->routeIs('inicio') ? 'is-active' : '' }}">
            <span class="gei-menu__icon" aria-hidden="true">⌂</span>
            <span class="gei-menu__label">Inicio</span>
        </a>
    </li>

    @if ($puedeCamaras)
        <li>
            <a href="{{ route('camaras.index') }}" class="gei-menu__link {{ request()->routeIs('camaras.*') ? 'is-active' : '' }}">
                <span class="gei-menu__icon" aria-hidden="true">▣</span>
                <span class="gei-menu__label">Cámaras</span>
            </a>
        </li>
    @endif

    @if ($puedeReloj)
        <li>
            <a href="{{ route('reloj.index') }}" class="gei-menu__link {{ request()->routeIs('reloj.*') ? 'is-active' : '' }}">
                <span class="gei-menu__icon" aria-hidden="true">◷</span>
                <span class="gei-menu__label">Reloj</span>
            </a>
        </li>
    @endif

    @if ($mostrarArchivo)
        <li>
            <details class="gei-menu__group {{ $archivoActivo ? 'is-active' : '' }}">
                <summary class="gei-menu__summary">
                    <span class="gei-menu__icon" aria-hidden="true">▣</span>
                    <span class="gei-menu__label">Archivo</span>
                    <span class="gei-menu__chevron" aria-hidden="true"></span>
                </summary>

                <ul class="gei-submenu">
                    @if ($puedeClientes)
                        <li>
                            <a href="{{ route('clientes-maestro.index') }}" class="gei-menu__link {{ request()->routeIs('clientes-maestro.*') ? 'is-active' : '' }}">
                                <span class="gei-menu__label">Clientes</span>
                            </a>
                        </li>
                    @endif
                    @if ($puedeInmuebles)
                        <li>
                            <a href="{{ route('inmuebles.maestro.index') }}" class="gei-menu__link {{ (request()->routeIs('inmuebles.*') && !request()->routeIs('inmuebles.impuestos.inventario')) ? 'is-active' : '' }}">
                                <span class="gei-menu__label">Inmuebles</span>
                            </a>
                        </li>
                    @endif
                    @if ($puedeInventarioFiscal)
                        <li>
                            <a href="{{ route('inmuebles.impuestos.inventario') }}" class="gei-menu__link {{ request()->routeIs('inmuebles.impuestos.inventario') ? 'is-active' : '' }}">
                                <span class="gei-menu__label">Impuestos y servicios</span>
                            </a>
                        </li>
                    @endif
                    @if ($puedeClientes && config('portal.funcionalidades.transferencias', false))
                        <li>
                            <a href="{{ route('transferencias-informadas.index') }}" class="gei-menu__link {{ request()->routeIs('transferencias-informadas.*') ? 'is-active' : '' }}">
                                <span class="gei-menu__label">Transferencias informadas</span>
                            </a>
                        </li>
                    @endif
                    @if ($puedeImpresionesCobol)
                        <li>
                            <a href="{{ route('archivo.impresiones-cobol.index') }}" class="gei-menu__link {{ request()->routeIs('archivo.impresiones-cobol.*') ? 'is-active' : '' }}">
                                <span class="gei-menu__label">Impresiones COBOL</span>
                            </a>
                        </li>
                    @endif
                    @if ($puedeImportar)
                        <li>
                            <a href="{{ route('archivo.importar') }}" class="gei-menu__link {{ request()->routeIs('archivo.importar*') ? 'is-active' : '' }}">
                                <span class="gei-menu__label">Importar</span>
                            </a>
                        </li>
                    @endif
                    @if ($puedeUnificar)
                        <li class="border-top mt-1 pt-1"><span class="small text-muted px-3">Unificación</span></li>
                        <li>
                            <a href="{{ route('archivo.unificacion.clientes.index', ['vista' => 'activos_revision']) }}" class="gei-menu__link {{ request()->routeIs('archivo.unificacion.clientes.*') ? 'is-active' : '' }}">
                                <span class="gei-menu__label">Unificar clientes</span>
                            </a>
                        </li>
                        <li>
                            <a href="{{ route('archivo.unificacion.index') }}" class="gei-menu__link {{ request()->routeIs('archivo.unificacion.index','archivo.unificacion.inmuebles.*') ? 'is-active' : '' }}">
                                <span class="gei-menu__label">Unificar inmuebles</span>
                            </a>
                        </li>
                        @if ($puedeInventarioFiscal)
                            <li>
                                <a href="{{ route('archivo.unificacion.impuestos.index') }}" class="gei-menu__link {{ request()->routeIs('archivo.unificacion.impuestos.*') ? 'is-active' : '' }}">
                                    <span class="gei-menu__label">Vinculación fiscal de inmuebles</span>
                                </a>
                            </li>
                        @endif
                    @endif
                </ul>
            </details>
        </li>
    @endif

    @if ($puedeLiquidacionesPropietarios)
        <li>
            <details class="gei-menu__group {{ $propietariosActivo ? 'is-active' : '' }}">
                <summary class="gei-menu__summary">
                    <span class="gei-menu__icon" aria-hidden="true">⌂</span>
                    <span class="gei-menu__label">Propietarios</span>
                    <span class="gei-menu__chevron" aria-hidden="true"></span>
                </summary>
                <ul class="gei-submenu">
                    <li>
                        <a href="{{ route('propietarios.liquidaciones.index') }}" class="gei-menu__link {{ request()->routeIs('propietarios.liquidaciones.*') ? 'is-active' : '' }}">
                            <span class="gei-menu__label">Liquidaciones</span>
                        </a>
                    </li>
                </ul>
            </details>
        </li>
    @endif

    @if (false && $puedeContabilidad)
        <li>
            <details class="gei-menu__group {{ $contabilidadActivo ? 'is-active' : '' }}">
                <summary class="gei-menu__summary">
                    <span class="gei-menu__icon" aria-hidden="true">▤</span>
                    <span class="gei-menu__label">Contabilidad</span>
                    <span class="gei-menu__chevron" aria-hidden="true"></span>
                </summary>
                <ul class="gei-submenu">
                    <li><a href="{{ route('contabilidad.plan-cuentas.index') }}" class="gei-menu__link {{ request()->routeIs('contabilidad.plan-cuentas.*') ? 'is-active' : '' }}"><span class="gei-menu__label">Plan de Cuentas</span></a></li>
                </ul>
            </details>
        </li>
    @endif

    @if ($mostrarOpciones)
        <li>
            <details class="gei-menu__group {{ $opcionesActivo ? 'is-active' : '' }}">
                <summary class="gei-menu__summary">
                    <span class="gei-menu__icon" aria-hidden="true">⚙</span>
                    <span class="gei-menu__label">Opciones</span>
                    <span class="gei-menu__chevron" aria-hidden="true"></span>
                </summary>
                <ul class="gei-submenu">
                    @if ($puedeUsuarios)
                        <li>
                            <a href="{{ route('usuarios.index') }}" class="gei-menu__link {{ request()->routeIs('usuarios.*') ? 'is-active' : '' }}">
                                <span class="gei-menu__label">Usuarios</span>
                            </a>
                        </li>
                    @endif
                    @if ($puedePerfiles)
                        <li>
                            <a href="{{ route('perfiles.index') }}" class="gei-menu__link {{ request()->routeIs('perfiles.*') ? 'is-active' : '' }}">
                                <span class="gei-menu__label">Perfiles</span>
                            </a>
                        </li>
                    @endif
                    @if ($puedePermisos)
                        <li>
                            <a href="{{ route('permisos.index') }}" class="gei-menu__link {{ request()->routeIs('permisos.*') ? 'is-active' : '' }}">
                                <span class="gei-menu__label">Permisos</span>
                            </a>
                        </li>
                    @endif
                    @if ($puedeSedes)
                        <li>
                            <a href="{{ route('parametros.sedes.index') }}" class="gei-menu__link {{ request()->routeIs('parametros.sedes.*') ? 'is-active' : '' }}">
                                <span class="gei-menu__label">Sedes</span>
                            </a>
                        </li>
                    @endif
                    @if ($puedeSeteos && $puedeUnificar && auth()->user()?->activo && count(array_intersect(['SF','ST'], array_map('strtoupper', auth()->user()?->codigosSucursales() ?? []))) === 2)
                        <li><a href="{{ route('catalogo-impuestos.index') }}" class="gei-menu__link {{ request()->routeIs('catalogo-impuestos.*') ? 'is-active' : '' }}"><span class="gei-menu__label">Catálogo de impuestos y servicios</span></a></li>
                    @endif
                    @if ($puedeSeteos)
                        <li>
                            <a href="{{ route('seteos.index') }}" class="gei-menu__link {{ request()->routeIs('seteos.*') ? 'is-active' : '' }}">
                                <span class="gei-menu__label">Seteos</span>
                            </a>
                        </li>
                    @endif
                </ul>
            </details>
        </li>
    @endif


    @if (false && $perfilActual?->codigo !== 'CONTADOR')
    <li>
        <details class="gei-menu__group {{ request()->routeIs('parametros.*') ? 'is-active' : '' }}">
            <summary class="gei-menu__summary">
                <span class="gei-menu__icon" aria-hidden="true">⚙</span>
                <span class="gei-menu__label">Parámetros</span>
                <span class="gei-menu__chevron" aria-hidden="true"></span>
            </summary>
            <ul class="gei-submenu">
                <li>
                    <a href="{{ route('parametros.conceptos.index') }}" class="gei-menu__link {{ request()->routeIs('parametros.conceptos.*') ? 'is-active' : '' }}">
                        <span class="gei-menu__label">Conceptos</span>
                    </a>
                </li>
            </ul>
        </details>
    </li>
    @endif
</ul>
