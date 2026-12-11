"""Extrae evidencia documental de DAILOC; no ejecuta COBOL ni calcula importes."""
import hashlib
import json
import re
import sys
from pathlib import Path
from dailoc_parser import parsear_dailoc

TIPOS = {'AG.SANTAF': 'SS', 'I. INMOB.': 'II', 'T. MUNIC.': 'TM',
         'GAS NAT.': 'GN', 'CLOACAS': 'CL', 'PAVIMENT': 'PV'}


def exportar(base):
    lotes = []
    for periodo in sorted(base.glob('20[0-9][0-9][01][0-9]')):
        if not re.fullmatch(r'20\d{2}(?:0[1-9]|1[012])', periodo.name) or periodo.name < '202606':
            continue
        for archivo in sorted(periodo.rglob('*')):
            if not archivo.is_file() or not re.fullmatch(r'dailoc\d*\.(SF|ST)\.txt', archivo.name, re.I):
                continue
            if archivo.is_symlink():
                raise ValueError(f'Enlace no permitido: {archivo}')
            sha = hashlib.sha256(archivo.read_bytes()).hexdigest()
            filas = []
            for d in parsear_dailoc(archivo):
                cuenta = d.cuenta.replace('/', '')
                if not re.fullmatch(r'[12]202\d{7}', cuenta) or cuenta[0] != ('1' if d.sede == 'SF' else '2'):
                    raise ValueError(f'Cuenta/sede inconsistente: {archivo} {d.cuenta} {d.sede}')
                for x in d.items:
                    if x.tipo not in TIPOS or not re.fullmatch(r'\d{2}/20\d{2}', x.periodo) or not x.partida or len(x.partida) > 18:
                        raise ValueError(f'Item no reconocido: {archivo} {x}')
                    filas.append(dict(ordinal=len(filas)+1, tipo=TIPOS[x.tipo], partida=x.partida,
                        sucursal_cobol=cuenta[0], cuenta_propietario_cobol=cuenta, numero=d.numero,
                        cuota=int(x.periodo[:2]), anio=int(x.periodo[3:]), importe=format(x.importe, '.2f'),
                        porcentaje_propietario=format(x.porcentaje_propietario, '.2f'),
                        importe_propietario=format(x.importe_propietario, '.2f'),
                        periodo_impreso=d.periodo_aaaamm or None, domicilio_impreso=x.inmueble))
            if not filas or hashlib.sha256(archivo.read_bytes()).hexdigest() != sha:
                raise ValueError(f'Archivo vacío o modificado: {archivo}')
            lotes.append(dict(periodo_liquidacion=periodo.name, archivo_origen=str(archivo.relative_to(base)), sha256_origen=sha, filas=filas))
    return lotes

if __name__ == '__main__':
    print(json.dumps(exportar(Path(sys.argv[1])), ensure_ascii=False))
