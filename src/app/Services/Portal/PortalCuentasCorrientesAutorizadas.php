<?php

namespace App\Services\Portal;

use App\Models\Cliente;
use Illuminate\Support\Collection;

final class PortalCuentasCorrientesAutorizadas
{
    /** Solo cuentas directamente asociadas a la identidad autenticada. */
    public static function desdeCliente(Cliente $cliente): Collection
    {
        // Mantener primero las cuentas que ya eran visibles: no cambiar la
        // seleccion por defecto de un cliente con ambos roles.
        // NULL en propietarios es estado no informado, no una baja explicita.
        return $cliente->cuentas
            ->filter(static fn ($fila): bool => (bool) $fila->activo)
            ->concat($cliente->cuentas->filter(static fn ($fila): bool =>
                $fila->activo === null && strtoupper(trim((string) $fila->rol)) === 'PROPIETARIO'))
            ->map(static function ($fila): ?array {
                $cuenta = preg_replace('/\D+/', '', (string) $fila->cuenta) ?? '';
                $rol = strtoupper(trim((string) $fila->rol));
                if (! preg_match('/^[0-9]{11}$/D', $cuenta)
                    || ! in_array($rol, ['INQUILINO', 'PROPIETARIO'], true)) {
                    return null;
                }
                return ['cuenta' => $cuenta, 'rol' => $rol];
            })
            ->filter()
            ->unique(static fn (array $fila): string => $fila['rol'].'|'.$fila['cuenta'])
            ->values();
    }
}
