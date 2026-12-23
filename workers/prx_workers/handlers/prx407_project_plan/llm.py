"""Структурированный вызов локальной модели: схема в запросе, temperature 0, починка ответа.

Адрес — только LOCAL_API_URL: общий LlmClient умеет переключаться на внешних
провайдеров, а документы проекта наружу отправлять нельзя.
"""
from __future__ import annotations

import json
import logging
import os
import re
from typing import Any

from langchain_core.messages import AIMessage, HumanMessage, SystemMessage

from ... import langchain_llm
from ...base import PermanentJobError
from ...llm_trace import RequestTrace
from ...ocr.errors import DocumentJobError

log = logging.getLogger("prx.project_plan")
REPAIRS = 2


class Truncated(ValueError):
    """Ответ упёрся в max_tokens: повторять бессмысленно, нужно делить задание."""


def model_name() -> str:
    raw = os.getenv("PRX407_LLM_MODEL", "").strip()
    return raw.split("::", 1)[-1].strip() or langchain_llm.model_name()


def problem(schema: dict, value: Any, path: str = "$") -> str | None:
    """Первая ошибка ответа относительно схемы. Проверяется то подмножество JSON Schema, которое задаёт prompts.py."""
    kinds = schema["type"] if isinstance(schema["type"], list) else [schema["type"]]
    actual = ("null" if value is None else "boolean" if isinstance(value, bool) else "integer" if isinstance(value, int) else "number" if isinstance(value, float)
              else "string" if isinstance(value, str) else "array" if isinstance(value, list) else "object")
    if actual not in kinds and not (actual == "integer" and "number" in kinds):
        return f"{path}: ожидается {'/'.join(kinds)}"
    if "enum" in schema and value not in schema["enum"]:
        return f"{path}: недопустимое значение"
    if actual in ("integer", "number") and not schema.get("minimum", value) <= value <= schema.get("maximum", value):
        return f"{path}: вне диапазона"
    if actual == "array":
        if not schema.get("minItems", 0) <= len(value) <= schema.get("maxItems", len(value)):
            return f"{path}: элементов {len(value)}, нужно от {schema.get('minItems', 0)} до {schema.get('maxItems', '∞')}"
        return next((p for i, item in enumerate(value) if (p := problem(schema["items"], item, f"{path}[{i}]"))), None)
    if actual == "object":
        if missing := [k for k in schema["required"] if k not in value]:
            return f"{path}: нет полей {', '.join(missing)}"
        if extra := [k for k in value if k not in schema["properties"]]:
            return f"{path}: лишние поля: {len(extra)}"
        return next((p for k, item in value.items() if (p := problem(schema["properties"][k], item, f"{path}.{k}"))), None)
    return None


def parse(text: str) -> Any:
    text = re.sub(r"<think>.*?</think>", "", text, flags=re.S).strip()
    if fenced := re.fullmatch(r"```(?:json)?\s*(.*?)\s*```", text, flags=re.S):
        text = fenced[1]
    return json.loads(text)


async def ask(schema: dict, system: str, user: str, *, name: str, max_tokens: int, timeout: int = 300) -> dict:
    """Ответ, который соответствует схеме, или ошибка: Truncated, invalid_result, llm_config, llm_unavailable."""
    try:
        model = langchain_llm.build_chat_model(timeout=timeout)
    except RuntimeError:
        raise PermanentJobError("llm_config") from None
    model = model.model_copy(update={
        "model_name": model_name(), "temperature": 0.0,
        # max_tokens — в extra_body: клиент переименовал бы его в max_completion_tokens, а локальные серверы знают не все.
        "extra_body": {"max_tokens": max_tokens, "chat_template_kwargs": {"enable_thinking": False}},
    }).bind(response_format={"type": "json_schema", "json_schema": {"name": name, "strict": True, "schema": schema}})
    messages: list = [SystemMessage(content=system), HumanMessage(content=user)]
    for attempt in range(REPAIRS + 1):
        with RequestTrace(client="langchain", provider="local", model=model_name(), messages=messages, schema=name, timeout=timeout) as trace:
            try:
                reply = await model.ainvoke(messages)
            except Exception as exc:  # noqa: BLE001 — текст ошибки может содержать запрос, наружу идёт только код
                if type(exc).__name__ == "LengthFinishReasonError":
                    raise Truncated from None
                log.warning("project-plan llm error_type=%s", type(exc).__name__)
                raise DocumentJobError("llm_unavailable") from None
            trace.finish("success", usage=langchain_llm._record_usage(reply))
        text = langchain_llm._raw_text(reply)
        if (reply.response_metadata or {}).get("finish_reason") == "length":
            raise Truncated
        try:
            value = parse(text)
            error = problem(schema, value)
        except ValueError:
            value, error = None, "ответ — не JSON"
        if error is None:
            return value
        log.warning("project-plan schema=%s attempt=%d: %s", name, attempt, error)
        messages = [*messages[:2], AIMessage(content=text[:6000]), HumanMessage(content=f"Ответ не соответствует схеме: {error}. Верни исправленный JSON целиком, без пояснений.")]
    raise PermanentJobError("invalid_result")
