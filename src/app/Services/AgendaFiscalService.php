<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Agenda documental: las novedades COBOL nunca son boletas ni deuda confirmada. */
final class AgendaFiscalService
{
    public static function grupo(?string $fecha, string $estado, string $hoy): string
    {
        if ($estado === 'PAGADO') return 'PAGADOS';
        if ($fecha === null || $fecha === '') return 'SIN_FECHA';
        if ($fecha >= $hoy) return 'PROXIMOS';
        return in_array($estado, ['PENDIENTE','PAGO_PARCIAL'], true) ? 'VENCIDOS' : 'ANTERIORES_SIN_VERIFICAR';
    }

    public function consulta(?iterable $ids = null, ?iterable $novedadIds = null): Builder
    {
        $base = static fn() => DB::table('inmuebles_servicios as s')
            ->leftJoin('catalogo_impuestos as cat','cat.codigo_cobol','=','s.tipo_cobol')
            ->leftJoin('prestadores_servicios as p','p.id','=','s.prestador_id')
            ->leftJoin('inmuebles as i','i.id','=','s.inmueble_id');
        $comunes = ['s.id as servicio_id','s.sucursal_cobol','s.tipo_cobol','s.partida_cobol','s.identificador_externo','i.domicilio'];
        $nombre = "COALESCE(cat.nombre,p.nombre,s.tipo_cobol,'Servicio') as nombre";
        $boletas = $base()->join('servicios_boletas as b','b.inmueble_servicio_id','=','s.id')
            ->select($comunes)->selectRaw($nombre)
            ->selectRaw("'BOLETA' as fuente, b.id as origen_id, b.vencimiento, b.importe, b.cuota, b.periodo::text as periodo, b.estado_prestador as estado")
            ->selectSub(DB::table('servicios_boletas_pagos as pg')->selectRaw('COALESCE(SUM(importe),0)')->whereColumn('pg.boleta_id','b.id')->whereNull('pg.anulado_at'),'pagado');
        // Date parsing without throwing on invalid COBOL dates: validate by round-trip only after range checks.
        $f = 'n.fecha_vencimiento_cobol';
        $fecha = "CASE WHEN $f ~ '^(0[1-9]|[12][0-9]|3[01])(0[1-9]|1[0-2])[1-9][0-9]{3}$' THEN CASE WHEN substring($f,1,2)::int <= EXTRACT(DAY FROM (make_date(substring($f,5,4)::int,substring($f,3,2)::int,1) + interval '1 month' - interval '1 day')) THEN make_date(substring($f,5,4)::int,substring($f,3,2)::int,substring($f,1,2)::int) END END";
        // Same fiscal event across snapshots: retain latest record ID only when all original event fields agree.
        $nov = DB::table('impuestos_cobol_novedades')->selectRaw('MAX(id) as id')
            ->groupBy('tipo','partida','sucursal_cobol','cuota','importe','fecha_vencimiento_cobol','fecha_desde_cobol','fecha_hasta_cobol');
        if ($novedadIds !== null) $nov->whereIn('id',collect($novedadIds)->unique()->values()->all());
        $novedades = $base()->join('impuestos_cobol_novedades as n',function($j) {
            $j->on('n.tipo','=','s.tipo_cobol')->on('n.partida','=','s.partida_cobol')->on('n.sucursal_cobol','=','s.sucursal_cobol');
        })->joinSub($nov,'u','u.id','=','n.id')->select($comunes)->selectRaw($nombre)
            ->selectRaw("'NOVPART' as fuente, n.id as origen_id, $fecha as vencimiento, n.importe, n.cuota, NULL::text as periodo, 'NO_VERIFICADO' as estado, NULL::numeric as pagado");
        if ($ids !== null) {
            $ids = collect($ids)->unique()->values()->all();
            $boletas->whereIn('s.id',$ids); $novedades->whereIn('s.id',$ids);
        }
        return DB::query()->fromSub($boletas->unionAll($novedades),'a');
    }

    public function ordenar(Builder $q, string $hoy): Builder
    {
        return $q->orderByRaw("CASE WHEN estado = 'PAGADO' THEN 4 WHEN vencimiento >= ? THEN 0 WHEN vencimiento < ? AND estado IN ('PENDIENTE','PAGO_PARCIAL') THEN 1 WHEN vencimiento < ? THEN 2 ELSE 3 END",[$hoy,$hoy,$hoy])
            ->orderByRaw("CASE WHEN estado <> 'PAGADO' AND vencimiento >= ? THEN vencimiento END ASC NULLS LAST",[$hoy])
            ->orderByRaw('vencimiento DESC NULLS LAST')->orderBy('nombre')->orderBy('identificador_externo')->orderBy('fuente')->orderBy('origen_id');
    }
}
