<?php

namespace App\Services\Portal;

use App\Models\Cliente;
use App\Services\AgendaFiscalService;
use App\Services\AgrupadorFiscalFichaService;
use App\Services\CatalogoImpuestosService;
use App\Services\ImpuestosCobolFichaConsultaService;
use App\Services\UnificacionDocumentalFiscalService;
use App\Services\VencimientosFiscalesCuentaService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Proyección de lectura del inquilino; nunca registra deuda ni pagos. */
final class PortalImpuestosService
{
    public function __construct(
        private readonly ImpuestosCobolFichaConsultaService $ficha,
        private readonly CatalogoImpuestosService $catalogo,
        private readonly VencimientosFiscalesCuentaService $vencimientos,
    ) {}

    private function cuentas(Cliente $cliente): Collection
    {
        // La identidad se obtiene de la sesión, nunca de parámetros de la URL.
        $cuentas = $cliente->cuentas()->where('rol', 'INQUILINO')->where('activo', true)->get();
        $sedes = DB::table('sucursales')->pluck('codigo', 'id');
        $titulares = DB::table('clientes_cuentas as cc')->join('clientes as c', 'c.id', '=', 'cc.cliente_id')
            ->where('cc.rol', 'INQUILINO')->whereIn('cc.cuenta', $cuentas->pluck('cuenta'))
            ->select('cc.cuenta')->selectRaw('COALESCE(c.id_cliente_canonico,c.id) as cliente_id')
            ->distinct()->get()->groupBy('cuenta');
        return $cuentas->filter(function ($c) use ($cliente, $sedes, $titulares) {
            $sede = UnificacionDocumentalFiscalService::sede('INQUILINO', $c->cuenta);
            $ids = $titulares->get($c->cuenta, collect())->pluck('cliente_id')->unique()->values();
            return $sede !== null && ($c->sucursal_id === null || $sedes->get($c->sucursal_id) === ($sede === '1' ? 'SF' : 'ST'))
                && $ids->count() === 1 && (int)$ids->first() === (int)$cliente->id;
        })->values();
    }

    public static function clave(string $cuenta, string $tipo, string $partida, string $sede): string
    {
        return json_encode([$cuenta, trim($tipo), $partida, trim($sede)], JSON_THROW_ON_ERROR);
    }

    /** No rescatar una distribución desaparecida de una fotografía anterior. */
    public static function actuales(Collection $filas, array $fotos): Collection
    {
        return $filas->filter(function ($r) use ($fotos) {
            $sede = (string)$r->sucursal_cobol;
            return isset($fotos[$sede]) && $r->fotografia === $fotos[$sede]
                && $r->rol === 'INQUILINO' && !empty($r->distribucion_id)
                && UnificacionDocumentalFiscalService::sede('INQUILINO', $r->cuenta) === $sede
                && $r->cuenta === $r->cuenta_inquilino_cobol
                && $r->baja !== true && $r->estado_inquilino !== 'BAJA';
        })->values();
    }

