"""Принципиальная электрическая схема из DXF: цепи строятся КОДОМ по геометрии.

Правила (зафиксированы в тестах):
  * провод — отрезок (верхнеуровневый LINE/полилиния). Его концы сходятся в узел,
    если совпадают в пределах `snap_mm`;
  * конец провода, попавший в середину другого провода, — соединение (T-узел);
  * пересечение проводов без общего конца — НЕ соединение (правило ЕСКД:
    соединение обозначается точкой; без точки проводники пересекаются);
  * вывод символа — конец провода у габарита блока (допуск `pin_margin_mm`);
  * цепь — компонента связности проводов с ≥2 выводами; имя — метка на проводе,
    если задан `net_pattern`, иначе N1, N2…;
  * обозначения (R12, C3) и номиналы берутся из ближайших текстов в
    `label_radius_mm`, каждый текст назначается не более чем одному символу.

Всё детерминировано: одинаковый DXF и профиль дают одинаковый результат.
"""

from __future__ import annotations

import math
from dataclasses import dataclass, field

from .model import BBox, Geometry, Grid, Segment, bbox_contains, bbox_of, point_segment, segment_length
from .profile import Profile
from .result import make_entity, make_relation


@dataclass
class Analysis:
    entities: list[dict] = field(default_factory=list)
    relations: list[dict] = field(default_factory=list)
    warnings: list[str] = field(default_factory=list)
    stats: dict[str, int] = field(default_factory=dict)


class _UnionFind:
    def __init__(self, n: int):
        self.parent = list(range(n))

    def find(self, x: int) -> int:
        while self.parent[x] != x:
            self.parent[x] = self.parent[self.parent[x]]
            x = self.parent[x]
        return x

    def union(self, a: int, b: int) -> None:
        ra, rb = self.find(a), self.find(b)
        if ra != rb:
            # меньший индекс — корень: результат не зависит от порядка обхода
            if ra < rb:
                self.parent[rb] = ra
            else:
                self.parent[ra] = rb


def _expand(bbox: BBox, m: float) -> BBox:
    return (bbox[0] - m, bbox[1] - m, bbox[2] + m, bbox[3] + m)


def _point_box(p, r: float) -> BBox:
    return (p[0] - r, p[1] - r, p[0] + r, p[1] + r)


def _box_distance(p, bbox: BBox) -> float:
    dx = max(bbox[0] - p[0], 0.0, p[0] - bbox[2])
    dy = max(bbox[1] - p[1], 0.0, p[1] - bbox[3])
    return math.hypot(dx, dy)


def _round(v: float) -> float:
    return round(v, 3)


def _wires(geo: Geometry, profile: Profile) -> list[Segment]:
    out = []
    for s in geo.segments:
        if s.layer in profile.ignore_layers:
            continue
        if profile.wire_layers and s.layer not in profile.wire_layers:
            continue
        if segment_length(s) <= profile.snap_mm * 0.5:
            continue  # вырожденный отрезок — не провод
        out.append(s)
    return out


