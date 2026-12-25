"""Канал drawing.read: протокол с PHP (скачать файл → результат → отправить) и ошибки.

PHP подменён httpx.MockTransport: проверяем заголовки, адреса, тело результата и
то, что постоянные ошибки не ретраятся, а временные — ретраятся.
"""

import asyncio
import json
from pathlib import Path
from types import SimpleNamespace

import httpx
import pytest

from prx_workers.base import PermanentJobError
from prx_workers.handlers.prx410_drawing_reader import handler as H
from prx_workers.ocr.errors import DocumentJobError

FIX = Path(__file__).parent / "fixtures" / "mit-cad-geometry-suite"
BASE = "https://php.test/prx410_drawing_reader/worker"


@pytest.fixture
def env(monkeypatch):
    monkeypatch.setenv("PRX410_DRAWING_READER_API_BASE", BASE)
    return monkeypatch


def _ctx(attempts=1, token="tok"):
    async def noop(*_a, **_k):
        return None

    return SimpleNamespace(config=SimpleNamespace(api_token=token),
                           _current_job={"id": 7, "attempts": attempts},
                           progress=noop, heartbeat=noop)


class Php:
    """Минимальный сайт: /file отдаёт файл, /result принимает результат."""

    def __init__(self, file_bytes=None, file_status=200, result_status=200):
        self.file_bytes = file_bytes
        self.file_status = file_status
        self.result_status = result_status
        self.seen = []
        self.result_body = None

    def __call__(self, request: httpx.Request) -> httpx.Response:
        self.seen.append(request)
        if request.url.path.endswith("/file"):
            if self.file_status != 200:
                return httpx.Response(self.file_status, json={"error": {"code": "x"}})
            return httpx.Response(200, content=self.file_bytes)
        if request.url.path.endswith("/result"):
            self.result_body = json.loads(request.content)
            if self.result_status != 200:
                return httpx.Response(self.result_status, json={"error": {"code": "x"}})
            return httpx.Response(200, json={"ok": True})
        return httpx.Response(404)


def _run(php, payload, ctx=None, env=None):
    transport = httpx.MockTransport(php)
    return asyncio.run(H.handle(ctx or _ctx(), payload, transport=transport))


def _dxf_bytes():
    return (FIX / "closed_rectangle.dxf").read_bytes()


def test_happy_path_dxf_sends_schema_valid_result(env):
    php = Php(file_bytes=_dxf_bytes())
    out = _run(php, {"read_id": 3, "kind": "electrical", "source": "dxf"})
    assert out["read_id"] == 3
    doc = php.result_body["result"]
    assert doc["schema"] == "drawing-result.v1"
    assert doc["kind"] == "electrical"
    from prx_workers.drawing import result

    result.validate(doc)  # то, что уходит в ИС, проходит контракт
    paths = [r.url.path for r in php.seen]
    assert paths == ["/prx410_drawing_reader/worker/3/file", "/prx410_drawing_reader/worker/3/result"]


def test_protocol_headers_are_sent(env):
    php = Php(file_bytes=_dxf_bytes())
    _run(php, {"read_id": 3, "kind": "assembly", "source": "dxf"}, ctx=_ctx(attempts=2, token="SECRET"))
    for req in php.seen:
        assert req.headers["X-Worker-Token"] == "SECRET"
        assert req.headers["X-PRX-Worker-Attempt"] == "2"


def test_profile_from_payload_is_applied(env):
    php = Php(file_bytes=_dxf_bytes())
    _run(php, {"read_id": 3, "kind": "electrical", "source": "dxf",
               "profile": {"name": "my-sheet", "snap_mm": 0.2}})
    assert php.result_body["result"]["kind"] == "electrical"


@pytest.mark.parametrize("payload,code", [
    ({"read_id": 0, "kind": "electrical", "source": "dxf"}, "worker_config"),
    ({"read_id": "3", "kind": "electrical", "source": "dxf"}, "worker_config"),
    ({"read_id": 3, "kind": "gears", "source": "dxf"}, "kind_invalid"),
    ({"read_id": 3, "kind": "electrical", "source": "step"}, "source_invalid"),
    ({"read_id": 3, "kind": "electrical", "source": "dxf", "profile": {"snap_mm": -1}}, "profile_invalid"),
    ({"read_id": 3, "kind": "electrical", "source": "dxf", "profile": {"unknown_key": 1}}, "profile_invalid"),
])
def test_bad_payload_is_permanent(env, payload, code):
    php = Php(file_bytes=_dxf_bytes())
    with pytest.raises(PermanentJobError) as info:
        _run(php, payload)
    assert str(info.value) == code
    assert php.seen == []  # до сайта не ходили


def test_missing_token_or_base_is_worker_config(env):
    php = Php(file_bytes=_dxf_bytes())
    with pytest.raises(PermanentJobError) as info:
        _run(php, {"read_id": 3, "kind": "electrical", "source": "dxf"}, ctx=_ctx(token=""))
    assert str(info.value) == "worker_config"


