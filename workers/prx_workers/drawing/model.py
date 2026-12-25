"""Нейтральная геометрическая модель листа (все координаты — в мм листа).

Одинакова для DXF (точная геометрия) и растра (после VLM). Модуль ничего не
импортирует из тяжёлых зависимостей: его можно гонять в тестах и в CLI.
"""

from __future__ import annotations

import math
from dataclasses import dataclass, field

Point = tuple[float, float]
BBox = tuple[float, float, float, float]  # x0, y0, x1, y1


@dataclass(frozen=True)
class Segment:
    a: Point
    b: Point
    layer: str = "0"


@dataclass(frozen=True)
class Circle:
    center: Point
    radius: float
    layer: str = "0"


@dataclass(frozen=True)
class Text:
    value: str
    at: Point
    height: float = 0.0
    layer: str = "0"


@dataclass(frozen=True)
class Symbol:
    """Вставка блока (INSERT): условный графический знак, компонент или рамка."""

    name: str
    at: Point
    bbox: BBox
    layer: str = "0"
    attribs: tuple[tuple[str, str], ...] = ()


@dataclass
class Geometry:
    segments: list[Segment] = field(default_factory=list)
    circles: list[Circle] = field(default_factory=list)
    texts: list[Text] = field(default_factory=list)
    symbols: list[Symbol] = field(default_factory=list)
    extent: BBox | None = None
    units: str = "mm"
    units_assumed: bool = False
    dxf_version: str | None = None
    warnings: list[str] = field(default_factory=list)
    ignored_types: dict[str, int] = field(default_factory=dict)


def bbox_of(points) -> BBox | None:
    xs: list[float] = []
    ys: list[float] = []
    for x, y in points:
        xs.append(x)
        ys.append(y)
    if not xs:
        return None
    return (min(xs), min(ys), max(xs), max(ys))


def bbox_union(a: BBox | None, b: BBox | None) -> BBox | None:
    if a is None:
        return b
    if b is None:
        return a
    return (min(a[0], b[0]), min(a[1], b[1]), max(a[2], b[2]), max(a[3], b[3]))


def bbox_contains(bbox: BBox, p: Point, margin: float = 0.0) -> bool:
    return (bbox[0] - margin <= p[0] <= bbox[2] + margin
            and bbox[1] - margin <= p[1] <= bbox[3] + margin)


def point_segment(p: Point, a: Point, b: Point) -> tuple[float, float]:
    """Расстояние от точки до отрезка и параметр проекции t ∈ [0, 1]."""
    dx, dy = b[0] - a[0], b[1] - a[1]
    length2 = dx * dx + dy * dy
    if length2 == 0.0:
        return math.hypot(p[0] - a[0], p[1] - a[1]), 0.0
    t = ((p[0] - a[0]) * dx + (p[1] - a[1]) * dy) / length2
    t = max(0.0, min(1.0, t))
    cx, cy = a[0] + t * dx, a[1] + t * dy
    return math.hypot(p[0] - cx, p[1] - cy), t


def segment_length(s: Segment) -> float:
    return math.hypot(s.b[0] - s.a[0], s.b[1] - s.a[1])


class Grid:
    """Равномерная сетка для поиска кандидатов по bbox (без O(n²) по листу)."""

    def __init__(self, cell: float):
        self.cell = max(cell, 1e-6)
        self._cells: dict[tuple[int, int], list[int]] = {}

    def _keys(self, bbox: BBox):
        c = self.cell
        for ix in range(math.floor(bbox[0] / c), math.floor(bbox[2] / c) + 1):
            for iy in range(math.floor(bbox[1] / c), math.floor(bbox[3] / c) + 1):
                yield (ix, iy)

    def insert(self, idx: int, bbox: BBox) -> None:
        for key in self._keys(bbox):
            self._cells.setdefault(key, []).append(idx)

    def query(self, bbox: BBox) -> set[int]:
        found: set[int] = set()
        for key in self._keys(bbox):
            found.update(self._cells.get(key, ()))
        return found
