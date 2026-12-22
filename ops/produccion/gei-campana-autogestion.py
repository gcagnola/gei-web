#!/usr/bin/env python3
"""Auditoría y envío individual por el relay existente. Por defecto, NO envía."""
import argparse
import datetime as dt
import email.policy
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
import time
from email.message import EmailMessage
from email.utils import formataddr, formatdate, make_msgid

APP = "gei-app"
RELAY = "gei-mail-relay"
FROM = "sistemas@geiycia.com.ar"
REPLY_TO = "guastavinoeimbertycia@gmail.com"
GIF_REL = "src/public/autogestion-media/gei-autogestion-vista-previa.gif"
ROOT = Path(__file__).resolve().parents[2]
GAP = 120
CLEANUP = re.compile(r"postfix/cleanup\[\d+\]: ([A-Za-z0-9]+): message-id=(<[^>]+>)")
SMTP = re.compile(r"postfix/smtp\[\d+\]: ([A-Za-z0-9]+): to=<([^>]+)>.*?status=(sent|deferred|bounced)\s*(.*)")
STATUSES = {"sent": "aceptado_smtp", "deferred": "diferido", "bounced": "rechazado"}


def cmd(args, input=None, check=True):
    return subprocess.run(args, input=input, stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=check)


def artisan(accion, codigo, *opciones):
    p = cmd(["docker", "exec", "-w", "/var/www/html", APP, "php", "artisan",
             "portal:campana", accion, "--codigo=" + codigo, *opciones], check=False)
    if p.returncode:
        raise RuntimeError("Artisan: " + p.stdout.decode(errors="replace")[-1500:] +
                           p.stderr.decode(errors="replace")[-500:])
    for linea in reversed(p.stdout.decode().splitlines()):
        try:
            return json.loads(linea)
        except json.JSONDecodeError:
            continue
    raise RuntimeError("Artisan no devolvió JSON.")


def sha(data):
    return hashlib.sha256(data).hexdigest()


def utcnow():
    return dt.datetime.now(dt.timezone.utc)


def fecha(valor):
    v = str(valor).replace("Z", "+00:00")
    f = dt.datetime.fromisoformat(v)
    if f.tzinfo is None:
        # timestampTz de PostgreSQL debería incluir zona; sin ella no hay correlación segura.
        raise ValueError("Fecha sin zona horaria")
    return f.astimezone(dt.timezone.utc)


def construir(contenido, gif, destinatario, message_id):
    if sha(gif) != contenido["gif_sha256"]:
        raise ValueError("El GIF cambió con respecto a la campaña preparada.")
    if not gif.startswith((b"GIF87a", b"GIF89a")):
        raise ValueError("Formato GIF inválido.")
    cid = make_msgid(domain="geiycia.com.ar")
    html, n = re.subn(
        r'src="[^"]*/autogestion-media/gei-autogestion-vista-previa\.gif"',
        'src="cid:' + cid[1:-1] + '"', contenido["html"]
    )
    if n != 1 or REPLY_TO not in html:
        raise ValueError("Plantilla o firma inesperada.")
    m = EmailMessage(policy=email.policy.SMTP)
    m["From"] = formataddr(("Guastavino e Imbert", FROM))
    m["To"] = destinatario
    m["Reply-To"] = REPLY_TO
    m["Subject"] = contenido["asunto"]
    m["Date"] = formatdate(localtime=True)
    m["Message-ID"] = message_id
    m.set_content(contenido["texto"])
    m.add_alternative(html, subtype="html")
    m.get_payload()[-1].add_related(gif, maintype="image", subtype="gif",
                                    cid=cid, disposition="inline",
                                    filename="gei-autogestion-vista-previa.gif")
    return m.as_bytes()


def cola_vacia():
    p = cmd(["docker", "exec", RELAY, "postqueue", "-j"])
    return not p.stdout.strip()


def limite_postfix():
    p = cmd(["docker", "exec", RELAY, "postconf", "-h", "message_size_limit"])
    return int(p.stdout.strip())


