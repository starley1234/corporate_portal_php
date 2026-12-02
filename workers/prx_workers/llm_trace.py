"""Последние LLM-вызовы: только технические метаданные, без содержимого.

Каждый запрос сначала сохраняется как pending, затем обновляется атомарно.
Доступ к каталогу/ротации сериализован между процессами; asyncio-задачи
получают идентификаторы из контекста текущей задачи воркера.
"""
from __future__ import annotations

import contextlib
try:
    import fcntl
except ImportError:  # Windows: журнал недоступен, но вызовы LLM продолжают работать.
    fcntl = None
import json
import logging
import math
import os
import re
import tempfile
import time
import uuid
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

DIRECTORY = Path(__file__).resolve().parents[1] / "logs" / "llm"
MAX_RECORDS = 100
log = logging.getLogger("prx.llm.trace")


def _label(value: Any, limit: int = 160) -> str:
    # Только технические идентификаторы, не URL, заголовки или текст исключения.
    text = value if isinstance(value, str) else ""
    if re.search(r"://|[?@#]|(?:^|[^a-z0-9])(?:sk-|bearer\s|password|api_key|access_token)", text, re.I):
        return "[redacted]"
    return re.sub(r"[^a-zA-Z0-9_.:/-]", "_", text)[:limit]


def _current_job() -> dict:
    # Ленивая зависимость: base импортирует LlmClient, который импортирует нас.
    from .base import _CURRENT_JOB
    job = _CURRENT_JOB.get() or {}
    def integer(value):
        if type(value) is int and 0 <= value <= 2**63 - 1:
            return value
        if isinstance(value, str) and len(value) <= 18 and value.isascii() and value.isdigit():
            return int(value)
        return None
    return {"job_id": integer(job.get("id")), "attempt": integer(job.get("attempts")),
            "channel": _label(job.get("channel"), 80)}


def _shape(messages: Any) -> dict:
    """Только размеры и типы мультимодальных блоков, сами данные не сохраняются."""
    result = {"messages": 0, "text_chars": 0, "image_blocks": 0, "other_blocks": 0}
    if not isinstance(messages, (list, tuple)):
        return result
    result["messages"] = len(messages)
    for message in messages:
        content = message.get("content") if isinstance(message, dict) else getattr(message, "content", None)
        if isinstance(content, str):
            result["text_chars"] += len(content)
        elif isinstance(content, list):
            for block in content:
                if not isinstance(block, dict):
                    result["other_blocks"] += 1
                elif block.get("type") in ("image_url", "image", "input_image"):
                    result["image_blocks"] += 1
                elif block.get("type") in ("text", "input_text") and isinstance(block.get("text"), str):
                    result["text_chars"] += len(block["text"])
                else:
                    result["other_blocks"] += 1
    return result


def _options(options: Any) -> dict:
    """Только известные численные настройки; произвольные значения не пишем."""
    if not isinstance(options, dict):
        return {}
    out = {}
    for key in ("temperature", "top_p", "max_tokens", "max_completion_tokens", "seed", "n"):
        value = options.get(key)
        if type(value) in (int, float) and abs(value) <= 1_000_000_000 and math.isfinite(value):
            out[key] = value
    return out


def _timestamp() -> str:
    return datetime.now(timezone.utc).isoformat()


def _write(record: dict) -> None:
    """0600 и атомарная замена; ротация только наших файлов под flock."""
    temporary = None
    try:
        if fcntl is None:
            raise RuntimeError("file locking unavailable")
        DIRECTORY.mkdir(parents=True, exist_ok=True, mode=0o700)
        os.chmod(DIRECTORY, 0o700)
        lock_fd = os.open(DIRECTORY / ".lock", os.O_CREAT | os.O_RDWR | getattr(os, "O_NOFOLLOW", 0), 0o600)
        try:
            os.fchmod(lock_fd, 0o600)
            fcntl.flock(lock_fd, fcntl.LOCK_EX)
            with tempfile.NamedTemporaryFile(mode="w", encoding="utf-8", dir=DIRECTORY, delete=False) as stream:
                temporary = Path(stream.name)
                json.dump(record, stream, ensure_ascii=False, separators=(",", ":"))
            os.replace(temporary, DIRECTORY / (str(record["started_ns"]) + "-" + record["request_id"] + ".json"))
            temporary = None
            files = sorted(DIRECTORY.glob("*.json"), key=lambda path: path.name, reverse=True)
            for stale in files[MAX_RECORDS:]:
                stale.unlink(missing_ok=True)
        finally:
            os.close(lock_fd)
    except Exception as exc:  # noqa: BLE001 — диагностика не должна ломать запрос
        # Ни текст исключения (может содержать путь), ни запрос не пишем в лог.
        log.warning("LLM trace: запись недоступна (%s)", type(exc).__name__)
    finally:
        if temporary is not None:
            with contextlib.suppress(OSError):
                temporary.unlink(missing_ok=True)


class RequestTrace:
    def __init__(self, *, client: str, provider: str, model: str, messages: Any,
                 options: Any = None, schema: str = "", timeout: Any = None):
        self.started = time.monotonic()
        self.record = {
            "request_id": uuid.uuid4().hex, "started_ns": time.time_ns(),
            "started_at": _timestamp(), "status": "pending", **_current_job(),
            "client": _label(client), "provider": _label(provider), "model": _label(model),
            "schema": _label(schema), "request": _shape(messages), "options": _options(options),
            "timeout_seconds": timeout if type(timeout) in (int, float) and abs(timeout) <= 1_000_000_000 and math.isfinite(timeout) else None,
        }
        _write(self.record)
        log.info("LLM request id=%s job=%s attempt=%s channel=%s client=%s provider=%s model=%s status=pending",
                 self.record["request_id"], self.record["job_id"], self.record["attempt"], self.record["channel"],
                 self.record["client"], self.record["provider"], self.record["model"])

    def response_status(self, code: Any) -> None:
        if type(code) is int and 100 <= code <= 599:
            self.record["http_status"] = code

    def finish(self, status: str, error: BaseException | None = None, usage: Any = None) -> None:
        self.record.update(status=status, finished_at=_timestamp(), elapsed_ms=int((time.monotonic() - self.started) * 1000))
        if error is not None:
            self.record["error_type"] = _label(type(error).__name__)
            response = getattr(error, "response", None)
            code = getattr(response, "status_code", None) or getattr(error, "status_code", None)
            self.response_status(code)
        if isinstance(usage, dict):
            self.record["usage"] = {k: usage[k] for k in ("prompt_tokens", "completion_tokens")
                                    if type(usage.get(k)) is int and 0 <= usage[k] <= 10**12}
            finish = usage.get("_llm_finish_reason")
            if isinstance(finish, str) and finish in {"stop", "length", "content_filter", "tool_calls", "function_call"}:
                self.record["finish_reason"] = finish
            if usage.get("_llm_reasoning_only") is True:
                self.record["reasoning_only"] = True
        _write(self.record)
        log.info("LLM request id=%s job=%s status=%s elapsed_ms=%s error=%s http_status=%s",
                 self.record["request_id"], self.record["job_id"], status, self.record["elapsed_ms"],
                 self.record.get("error_type", "-"), self.record.get("http_status", "-"))

    def __enter__(self):
        return self

    def __exit__(self, typ, error, tb):
        if self.record["status"] == "pending":
            if error is not None:
                # CancelledError / KeyboardInterrupt не должны превращаться в success.
                self.finish("cancelled" if not isinstance(error, Exception) else "failed", error)
            else:
                self.finish("success")
        return False
