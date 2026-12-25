"""Локальный веб-интерфейс модуля чертежей (без PHP, без очереди, без БД).

Запуск:  python -m prx_workers.drawing serve [--host 127.0.0.1] [--port 8080]

Что умеет: загрузить DXF или PDF, выбрать вид чертежа, отредактировать профиль (JSON,
с проверкой), получить drawing-result.v1, текст для LLM и выгрузку XLSX/JSON/TXT.
PDF разбирается через VLM: нужны LOCAL_API_URL и DEFAULT_LLM_MODEL (как у воркера).
Без PHP нет ни авторизации, ни учёта: сервис для одного пользователя в закрытой сети.
Не выставляйте его наружу без прокси с авторизацией.

Ответы — JSON. Ошибки разбора — код из DrawingError (тот же, что в воркере), профиль — `profile_invalid`.
"""

from __future__ import annotations

import asyncio
import email.policy
import json
import logging
import os
import tempfile
from dataclasses import asdict
from email.parser import BytesParser
from http import HTTPStatus
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from . import profile as profile_mod
from . import result as result_mod
from .dxf_reader import DrawingError
from .export import to_xlsx
from .llm_text import to_llm_text
from .pipeline import analyze_dxf
from .profile import ProfileError

log = logging.getLogger("prx.drawing.web")

MAX_UPLOAD_BYTES = 150 * 1024 * 1024  # тот же лимит, что у воркера
KINDS = ("assembly", "electrical")
STATIC_HTML = Path(__file__).with_name("web_index.html")


def _parse_multipart(content_type: str, body: bytes) -> dict:
    """multipart/form-data без устаревшего модуля cgi: поля → строка или {filename, data}."""
    head = b"Content-Type: " + content_type.encode("latin-1") + b"\r\nMIME-Version: 1.0\r\n\r\n"
    msg = BytesParser(policy=email.policy.HTTP).parsebytes(head + body)
    fields: dict = {}
    if not msg.is_multipart():
        raise ValueError("expected multipart/form-data")
    for part in msg.iter_parts():
        name = part.get_param("name", header="content-disposition")
        if not name:
            continue
        data = part.get_payload(decode=True) or b""
        if part.get_filename():
            fields[name] = {"filename": part.get_filename(), "data": data}
        else:
            fields[name] = data.decode("utf-8", errors="replace")
    return fields


def _profile_from_text(text: str | None) -> profile_mod.Profile:
    if not text or not text.strip():
        return profile_mod.default()
    try:
        data = json.loads(text)
    except json.JSONDecodeError as exc:
        raise ProfileError(f"профиль не JSON: {exc.msg} (строка {exc.lineno})") from None
    if not isinstance(data, dict):
        raise ProfileError("профиль должен быть JSON-объектом")
    return profile_mod.from_dict(data)


def run_analysis(filename: str, data: bytes, kind: str, profile: profile_mod.Profile) -> dict:
    """Разобрать файл. Возвращает drawing-result.v1; ошибки — DrawingError/ProfileError."""
    suffix = Path(filename).suffix.lower()
    if suffix not in (".dxf", ".pdf"):
        raise DrawingError("unsupported_file_type")
    if kind not in KINDS:
        raise DrawingError("kind_invalid")
    with tempfile.TemporaryDirectory(prefix="prx410_web_") as tmp:
        path = Path(tmp) / f"drawing{suffix}"
        path.write_bytes(data)
        if suffix == ".dxf":
            return analyze_dxf(path, kind, profile)
        return _analyze_pdf(path, kind, profile)


def _analyze_pdf(path: Path, kind: str, profile: profile_mod.Profile) -> dict:
    from .raster import analyze_pdf_raster
    from .vlm import extract_tile, model_override_notes

    return asyncio.run(analyze_pdf_raster(path, kind, profile, extract_tile,
                                          notes=model_override_notes(profile)))


