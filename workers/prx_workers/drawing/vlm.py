"""VLM-экстрактор тайла: PNG → список Detection через структурированный вывод.

Тот же способ передачи картинки, что в prx400/vision.py: data:image/png;base64
в блоке image_url (LOCAL_API_URL подтверждённо принимает base64). Модель
ПРЕДЛАГАЕТ элементы; их проверка и статус — в checks.py и raster.py (ADR-004).

Импорты LangChain ленивые: модуль импортируется без зависимостей воркера.
"""

from __future__ import annotations

import base64
from typing import Any

from .dxf_reader import DrawingError
from .profile import Profile
from .raster import Detection, page_size_px

_SYSTEM = (
    "Ты извлекаешь элементы с листа инженерного чертежа (ЕСКД). Возвращай ТОЛЬКО то, что "
    "видно и читается. Нечитаемое не угадывай: label и text = null, confidence низкий. "
    "Числа, обозначения и номиналы переписывай дословно. Координаты bbox_px — в пикселях "
    "этого изображения, [x0, y0, x1, y1]. Не возвращай рамку листа и штамп, если их не просят."
)

_HINTS = {
    "electrical": (
        "Это принципиальная электрическая схема. Нужны: условные графические обозначения "
        "компонентов (type=component, label=обозначение вроде R12, C3, VD1, DD2, X1), номиналы "
        "в attributes.value, номера выводов (type=pin, label=номер), точки соединения "
        "(type=junction), подписи цепей (type=label, text=имя цепи, например GND, +24V)."
    ),
    "assembly": (
        "Это сборочный конструкторский чертёж. Нужны: номера позиций в кружках или полках "
        "(type=callout, label=номер позиции), строки спецификации из таблицы (type=spec_row, "
        "label=номер позиции, text=наименование, attributes: обозначение, количество, материал "
        "— только если написано), размеры и обозначения на видах (type=other, text=дословно)."
    ),
}


def _schemas():
    from pydantic import BaseModel, Field

    class Item(BaseModel):
        type: str = Field(default="other", description="component | pin | junction | terminal | wire | label | callout | spec_row | part | title_block | other")
        label: str | None = Field(default=None, description="обозначение как на листе; null если не читается")
        text: str | None = Field(default=None, description="наименование или подпись дословно")
        attributes: dict[str, str] = Field(default_factory=dict, description="номинал, марка, материал, количество — только написанное")
        bbox_px: list[float] = Field(min_length=4, max_length=4, description="[x0, y0, x1, y1] в пикселях изображения")
        confidence: float = Field(ge=0.0, le=1.0, description="уверенность в элементе от 0 до 1")

    class Tile(BaseModel):
        # Обязательное поле: ответ не по схеме — ошибка тайла (vision_unavailable), а не «пустой лист».
        items: list[Item] = Field(description="все элементы тайла; пустой список, если на тайле ничего нет")

    return Item, Tile


async def extract_tile(png: bytes, kind: str, profile: Profile) -> list[Detection]:
    """Один тайл → список Detection (координаты в пикселях тайла)."""
    try:
        from langchain_core.messages import HumanMessage, SystemMessage

        from ..langchain_llm import arun_structured_messages
    except ImportError as exc:  # зависимости воркера не установлены
        raise DrawingError("vision_config") from exc

    _, Tile = _schemas()
    width, height = page_size_px(png)
    prompt = (
        f"Изображение {width}×{height} px — фрагмент листа. {_HINTS.get(kind, '')} "
        f"{profile.vlm.prompt_extra}".strip()
    )
    b64 = base64.b64encode(png).decode("ascii")
    messages = [
        SystemMessage(content=_SYSTEM),
        HumanMessage(content=[
            {"type": "text", "text": prompt},
            {"type": "image_url", "image_url": {"url": f"data:image/png;base64,{b64}"}},
        ]),
    ]
    try:
        parsed, _usage = await arun_structured_messages(Tile, messages, timeout=profile.vlm.timeout_s)
    except RuntimeError as exc:  # LOCAL_API_URL / DEFAULT_LLM_MODEL не заданы
        raise DrawingError("vision_config") from exc
    except Exception as exc:  # noqa: BLE001 — сеть, модель, разбор ответа
        raise DrawingError("vision_unavailable") from exc
    return to_detections(parsed, width, height)


def model_override_notes(profile: Profile) -> list[str]:
    """Предупреждение, если профиль задаёт `vlm.model`, а модель берётся из воркера.

    Модель выбирает `langchain_llm` по DEFAULT_LLM_MODEL (общая инфраструктура
    платформы). Переопределение из профиля не применяется, и это видно в результате,
    а не молча.
    """
    wanted = (profile.vlm.model or "").strip()
    if not wanted:
        return []
    try:
        from ..langchain_llm import model_name

        current = model_name()
    except Exception:  # noqa: BLE001 — LangChain не установлен: модель точно не переопределена
        current = ""
    if wanted == current:
        return []
    return ["vlm_model_override_ignored"]


def to_detections(parsed: Any, width: int, height: int) -> list[Detection]:
    """Нормализация ответа модели: отсекаем вырожденные боксы и обрезаем по тайлу."""
    out: list[Detection] = []
    for item in getattr(parsed, "items", []) or []:
        x0, y0, x1, y1 = (float(v) for v in item.bbox_px)
        x0, x1 = sorted((max(0.0, min(x0, width)), max(0.0, min(x1, width))))
        y0, y1 = sorted((max(0.0, min(y0, height)), max(0.0, min(y1, height))))
        if x1 - x0 < 1.0 or y1 - y0 < 1.0:
            continue
        out.append(Detection(
            type=(item.type or "other").strip().lower(),
            label=_clean(item.label, 255),
            text=_clean(item.text, 4000),
            attributes={str(k)[:64]: str(v)[:255] for k, v in list(item.attributes.items())[:32]},
            bbox_px=(x0, y0, x1, y1),
            confidence=float(item.confidence),
        ))
    return out


def _clean(value: str | None, limit: int) -> str | None:
    if value is None:
        return None
    value = " ".join(str(value).split())
    return value[:limit] or None
