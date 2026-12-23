"""Чанки → типизированные факты с цитатами и векторы для поиска. Каждый чанк читается один раз."""
from __future__ import annotations

import logging

import httpx

from ...base import HandlerContext, PermanentJobError
from . import job, llm, prompts

CHANNEL = "project-plan.facts"
MAX_TOKENS = 3000
log = logging.getLogger("prx.project_plan")

async def chunk_facts(paragraphs: list[dict]) -> list[dict]:
    try:
        answer = await llm.ask(prompts.facts_schema([p["no"] for p in paragraphs]), prompts.FACTS_SYSTEM, prompts.facts_user(paragraphs),
                               name="facts", max_tokens=MAX_TOKENS)
        return answer["facts"]
    except llm.Truncated:
        if len(paragraphs) < 2:
            raise PermanentJobError("invalid_result") from None
        middle = len(paragraphs) // 2
        return await chunk_facts(paragraphs[:middle]) + await chunk_facts(paragraphs[middle:])


async def work(client: httpx.AsyncClient, url: str, data: dict, ctx: HandlerContext) -> dict:
    facts: dict[str, list] = {}
    failed = []
    for number, chunk in enumerate(data["chunks"], 1):
        await ctx.progress("facts", f"{number}/{len(data['chunks'])}")
        try:
            facts[chunk["id"]] = await chunk_facts(chunk["paragraphs"])
        except PermanentJobError as exc:
            if str(exc) != "invalid_result":
                raise
            failed.append(chunk["id"])
    if failed and not facts:
        raise PermanentJobError("invalid_result")
    return {"facts": facts, "failed_chunks": failed, "embeddings": await embeddings(data, ctx)}


async def embeddings(data: dict, ctx: HandlerContext) -> dict | None:
    """Векторы — ускоритель поиска: без сервера эмбеддингов план строится по ключевым словам."""
    if ctx.embed is None or not ctx.embed.base_url or not ctx.embed.model:
        return None
    await ctx.progress("embeddings")
    ids = [c["id"] for c in data["chunks"]]
    keys = [r["key"] for r in data["embed_rows"]]
    texts = ["\n".join(p["text"] for p in c["paragraphs"])[:4000] for c in data["chunks"]] + [r["text"] for r in data["embed_rows"]]
    try:
        vectors = await ctx.embed.embed(texts)
    except Exception as exc:  # noqa: BLE001
        log.warning("project-plan.facts embeddings skipped error_type=%s", type(exc).__name__)
        return None
    if len(vectors) != len(texts):
        return None
    return {"model": ctx.embed.model, "chunks": dict(zip(ids, vectors)), "rows": dict(zip(keys, vectors[len(ids):]))}


async def handle(ctx: HandlerContext, payload: dict, *, transport: httpx.AsyncBaseTransport | None = None) -> dict:
    return await job.run(ctx, "facts", work, transport)
