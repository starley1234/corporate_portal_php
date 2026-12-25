"""Сборочный конструкторский чертёж из DXF: выноски, лидеры, спецификация.

Что извлекаем (эвристики, настраиваются профилем):
  * выноска — окружность радиусом из `callout_radius_mm`, внутри которой есть
    текст, совпавший с `callout_pattern` (номер позиции);
  * лидер — отрезок, начинающийся на окружности выноски. Цепочка отрезков
    проходится до `leader_max_steps`; конец цепочки — точка на детали;
  * спецификация — строки таблицы: тексты, сгруппированные по Y
    (`row_tolerance_mm`), первая ячейка — номер позиции; строка с ≥
    `spec_row_min_cells` ячейками.

Связи: callout → part (лидер), callout ↔ spec_row (совпадение номера позиции).
Несовпавшие номера — предупреждения `unmatched_callout` / `unmatched_spec_row`,
а не молчаливое отбрасывание.

Ограничение: без блоков детали в DXF — это линии контура. Лидер тогда ведёт
в точку, а не в деталь; такой конец помечается сущностью `part` без имени и
предупреждением `leader_target_unknown`.
"""

from __future__ import annotations

import math

from .electrical import Analysis, _expand, _point_box, _round_box
from .model import BBox, Geometry, Grid, Segment, bbox_contains, bbox_of
from .profile import Profile
from .result import make_entity, make_relation


def analyze(geo: Geometry, profile: Profile) -> Analysis:
    res = Analysis()
    snap = profile.snap_mm
    rx = profile.compiled()
    rmin, rmax = profile.callout_radius_mm

    segs = [s for s in geo.segments
            if s.layer not in profile.ignore_layers
            and (not profile.wire_layers or s.layer in profile.wire_layers)]

    # Сетка концов отрезков для поиска лидеров
    ends: list[tuple[float, float]] = []
    for s in segs:
        ends.append(s.a)
        ends.append(s.b)
    egrid = Grid(max(snap * 2, 1.0))
    for k, p in enumerate(ends):
        egrid.insert(k, (p[0], p[1], p[0], p[1]))
    sgrid = Grid(max(snap * 4, 5.0))
    for i, s in enumerate(segs):
        sgrid.insert(i, _expand(bbox_of([s.a, s.b]), snap))

    ids = _Ids()
    texts = [t for t in geo.texts if rx["callout"] and rx["callout"].match(t.value)]

    # --- 1. Выноски -----------------------------------------------------------
    callouts: list[tuple[str, str, object]] = []  # (entity id, label, circle)
    used_text: set[int] = set()
    bubbles: list = []  # окружности выносок: тексты внутри них не являются ячейками таблицы
    for c in sorted(geo.circles, key=lambda c: (c.center, c.radius)):
        if not (rmin <= c.radius <= rmax):
            continue
        if c.layer in profile.ignore_layers:
            continue
        bubbles.append(c)
        inside = [
            (ti, t) for ti, t in enumerate(texts)
            if ti not in used_text and math.dist(t.at, c.center) <= c.radius
        ]
        if not inside:
            continue
        ti, t = min(inside, key=lambda it: math.dist(it[1].at, c.center))
        used_text.add(ti)
        eid = ids.next()
        callouts.append((eid, t.value, c))
        res.entities.append(make_entity(
            eid, "callout", t.value, None, {}, _round_box((c.center[0] - c.radius, c.center[1] - c.radius,
                                                             c.center[0] + c.radius, c.center[1] + c.radius)),
            source="dxf", confidence=1.0, checks=["geometry_exact"], status="auto"))
    res.stats = {"callouts": len(callouts)}

    # --- 2. Лидеры: от окружности выноски вдоль цепочки отрезков -------------
    part_of_symbol: dict[int, str] = {}  # индекс блока → id сущности part (одна на блок)
    leader_unknown = 0
    for cid, _label, circle in callouts:
        start = _leader_start(circle, ends, egrid, snap)
        if start is None:
            continue
        target = _follow(start, segs, sgrid, snap, profile.leader_max_steps)
        sym_idx = _symbol_at(geo, profile, target)
        if sym_idx is not None:
            if sym_idx not in part_of_symbol:
                sym = geo.symbols[sym_idx]
                pid = ids.next()
                part_of_symbol[sym_idx] = pid
                res.entities.append(make_entity(
                    pid, "part", None, sym.name, {"symbol": sym.name}, _round_box(sym.bbox),
                    source="dxf", confidence=1.0, checks=["geometry_exact"], status="auto"))
            part_id = part_of_symbol[sym_idx]
        else:
            leader_unknown += 1
            part_id = ids.next()
            res.entities.append(make_entity(
                part_id, "part", None, None, {}, _round_box(_point_box(target, snap)),
                source="dxf", confidence=1.0, checks=["geometry_exact"], status="auto"))
        res.relations.append(make_relation(cid, part_id, "leader", 1, "code", "auto"))
    if leader_unknown:
        res.warnings.append("leader_target_unknown")

    # --- 3. Спецификация: строки таблицы --------------------------------------
    cells_rows = _spec_rows(geo, profile, bubbles)
    spec_ids: dict[str, list[str]] = {}
    for label, cells, box in cells_rows:
        sid = ids.next()
        spec_ids.setdefault(label, []).append(sid)
        res.entities.append(make_entity(
            sid, "spec_row", label, " | ".join(cells[1:])[:4000] or None,
            {"cells": " | ".join(cells)[:255]}, _round_box(box),
            source="dxf", confidence=1.0, checks=["geometry_exact"], status="auto"))
    res.stats["spec_rows"] = len(cells_rows)

    # --- 4. Совпадение: номер выноски ↔ строка спецификации ------------------
    unmatched_callouts = 0
    ambiguous = 0
    matched_rows: set[str] = set()
    for cid, label, _c in callouts:
        rows = spec_ids.get(label)
        if not rows:
            unmatched_callouts += 1
            continue
        matched_rows.add(label)
        if len(rows) == 1:
            res.relations.append(make_relation(cid, rows[0], "spec_match", 1, "code", "auto"))
        else:
            # Один номер в нескольких строках: решает человек, код не выбирает строку.
            ambiguous += 1
            for sid in rows:
                res.relations.append(make_relation(cid, sid, "spec_match", 1, "code", "review"))
    unmatched_rows = len([r for r in spec_ids if r not in matched_rows])
    if unmatched_callouts:
        res.warnings.append("unmatched_callout")
    if unmatched_rows and callouts:
        res.warnings.append("unmatched_spec_row")
    if ambiguous:
        res.warnings.append("spec_match_ambiguous")
    res.stats.update({"unmatched_callouts": unmatched_callouts, "unmatched_spec_rows": unmatched_rows,
                      "spec_match_ambiguous": ambiguous})

    if len(res.entities) > profile.max_entities:
        res.warnings.append("result_too_large")
    return res


