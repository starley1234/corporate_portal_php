"""Контракт VLM-тайла: что уходит в модель и как разбирается ответ.

Два уровня:
  * записывающий OpenAI-совместимый сервер в тесте — проверяем запрос целиком
    (картинка в base64 как image_url, схема ответа) и разбор ответа;
  * настоящий workers/mock/mock_llm_server.py процессом — сквозной прогон через
    LangChain (тот же путь, что в продакшене, только локальный мок).

Нужны langchain-core и langchain-openai (есть в workers/requirements.txt) и Pillow.
"""

import base64
import io
import json
import os
import socket
import subprocess
import sys
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

import pytest

pytest.importorskip("langchain_core")
pytest.importorskip("langchain_openai")
pytest.importorskip("PIL")
from PIL import Image  # noqa: E402

from prx_workers.drawing import profile as P  # noqa: E402
from prx_workers.drawing import vlm  # noqa: E402
from prx_workers.drawing.dxf_reader import DrawingError  # noqa: E402

WORKERS = Path(__file__).resolve().parents[2]
MOCK = WORKERS / "mock" / "mock_llm_server.py"

REPLY = {
    "items": [
        {"type": "component", "label": "R1", "text": None, "attributes": {"value": "10k"},
         "bbox_px": [10, 10, 50, 30], "confidence": 0.9},
        # вырожденный бокс: отбрасывается
        {"type": "pin", "label": "1", "text": None, "attributes": {},
         "bbox_px": [5, 5, 5.2, 5.2], "confidence": 0.8},
        # вылезает за тайл: обрезается по границе 100×100
        {"type": "label", "label": None, "text": "GND", "attributes": {},
         "bbox_px": [90, 90, 130, 120], "confidence": 0.7},
    ]
}


def _png(w=100, h=100) -> bytes:
    buf = io.BytesIO()
    Image.new("L", (w, h), 200).save(buf, format="PNG")
    return buf.getvalue()


def _free_port() -> int:
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


class _Recorder:
    def __init__(self, reply: dict | None, status: int = 200):
        self.requests: list[dict] = []
        outer = self
        body = json.dumps(reply, ensure_ascii=False) if reply is not None else ""

        class Handler(BaseHTTPRequestHandler):
            def do_POST(self):  # noqa: N802
                length = int(self.headers.get("Content-Length", 0))
                outer.requests.append(json.loads(self.rfile.read(length) or b"{}"))
                if status != 200:
                    self.send_response(status)
                    self.send_header("Content-Type", "application/json")
                    self.end_headers()
                    self.wfile.write(b'{"error":"boom"}')
                    return
                payload = {
                    "id": "rec-1", "object": "chat.completion", "created": 0, "model": "mock-llm",
                    "choices": [{"index": 0, "finish_reason": "stop",
                                 "message": {"role": "assistant", "content": body}}],
                    "usage": {"prompt_tokens": 10, "completion_tokens": 5, "total_tokens": 15},
                }
                data = json.dumps(payload).encode()
                self.send_response(200)
                self.send_header("Content-Type", "application/json")
                self.send_header("Content-Length", str(len(data)))
                self.end_headers()
                self.wfile.write(data)

            def log_message(self, *args):
                pass

        self._server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self.url = f"http://127.0.0.1:{self._server.server_address[1]}/v1"
        self._thread = threading.Thread(target=self._server.serve_forever, daemon=True)

    def __enter__(self):
        self._thread.start()
        return self

    def __exit__(self, *exc):
        self._server.shutdown()
        self._server.server_close()


@pytest.fixture
def llm_env(monkeypatch):
    monkeypatch.setenv("LOCAL_API_KEY", "test-key")
    monkeypatch.setenv("DEFAULT_LLM_MODEL", "mock-llm")
    return monkeypatch