def test_missing_job_attempt_is_worker_config(env):
    php = Php(file_bytes=_dxf_bytes())
    ctx = _ctx()
    ctx._current_job = {"id": 0, "attempts": 0}
    with pytest.raises(PermanentJobError) as info:
        _run(php, {"read_id": 3, "kind": "electrical", "source": "dxf"}, ctx=ctx)
    assert str(info.value) == "worker_config"


def test_file_404_is_permanent_file_unavailable(env):
    php = Php(file_status=404)
    with pytest.raises(PermanentJobError) as info:
        _run(php, {"read_id": 3, "kind": "electrical", "source": "dxf"})
    assert str(info.value) == "file_unavailable"


def test_auth_failure_is_permanent_worker_auth(env):
    php = Php(file_status=401)
    with pytest.raises(PermanentJobError) as info:
        _run(php, {"read_id": 3, "kind": "electrical", "source": "dxf"})
    assert str(info.value) == "worker_auth"


def test_result_server_error_is_retryable(env):
    php = Php(file_bytes=_dxf_bytes(), result_status=500)
    with pytest.raises(DocumentJobError) as info:
        _run(php, {"read_id": 3, "kind": "electrical", "source": "dxf"})
    assert str(info.value) == "worker_endpoint_unavailable"


def test_result_conflict_is_permanent_lease_lost(env):
    php = Php(file_bytes=_dxf_bytes(), result_status=409)
    with pytest.raises(PermanentJobError) as info:
        _run(php, {"read_id": 3, "kind": "electrical", "source": "dxf"})
    assert str(info.value) == "lease_lost"


def test_broken_dxf_is_permanent_invalid_dxf(env):
    php = Php(file_bytes=b"\x00 not a drawing at all \xff" * 10)
    with pytest.raises(PermanentJobError) as info:
        _run(php, {"read_id": 3, "kind": "electrical", "source": "dxf"})
    assert str(info.value) == "invalid_dxf"


def test_empty_file_is_permanent(env):
    php = Php(file_bytes=b"")
    with pytest.raises(PermanentJobError) as info:
        _run(php, {"read_id": 3, "kind": "electrical", "source": "dxf"})
    assert str(info.value) == "file_unavailable"


# --- ветка PDF: рендер подменяется, тестируется протокол и классификация ошибок ---

from prx_workers.drawing.raster import DrawingError as _DrawingError  # noqa: E402


def _pdf_fake(monkeypatch, *, raises=None):
    seen = {}

    async def fake(path, kind, profile, extractor, notes=None):
        seen.update(path=str(path), kind=kind, notes=notes)
        if raises:
            raise _DrawingError(raises)
        return {"schema": "drawing-result.v1", "kind": kind, "entities": [{"id": "x"}], "warnings": ["w1"]}

    monkeypatch.setattr(H, "analyze_pdf_raster", fake)
    return seen


def test_pdf_happy_path_stores_result_and_reports_counts(env, monkeypatch):
    seen = _pdf_fake(monkeypatch)
    php = Php(file_bytes=b"%PDF-1.4 fake")
    out = _run(php, {"read_id": 5, "kind": "assembly", "source": "pdf"})
    assert seen["kind"] == "assembly" and seen["path"].endswith("sheet.pdf")
    assert php.result_body["result"]["kind"] == "assembly"
    assert out == {"read_id": 5, "entities": 1, "warnings": ["w1"]}


def test_pdf_profile_model_override_is_passed_as_notes(env, monkeypatch):
    seen = _pdf_fake(monkeypatch)
    php = Php(file_bytes=b"%PDF-1.4 fake")
    profile = {"vlm": {"model": "other-model"}}
    _run(php, {"read_id": 5, "kind": "assembly", "source": "pdf", "profile": profile})
    # Обработчик передаёт предупреждения той же функцией, что и CLI: сравниваем с ней.
    from prx_workers.drawing import profile as profile_mod
    from prx_workers.drawing.vlm import model_override_notes
    assert seen["notes"] == model_override_notes(profile_mod.from_dict(profile))  # как в обработчике


@pytest.mark.parametrize("code,expected", [
    ("pdftoppm_unavailable", PermanentJobError),   # ошибка развёртывания: сразу в ошибку, без повторов
    ("invalid_pdf", PermanentJobError),
    ("vision_config", PermanentJobError),
    ("vision_unavailable", DocumentJobError),       # временная: повтор
    ("vision_tiles_failed", DocumentJobError),
])
def test_pdf_drawing_error_classification(env, monkeypatch, code, expected):
    _pdf_fake(monkeypatch, raises=code)
    php = Php(file_bytes=b"%PDF-1.4 fake")
    with pytest.raises(expected) as info:
        _run(php, {"read_id": 5, "kind": "assembly", "source": "pdf"})
    assert str(info.value) == code
    assert not any(r.url.path.endswith("/result") for r in php.seen)  # результат не отправлен
