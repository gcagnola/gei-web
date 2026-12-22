import importlib.util
from email import policy
from email.parser import BytesParser
from pathlib import Path
import unittest
from unittest.mock import patch

p = Path(__file__).resolve().parents[1] / "gei-campana-autogestion.py"
spec = importlib.util.spec_from_file_location("campana", p)
m = importlib.util.module_from_spec(spec)
spec.loader.exec_module(m)


class TestCampana(unittest.TestCase):
    def setUp(self):
        self.gif = b"GIF89a" + b"muestra"
        self.contenido = {
            "gif_sha256": m.sha(self.gif),
            "asunto": "Invitación",
            "html": '<img src="https://example.invalid/autogestion-media/gei-autogestion-vista-previa.gif">'
                    '<a href="mailto:guastavinoeimbertycia@gmail.com">Contacto</a>',
            "texto": "Invitación",
        }
        self.r = {
            "id": 1, "message_id": "<gei-campana-1@geiycia.com.ar>", "postfix_id": None,
            "email": "cliente@example.invalid", "estado": "en_cola",
            "reservado_at": "2026-12-22 12:00:00-03", "ultimo_evento_at": "2026-12-22 12:00:01-03"
        }

    def test_mime(self):
        b = m.construir(self.contenido, self.gif, self.r["email"], self.r["message_id"])
        correo = BytesParser(policy=policy.default).parsebytes(b)
        self.assertEqual(str(correo["Reply-To"]), m.REPLY_TO)
        self.assertEqual(str(correo["To"]), self.r["email"])
        self.assertEqual(str(correo["Message-ID"]), self.r["message_id"])
        self.assertEqual(len(correo.get_all("To")), 1)
        self.assertIsNone(correo["Cc"])
        partes = list(correo.walk())
        gif = next(x for x in partes if x.get_content_type() == "image/gif")
        html = next(x for x in partes if x.get_content_type() == "text/html").get_content()
        self.assertEqual(gif.get_content_disposition(), "inline")
        self.assertEqual(gif.get_payload(decode=True), self.gif)
        self.assertIn("cid:" + gif["Content-ID"][1:-1], html)

    def test_detecta_gif_modificado(self):
        with self.assertRaises(ValueError):
            m.construir(self.contenido, b"GIF89adistinto", self.r["email"], self.r["message_id"])

    def test_correlacion_con_destino_y_messageid(self):
        logs = "\n".join([
            "2026-12-22T15:00:00.100Z relay postfix/cleanup[123]: ABCDE12: message-id=<gei-campana-1@geiycia.com.ar>",
            "2026-12-22T15:00:02Z relay postfix/smtp[123]: ABCDE12: to=<otro@example.invalid>, relay=x, dsn=2.0.0, status=sent (250 OK)",
            "2026-12-22T15:00:03Z relay postfix/smtp[123]: ABCDE12: to=<cliente@example.invalid>, relay=x, dsn=4.0.0, status=deferred (error)",
            "2026-12-22T15:00:04Z relay postfix/smtp[123]: ABCDE12: to=<cliente@example.invalid>, relay=x, dsn=2.0.0, status=sent (250 OK)",
        ])
        estados = [x[1] for x in m.extraer_eventos(logs, [self.r])]
        self.assertEqual(estados, ["en_cola", "diferido", "aceptado_smtp"])

    def test_reuso_queue_id_no_atribuye_ajeno(self):
        self.r["postfix_id"] = "ABCDE12"
        logs = "\n".join([
            "2026-12-22T15:01:00Z relay postfix/cleanup[123]: ABCDE12: message-id=<otro@geiycia.com.ar>",
            "2026-12-22T15:01:01Z relay postfix/smtp[123]: ABCDE12: to=<cliente@example.invalid>, relay=x, dsn=2.0.0, status=sent (250 OK)",
        ])
        self.assertEqual(list(m.extraer_eventos(logs, [self.r])), [])

    def test_default_no_envia(self):
        with patch.object(m, "artisan", return_value={"estados":{"pendiente":1}}), \
             patch.object(m, "enviar") as envio, patch.object(m, "conciliar") as conciliacion, \
             patch("sys.argv", ["programa"]):
            m.main()
            envio.assert_not_called()
            conciliacion.assert_not_called()

    def test_proteccion_desarrollo(self):
        from argparse import Namespace
        with patch.object(m.socket, "gethostname", return_value="gei-desarrollo"), patch.object(m, "cmd") as docker:
            with self.assertRaises(RuntimeError):
                m.enviar(Namespace())
            docker.assert_not_called()


if __name__ == "__main__":
    unittest.main()
