<div class="small text-muted">
    <strong>Información importante sobre los movimientos en tu cuenta:</strong>
    @if(!empty($fechaCorteAutogestion))
        Los saldos que visualizas en este portal de autogestión corresponden a conceptos registrados hasta las
        <strong>23:59 hs del {{ \Carbon\CarbonImmutable::parse($fechaCorteAutogestion)->format('d/m/Y') }}</strong>
        (S.E.U.O. - Salvo error u omisión).
    @else
        La fecha de actualización de los movimientos no está disponible.
    @endif
    Tené en cuenta que pueden existir gastos o cargos de impuestos, servicios, tasas y/o expensas que aún no se ven reflejados, y serán registrados posteriormente, por cuestiones de terceros que son ajenas a la gestión directa de nuestra empresa.
</div>
