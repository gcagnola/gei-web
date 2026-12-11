from pathlib import Path
from decimal import Decimal
from xml.sax.saxutils import escape
from reportlab.lib import colors
from reportlab.lib.pagesizes import A4
from reportlab.lib.units import mm
from reportlab.lib.styles import getSampleStyleSheet, ParagraphStyle
from reportlab.platypus import (
    SimpleDocTemplate, Paragraph, Spacer, Table, TableStyle
)
import hashlib
import tempfile
import shutil
import json
import sys
import re

D = Decimal

VIOLETA = colors.HexColor("#8f159c")
CLARO = colors.HexColor("#ead8f4")

TIPOS = {
    "II": "I. INMOB.",
    "TM": "T. MUNIC.",
    "SS": "AG.SANTAF",
    "GN": "GAS NAT.",
    "CL": "CLOACAS",
    "PV": "PAVIMENT",
}

def sha(p):
    return hashlib.sha256(p.read_bytes()).hexdigest()

def dinero(n):
    return "$ " + f"{D(n):,.2f}".replace(
        ",", "#"
    ).replace(".", ",").replace("#", ".")

estilos = getSampleStyleSheet()

estilos.add(ParagraphStyle(
    name="DetalleGeI",
    fontName="Helvetica",
    fontSize=8,
    leading=10,
))

estilos.add(ParagraphStyle(
    name="EncabezadoGeI",
    fontName="Helvetica-Bold",
    fontSize=17,
    leading=21,
    textColor=VIOLETA,
))

def par(texto):
    return Paragraph(
        escape(str(texto)),
        estilos["DetalleGeI"]
    )

def pie(c, doc):
    c.setFont("Helvetica-Bold", 8)
    c.setFillColor(VIOLETA)

    c.drawCentredString(
        A4[0] / 2, 12 * mm,
        "RECONSTRUCCIÓN HISTÓRICA - NO PUBLICABLE"
    )

    c.setFont("Helvetica", 7)
    c.drawRightString(
        A4[0] - 15 * mm, 7 * mm,
        f"Página {doc.page}"
    )


