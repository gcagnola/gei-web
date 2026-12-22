<?php

namespace App\Services\Portal;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PortalCampanaHistorial
{
    /** Sólo para consumidores internos que hayan validado autorización sobre el cliente. */
    public function paraCliente(int $clienteId): Collection
    {
        if (! Schema::hasTable('portal_campana_destinatario_clientes')) {
            return collect();
        }

        return DB::table('portal_campana_destinatario_clientes as v')
            ->join('portal_campana_destinatarios as d', 'd.id', '=', 'v.destinatario_id')
            ->join('portal_campanas as c', 'c.id', '=', 'd.campana_id')
            ->where(function ($q) use ($clienteId): void {
                $q->where('v.cliente_id', $clienteId)
                    ->orWhereIn('v.cliente_id', DB::table('clientes')->select('id')
                        ->where('id_cliente_canonico', $clienteId));
            })
            ->distinct()
            ->orderByDesc('c.id')->orderBy('d.id')
            ->get(['c.id as campana_id', 'd.id as destinatario_id', 'c.asunto', 'c.codigo',
                'd.email', 'd.estado', 'd.en_cola_at', 'd.aceptado_at', 'd.intentos', 'd.postfix_id', 'd.ultimo_error']);
    }
}
