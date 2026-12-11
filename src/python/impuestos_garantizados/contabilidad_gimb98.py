"""Simulacion contable GIMB98. No genera movimientos reales."""
from decimal import Decimal as D, ROUND_HALF_UP, ROUND_DOWN

CENT = D('.01')
ZERO = D(0)


def red(v):
    return v.quantize(CENT, rounding=ROUND_HALF_UP)


def factor(v, f):
    return red(red(v / f) * f)


def dinero(v):
    return f'{v:.2f}'


def simular_contabilidad(documento, parametros):

    if documento['cuenta_especial_sin_debito']:
        return {
            'estado': 'CUENTA_ESPECIAL_SIN_DEBITO',
            'movimientos': [],
            'total': '0.00',
        }

    movimientos = []
    tipoiva = documento['tipo_iva']
    f = parametros['factor']
    tasaiva = parametros['iva']
    sobretasa = parametros['sobretasa']

    def agregar(codigo, neto, iva=ZERO, adicional=ZERO):

        total = neto + iva + adicional

        movimientos.append({
            'codigo': codigo,
            'neto': dinero(neto),
            'iva': dinero(iva),
            'sobretasa': dinero(adicional),
            'importe': dinero(total),
        })

        return total

    def percepcion(codigo, importe):

        # GIMB98: COMPUTE sin ROUNDED, luego factor.
        valor = (importe * D('10.5') / 100).quantize(
            CENT, rounding=ROUND_DOWN
        )

        valor = factor(valor, f)

        agregar('27' if int(codigo) > 20 else '13', valor)

    cargo = D(documento['total_propietario'])

    if cargo > 0:
        codigo = parametros['codigo_impuestos']
        agregar(codigo, cargo)

        if tipoiva == 6 and parametros['iva_impuestos']:
            percepcion(codigo, cargo)

    for posicion, concepto in enumerate(parametros['comisiones']):

        neto = sum(
            (
                D(fila['conceptos'][posicion]['neto'])
                for fila in documento['comisiones_por_partida']
            ),
            ZERO
        )

        if neto == 0:
            continue

        iva = ZERO
        adicional = ZERO

        if concepto['iva_contable']:

            iva = factor(red(neto * tasaiva / 100), f)

            if tipoiva == 2:
                adicional = factor(
                    red(iva * sobretasa / 100), f
                )

        importe = agregar(
            concepto['codigo'], neto, iva, adicional
        )

        if tipoiva == 6 and concepto['iva_contable']:
            percepcion(concepto['codigo'], importe)

    return {
        'estado': 'SIMULACION_CONTABLE',
        'movimientos': movimientos,
        'total': dinero(sum(
            (D(m['importe']) for m in movimientos),
            ZERO
        )),
    }
