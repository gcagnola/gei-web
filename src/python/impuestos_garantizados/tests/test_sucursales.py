"""Regresion CLI DAILOC; usa registros COBOL sinteticos y un renderer simulado."""
import contextlib
import io
import json
import sys
import tempfile
import types
import unittest
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from dailoc_parser import parsear_dailoc

# Este test comprueba parser, validacion, manifiestos y aislamiento de archivos.
# No sustituye la prueba de renderizado real en gei-desarrollo.
pdf = types.ModuleType("dailoc_pdf")
pdf.generar_pdf_dailoc = lambda det, dest, opts: dest.write_bytes(b"%PDF-1.4\n")
with patch.dict(sys.modules, {"dailoc_pdf": pdf}):
    import generar


def pagina(cuenta, numero=42, total="100,00", propietario="PROPIETARIO PRUEBA"):
    cabecera = f'{cuenta} ***{numero}'
    cab = ' ' * 15 + propietario.ljust(37) + 'DICIEMBRE de 2026'
    item = (' ' * 4 + 'DOMICILIO PRUEBA'.ljust(34) + 'TASA'.ljust(11)
            + '01/' + '2026' + '1234'.ljust(18) + '100,00'.rjust(12)
            + ' ' * 12 + '100,00' + '100,00'.rjust(10))
    return '\n'.join([cabecera, cab, item, f'TOTAL.........: {total} 0,00 {total}']) + '\f'


class SucursalesTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        self.entrada = self.root / 'entrada'
        self.entrada.mkdir()
        self.sf = self.entrada / 'dailoc.SF.txt'
        self.st = self.entrada / 'dailoc.st.txt'
        self.sf.write_text(pagina('120200001/01'), encoding='cp1252')
        self.st.write_text(pagina('120200002/01'), encoding='cp1252')

    def ejecutar(self, sede, accion='generar', esperado=0):
        salida = self.root / 'salida'
        if sede == 'ST':
            salida /= 'ST'
        resultado = self.root / 'resultado.json'
        args = ['generar.py', accion, '--sucursal', sede, '--directorio', str(self.entrada),
                '--periodo', '202612', '--salida', str(salida), '--resultado', str(resultado)]
        with patch.object(sys, 'argv', args), contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
            try:
                generar.main()
            except SystemExit as exc:
                self.assertEqual(exc.code, esperado)
            else:
                self.assertEqual(esperado, 0)
        return salida, json.loads(resultado.read_text())

    def test_parseo_y_generacion_aislados(self):
        self.assertEqual(parsear_dailoc(self.st)[0].sede, 'ST')
        sf, resumen_sf = self.ejecutar('SF')
        st, resumen_st = self.ejecutar('ST')
        for resumen in [resumen_sf, resumen_st]:
            self.assertEqual(resumen['pdf_generados'], 1)
            self.assertTrue(resumen['validacion_ok'])
        self.assertEqual(resumen_st['sucursal'], 'ST')
        sf_pdf = next((sf / 'pdf').glob('*.pdf'))
        st_pdf = next((st / 'pdf').glob('*.pdf'))
        self.assertEqual(sf_pdf.name, st_pdf.name)
        self.assertNotEqual(sf_pdf, st_pdf)
        detalle = json.loads((st / 'detalles.jsonl').read_text())
        self.assertEqual(detalle['cuenta'], '120200002/01')
        self.assertEqual(detalle['sede'], 'ST')
        self.st.write_text(pagina('120200002/01', numero=43), encoding='cp1252')
        self.ejecutar('ST')
        self.assertFalse(st_pdf.exists())
        self.assertTrue(sf_pdf.exists())

    def test_diferencia_st_bloquea_generacion(self):
        self.st.write_text(pagina('120200002/01', total='200,00'), encoding='cp1252')
        salida, analisis = self.ejecutar('ST', 'analizar')
        self.assertFalse(analisis['validacion_ok'])
        self.assertEqual(analisis['validaciones_con_diferencia'], 1)
        self.assertFalse(salida.exists())
        self.ejecutar('ST', esperado=1)
        self.assertFalse(salida.exists())

    def test_busqueda_no_utiliza_archivo_sf_como_st(self):
        self.st.unlink()
        self.assertIsNone(generar._buscar_origen(self.entrada, 'ST'))
        self.assertEqual(generar._buscar_origen(self.entrada), self.sf)


if __name__ == '__main__':
    unittest.main()
