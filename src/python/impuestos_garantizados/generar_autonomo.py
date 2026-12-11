"""Generacion de PDF privados a partir de comprobantes persistidos."""

import argparse
import hashlib
import json
import os
import re
import shutil
import tempfile
import fcntl

from decimal import Decimal as D
from pathlib import Path
from types import SimpleNamespace

from pdf_autonomo import generar_pdf_autonomo


MESES = [
    'Enero', 'Febrero', 'Marzo', 'Abril',
    'Mayo', 'Junio', 'Julio', 'Agosto',
    'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'
]


def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def verificar(directorio, manifest):

    encontrados = {
        p.name for p in directorio.glob('*.pdf')
    }

    esperados = {
        fila['archivo'] for fila in manifest['pdf']
    }

    if encontrados != esperados:
        raise ValueError('Archivos PDF inconsistentes')

    for fila in manifest['pdf']:
        ruta = directorio / fila['archivo']

        if ruta.is_symlink() or sha(ruta) != fila['sha256']:
            raise ValueError(f'PDF alterado: {ruta.name}')


def main():

    parser = argparse.ArgumentParser()

    parser.add_argument('--entrada', type=Path, required=True)
    parser.add_argument('--resultado-motor', type=Path, required=True)
    parser.add_argument('--salida', type=Path, required=True)

    args = parser.parse_args()

    datos = json.loads(args.entrada.read_text(encoding='utf8'))

    motor = json.loads(
        args.resultado_motor.read_text(encoding='utf8')
    )

    if sha(args.resultado_motor) != datos['resultado_hash']:
        raise ValueError('Resultado original del motor alterado')

    sede = datos['sucursal']
    periodo = datos['periodo']

    if sede not in ('SF', 'ST'):
        raise ValueError('Sucursal invalida')

    if not re.fullmatch(r'\d{6}', periodo):
        raise ValueError('Periodo invalido')

    if not 1 <= int(periodo[4:]) <= 12:
        raise ValueError('Mes invalido')

    if (
        motor['periodo'] != periodo
        or motor['sucursal'] != sede
        or motor['estado'] != 'SIMULACION_NO_PUBLICABLE'
    ):
        raise ValueError('Identidad de resultado incorrecta')

    originales = {
        d['cuenta']: d for d in motor['documentos']
    }

    preparados = []
    numeros = set()
    cuentas = set()

    for doc in datos['documentos']:

        cuenta = doc['cuenta']
        numero = int(doc['numero'])

        if (
            cuenta in cuentas
            or numero in numeros
            or numero < 1
            or numero > 99999999
        ):
            raise ValueError('Numeracion incompatible')

        if doc['estado'] != 'NO_PUBLICADO':
            raise ValueError('Estado no autorizado')

        cuentas.add(cuenta)
        numeros.add(numero)

        original = originales[cuenta]

        if doc['propietario'] != original['propietario']:
            raise ValueError(f'Propietario incompatible: {cuenta}')

        for campo in (
            'total_impuestos',
            'total_propietario',
        ):
            if D(doc[campo]) != D(original[campo]):
                raise ValueError(f'Diferencia {cuenta}: {campo}')

        if (
            D(doc['total_comision_impresa'])
            != D(original['total_comision_iva'])
        ):
            raise ValueError(f'Comision incompatible: {cuenta}')

        items = []

        if len(doc['items']) != len(original['items']):
            raise ValueError(f'Cantidad incorrecta: {cuenta}')

        for fila, referencia in zip(
            doc['items'], original['items']
        ):

            for campo in (
                'clave_cobol', 'inmueble', 'tipo',
                'periodo', 'partida'
            ):
                if fila[campo] != referencia[campo]:
                    raise ValueError(
                        f'Diferencia {cuenta}: {campo}'
                    )

            for campo in (
                'importe',
                'porcentaje_propietario',
                'importe_propietario',
            ):
                if D(fila[campo]) != D(referencia[campo]):
                    raise ValueError(
                        f'Diferencia monetaria {cuenta}: {campo}'
                    )

            items.append(SimpleNamespace(
                inmueble=fila['inmueble'],
                tipo=fila['tipo'],
                periodo=fila['periodo'],
                partida=fila['partida'],
                importe=D(fila['importe']),
                porcentaje_propietario=D(
                    fila['porcentaje_propietario']
                ),
                importe_propietario=D(
                    fila['importe_propietario']
                )
            ))

        identificador = (
            f'IG-{sede}-{periodo}-{numero:08d}'
        )

        detalle = SimpleNamespace(
            cuenta=cuenta,
            numero=identificador,
            propietario=doc['propietario'],
            periodo=(
                MESES[int(periodo[4:]) - 1]
                + '/' + periodo[:4]
            ),
            sede=sede,
            items=items,
            total_impuestos=D(doc['total_impuestos']),
            total_propietario=D(doc['total_propietario']),
            total_comision_impresa=D(
                doc['total_comision_impresa']
            )
        )

        preparados.append((identificador, detalle))

    if not preparados:
        raise ValueError('No hay comprobantes para generar')

    huellas = {
        nombre: sha(Path(__file__).with_name(nombre))
        for nombre in (
            'generar_autonomo.py',
            'pdf_autonomo.py'
        )
    }

    logo = Path(__file__).with_name('GeI_fox.png')

    if logo.is_file():
        huellas['GeI_fox.png'] = sha(logo)

    identidad = {
        'entrada_sha256': sha(args.entrada),
        'resultado_motor_sha256': datos['resultado_hash'],
        'huellas_generador': huellas,
        'proceso_id': datos['proceso_id'],
        'sucursal': sede,
        'periodo': periodo,
        'publicable': False,
    }

    huella_lote = hashlib.sha256(
        json.dumps(
            identidad,
            sort_keys=True
        ).encode()
    ).hexdigest()

    args.salida.mkdir(parents=True, exist_ok=True)

    destino = args.salida / huella_lote

    with (args.salida / '.generacion.lock').open('a') as lock:

        fcntl.flock(lock, fcntl.LOCK_EX)

        if destino.exists():

            manifest = json.loads(
                (destino / 'manifest.json').read_text()
            )

            if manifest['identidad'] != identidad:
                raise ValueError('Manifiesto incompatible')

            verificar(destino, manifest)

            print('LOTE YA GENERADO: INTEGRIDAD OK')
            print('PDF:', len(manifest['pdf']))
            print('RUTA:', destino)

            return

        temporal = Path(tempfile.mkdtemp(
            prefix='.tmp-',
            dir=args.salida
        ))

        try:

            manifest = {
                'identidad': identidad,
                'estado': 'SIMULACION_NO_PUBLICABLE',
                'excluidos': datos['excluidos'],
                'pdf': []
            }

            for identificador, detalle in preparados:

                nombre = identificador + '.pdf'
                ruta = temporal / nombre

                generar_pdf_autonomo(
                    detalle,
                    ruta,
                    {}
                )

                if not ruta.read_bytes().startswith(b'%PDF-'):
                    raise ValueError(f'PDF invalido: {nombre}')

                manifest['pdf'].append({
                    'archivo': nombre,
                    'cuenta': detalle.cuenta,
                    'items': len(detalle.items),
                    'sha256': sha(ruta),
                    'total_impuestos': str(
                        detalle.total_impuestos
                    ),
                    'total_propietario': str(
                        detalle.total_propietario
                    ),
                    'total_comision_impresa': str(
                        detalle.total_comision_impresa
                    )
                })

                ruta.chmod(0o440)

            (temporal / 'manifest.json').write_text(
                json.dumps(
                    manifest,
                    ensure_ascii=False,
                    indent=2
                ),
                encoding='utf8'
            )

            verificar(temporal, manifest)

            # Consolidar el lote solo si todos los PDF son correctos.
            os.rename(temporal, destino)

        finally:

            if temporal.exists():
                shutil.rmtree(temporal)

    print('PDF GENERADOS:', len(manifest['pdf']))
    print('EXCLUIDOS:', len(manifest['excluidos']))
    print('ESTADO: SIMULACION_NO_PUBLICABLE')
    print('RUTA:', destino)
    print('GENERACION AUTONOMA: OK')


if __name__ == '__main__':
    main()
