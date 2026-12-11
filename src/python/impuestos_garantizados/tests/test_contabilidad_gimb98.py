import sys
import unittest

from pathlib import Path
from decimal import Decimal as D

BASE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(BASE))

from contabilidad_gimb98 import simular_contabilidad


def parametros(iva_contable=True, iva_impuestos=False):
    return {
        'factor': D(1),
        'iva': D(21),
        'sobretasa': D(50),
        'codigo_impuestos': '31',
        'iva_impuestos': iva_impuestos,
        'comisiones': [{
            'codigo': '22',
            'redondeo': D(1),
            'iva_contable': iva_contable,
        }],
    }


def documento(tipoiva=6, cargo='10000.00',
              comisiones=('1000.00',), especial=False):

    return {
        'tipo_iva': tipoiva,
        'total_propietario': cargo,
        'cuenta_especial_sin_debito': especial,
        'comisiones_por_partida': [
            {
                'conceptos': [{
                    'codigo': '22',
                    'neto': importe,
                }]
            }
            for importe in comisiones
        ],
    }


class TestContabilidadGimb98(unittest.TestCase):

    def movimientos(self, doc, params=None):

        resultado = simular_contabilidad(
            doc, params or parametros()
        )

        return resultado['movimientos']

    def por_codigo(self, movimientos, codigo):

        return sum(
            (D(m['importe']) for m in movimientos
             if m['codigo'] == codigo),
            D(0)
        )

    def test_codigo31(self):

        m = self.movimientos(documento())

        self.assertEqual(
            self.por_codigo(m, '31'), D('10000.00')
        )

    def test_tipo_iva_1(self):

        m = self.movimientos(documento(tipoiva=1))

        self.assertEqual(
            self.por_codigo(m, '22'), D('1210.00')
        )
        self.assertEqual(
            self.por_codigo(m, '27'), D(0)
        )

    def test_tipo_iva_2_sobretasa(self):

        m = self.movimientos(documento(tipoiva=2))

        self.assertEqual(
            self.por_codigo(m, '22'), D('1315.00')
        )

        com = next(x for x in m if x['codigo'] == '22')

        self.assertEqual(com['iva'], '210.00')
        self.assertEqual(com['sobretasa'], '105.00')

    def test_tipo_iva_3(self):

        m = self.movimientos(documento(tipoiva=3))

        self.assertEqual(
            self.por_codigo(m, '22'), D('1210.00')
        )
        self.assertEqual(
            self.por_codigo(m, '27'), D(0)
        )

    def test_tipo_iva_5(self):

        m = self.movimientos(documento(tipoiva=5))

        self.assertEqual(
            self.por_codigo(m, '22'), D('1210.00')
        )
        self.assertEqual(
            self.por_codigo(m, '27'), D(0)
        )

    def test_tipo_iva_6_percepcion(self):

        m = self.movimientos(documento(tipoiva=6))

        self.assertEqual(
            self.por_codigo(m, '22'), D('1210.00')
        )
        self.assertEqual(
            self.por_codigo(m, '27'), D('127.05')
        )

    def test_percepcion_truncamiento(self):

        m = self.movimientos(documento(
            cargo='0.00',
            comisiones=('1.00',),
        ))

        self.assertEqual(
            self.por_codigo(m, '22'), D('1.21')
        )
        self.assertEqual(
            self.por_codigo(m, '27'), D('0.12')
        )

    def test_concepto_sin_iva(self):

        m = self.movimientos(
            documento(),
            parametros(iva_contable=False)
        )

        self.assertEqual(
            self.por_codigo(m, '22'), D('1000.00')
        )
        self.assertEqual(
            self.por_codigo(m, '27'), D(0)
        )

    def test_impuesto_sin_cargo_propietario(self):

        m = self.movimientos(documento(cargo='0.00'))

        self.assertEqual(
            self.por_codigo(m, '31'), D(0)
        )
        self.assertEqual(
            self.por_codigo(m, '22'), D('1210.00')
        )

    def test_comision_cero(self):

        m = self.movimientos(documento(
            comisiones=('0.00',)
        ))

        self.assertEqual(len(m), 1)
        self.assertEqual(m[0]['codigo'], '31')

    def test_iva_sobre_comision_acumulada(self):

        m = self.movimientos(documento(
            tipoiva=5,
            cargo='0.00',
            comisiones=('0.03', '0.03')
        ))

        self.assertEqual(
            self.por_codigo(m, '22'), D('0.07')
        )

        # Neto acumulado: 0.06
        # IVA contable acumulado: 0.01
        # IVA calculado por partida: 0.01 + 0.01

        self.assertEqual(m[0]['iva'], '0.01')

    def test_cuenta_especial_sin_debito(self):

        resultado = simular_contabilidad(
            documento(especial=True),
            parametros()
        )

        self.assertEqual(resultado['movimientos'], [])
        self.assertEqual(resultado['total'], '0.00')
        self.assertEqual(
            resultado['estado'],
            'CUENTA_ESPECIAL_SIN_DEBITO'
        )

    def test_total_contable(self):

        resultado = simular_contabilidad(
            documento(),
            parametros()
        )

        self.assertEqual(
            resultado['total'], '11337.05'
        )


if __name__ == '__main__':
    unittest.main()