def evento(codigo, id_, tipo, clave, cuando=None, cola=None, detalle=None):
    opciones = ["--id=" + str(id_), "--evento=" + tipo, "--clave=" + clave]
    if cuando:
        opciones.append("--fecha=" + cuando.isoformat())
    if cola:
        opciones.append("--postfix-id=" + cola)
    if detalle:
        opciones.append("--detalle=" + detalle[:600].replace("\x00", ""))
    return artisan("evento", codigo, *opciones)


def extraer_eventos(logs, registros):
    """Correlaciona queue ID por Message-ID exacto, destinatario y fecha de reserva."""
    mids = {r["message_id"]: r for r in registros}
    activos = {}
    # Si cleanup fue rotado, se permite el ID ya persistido, comprobando reserva,
    # destinatario y cualquier reutilización observada en los logs actuales.
    for r in registros:
        if r["postfix_id"] and r["estado"] not in ("aceptado_smtp", "rechazado"):
            activos[r["postfix_id"]] = r
    for linea in logs.splitlines():
        try:
            stamp, resto = linea.split(" ", 1)
            t = fecha(stamp)
        except (ValueError, TypeError):
            continue
        m = CLEANUP.search(resto)
        if m:
            q, mid = m.groups()
            r = mids.get(mid)
            if r is None or t < fecha(r["reservado_at"]):
                activos.pop(q, None)
                continue
            activos[q] = r
            if not r["postfix_id"]:
                yield r, "en_cola", q, t, None, sha(linea.encode())
            continue
        m = SMTP.search(resto)
        if not m:
            continue
        q, destino, status, detalle = m.groups()
        r = activos.get(q)
        if r is None or destino.lower() != r["email"].lower() or t < fecha(r["reservado_at"]):
            continue
        ultimo = fecha(r["ultimo_evento_at"]) if r["ultimo_evento_at"] else None
        if r["estado"] in ("aceptado_smtp", "rechazado"):
            continue
        # Una aceptación posterior que llegó antes de nuestro registro local
        # sigue siendo válida; los demás eventos históricos se omiten.
        if ultimo and t < ultimo and status not in ("sent", "bounced"):
            continue
        yield r, STATUSES[status], q, t, detalle, sha(linea.encode())


def conciliar(codigo, desde="2h"):
    regs = artisan("registros", codigo)
    if not regs:
        return 0
    p = cmd(["docker", "logs", "--timestamps", "--since", desde, RELAY])
    # Docker hace multiplex de stdout/stderr; ordenar por marca ISO para tratar
    # los eventos en secuencia. No se muestran logs de otros destinatarios.
    lineas = sorted((p.stdout + b"\n" + p.stderr).decode(errors="replace").splitlines())
    count = 0
    for r, tipo, q, t, detalle, clave in extraer_eventos("\n".join(lineas), regs):
        if r["estado"] in ("aceptado_smtp", "rechazado"):
            continue
        res = evento(codigo, r["id"], tipo, clave, t, q, detalle)
        r["estado"] = res["estado"]
        r["postfix_id"] = r["postfix_id"] or q
        if not res.get("duplicado"):
            print("Registro", r["id"], "-", tipo, "- Postfix", q, flush=True)
            count += 1
    return count


def verificar_contenido(contenido, gif):
    if (not contenido["url_base"].startswith("https://")
        or contenido["url_base"] != contenido["base_actual"]
        or not contenido["publico_habilitado"]
        or not contenido["rutas_ok"]
        or not contenido["archivos_ok"]):
        raise RuntimeError("Portal público o multimedia no verificados; no se reserva ningún destinatario.")
    if "http://192.168." in contenido["html"] or "http://192.168." in contenido["texto"]:
        raise RuntimeError("La campaña contiene enlaces de Desarrollo.")
    datos = construir(contenido, gif, "prueba@example.invalid", "<gei-medicion@geiycia.com.ar>")
    limite = limite_postfix()
    if limite and len(datos) + 4096 >= limite:
        raise RuntimeError("Tamaño MIME superior al límite del relay.")
    return len(datos)