def generar_parcial(d, destino):

    if (
        d["modalidad"] != "PARCIAL"
        or d["publicable"] is not False
        or d["total_impuestos"] is not None
        or d["items"]
        or not re.fullmatch(r"2202[0-9]{7}", d["cuenta"])
    ):
        raise ValueError("Reconstruccion parcial incompatible")

    for codigo in ["31", "22", "27"]:

        total = sum(
            (
                D(m["importe"])
                for m in d["movimientos_referencia"]
                if m["codigo"] == codigo
            ),
            D(0)
        )

        if total != D(d["codigo" + codigo]):
            raise ValueError("Movimiento contable incompatible")

    if D(d["codigo31"]) != D(d["total_propietario_reconstruido"]):
        raise ValueError("Total propietario incompatible")

    cuenta = d["cuenta"]
    periodo = d["periodo"]

    doc = SimpleDocTemplate(
        str(destino),
        pagesize=A4,
        leftMargin=15 * mm,
        rightMargin=15 * mm,
        topMargin=15 * mm,
        bottomMargin=19 * mm,
        title=f"Reconstruccion parcial ST {cuenta} {periodo}",
        author="Guastavino e Imbert",
        invariant=1,
    )

    elementos = [
        Paragraph(
            "GUASTAVINO E IMBERT",
            estilos["EncabezadoGeI"]
        ),
        Paragraph(
            "Impuestos garantizados - Santo Tomé",
            estilos["Heading2"]
        ),
        par("RECONSTRUCCIÓN HISTÓRICA PARCIAL - SIMULACIÓN"),
        Spacer(1, 5 * mm),
        par(f'Propietario: {d["propietario"]}'),
        par(
            f"Cuenta COBOL: "
            f"{cuenta[:4]}/{cuenta[4:9]}/{cuenta[9:]}"
        ),
        par(f"Período: {periodo[4:]}/{periodo[:4]}"),
        par(f'Proceso original: {d["fecha_proceso"]}'),
        par(f'Cierre contable: {d["fecha_corte"]}'),
        par(f'Liquidación: {d["fecha_liquidacion"]}'),
        Spacer(1, 7 * mm),
        Paragraph(
            "Movimientos contables originales",
            estilos["Heading3"]
        ),
    ]

    filas = [[
        "Correlativo", "Código", "Descripción", "Importe"
    ]]

    for m in sorted(
        d["movimientos_referencia"],
        key=lambda m: int(m["correlativo"])
    ):
        filas.append([
            str(m["correlativo"]),
            m["codigo"],
            par(m["descripcion"]),
            dinero(m["importe"])
        ])

    tabla = Table(
        filas,
        colWidths=[25*mm, 17*mm, 98*mm, 40*mm],
        repeatRows=1
    )

    tabla.setStyle(TableStyle([
        ("BACKGROUND", (0, 0), (-1, 0), VIOLETA),
        ("TEXTCOLOR", (0, 0), (-1, 0), colors.white),
        ("FONTNAME", (0, 0), (-1, 0), "Helvetica-Bold"),
        ("FONTSIZE", (0, 0), (-1, -1), 9),
        ("ALIGN", (3, 1), (3, -1), "RIGHT"),
        ("VALIGN", (0, 0), (-1, -1), "MIDDLE"),
        ("ROWBACKGROUNDS", (0, 1), (-1, -1),
            [colors.white, CLARO]),
        ("TOPPADDING", (0, 0), (-1, -1), 6),
        ("BOTTOMPADDING", (0, 0), (-1, -1), 6),
    ]))

    elementos.extend([
        tabla,
        Spacer(1, 7 * mm),
    ])

    total_contable = sum(
        (D(d["codigo" + c]) for c in ["31", "22", "27"]),
        D(0)
    )

    resumen = [
        ["Total nominal de impuestos", "NO DISPONIBLE"],
        ["Impuestos a cargo del propietario", dinero(d["codigo31"])],
        ["Comisión contabilizada", dinero(d["codigo22"])],
        ["Percepción contabilizada", dinero(d["codigo27"])],
        ["Total de movimientos contables", dinero(total_contable)],
    ]

    tr = Table(resumen, colWidths=[120*mm, 60*mm])

    tr.setStyle(TableStyle([
        ("FONTNAME", (0, 0), (-1, -1), "Helvetica"),
        ("FONTSIZE", (0, 0), (-1, -1), 10),
        ("ALIGN", (1, 0), (1, -1), "RIGHT"),
        ("BACKGROUND", (0, 1), (-1, 1), CLARO),
        ("FONTNAME", (0, 1), (-1, 1), "Helvetica-Bold"),
        ("BACKGROUND", (0, 4), (-1, 4), CLARO),
        ("TOPPADDING", (0, 0), (-1, -1), 6),
        ("BOTTOMPADDING", (0, 0), (-1, -1), 6),
    ]))

    elementos.extend([
        tr,
        Spacer(1, 8 * mm),
        Paragraph(
            "Alcance de la reconstrucción",
            estilos["Heading3"]
        ),
        par(
            "Los importes corresponden a movimientos contables "
            "originales de COBOL identificados en el lote de "
            "impuestos garantizados."
        ),
        Spacer(1, 3 * mm),
        par(
            "No fue posible recuperar de manera unívoca la "
            "distribución por partida fiscal. Por ese motivo "
            "no se informa un detalle de impuestos individuales, "
            "ni cuotas, vencimientos o porcentajes estimados."
        ),
        Spacer(1, 3 * mm),
        par(
            "Este documento no reemplaza al comprobante fiscal "
            "original. Uso interno de auditoría."
        ),
    ])

    doc.build(
        elementos,
        onFirstPage=pie,
        onLaterPages=pie
    )