    public function consultar(Cliente $cliente): array
    {
        $cuentas = $this->cuentas($cliente);
        $hoy = now()->toDateString();
        $fotos = [];
        foreach (['1'=>'SF', '2'=>'ST'] as $sede=>$codigo) {
            $fotos[$sede] = DB::table('impuestos_cobol_fotografias')->where('codigo', 'like', $codigo.'_DIARIO_%')
                ->orderByDesc('id')->value('codigo');
        }
        $historicas = $this->ficha->paraCuentas($cuentas, 'INQUILINO');
        $filas = self::actuales($historicas, $fotos);
        $historialPartidas = app(\App\Services\HistorialPartidaFiscalService::class)->paraPortal($filas, $historicas);
        $partidas = $filas->groupBy(fn($r)=>self::clave($r->cuenta,$r->tipo,$r->partida,$r->sucursal_cobol))
            ->map(function ($grupo) {
                $r = $grupo->first();
                $ps = $grupo->pluck('porcentaje_cobol')->unique();
                $gs = $grupo->pluck('garantia_cobol')->unique();
                $doms = $grupo->map(fn($x)=>AgrupadorFiscalFichaService::domicilio((string)$x->domicilio_inquilino))->filter()->unique();
                return (object)[
                    'cuenta'=>$r->cuenta, 'tipo'=>$r->tipo, 'partida'=>$r->partida, 'sede'=>(string)$r->sucursal_cobol,
                    'nombre'=>$this->nombre($r->tipo, 'Impuesto o servicio'),
                    'domicilio'=>$doms->count() === 1 ? $doms->first() : 'Domicilio no informado',
                    'porcentaje'=>$ps->count() === 1 && is_numeric($ps->first()) && $ps->first() >= 0 && $ps->first() <= 100 ? $ps->first() : null,
                    'garantia'=>$gs->count() === 1 ? $gs->first() : null,
                ];
            });
        $grupos = $partidas->groupBy(fn($p)=>json_encode([$p->sede,$p->domicilio,$p->domicilio === 'Domicilio no informado' ? $p->cuenta : null]))
            ->map(fn($g)=>$g->sortBy(fn($p)=>$this->catalogo->ordenar($p->tipo,$p->partida))->values())
            ->sortBy(fn($g)=>$g->first()->domicilio)->values();

        // Boletas con distribución documental CONFIRMADA a esta cuenta exacta.
        // Ni el vínculo físico ni una partida por sí solos habilitan un PDF.
        $boletas = $this->boletas($cuentas)->get()->map(function ($b) use ($partidas, $hoy) {
            $p = $partidas->get(self::clave($b->cuenta,(string)$b->tipo,(string)$b->partida,(string)$b->sede));
            $b->nombre = $this->nombre($b->tipo, $b->prestador ?: 'Servicio');
            $b->partida = $b->partida ?: $b->identificador_externo;
            $b->domicilio = $p?->domicilio ?? ($b->domicilio ?: 'Domicilio no informado');
            $b->garantia = $p?->garantia;
            $b->grupo = AgendaFiscalService::grupo($b->vencimiento, $b->estado, $hoy);
            $b->estimado = false;
            $b->pdf = self::rutaPdf($b) !== null;
            return $b;
        });
        // Una única fuente de cargos: cálculo GIMB98 sobre la novedad y
        // distribución originales. V7 permanece para la conciliación física.
        $eventos = $this->vencimientos->complementar($filas, $hoy)
            ->groupBy(fn($e)=>json_encode([$e->cuenta_inquilino_contrato,$e->tipo,$e->partida,$e->sucursal_cobol,$e->cuota,$e->periodo_desde,$e->periodo_hasta]))
            ->map(function ($g) use ($partidas, $boletas, $hoy) {
                $e = $g->sortByDesc('id')->first();
                $p = $partidas->get(self::clave($e->cuenta_inquilino_contrato,$e->tipo,$e->partida,$e->sucursal_cobol));
                if (!$p || $g->map(fn($x)=>json_encode([$x->vencimiento,$x->importe_nominal,$x->porcentaje_inquilino_foto]))->unique()->count() !== 1) return null;
                if ($boletas->contains(fn($b)=>$b->cuenta === $p->cuenta && $b->tipo === $p->tipo && $b->partida === $p->partida
                    && (string)$b->sede === $p->sede && (string)$b->cuota === (string)$e->cuota && $b->vencimiento === $e->vencimiento)) return null;
                $importe = $e->importe_calculado;
                return (object)[
                    'nombre'=>$p->nombre,'partida'=>$p->partida,'domicilio'=>$p->domicilio,'sede'=>$p->sede,
                    'cuota'=>$e->cuota,'vencimiento'=>$e->vencimiento,'importe'=>$importe,'garantia'=>$e->garantia,
                    'grupo'=>AgendaFiscalService::grupo($e->vencimiento,'NO_VERIFICADO',$hoy),
                    'estado'=>'NO_VERIFICADO','estimado'=>false,'pdf'=>false,
                ];
            })->filter();
        $agenda = $boletas->concat($eventos)->filter(fn($b)=>in_array($b->grupo,['PROXIMOS','VENCIDOS'],true));
        $proximos = $agenda->where('grupo','PROXIMOS')->sortBy('vencimiento')->values();
        $vencidos = $agenda->where('grupo','VENCIDOS')->sortByDesc('vencimiento')->values();
        return compact('grupos','proximos','vencidos','hoy','historialPartidas');
    }

    private function nombre(?string $tipo, string $alternativo): string
    {
        $nombre = $this->catalogo->nombre($tipo, $alternativo);
        return str_starts_with($nombre, 'Tipo COBOL ') ? $alternativo : $nombre;
    }

    public static function rutaPdf(object $fila): ?string
    {
        if (!$fila->ruta_pdf || !$fila->sha256_pdf) return null;
        $base = realpath(storage_path('app/private'));
        $ruta = realpath(storage_path('app/private/'.$fila->ruta_pdf));
        return $base !== false && $ruta !== false && str_starts_with($ruta,$base.DIRECTORY_SEPARATOR)
            && is_file($ruta) && is_readable($ruta) ? $ruta : null;
    }

    private function boletas(Collection $cuentas)
    {
        return DB::table('servicios_boletas_distribuciones as d')
            ->join('clientes_cuentas as cc','cc.id','=','d.cliente_cuenta_id')
            ->join('servicios_boletas as b','b.id','=','d.boleta_id')
            ->join('inmuebles_servicios as s','s.id','=','b.inmueble_servicio_id')
            ->leftJoin('prestadores_servicios as p','p.id','=','s.prestador_id')
            ->leftJoin('inmuebles as i','i.id','=','s.inmueble_id')
            ->whereIn('d.cliente_cuenta_id',$cuentas->pluck('id'))->where('d.rol','INQUILINO')->where('d.estado','CONFIRMADO')
            ->where('b.estado_gei','DISTRIBUIDO')
            ->where(fn($q)=>$q->whereNull('s.sucursal_cobol')->orWhereRaw("(s.sucursal_cobol = '1' AND cc.cuenta LIKE '1103%') OR (s.sucursal_cobol = '2' AND cc.cuenta LIKE '2103%')"))
            ->select('b.id','b.vencimiento','b.cuota','b.ruta_pdf','b.sha256_pdf','b.estado_prestador as estado',
                'd.importe','cc.cuenta','s.tipo_cobol as tipo','s.partida_cobol as partida','s.sucursal_cobol as sede',
                's.identificador_externo','p.nombre as prestador','i.domicilio');
    }

    public function documento(Cliente $cliente, int $boleta): ?object
    {
        return $this->boletas($this->cuentas($cliente))->where('b.id',$boleta)->first();
    }
}
