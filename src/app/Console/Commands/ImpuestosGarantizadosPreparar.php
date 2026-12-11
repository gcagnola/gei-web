<?php

namespace App\Console\Commands;

use App\Services\ImpuestosGarantizadosPreparacionService;
use Illuminate\Console\Command;
use Throwable;

class ImpuestosGarantizadosPreparar extends Command
{
    protected $signature = 'impuestos-garantizados:preparar
        {fotografia : ID de la fotografia fiscal COBOL}
        {--fecha= : Fecha de proceso YYYY-MM-DD}
        {--maestros= : Periodo AAAAMM de maestros conservados}
        {--parametros= : ID de fotografia autonoma con parametros verificados}
        {--boleta=* : ID de boleta manual a incluir exclusivamente}
        {--parametros-compartidos : Aceptar otra sucursal solo para simulacion}
        {--aplicar : Registrar fotografia no certificada}';

    protected $description = 'Prepara una fotografia documental desde PostgreSQL; no genera movimientos ni publica';

    public function handle(ImpuestosGarantizadosPreparacionService $servicio): int
    {
        try {
            foreach ([$this->argument('fotografia'),$this->option('parametros'),...$this->option('boleta')] as $id) {
                if (!ctype_digit((string)$id) || (int)$id < 1) throw new \RuntimeException('ID invalido');
            }
            $resumen = $servicio->preparar((int)$this->argument('fotografia'),(string)$this->option('fecha'),
                (string)$this->option('maestros'),(int)$this->option('parametros'),$this->option('boleta'),
                (bool)$this->option('aplicar'),(bool)$this->option('parametros-compartidos'));
            $this->table(['Campo','Valor'], array_map(static fn($k,$v)=>[$k,is_array($v)?json_encode($v):(string)$v],array_keys($resumen),array_values($resumen)));
            $this->info($this->option('aplicar') ? 'Fotografia no certificada registrada' : 'Solo diagnostico; sin escrituras');
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }
}