def generar(d, destino):

    if d.get("modalidad") == "PARCIAL":
        return generar_parcial(d, destino)


    cuenta = d["cuenta"]

    if not re.fullmatch(r"2202[0-9]{7}", cuenta):
        raise ValueError("Cuenta invalida")

    if d["publicable"] is not False:
        raise ValueError("Documento no autorizado")

    nominal = sum(
        (D(i["importe_nominal"]) for i in d["items"]), D(0)
    )

    propietario = sum(
        (
            D(i["saldo_propietario_reconstruido"])
            for i in d["items"]
        ), D(0)
    )

    inquilinos = sum(
        (D(i["debitos_inquilinos"]) for i in d["items"]), D(0)
    )

    if nominal != D(d["total_impuestos"]):
        raise ValueError("Total nominal incompatible")

    if propietario != D(d["codigo31"]):
        raise ValueError("Codigo 31 incompatible")

    if nominal != propietario + inquilinos:
        raise ValueError("Distribucion incompatible")

    periodo = d["periodo"]

    doc = SimpleDocTemplate(
        str(destino),
        pagesize=A4,
        leftMargin=15 * mm,
        rightMargin=15 * mm,
        topMargin=15 * mm,
        bottomMargin=19 * mm,
        title=f"Impuestos garantizados ST {cuenta} {periodo}",
        author="Guastavino e Imbert",
        invariant=1,
    )

    elementos = [
        Paragraph(
            "GUASTAVINO E IMBERT",
            estilos["EncabezadoGeI"]
        ),
        Paragraph(
            "Impuestos garantizados - Santo Tomé",
            estilos["Heading2"]
        ),
        par("RECONSTRUCCIÓN HISTÓRICA - SIMULACIÓN"),
        Spacer(1, 5 * mm),
        par(f'Propietario: {d["propietario"]}'),
        par(
            "Cuenta COBOL: "
            f"{cuenta[:4]}/{cuenta[4:9]}/{cuenta[9:]}"
        ),
        par(f"Período: {periodo[4:]}/{periodo[:4]}"),
        par(f'Cálculo original: {d["fecha_proceso"]}'),
        par(f'Cierre contable: {d["fecha_corte"]}'),
        par(f'Liquidación: {d["fecha_liquidacion"]}'),
        Spacer(1, 5 * mm),
    ]

    filas = [[
        "Inmueble",
        "Tipo",
        "Partida",
        "Nominal",
        "Inquilinos",
        "Propietario"
    ]]

    for i in d["items"]:

        filas.append([
            par(i["inmueble"]),
            par(TIPOS.get(i["tipo"], i["tipo"])),
            par(i["partida"]),
            dinero(i["importe_nominal"]),
            dinero(i["debitos_inquilinos"]),
            dinero(i["saldo_propietario_reconstruido"])
        ])

    tabla = Table(
        filas,
        colWidths=[45*mm, 20*mm, 31*mm, 28*mm, 28*mm, 28*mm],
        repeatRows=1,
    )

    tabla.setStyle(TableStyle([
        ("BACKGROUND", (0, 0), (-1, 0), VIOLETA),
        ("TEXTCOLOR", (0, 0), (-1, 0), colors.white),
        ("FONTNAME", (0, 0), (-1, 0), "Helvetica-Bold"),
        ("FONTSIZE", (0, 0), (-1, -1), 8),
        ("ALIGN", (3, 1), (-1, -1), "RIGHT"),
        ("VALIGN", (0, 0), (-1, -1), "MIDDLE"),
        ("ROWBACKGROUNDS", (0, 1), (-1, -1),
            [colors.white, CLARO]),
        ("BOTTOMPADDING", (0, 0), (-1, -1), 5),
        ("TOPPADDING", (0, 0), (-1, -1), 5),
    ]))

    elementos.extend([
        tabla,
        Spacer(1, 6 * mm)
    ])

    resumen = [
        ["Total impuestos reconstruidos", dinero(nominal)],
        ["Total debitado a inquilinos", dinero(inquilinos)],
        ["Total a cargo del propietario", dinero(propietario)],
        ["Comisión contabilizada - Código 22",
            dinero(d["codigo22"])],
        ["Percepción contabilizada - Código 27",
            dinero(d["codigo27"])],
    ]

    tabla_resumen = Table(
        resumen,
        colWidths=[125*mm, 55*mm],
    )

    tabla_resumen.setStyle(TableStyle([
        ("FONTNAME", (0, 0), (-1, -1), "Helvetica"),
        ("FONTSIZE", (0, 0), (-1, -1), 10),
        ("ALIGN", (1, 0), (1, -1), "RIGHT"),
        ("BACKGROUND", (0, 2), (-1, 2), CLARO),
        ("FONTNAME", (0, 2), (-1, 2), "Helvetica-Bold"),
        ("BOTTOMPADDING", (0, 0), (-1, -1), 6),
    ]))

    elementos.extend([
        tabla_resumen,
        Spacer(1, 7 * mm),
        par(
            "Documento elaborado mediante reconstrucción "
            "condicional de registros históricos COBOL."
        ),
        Spacer(1, 2 * mm),
        par(
            "Cuotas, fechas fiscales y porcentajes originales: "
            "no disponibles. Los importes reconstruidos "
            "no certifican la integridad del archivo fiscal original."
        ),
        Spacer(1, 2 * mm),
        par(
            "La comisión informada corresponde al movimiento "
            "contable y no necesariamente a la comisión "
            "que hubiera impreso GIMB98."
        )
    ])

    doc.build(
        elementos,
        onFirstPage=pie,
        onLaterPages=pie
    )

