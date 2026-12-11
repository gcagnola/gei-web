<?php

namespace App\Console\Commands;

use App\Services\ImpuestosGarantizadosNumeracionService;
use Illuminate\Console\Command;
use Throwable;

class ImpuestosGarantizadosNumerar extends Command
{
    protected $signature = 'impuestos-garantizados:numerar
        {proceso : ID del proceso calculado y persistido}';

    protected $description =
        'Asigna numeracion autonoma sin publicar comprobantes';

    public function handle(
        ImpuestosGarantizadosNumeracionService $servicio
    ): int {
        if (!config('fiscal.impuestos_garantizados_autonomos', false)) {
            $this->error('Motor documental autonomo deshabilitado');
            return self::FAILURE;
        }

        try {
            $id = (string) $this->argument('proceso');

            if (!ctype_digit($id) || (int) $id < 1) {
                $this->error('Proceso invalido');
                return self::FAILURE;
            }

            $resultado = $servicio->numerar((int) $id);

            $filas = [];

            foreach ($resultado as $campo => $valor) {
                $filas[] = [$campo, (string) $valor];
            }

            $this->table(['Campo', 'Valor'], $filas);
            $this->info('NUMERACION AUTONOMA: OK');

            return self::SUCCESS;

        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }
}