def enviar(args):
    if socket.gethostname().split(".")[0] != "gei-produccion":
        raise RuntimeError("El envío real sólo se permite en gei-produccion.")
    if not (args.confirmar_proveedor and args.confirmar_portal and args.cantidad):
        raise RuntimeError("Requiere --confirmar-proveedor --confirmar-portal y --cantidad explícita.")
    if not 1 <= args.cantidad <= 50 or not 1 <= args.max_hora <= 50:
        raise RuntimeError("Cantidad y límite por hora deben estar entre 1 y 50.")
    gif = (ROOT / GIF_REL).read_bytes()
    contenido = artisan("contenido", args.codigo)
    print("Tamaño MIME estimado:", verificar_contenido(contenido, gif), "bytes", flush=True)
    # Lock en un archivo privado del administrador; no se crean timers ni procesos en background.
    lock = Path.home() / ".gei-campana-autogestion.lock"
    with open(lock, "a", encoding="utf-8") as f:
        os.chmod(lock, 0o600)
        fcntl.flock(f, fcntl.LOCK_EX | fcntl.LOCK_NB)
        conciliar(args.codigo, args.desde)
        for i in range(args.cantidad):
            if not cola_vacia():
                print("Pausa: la cola del relay no está vacía; se prioriza el correo existente.")
                break
            r = artisan("reservar", args.codigo, "--max-hora=" + str(args.max_hora))
            if "motivo" in r:
                print("Pausa:", r["motivo"])
                break
            mid, id_ = r["message_id"], r["id"]
            try:
                datos = construir(contenido, gif, r["email"], mid)
                p = cmd(["docker", "exec", "-i", RELAY, "/usr/sbin/sendmail",
                         "-i", "-f", FROM, r["email"]], input=datos, check=False)
                if p.returncode:
                    raise RuntimeError("sendmail retornó error: " + p.stderr.decode(errors="replace")[:300])
                evento(args.codigo, id_, "en_cola", sha((mid+"|aceptado_local").encode()), utcnow())
            except Exception as e:
                evento(args.codigo, id_, "revision", sha((mid+"|revision").encode()), utcnow(), detalle=str(e))
                print("Envío incierto. No se reintenta automáticamente.", file=sys.stderr)
                break
            # Espera a la aceptación del servidor remoto; nunca acumula campañas en la cola.
            confirmado = False
            for _ in range(12):
                time.sleep(5)
                conciliar(args.codigo, "2h")
                actual = next(x for x in artisan("registros", args.codigo) if x["id"] == id_)
                if actual["estado"] in ("aceptado_smtp", "rechazado", "diferido"):
                    confirmado = actual["estado"] == "aceptado_smtp"
                    break
            if not confirmado:
                print("Pausa: envío diferido, rechazado o sin confirmación remota. No se duplica.", flush=True)
                break
            if i + 1 < args.cantidad:
                time.sleep(GAP)
    print(json.dumps(artisan("estado", args.codigo), ensure_ascii=False, indent=2))


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("--codigo", default="autogestion-2026")
    p.add_argument("--conciliar", action="store_true", help="Actualiza registros a partir de logs, sin enviar.")
    p.add_argument("--desde", default="48h", help="Ventana de consulta de logs de Docker.")
    p.add_argument("--enviar", action="store_true", help="Habilita explícitamente el envío real.")
    p.add_argument("--confirmar-proveedor", action="store_true", help="Declara que el proveedor autorizó este uso.")
    p.add_argument("--confirmar-portal", action="store_true", help="Declara que se probaron los enlaces públicos y la activación real.")
    p.add_argument("--cantidad", type=int, help="Cantidad máxima de este lote, entre 1 y 50.")
    p.add_argument("--max-hora", type=int, default=30)
    args = p.parse_args()
    if args.enviar:
        enviar(args)
    else:
        if args.conciliar:
            conciliar(args.codigo, args.desde)
        print(json.dumps(artisan("estado", args.codigo), ensure_ascii=False, indent=2))


if __name__ == "__main__":
    try:
        main()
    except (RuntimeError, ValueError, OSError, subprocess.CalledProcessError) as e:
        print("DETENIDO:", str(e), file=sys.stderr)
        sys.exit(1)