class Handler(BaseHTTPRequestHandler):
    server_version = "prx410-drawing"

    # --- ответы -------------------------------------------------------------
    def _send(self, status: int, body: bytes, content_type: str, filename: str | None = None) -> None:
        self.send_response(status)
        self.send_header("Content-Type", content_type)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("X-Content-Type-Options", "nosniff")
        self.send_header("Cache-Control", "no-store")
        if filename:
            self.send_header("Content-Disposition", f"attachment; filename=\"{filename}\"")
        self.end_headers()
        self.wfile.write(body)

    def _json(self, status: int, payload: dict) -> None:
        self._send(status, json.dumps(payload, ensure_ascii=False).encode("utf-8"),
                   "application/json; charset=utf-8")

    def _error(self, status: int, code: str, message: str = "") -> None:
        self._json(status, {"ok": False, "error": code, "message": message})

    def _body(self) -> bytes | None:
        length = int(self.headers.get("Content-Length") or 0)
        if length > MAX_UPLOAD_BYTES:
            self._error(HTTPStatus.REQUEST_ENTITY_TOO_LARGE, "file_too_large")
            return None
        return self.rfile.read(length) if length else b""

    # --- маршруты -----------------------------------------------------------
    def do_GET(self):  # noqa: N802
        if self.path in ("/", "/index.html"):
            self._send(200, STATIC_HTML.read_bytes(), "text/html; charset=utf-8")
        elif self.path == "/api/profile/template":
            self._json(200, {"ok": True, "profile": asdict(profile_mod.Profile())})
        elif self.path == "/api/health":
            self._json(200, {"ok": True, "vlm_configured": bool(os.environ.get("LOCAL_API_URL"))})
        else:
            self._error(HTTPStatus.NOT_FOUND, "not_found")

    def do_POST(self):  # noqa: N802
        body = self._body()
        if body is None:
            return
        try:
            if self.path == "/api/profile/check":
                self._profile_check(body)
            elif self.path == "/api/analyze":
                self._analyze(body)
            elif self.path == "/api/export/xlsx":
                self._export_xlsx(body)
            else:
                self._error(HTTPStatus.NOT_FOUND, "not_found")
        except Exception:  # noqa: BLE001 — не отдаём трассировку наружу
            log.exception("drawing web: unexpected error on %s", self.path)
            self._error(HTTPStatus.INTERNAL_SERVER_ERROR, "internal_error")

    def _profile_check(self, body: bytes) -> None:
        try:
            data = json.loads(body or b"{}")
            prof = _profile_from_text(json.dumps(data.get("profile") or {}))
        except json.JSONDecodeError:
            self._error(HTTPStatus.BAD_REQUEST, "profile_invalid", "тело запроса не JSON")
            return
        except ProfileError as exc:
            self._error(HTTPStatus.BAD_REQUEST, "profile_invalid", str(exc))
            return
        self._json(200, {"ok": True, "profile": asdict(prof)})

    def _analyze(self, body: bytes) -> None:
        ctype = self.headers.get("Content-Type", "")
        if not ctype.startswith("multipart/form-data"):
            self._error(HTTPStatus.UNSUPPORTED_MEDIA_TYPE, "multipart_required")
            return
        try:
            fields = _parse_multipart(ctype, body)
        except ValueError:
            self._error(HTTPStatus.BAD_REQUEST, "multipart_invalid")
            return
        upload = fields.get("file")
        if not isinstance(upload, dict) or not upload.get("data"):
            self._error(HTTPStatus.BAD_REQUEST, "file_missing")
            return
        kind = fields.get("kind", "")
        try:
            prof = _profile_from_text(fields.get("profile"))
            doc = run_analysis(upload["filename"], upload["data"], kind, prof)
            result_mod.validate(doc)
        except ProfileError as exc:
            self._error(HTTPStatus.BAD_REQUEST, "profile_invalid", str(exc))
            return
        except DrawingError as exc:
            code = exc.code.split(":", 1)[0]
            status = HTTPStatus.BAD_REQUEST if code in {
                "unsupported_file_type", "kind_invalid", "invalid_dxf", "invalid_pdf",
                "dxf_units_unknown", "empty_geometry"} else HTTPStatus.UNPROCESSABLE_ENTITY
            if code == "vision_config":
                status = HTTPStatus.SERVICE_UNAVAILABLE
            self._error(status, code, exc.code)
            return
        self._json(200, {"ok": True, "result": doc, "llm_text": to_llm_text(doc)})

    def _export_xlsx(self, body: bytes) -> None:
        try:
            doc = json.loads(body or b"{}")
            result_mod.validate(doc)
        except (json.JSONDecodeError, DrawingError):
            self._error(HTTPStatus.BAD_REQUEST, "result_invalid")
            return
        self._send(200, to_xlsx(doc),
                   "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
                   filename="drawing-result.xlsx")

    def log_message(self, fmt, *args):  # короткий лог в stderr
        log.info("%s %s", self.address_string(), fmt % args)


def make_server(host: str, port: int) -> ThreadingHTTPServer:
    return ThreadingHTTPServer((host, port), Handler)


def serve(host: str = "127.0.0.1", port: int = 8080) -> int:
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    server = make_server(host, port)
    log.info("Чертежи: http://%s:%s/", host, port)
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        server.server_close()
    return 0
