<?php

return [
    // Durante la convivencia con COBOL: consulta exclusivamente.
    'operaciones_autonomas' => false,

    // Motor documental experimental, independiente de pagos y contabilidad.
    'impuestos_garantizados_autonomos' => (bool) env('GEI_IMPUESTOS_GARANTIZADOS_AUTONOMOS_ENABLED', false),
];
