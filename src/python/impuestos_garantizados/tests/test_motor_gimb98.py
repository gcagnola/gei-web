import sys
import unittest
import tempfile
import subprocess
import json

from pathlib import Path
from collections import Counter
from decimal import Decimal as D

BASE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(BASE))

from motor_gimb98 import reparto, red, factor
from parametros_cobol import leer_parametros

CLAVE = f"TM{'12345':>18}1"


def inquilino(cuenta, inicio='01012020', baja=' ', indice='001'):
    r = [' '] * 333
    r[:11] = cuenta
    r[119:122] = indice
    r[144] = baja
    r[325:333] = inicio
    return ''.join(r)


def distribucion(cuenta, porcentaje, garantia='G', clave=CLAVE):
    return (
        clave + cuenta
        + f'{int(D(porcentaje)*100):05d}'
        + garantia + ' '*18
    )


def propietario(cuenta, comision='100', iva='6'):
    r = [' '] * 198
    r[:11] = cuenta
    r[11:46] = 'PROPIETARIO DE PRUEBA'.ljust(35)
    r[145:148] = comision
    r[184] = iva
    return ''.join(r)


def concepto(codigo, habilita='N', comisiones='00000000',
             redondeo='000001', iva='N'):

    return (
        codigo
        + 'CONCEPTO DE PRUEBA'.ljust(40)
        + 'N00000000'
        + habilita + comisiones
        + 'N00000000'
        + ' '
        + redondeo
        + iva
    ).ljust(330)


def escribir(path, filas):
    path.write_bytes(
        ''.join(fila+'\n' for fila in filas).encode('latin-1')
    )


def crear_parametros(base, multiples=False):
    escribir(base/'INQREDONDE', ['000001'])
    escribir(base/'INQIVA', ['0210005000'])
    escribir(base/'TABLACOD', [
        concepto('31', 'S', '22240000' if multiples else '22000000'),
        concepto('22', iva='S'),
        concepto('24', iva='S', redondeo='000002'),
    ])


class TestReparto(unittest.TestCase):

    def calcular(self, distribuciones, inquilinos):
        return reparto(
            D('10000.00'),
            '01092026',
            '01102026',
            distribuciones,
            inquilinos,
            D(1),
            Counter()
        )[:2]

    def test_propietario_100(self):
        self.assertEqual(
            self.calcular([], {}),
            (D(100), D('10000.00'))
        )

    def test_inquilino_100(self):
        c = '11030000100'
        self.assertEqual(
            self.calcular(
                [distribucion(c, '100')],
                {c: inquilino(c)}
            ),
            (D(0), D(0))
        )

    def test_distribucion_parcial(self):
        c = '11030000100'
        self.assertEqual(
            self.calcular(
                [distribucion(c, '25')],
                {c: inquilino(c)}
            ),
            (D(75), D('7500.00'))
        )

    def test_distribucion_superior_100(self):
        a = '11030000100'
        b = '11030000200'

        self.assertEqual(
            self.calcular(
                [distribucion(a, '100'), distribucion(b, '100')],
                {a: inquilino(a), b: inquilino(b)}
            ),
            (D(0), D(0))
        )

    def test_baja(self):
        c = '11030000100'
        self.assertEqual(
            self.calcular(
                [distribucion(c, '100')],
                {c: inquilino(c, baja='B')}
            ),
            (D(100), D('10000.00'))
        )

    def test_indice_999(self):
        c = '11030000100'
        self.assertEqual(
            self.calcular(
                [distribucion(c, '100')],
                {c: inquilino(c, indice='999')}
            ),
            (D(100), D('10000.00'))
        )

    def test_inquilino_no_localizado(self):
        self.assertEqual(
            self.calcular(
                [distribucion('11030000100', '100')],
                {}
            ),
            (D(100), D('10000.00'))
        )

    def test_prorrateo(self):
        c = '11030000100'
        self.assertEqual(
            self.calcular(
                [distribucion(c, '100')],
                {c: inquilino(c, inicio='16092026')}
            ),
            (D(0), D('5000.00'))
        )

    def test_no_filtrar_garantia_en_gimb98(self):
        c = '11030000100'
        self.assertEqual(
            self.calcular(
                [distribucion(c, '50', garantia='N')],
                {c: inquilino(c)}
            ),
            (D(50), D('5000.00'))
        )

    def test_redondeo(self):
        self.assertEqual(red(D('10.125')), D('10.13'))
        self.assertEqual(red(D('10.124')), D('10.12'))
        self.assertEqual(factor(D('10.13'), D(1)), D('10.13'))


