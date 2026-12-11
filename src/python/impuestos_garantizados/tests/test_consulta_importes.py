import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from consulta_importes import calcular


class TestConsultaImportes(unittest.TestCase):
    def test_calculo_gimb98(self):
        base = {'importe': '10000.00', 'porcentaje': '100.00',
                'desde': '01092026', 'hasta': '01102026', 'inicio': '01012020', 'factor': '1'}
        self.assertEqual(calcular(base), '10000.00')
        self.assertEqual(calcular({**base, 'inicio': '16092026'}), '5000.00')
        self.assertEqual(calcular({**base, 'inicio': '16092026', 'porcentaje': '25.00'}), '1250.00')
        self.assertEqual(calcular({**base, 'importe': '100.01', 'porcentaje': '50'}), '50.01')
        self.assertIsNone(calcular({**base, 'inicio': '02102026'}))
        self.assertIsNone(calcular({**base, 'inicio': None}))
        self.assertIsNone(calcular({**base, 'factor': None}))
        self.assertIsNone(calcular({**base, 'porcentaje': '101'}))

    def test_lazzarino(self):
        base = {'porcentaje': '100.00', 'desde': '01122026', 'hasta': '31122026',
                'inicio': '01112018', 'factor': '1'}
        self.assertEqual(calcular({**base, 'importe': '8635.50'}), '8635.50')
        self.assertEqual(calcular({**base, 'importe': '19326.68'}), '19326.68')