def analyze(geo: Geometry, profile: Profile) -> Analysis:
    res = Analysis()
    snap = profile.snap_mm
    rx = profile.compiled()
    wires = _wires(geo, profile)
    res.stats = {"wires": len(wires)}
    if not wires:
        res.warnings.append("no_wires_found")

    # --- 1. Узлы: концы проводов 2i (a) и 2i+1 (b); провод — проводник ------
    points: list[tuple[float, float]] = []
    for s in wires:
        points.append(s.a)
        points.append(s.b)
    uf = _UnionFind(len(points))
    for i in range(len(wires)):
        uf.union(2 * i, 2 * i + 1)

    pgrid = Grid(max(snap * 2, 1.0))
    for k, p in enumerate(points):
        pgrid.insert(k, (p[0], p[1], p[0], p[1]))
    for k, p in enumerate(points):
        for j in pgrid.query(_point_box(p, snap)):
            if j != k and math.dist(p, points[j]) <= snap:
                uf.union(k, j)

    sgrid = Grid(max(snap * 4, 5.0))
    for i, s in enumerate(wires):
        sgrid.insert(i, _expand(bbox_of([s.a, s.b]), snap))

    # T-узлы: конец провода лежит внутри другого провода
    touching: dict[int, set[int]] = {k: set() for k in range(len(points))}
    for k, p in enumerate(points):
        own = k // 2
        for j in sgrid.query(_point_box(p, snap)):
            if j == own:
                continue
            seg = wires[j]
            dist, t = point_segment(p, seg.a, seg.b)
            length = segment_length(seg)
            if dist <= snap and t * length > snap and (1.0 - t) * length > snap:
                uf.union(k, 2 * j)
                touching[k].add(j)

    # Соседи по концам (≥3 провода в одной точке — явный узел-«точка»)
    junction_points: list[tuple[float, float]] = []
    for k, p in enumerate(points):
        segs_here = {k // 2} | touching[k]
        for j in pgrid.query(_point_box(p, snap)):
            if math.dist(p, points[j]) <= snap:
                segs_here.add(j // 2)
        if len(segs_here) >= 3 and not any(math.dist(p, q) <= snap for q in junction_points):
            junction_points.append(p)

    # --- 2. Символы → выводы -----------------------------------------------
    symbols = []
    for sym in geo.symbols:
        if sym.layer in profile.ignore_layers:
            continue
        if rx["symbol_ignore"] and rx["symbol_ignore"].search(sym.name):
            continue
        symbols.append(sym)
    res.stats["symbols"] = len(symbols)
    if not symbols:
        res.warnings.append("no_components_found")

    pins_of: dict[int, list[tuple[tuple[float, float], int]]] = {}  # symbol idx → [(pos, root)]
    for si, sym in enumerate(symbols):
        probe = _expand(sym.bbox, profile.pin_margin_mm)
        cands = []
        for k in pgrid.query(probe):
            p = points[k]
            if bbox_contains(sym.bbox, p, profile.pin_margin_mm):
                cands.append((p, uf.find(k)))
        cands.sort()
        groups: list[tuple[tuple[float, float], int]] = []
        for p, root in cands:
            if not any(math.dist(p, q) <= snap for q, _ in groups):
                groups.append((p, root))
        if groups:
            pins_of[si] = groups

    # --- 3. Обозначения и номиналы: каждый текст — не более одному символу ------
    des_texts = [t for t in geo.texts if rx["designation"] and rx["designation"].match(t.value)]
    val_texts = [t for t in geo.texts if rx["value"] and rx["value"].match(t.value)]
    designation_of = _assign_texts(symbols, des_texts, profile.label_radius_mm, used=set())
    value_of = _assign_texts(symbols, val_texts, profile.label_radius_mm, used=set())

    # --- 4. Имена цепей: метка на проводе -----------------------------------
    net_name_of_root: dict[int, str] = {}
    if rx["net"]:
        for t in geo.texts:
            if not rx["net"].match(t.value):
                continue
            best = None
            for j in sgrid.query(_point_box(t.at, snap * 4)):
                d, _ = point_segment(t.at, wires[j].a, wires[j].b)
                if best is None or d < best[0]:
                    best = (d, j)
            if best is not None and best[0] <= snap * 4:
                root = uf.find(2 * best[1])
                net_name_of_root.setdefault(root, t.value)

    # --- 5. Сборка сущностей и связей --------------------------------------
    ids = _Ids()
    component_id: dict[int, str] = {}
    pin_ids: dict[tuple[int, int], str] = {}  # (symbol idx, pin no) → entity id
    root_pins: dict[int, list[tuple[str, str]]] = {}  # root → [(pin entity id, component label)]

    for si, sym in enumerate(symbols):
        label = designation_of.get(si)
        value = value_of.get(si)
        attrs = {"symbol": sym.name}
        if value:
            attrs["value"] = value
        for tag, text in sym.attribs[:24]:
            if text and tag:
                attrs[tag[:64]] = text[:255]
        cid = ids.next()
        component_id[si] = cid
        res.entities.append(make_entity(
            cid, "component", label, None, _capped(attrs), _round_box(sym.bbox),
            source="dxf", confidence=1.0, checks=["geometry_exact"], status="auto"))
        for no, (pos, root) in enumerate(pins_of.get(si, []), start=1):
            pid = ids.next()
            pin_ids[(si, no)] = pid
            res.entities.append(make_entity(
                pid, "pin", str(no), None, {}, _round_box(_point_box(pos, snap)),
                source="dxf", confidence=1.0, checks=["geometry_exact"], status="auto"))
            res.relations.append(make_relation(cid, pid, "contains", 1, "code", "auto"))
            root_pins.setdefault(root, []).append((pid, label or sym.name))

    for p in junction_points:
        jid = ids.next()
        res.entities.append(make_entity(
            jid, "junction", None, None, {}, _round_box(_point_box(p, snap)),
            source="dxf", confidence=1.0, checks=["geometry_exact"], status="auto"))

    # Нумерация цепей — по минимальной точке проводов: стабильна между запусками
    nets = sorted(
        ((root, pins) for root, pins in root_pins.items() if len({pid for pid, _ in pins}) >= 2),
        key=lambda item: points[item[0]] if item[0] < len(points) else (0.0, 0.0))
    dangling = 0
    for root, pins in root_pins.items():
        if len({pid for pid, _ in pins}) == 1:
            dangling += 1
    if dangling:
        res.warnings.append("dangling_pin")
    res.stats["nets"] = len(nets)
    res.stats["dangling_pins"] = dangling

    for n, (root, pins) in enumerate(nets, start=1):
        net_id = net_name_of_root.get(root, f"N{n}")
        first = pins[0][0]
        for pid, _ in pins[1:]:
            res.relations.append(make_relation(first, pid, "net", 1, "code", "auto", net_id=net_id))
        for pid, _ in pins:
            _set_pin_net(res.entities, pid, net_id)

    if len(res.entities) > profile.max_entities:
        res.warnings.append("result_too_large")
    return res


def _set_pin_net(entities: list[dict], pid: str, net_id: str) -> None:
    for e in entities:
        if e["id"] == pid:
            e["attributes"]["net"] = net_id
            return


def _assign_texts(symbols, texts, radius: float, used: set[int]) -> dict[int, str]:
    """Жадное назначение: ближайший текст к каждому символу, текст используется один раз."""
    pairs = []
    for si, sym in enumerate(symbols):
        for ti, t in enumerate(texts):
            d = _box_distance(t.at, sym.bbox)
            if d <= radius:
                pairs.append((d, si, ti))
    pairs.sort()
    out: dict[int, str] = {}
    for _, si, ti in pairs:
        if si in out or ti in used:
            continue
        out[si] = texts[ti].value
        used.add(ti)
    return out


class _Ids:
    def __init__(self) -> None:
        self._n = 0

    def next(self) -> str:
        self._n += 1
        return f"e{self._n}"


def _round_box(b: BBox) -> list[float]:
    return [_round(b[0]), _round(b[1]), _round(b[2]), _round(b[3])]


def _capped(attrs: dict) -> dict:
    out = {}
    for k, v in attrs.items():
        if len(out) >= 32:
            break
        out[str(k)[:64]] = str(v)[:255]
    return out