class TestParametros(unittest.TestCase):

    def test_parametros_originales(self):
        with tempfile.TemporaryDirectory() as tmp:
            base = Path(tmp)
            crear_parametros(base)

            p = leer_parametros(base)

            self.assertEqual(p['factor'], D(1))
            self.assertEqual(p['iva'], D(21))
            self.assertEqual(p['sobretasa'], D(50))
            self.assertEqual(
                [c['codigo'] for c in p['comisiones']],
                ['22']
            )

    def test_varios_codigos_comision(self):
        with tempfile.TemporaryDirectory() as tmp:
            base = Path(tmp)
            crear_parametros(base, multiples=True)

            p = leer_parametros(base)

            self.assertEqual(
                [c['codigo'] for c in p['comisiones']],
                ['22', '24']
            )
            self.assertEqual(
                [c['redondeo'] for c in p['comisiones']],
                [D(1), D(2)]
            )


class TestMotorCompleto(unittest.TestCase):

    def ejecutar_motor(self, sede, tasa, tipoiva, multiples=False):

        with tempfile.TemporaryDirectory(dir='/tmp') as tmp:

            base = Path(tmp)
            crear_parametros(base, multiples=multiples)

            sf = '12020000100'
            st = '22020000100'

            claves = [
                f"TM{'12345':>18}1",
                f"TM{'12345':>18}2"
            ]

            escribir(base/'MAEPART.TXT', [
                clave + cuenta
                + 'INMUEBLE DE PRUEBA'.ljust(35)
                + ' ' + ' '*18
                for clave, cuenta in zip(claves, [sf, st])
            ])

            escribir(base/'NOVPART.TXT', [
                clave
                + '10'
                + '00001000000'
                + '05102026'
                + '01092026'
                + '01102026'
                + '  '
                for clave in claves
            ])

            escribir(base/'IMPACAR.TXT', [])
            escribir(base/'INQUILINO.TXT', [])

            escribir(base/'PROPIETAR.TXT', [
                propietario(sf, tasa, tipoiva),
                propietario(st, tasa, tipoiva),
            ])

            salida = base/'resultado.json'

            subprocess.run([
                sys.executable,
                str(BASE/'motor_gimb98.py'),
                '--directorio', str(base),
                '--maestros', str(base),
                '--parametros-cobol', str(base),
                '--periodo', '202610',
                '--fecha', '2026-10-01',
                '--sucursal', sede,
                '--salida', str(salida),
            ], check=True, capture_output=True, text=True)

            resultado = json.loads(salida.read_text())

            self.assertEqual(
                resultado['estado'],
                'SIMULACION_NO_PUBLICABLE'
            )
            self.assertEqual(len(resultado['huellas_archivos']), 8)
            self.assertEqual(len(resultado['documentos']), 1)

            doc = resultado['documentos'][0]

            self.assertEqual(
                doc['cuenta'],
                sf if sede == 'SF' else st
            )
            self.assertEqual(doc['total_impuestos'], '10000.00')
            self.assertEqual(doc['total_propietario'], '10000.00')

            return doc

    def test_santa_fe_comision_10_iva(self):
        d = self.ejecutar_motor('SF', '100', '6')
        self.assertEqual(d['total_comision_iva'], '1210.00')

    def test_santo_tome_comision_10_iva(self):
        d = self.ejecutar_motor('ST', '100', '6')
        self.assertEqual(d['total_comision_iva'], '1210.00')

    def test_comision_cero(self):
        d = self.ejecutar_motor('ST', '000', '6')
        self.assertEqual(d['total_comision_iva'], '0.00')

    def test_comision_5(self):
        d = self.ejecutar_motor('ST', '050', '6')
        self.assertEqual(d['total_comision_iva'], '605.00')

    def test_comision_7_5(self):
        d = self.ejecutar_motor('ST', '075', '6')
        self.assertEqual(d['total_comision_iva'], '907.50')

    def test_comision_impresa_sin_iva(self):
        d = self.ejecutar_motor('SF', '100', '1')
        self.assertEqual(d['total_comision_iva'], '1000.00')

    def test_multiples_comisiones(self):
        d = self.ejecutar_motor('ST', '100', '6', multiples=True)
        self.assertEqual(d['total_comision_iva'], '2420.00')


if __name__ == '__main__':
    unittest.main()