def main():

    entrada = Path(sys.argv[1])
    base = Path(sys.argv[2])

    datos = json.loads(entrada.read_text(encoding="utf8"))
    periodo = datos["periodo"]

    if (
        datos["sucursal"] != "ST"
        or datos["estado"] != "RECONSTRUCCION_NO_PUBLICABLE"
        or periodo not in {"202610", "202611"}
    ):
        raise RuntimeError("Entrada incompatible")

    evidencia = None

    if datos.get("modalidad") == "PARCIAL":

        evidencia = Path(sys.argv[3])

        fuentes = [
            digest
            for ruta, digest in datos["fuentes"].items()
            if Path(ruta).name == f"CTACTEPRO-ST-{periodo}.txt"
        ]

        if len(fuentes) != 1 or sha(evidencia) != fuentes[0]:
            raise RuntimeError("Evidencia contable incompatible")

        registros = evidencia.read_bytes().splitlines()

        if len(registros) != datos["cantidad_movimientos"]:
            raise RuntimeError("Cantidad de movimientos incompatible")

        reales = {}

        for raw in registros:
            assert len(raw) == 112
            assert raw.startswith(b"2202")
            assert raw[19:21] in {b"31", b"22", b"27"}
            assert raw[38:39] in {b"+", b"-"}
            assert raw[27:38].isdigit()
            assert raw[11:19] == (
                b"20261001" if periodo == "202610"
                else b"20261102"
            )

            numero = int(raw[21:27])
            assert numero not in reales

            importe = D(raw[27:38].decode()) / 100

            if raw[38:39] == b"-":
                importe = -importe

            reales[numero] = (
                raw[:11].decode(),
                raw[19:21].decode(),
                importe,
                raw[39:79].decode("latin1").strip(),
            )

        assert sorted(reales) == list(range(
            datos["correlativo_desde"],
            datos["correlativo_hasta"] + 1
        ))

        usados = set()

        for d in datos["documentos"]:
            for m in d["movimientos_referencia"]:
                numero = int(m["correlativo"])
                assert numero not in usados
                usados.add(numero)

                assert reales[numero] == (
                    d["cuenta"],
                    m["codigo"],
                    D(m["importe"]),
                    m["descripcion"]
                )

    identidad = {
        "entrada_sha256": sha(entrada),
        "generador_sha256": sha(Path(__file__)),
        "sucursal": "ST",
        "periodo": periodo,
    }

    lote = hashlib.sha256(
        json.dumps(
            identidad, sort_keys=True
        ).encode()
    ).hexdigest()

    padre = base / "ST" / periodo
    padre.mkdir(parents=True, exist_ok=True)

    destino = padre / lote

    if destino.exists():
        manifest = json.loads(
            (destino / "manifest.json").read_text()
        )

        if manifest["identidad"] != identidad:
            raise RuntimeError("Lote incompatible")

        for pdf in manifest["pdf"]:
            archivo = destino / pdf["archivo"]

            if sha(archivo) != pdf["sha256"]:
                raise RuntimeError("PDF alterado")

        if evidencia is not None:
            copia = destino / "CTACTEPRO-lote.txt"
            if sha(copia) != sha(evidencia):
                raise RuntimeError("Evidencia contable alterada")

        print("LOTE EXISTENTE VERIFICADO:", destino)
        return

    temporal = Path(
        tempfile.mkdtemp(prefix=".tmp-", dir=padre)
    )

    try:
        pdfs = []
        cuentas = set()

        shutil.copyfile(
            entrada,
            temporal / "reconstruccion.json"
        )

        if evidencia is not None:
            shutil.copyfile(
                evidencia,
                temporal / "CTACTEPRO-lote.txt"
            )

        for d in datos["documentos"]:

            cuenta = d["cuenta"]

            if cuenta in cuentas or d["periodo"] != periodo:
                raise RuntimeError("Cuenta o periodo incompatible")

            cuentas.add(cuenta)

            nombre = f"RH-ST-{periodo}-{cuenta}.pdf"

            archivo = temporal / nombre

            generar(d, archivo)

            pdfs.append({
                "archivo": nombre,
                "cuenta": cuenta,
                "propietario": d["propietario"],
                "modalidad": d.get("modalidad", "DETALLADA"),
                "items": len(d["items"]),
                "total_impuestos": d["total_impuestos"],
                "total_propietario":
                    d["total_propietario_reconstruido"],
                "comision_contabilizada": d["codigo22"],
                "sha256": sha(archivo),
                "bytes": archivo.stat().st_size,
            })

        manifest = {
            "identidad": identidad,
            "estado": "RECONSTRUCCION_NO_PUBLICABLE",
            "pdf": pdfs,
            "observados": datos["observados"],
        }

        if evidencia is not None:
            manifest["evidencia_contable"] = {
                "archivo": "CTACTEPRO-lote.txt",
                "sha256": sha(evidencia),
                "movimientos": datos["cantidad_movimientos"],
                "correlativo_desde": datos["correlativo_desde"],
                "correlativo_hasta": datos["correlativo_hasta"],
            }

        (temporal / "manifest.json").write_text(
            json.dumps(manifest, ensure_ascii=False, indent=2),
            encoding="utf8"
        )

        for archivo in temporal.iterdir():
            archivo.chmod(0o440)

        temporal.chmod(0o550)
        temporal.rename(destino)

    except Exception:
        if temporal.exists():
            temporal.chmod(0o750)
            shutil.rmtree(temporal)
        raise

    print("PERIODO:", periodo)
    print("PDF GENERADOS:", len(pdfs))
    print("RENGLONES:", sum(d["items"] for d in pdfs))
    print("LOTE:", lote)
    print("DIRECTORIO:", destino)
    print("ESTADO: RECONSTRUCCION_NO_PUBLICABLE")

if __name__ == "__main__":
    main()
