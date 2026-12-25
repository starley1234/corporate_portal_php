"""Профиль разбора: всё, что различается между заказчиками, — в JSON, а не в коде.

Профиль задаёт: какие слои — провода/служебные, как распознавать обозначения
(R12, С3, позиции выносок), допуски совпадения, пороги уверенности и параметры
VLM. Неизвестный ключ — ошибка (опечатка в конфиге не должна молча менять
результат). Значения валидируются, регулярные выражения компилируются заранее.
"""

from __future__ import annotations

import copy
import json
import re
from dataclasses import asdict, dataclass, field
from pathlib import Path
from typing import Any


class ProfileError(ValueError):
    code = "profile_invalid"


@dataclass
class Thresholds:
    auto_confidence: float = 0.85  # выше — auto при прохождении проверок
    drop_confidence: float = 0.50  # ниже — сущность отбрасывается


@dataclass
class VlmSettings:
    model: str = ""  # пусто → DEFAULT_LLM_MODEL воркера
    dpi: int = 300
    tile_size: int = 1792
    tile_overlap: float = 0.12
    timeout_s: int = 300
    prompt_extra: str = ""


@dataclass
class Profile:
    name: str = "generic"
    snap_mm: float = 0.5  # допуск совпадения концов проводов, мм
    pin_margin_mm: float = 1.0  # вывод считается подключённым, если у габарита символа ≤ этого
    label_radius_mm: float = 25.0  # радиус поиска обозначения/номинала у символа
    ignore_layers: list[str] = field(default_factory=lambda: ["DEFPOINTS"])
    wire_layers: list[str] = field(default_factory=list)  # пусто = все верхнеуровневые линии
    symbol_ignore_pattern: str | None = None  # блоки, которые не компоненты (рамка, основная надпись)
    designation_pattern: str = r"^[A-ZА-Я]{1,3}\d{1,4}[A-Za-zА-Я]?$"
    value_pattern: str | None = None  # номинал: например ^\d+([.,]\d+)?\s*(к|k|М|M|м|m|мк|µ|u|н|n|п|p)?(Ом|Ω|Ф|F|Гн|H|В|V|А|A)?$
    net_pattern: str | None = r"^(GND|AGND|DGND|VSS|VCC|VDD|VEE|\+?\d+(\.\d+)?\s?V)$"  # имена цепей; пусто = не распознавать
    callout_pattern: str = r"^\d{1,4}$"  # номер позиции на выноске
    callout_radius_mm: list[float] = field(default_factory=lambda: [1.5, 8.0])
    leader_max_steps: int = 20
    spec_table_bbox_mm: list[float] | None = None  # [x0,y0,x1,y1]; пусто = весь лист
    spec_row_min_cells: int = 2
    row_tolerance_mm: float = 2.5
    max_entities: int = 50000
    thresholds: Thresholds = field(default_factory=Thresholds)
    vlm: VlmSettings = field(default_factory=VlmSettings)

    def compiled(self) -> dict[str, re.Pattern | None]:
        return {
            "symbol_ignore": _compile(self.symbol_ignore_pattern),
            "designation": _compile(self.designation_pattern),
            "value": _compile(self.value_pattern),
            "net": _compile(self.net_pattern),
            "callout": _compile(self.callout_pattern),
        }

    def to_dict(self) -> dict[str, Any]:
        return asdict(self)


def _compile(pattern: str | None) -> re.Pattern | None:
    if not pattern:
        return None
    try:
        return re.compile(pattern)
    except re.error as exc:
        raise ProfileError(f"invalid regex {pattern!r}: {exc}") from exc


def _check_range(name: str, value: float, lo: float, hi: float) -> None:
    if not isinstance(value, (int, float)) or isinstance(value, bool) or not (lo <= value <= hi):
        raise ProfileError(f"{name} must be between {lo} and {hi}, got {value!r}")


def _nested(cls, data: dict, label: str):
    if not isinstance(data, dict):
        raise ProfileError(f"{label} must be an object")
    known = {f for f in cls.__dataclass_fields__}
    unknown = set(data) - known
    if unknown:
        raise ProfileError(f"unknown keys in {label}: {sorted(unknown)}")
    return cls(**data)


def from_dict(data: dict[str, Any]) -> Profile:
    """Профиль из словаря. Неизвестные ключи и выход за диапазон — ProfileError."""
    if not isinstance(data, dict):
        raise ProfileError("profile must be an object")
    known = set(Profile.__dataclass_fields__)
    unknown = set(data) - known
    if unknown:
        raise ProfileError(f"unknown keys: {sorted(unknown)}")

    values = dict(data)
    if "thresholds" in values:
        values["thresholds"] = _nested(Thresholds, values["thresholds"], "thresholds")
    if "vlm" in values:
        values["vlm"] = _nested(VlmSettings, values["vlm"], "vlm")
    profile = Profile(**values)

    _check_range("snap_mm", profile.snap_mm, 0.01, 5.0)
    _check_range("pin_margin_mm", profile.pin_margin_mm, 0.0, 10.0)
    _check_range("label_radius_mm", profile.label_radius_mm, 1.0, 200.0)
    _check_range("row_tolerance_mm", profile.row_tolerance_mm, 0.1, 20.0)
    _check_range("max_entities", profile.max_entities, 10, 500000)
    _check_range("leader_max_steps", profile.leader_max_steps, 1, 200)
    _check_range("spec_row_min_cells", profile.spec_row_min_cells, 1, 20)
    if len(profile.callout_radius_mm) != 2 or not profile.callout_radius_mm[0] < profile.callout_radius_mm[1]:
        raise ProfileError("callout_radius_mm must be [min, max] with min < max")
    if profile.spec_table_bbox_mm is not None:
        bb = profile.spec_table_bbox_mm
        if len(bb) != 4 or not (bb[0] < bb[2] and bb[1] < bb[3]):
            raise ProfileError("spec_table_bbox_mm must be [x0, y0, x1, y1] with x0<x1, y0<y1")

    t = profile.thresholds
    _check_range("thresholds.auto_confidence", t.auto_confidence, 0.0, 1.0)
    _check_range("thresholds.drop_confidence", t.drop_confidence, 0.0, 1.0)
    if t.drop_confidence > t.auto_confidence:
        raise ProfileError("drop_confidence must not exceed auto_confidence")

    v = profile.vlm
    _check_range("vlm.dpi", v.dpi, 72, 600)
    _check_range("vlm.tile_size", v.tile_size, 256, 4096)
    _check_range("vlm.tile_overlap", v.tile_overlap, 0.0, 0.5)
    _check_range("vlm.timeout_s", v.timeout_s, 10, 1800)

    profile.compiled()  # проверка регулярных выражений
    return profile


def load(path: str | Path) -> Profile:
    try:
        data = json.loads(Path(path).read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError) as exc:
        raise ProfileError(f"cannot read profile {path}: {exc}") from exc
    return from_dict(data)


def default() -> Profile:
    return Profile()


def template() -> str:
    """Шаблон для копирования: `python -m prx_workers.drawing profile-template`."""
    return json.dumps(copy.deepcopy(asdict(Profile())), ensure_ascii=False, indent=2) + "\n"