def test_request_carries_tile_as_base64_png_and_json_schema(llm_env):
    png = _png()
    with _Recorder(REPLY) as rec:
        llm_env.setenv("LOCAL_API_URL", rec.url)
        import asyncio

        asyncio.run(vlm.extract_tile(png, "electrical", P.default()))
    assert len(rec.requests) == 1
    req = rec.requests[0]
    # Схема ответа передана структурированно (не свободный текст).
    assert "response_format" in req
    # Картинка ушла в запросе как data-URL base64 и декодируется в тот же PNG.
    parts = [p for m in req["messages"] if isinstance(m.get("content"), list) for p in m["content"]]
    images = [p for p in parts if p.get("type") == "image_url"]
    assert len(images) == 1
    url = images[0]["image_url"]["url"]
    assert url.startswith("data:image/png;base64,")
    assert base64.b64decode(url.split(",", 1)[1]) == png
    # В промпте есть размер тайла и подсказка для типа листа.
    texts = [p["text"] for p in parts if p.get("type") == "text"]
    assert any("100×100" in t for t in texts)
    assert any("принципиальная электрическая схема" in t for t in texts)


def test_response_is_parsed_normalised_and_clipped(llm_env):
    with _Recorder(REPLY) as rec:
        llm_env.setenv("LOCAL_API_URL", rec.url)
        import asyncio

        dets = asyncio.run(vlm.extract_tile(_png(), "electrical", P.default()))
    kinds = [(d.type, d.label) for d in dets]
    assert ("component", "R1") in kinds
    assert ("pin", "1") not in kinds                 # вырожденный бокс отброшен
    gnd = next(d for d in dets if d.text == "GND")
    assert gnd.bbox_px == (90.0, 90.0, 100.0, 100.0)  # обрезано по тайлу
    r1 = next(d for d in dets if d.label == "R1")
    assert r1.attributes == {"value": "10k"}
    assert r1.confidence == pytest.approx(0.9)


def test_missing_configuration_is_vision_config(llm_env):
    llm_env.delenv("LOCAL_API_URL", raising=False)
    import asyncio

    with pytest.raises(DrawingError) as info:
        asyncio.run(vlm.extract_tile(_png(), "electrical", P.default()))
    assert info.value.code == "vision_config"


def test_server_error_is_vision_unavailable(llm_env):
    with _Recorder(None, status=500) as rec:
        llm_env.setenv("LOCAL_API_URL", rec.url)
        import asyncio

        with pytest.raises(DrawingError) as info:
            asyncio.run(vlm.extract_tile(_png(), "electrical", P.default()))
    assert info.value.code == "vision_unavailable"


def test_reply_not_matching_schema_is_vision_unavailable_not_empty(llm_env):
    """Ответ без `items` — ошибка тайла, а не тихий «ноль объектов»."""
    with _Recorder({"not": "the schema"}) as rec:
        llm_env.setenv("LOCAL_API_URL", rec.url)
        import asyncio

        with pytest.raises(DrawingError) as info:
            asyncio.run(vlm.extract_tile(_png(), "electrical", P.default()))
    assert info.value.code == "vision_unavailable"


def test_real_mock_llm_server_end_to_end(llm_env, tmp_path):
    """Сквозной прогон через настоящий workers/mock/mock_llm_server.py процессом."""
    reply = tmp_path / "reply.json"
    reply.write_text(json.dumps(REPLY, ensure_ascii=False), encoding="utf-8")
    port = _free_port()
    env = {**os.environ, "MOCK_PORT": str(port), "MOCK_LLM_REPLY_FILE": str(reply)}
    proc = subprocess.Popen([sys.executable, str(MOCK)], env=env,
                            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        deadline = time.time() + 15
        while time.time() < deadline:
            with socket.socket() as s:
                if s.connect_ex(("127.0.0.1", port)) == 0:
                    break
            time.sleep(0.1)
        llm_env.setenv("LOCAL_API_URL", f"http://127.0.0.1:{port}/v1")
        import asyncio

        dets = asyncio.run(vlm.extract_tile(_png(), "electrical", P.default()))
    finally:
        proc.terminate()
        proc.wait(timeout=10)
    assert any(d.label == "R1" and d.attributes.get("value") == "10k" for d in dets)


def test_model_override_warning(llm_env):
    p = P.default()
    assert vlm.model_override_notes(p) == []
    p.vlm.model = "some-other-model"
    llm_env.setenv("DEFAULT_LLM_MODEL", "mock-llm")
    assert vlm.model_override_notes(p) == ["vlm_model_override_ignored"]