def _leader_start(circle, ends, egrid: Grid, snap: float):
    """Конец отрезка, лежащий на окружности выноски (с допуском 2·snap)."""
    tol = max(snap * 2, 0.2)
    cx, cy = circle.center
    box = (cx - circle.radius - tol, cy - circle.radius - tol, cx + circle.radius + tol, cy + circle.radius + tol)
    best = None
    for k in egrid.query(box):
        p = ends[k]
        d = abs(math.dist(p, circle.center) - circle.radius)
        if d <= tol and (best is None or d < best[0]):
            best = (d, p)
    return best[1] if best else None


def _follow(start, segs: list[Segment], sgrid: Grid, snap: float, max_steps: int):
    """Проход по цепочке отрезков от выноски; возвращает конечную точку."""
    visited: set[int] = set()
    point = start
    for _ in range(max_steps):
        nxt = None
        for j in sgrid.query(_point_box(point, snap)):
            if j in visited:
                continue
            s = segs[j]
            if math.dist(point, s.a) <= snap:
                nxt = (j, s.b)
                break
            if math.dist(point, s.b) <= snap:
                nxt = (j, s.a)
                break
        if nxt is None:
            break
        visited.add(nxt[0])
        point = nxt[1]
    return point


def _symbol_at(geo: Geometry, profile: Profile, point) -> int | None:
    """Индекс блока, в габарит которого попал конец лидера (None — деталь не в блоке)."""
    for idx, sym in enumerate(geo.symbols):
        if bbox_contains(sym.bbox, point, profile.snap_mm * 2):
            return idx
    return None


def _in_bubble(point, bubbles) -> bool:
    return any(math.dist(point, c.center) <= c.radius for c in bubbles)


def _spec_rows(geo: Geometry, profile: Profile, bubbles=()) -> list[tuple[str, list[str], BBox]]:
    rx = profile.compiled()
    pool = [t for t in geo.texts if not _in_bubble(t.at, bubbles)]
    if profile.spec_table_bbox_mm:
        x0, y0, x1, y1 = profile.spec_table_bbox_mm
        pool = [t for t in pool if x0 <= t.at[0] <= x1 and y0 <= t.at[1] <= y1]
    pool.sort(key=lambda t: (-t.at[1], t.at[0]))
    rows: list[list] = []
    for t in pool:
        if rows and abs(rows[-1][0].at[1] - t.at[1]) <= profile.row_tolerance_mm:
            rows[-1].append(t)
        else:
            rows.append([t])
    out: list[tuple[str, list[str], BBox]] = []
    for row in rows:
        row.sort(key=lambda t: t.at[0])
        if len(row) < profile.spec_row_min_cells:
            continue
        head = row[0].value
        if not (rx["callout"] and rx["callout"].match(head)):
            continue
        box = bbox_of([t.at for t in row])
        out.append((head, [t.value for t in row], box))
    return out


class _Ids:
    def __init__(self) -> None:
        self._n = 0

    def next(self) -> str:
        self._n += 1
        return f"e{self._n}"
