"""Общий структурированный LLM-вызов для воркеров (LangChain).

Контракт: только LOCAL_API_URL, LOCAL_API_KEY, DEFAULT_LLM_MODEL.
Токены пишутся в Usage.current() и возвращаются вызывающему.
"""
from __future__ import annotations

import os
from typing import Any

from langchain_core.messages import HumanMessage, SystemMessage
from langchain_openai import ChatOpenAI

from .usage import Usage
from .llm_trace import RequestTrace


def _env(name: str) -> str:
    value = os.getenv(name)
    return value.strip() if isinstance(value, str) else ""


def _model_name() -> str:
    raw = _env("DEFAULT_LLM_MODEL")
    if not raw:
        return ""
    # Совместимо со спеками вида provider::model.
    if "::" in raw:
        return raw.split("::", 1)[1].strip()
    return raw


def _usage_dict(response: Any) -> dict[str, int]:
    meta = getattr(response, "usage_metadata", None) or {}
    if isinstance(meta, dict):
        prompt = int(meta.get("input_tokens") or meta.get("prompt_tokens") or 0)
        completion = int(meta.get("output_tokens") or meta.get("completion_tokens") or 0)
        return {"prompt_tokens": prompt, "completion_tokens": completion}
    # Fallback for response_metadata.token_usage
    rmeta = getattr(response, "response_metadata", None) or {}
    token_usage = rmeta.get("token_usage") or rmeta.get("usage") or {}
    if isinstance(token_usage, dict):
        prompt = int(token_usage.get("prompt_tokens") or token_usage.get("input_tokens") or 0)
        completion = int(token_usage.get("completion_tokens") or token_usage.get("output_tokens") or 0)
        return {"prompt_tokens": prompt, "completion_tokens": completion}
    return {"prompt_tokens": 0, "completion_tokens": 0}


def build_chat_model(*, timeout: int = 120) -> ChatOpenAI:
    base_url = _env("LOCAL_API_URL").rstrip("/")
    api_key = _env("LOCAL_API_KEY")
    model = _model_name()
    if not base_url:
        raise RuntimeError("LOCAL_API_URL is not configured")
    if not model:
        raise RuntimeError("DEFAULT_LLM_MODEL is not configured")
    return ChatOpenAI(
        base_url=base_url,
        api_key=api_key or "local",
        model=model,
        timeout=timeout,
        max_retries=0,
    )


def _record_usage(message: Any) -> dict[str, int]:
    usage = _usage_dict(message)
    current = Usage.current()
    if current is not None:
        try:
            current.add_llm("local", _model_name(), usage)
        except Exception:  # noqa: BLE001 — учёт не должен ронять задачу
            pass
    return usage


def _unpack(raw: Any) -> tuple[Any, Any]:
    parsed = raw.get("parsed") if isinstance(raw, dict) else None
    message = raw.get("raw") if isinstance(raw, dict) else None
    if parsed is None:
        raise ValueError("LLM returned no structured output")
    return parsed, message


def _unpack_traced(raw: Any, trace: RequestTrace) -> tuple[Any, Any]:
    # Не меняем публичное исключение _unpack; в диагностике сохраняем только
    # класс исходной ошибки валидации, без текста, input и ответа модели.
    if isinstance(raw, dict) and raw.get("parsed") is None and isinstance(raw.get("parsing_error"), BaseException):
        trace.finish("failed", raw["parsing_error"])
    return _unpack(raw)


def _structured(schema: Any, timeout: int):
    return build_chat_model(timeout=timeout).with_structured_output(schema, include_raw=True)


def _messages(system: str, user: str) -> list[Any]:
    return [SystemMessage(content=system), HumanMessage(content=user)]


def run_structured(schema: Any, system: str, user: str, timeout: int = 120) -> tuple[Any, dict[str, int]]:
    """Синхронный структурированный запрос. Только для не-async кода и тестов.

    В воркерах (async-обработчики и узлы графа) используйте arun_structured:
    синхронный .invoke() блокирует event loop, из-за чего встают heartbeat и
    параллельные задачи.
    """
    messages = _messages(system, user)
    with RequestTrace(client="langchain", provider="local", model=_model_name(), messages=messages,
                      schema=getattr(schema, "__name__", ""), timeout=timeout) as trace:
        parsed, message = _unpack_traced(_structured(schema, timeout).invoke(messages), trace)
        usage = _record_usage(message)
        trace.finish("success", usage=usage)
        return parsed, usage


async def arun_structured(schema: Any, system: str, user: str, timeout: int = 120) -> tuple[Any, dict[str, int]]:
    """Async-структурированный запрос: не блокирует event loop воркера."""
    return await arun_structured_messages(schema, _messages(system, user), timeout)


async def arun_structured_messages(schema: Any, messages: list, timeout: int = 120) -> tuple[Any, dict[str, int]]:
    """Async-структурированный запрос по готовым сообщениям (vision/multimodal).

    prx400 передаёт HumanMessage с image_url-блоками (pdftoppm → PNG → base64);
    учёт токенов тот же, что у arun_structured.
    """
    with RequestTrace(client="langchain", provider="local", model=_model_name(), messages=messages,
                      schema=getattr(schema, "__name__", ""), timeout=timeout) as trace:
        parsed, message = _unpack_traced(await _structured(schema, timeout).ainvoke(messages), trace)
        usage = _record_usage(message)
        trace.finish("success", usage=usage)
        return parsed, usage


def model_name() -> str:
    """Имя модели из DEFAULT_LLM_MODEL (без префикса провайдера) — для отчётов."""
    return _model_name()


def _raw_text(message: Any) -> str:
    """Текст ответа модели: content строкой или склейка текстовых блоков; tool calls — JSON."""
    if message is None:
        return ""
    content = getattr(message, "content", "")
    if isinstance(content, list):
        content = "".join(b.get("text", "") if isinstance(b, dict) else str(b) for b in content)
    text = content if isinstance(content, str) else str(content)
    calls = getattr(message, "tool_calls", None) or []
    if not text.strip() and calls:
        import json

        text = json.dumps([c.get("args") for c in calls if isinstance(c, dict)], ensure_ascii=False)
    return text


async def arun_structured_messages_raw(schema: Any, messages: list, timeout: int = 120) -> dict[str, Any]:
    """Как arun_structured_messages, но НЕ теряет сырой ответ (стенд prx447).

    Возвращает {parsed (объект схемы или None), raw (текст ответа модели),
    error (класс ошибки разбора или None), usage}. Ошибки настройки
    (RuntimeError) и транспорта пробрасываются — их классифицирует вызывающий.
    """
    with RequestTrace(client="langchain", provider="local", model=_model_name(), messages=messages,
                      schema=getattr(schema, "__name__", ""), timeout=timeout) as trace:
        raw = await _structured(schema, timeout).ainvoke(messages)
        parsed = raw.get("parsed") if isinstance(raw, dict) else None
        message = raw.get("raw") if isinstance(raw, dict) else None
        problem = raw.get("parsing_error") if isinstance(raw, dict) else None
        usage = _record_usage(message)
        result = {
            "parsed": parsed,
            "raw": _raw_text(message),
            "error": type(problem).__name__ if problem is not None else (None if parsed is not None else "no_structured_output"),
            "usage": usage,
        }
        if parsed is None or problem is not None:
            trace.finish("failed", problem if isinstance(problem, BaseException) else ValueError(), usage=usage)
        else:
            trace.finish("success", usage=usage)
        return result
