"""Строки формы + найденные фрагменты → значения с цитатами."""
from __future__ import annotations

import httpx

from ...base import HandlerContext, PermanentJobError
from . import job, llm, prompts

CHANNEL = "project-plan.fill"
MAX_TOKENS = 4000

async def fill_rows(data: dict, rows: list[dict]) -> dict:
    try:
        answer = await llm.ask(prompts.fill_schema(rows, data["columns"]), prompts.FILL_SYSTEM, prompts.fill_user(data, rows), name="plan_rows", max_tokens=MAX_TOKENS)
        found = {row.pop("key"): row for row in answer["rows"]}
        missing = [row for row in rows if row["key"] not in found]
        # Модель повторила одну строку вместо другой: спросить пропущенные отдельно.
        if missing and len(missing) < len(rows):
            found |= await fill_rows(data, missing)
        return found
    except (llm.Truncated, PermanentJobError) as exc:
        if isinstance(exc, PermanentJobError) and str(exc) != "invalid_result":
            raise
        if len(rows) < 2:
            return {}  # строку пометит на проверку PHP
        middle = len(rows) // 2
        return await fill_rows(data, rows[:middle]) | await fill_rows(data, rows[middle:])


async def work(client: httpx.AsyncClient, url: str, data: dict, ctx: HandlerContext) -> dict:
    await ctx.progress("fill", f"rows={len(data['rows'])}")
    answers = await fill_rows(data, data["rows"])
    if not answers:
        raise PermanentJobError("invalid_result")
    return {"answers": answers, "prompt_version": prompts.PROMPT_VERSION, "model": llm.model_name()}


async def handle(ctx: HandlerContext, payload: dict, *, transport: httpx.AsyncBaseTransport | None = None) -> dict:
    return await job.run(ctx, "fill", work, transport)
