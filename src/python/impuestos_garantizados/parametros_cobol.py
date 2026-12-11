"""Lectura de parametros fiscales utilizados por GIMB98."""
from decimal import Decimal as D
from pathlib import Path


def numero(raw, campo):
    if not raw.isdigit():
        raise ValueError(f"{campo}: dato no numerico {raw!r}")
    return D(raw.decode("ascii"))


def leer_parametros(directorio):
    directorio = Path(directorio)
    avisos = []

    redondeo = (directorio / "INQREDONDE").read_bytes()
    iva = (directorio / "INQIVA").read_bytes()
    tabla = (directorio / "TABLACOD").read_bytes()

    filas_red = redondeo.splitlines()
    if not filas_red or len(filas_red[0]) < 6:
        raise ValueError("INQREDONDE incompleto")

    raw_factor = filas_red[0][:6]

    if not raw_factor.isdigit() or int(raw_factor) == 0:
        factor = D(1)
        avisos.append("FACTOR_NORMALIZADO_A_1")
    else:
        factor = numero(raw_factor, "FACTOR")

    filas_iva = iva.splitlines()

    if not filas_iva or len(filas_iva[0]) < 10:
        raise ValueError("INQIVA incompleto")

    tasa_iva = numero(filas_iva[0][:5], "TASAIVA") / 100
    sobretasa = numero(filas_iva[0][5:10], "SOBRETA") / 100

    conceptos = {}

    for n, fila in enumerate(tabla.splitlines(), 1):

        if fila.startswith(b"/*"):
            break

        if len(fila) < 77 or not fila[:2].isdigit():
            raise ValueError(f"TABLACOD: linea invalida {n}")

        codigo = fila[:2].decode("ascii")

        if codigo in conceptos:
            raise ValueError(f"TABLACOD: codigo duplicado {codigo}")

        conceptos[codigo] = {
            "descripcion": fila[2:42].decode("latin-1").strip(),
            "comision_impuestos": fila[51:52].decode("ascii"),
            "codigos_comision": [
                fila[i:i+2].decode("ascii")
                for i in range(52, 60, 2)
            ],
            "redondeo_raw": fila[70:76],
            "iva": fila[76:77].decode("ascii"),
        }

    if "31" not in conceptos:
        raise ValueError("Falta concepto 31")

    comisiones = []

    if conceptos["31"]["comision_impuestos"] == "S":

        for codigo in conceptos["31"]["codigos_comision"]:

            if codigo == "00":
                break

            if codigo not in conceptos:
                raise ValueError(f"Falta concepto de comision {codigo}")

            c = conceptos[codigo]
            raw = c["redondeo_raw"]

            if not raw.isdigit() or int(raw) == 0:
                red = D(1)
                avisos.append(f"REDONDEO_{codigo}_NORMALIZADO_A_1")
            else:
                red = numero(raw, f"TREDOND_{codigo}")

            comisiones.append({
                "codigo": codigo,
                "descripcion": c["descripcion"],
                "redondeo": red,
                "iva_contable": c["iva"] == "S",
            })

    return {
        "factor": factor,
        "iva": tasa_iva,
        "sobretasa": sobretasa,
        "codigo_impuestos": "31",
        "iva_impuestos": conceptos["31"]["iva"] == "S",
        "comisiones": comisiones,
        "avisos": avisos,
    }
