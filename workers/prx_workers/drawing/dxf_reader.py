"""Чтение DXF (ezdxf) в нейтральную модель `Geometry` в мм листа.

Правила, на которых держится электрический разбор:
  * провода — верхнеуровневые LINE/полилинии/дуги модельного пространства;
  * символы — вставки INSERT (блоки). Геометрия внутри блока — это символ,
    а не провод: её не трогаем, учитываем только габарит и атрибуты;
  * единицы — из $INSUNITS. Если единицы не заданы, считаем мм и пишем
    предупреждение `units_assumed_mm` (его видно в результате);
  * бумажное пространство (layouts) не читаем — только модельное.
"""

from __future__ import annotations

import math

from .model import BBox, Circle, Geometry, Segment, Symbol, Text, bbox_of, bbox_union

# $INSUNITS → коэффициент перевода в мм (ezdxf/AutoCAD). 0 = не задано.
INSUNITS_TO_MM = {1: 25.4, 2: 304.8, 4: 1.0, 5: 10.0, 6: 1000.0, 7: 1_000_000.0}
FLATTEN_MM = 0.01  # допуск аппроксимации дуг и сплайнов, мм (ошибка длины дуги ~0.005%)

_POLY_TYPES = ("LWPOLYLINE", "POLYLINE", "ARC", "ELLIPSE", "SPLINE")
_TEXT_TYPES = ("TEXT", "MTEXT", "ATTRIB")


class DrawingError(Exception):
    """Ошибка разбора с кодом из белого списка (уходит в API как есть)."""

    def __init__(self, code: str):
        super().__init__(code)
        self.code = code


def _load(path: str):
    import ezdxf
    from ezdxf import recover

    try:
        return ezdxf.readfile(path), 0
    except Exception:  # noqa: BLE001 — пробуем восстановление повреждённого файла
        try:
            doc, auditor = recover.readfile(path)
            return doc, len(auditor.errors)
        except Exception as exc:  # noqa: BLE001
            raise DrawingError("invalid_dxf") from exc


def _is_default_extrusion(entity) -> bool:
    ext = entity.dxf.get("extrusion", (0.0, 0.0, 1.0))
    return abs(ext[0]) < 1e-9 and abs(ext[1]) < 1e-9 and abs(ext[2] - 1.0) < 1e-9


def _wcs(entity, v):
    if _is_default_extrusion(entity):
        return (float(v[0]), float(v[1]))
    w = entity.ocs().to_wcs(v)
    return (float(w.x), float(w.y))


def _flatten(entity, flatten_mm: float) -> list[tuple[float, float]]:
    """Вершины дуги/эллипса/сплайна в WCS (ezdxf аппроксимирует сам)."""
    return [(float(p[0]), float(p[1])) for p in entity.flattening(flatten_mm)]


def _polyline_virtual(entity, layer: str, flatten_mm: float, scale: float) -> list[Segment]:
    """Полилиния с выпуклостями: ezdxf разворачивает её в LINE и ARC (учитывает bulge)."""
    segs: list[Segment] = []
    for sub in entity.virtual_entities():
        kind = sub.dxf.dxftype
        if kind == "LINE":
            a = _wcs(sub, sub.dxf.start)
            b = _wcs(sub, sub.dxf.end)
            segs.append(Segment((a[0] * scale, a[1] * scale), (b[0] * scale, b[1] * scale), layer))
        elif kind in ("ARC", "ELLIPSE", "SPLINE"):
            pts = [(x * scale, y * scale) for x, y in _curve_points(sub, flatten_mm)]
            segs.extend(Segment(pts[i], pts[i + 1], layer) for i in range(len(pts) - 1))
    return segs


def _entity_points(entity, flatten_mm: float) -> list[tuple[float, float]]:
    kind = entity.dxf.dxftype
    if kind == "LINE":
        return [_wcs(entity, entity.dxf.start), _wcs(entity, entity.dxf.end)]
    if kind == "CIRCLE":
        c = _wcs(entity, entity.dxf.center)
        r = float(entity.dxf.radius)
        return [(c[0] - r, c[1] - r), (c[0] + r, c[1] + r)]
    if kind in _TEXT_TYPES:
        return [_wcs(entity, entity.dxf.insert)]
    if kind == "INSERT":
        pts: list[tuple[float, float]] = []
        try:
            for sub in entity.virtual_entities():
                pts.extend(_entity_points(sub, flatten_mm))
        except Exception:  # noqa: BLE001 — блок без определения: только точка вставки
            pass
        return pts or [_wcs(entity, entity.dxf.insert)]
    return _flatten(entity, flatten_mm)


# Относительный допуск для кривых. Ошибка длины хорд растёт примерно линейно
# с допуском, поэтому абсолютного flatten_mm мало для мелких кривых (сплайн
# 1.5 мм давал 0.13%). 1e-7 даёт ошибку < 5e-6 мм на всех фикстурах
# (манифест cad-geometry-test-suite). Цена: ~10× больше отрезков на кривых.
CURVE_REL_TOL = 1e-7


def _curve_points(entity, flatten_mm: float) -> list[tuple[float, float]]:
    """Точки кривой (дуга, эллипс, сплайн) в единицах файла.

    Допуск = min(flatten_mm, CURVE_REL_TOL × размер кривой). Размер берём из
    грубой аппроксимации, затем уточняем.
    """
    coarse = _flatten(entity, flatten_mm)
    if not coarse:
        return []
    xs = [p[0] for p in coarse]
    ys = [p[1] for p in coarse]
    size = math.hypot(max(xs) - min(xs), max(ys) - min(ys))
    tol = min(flatten_mm, max(size, 1e-9) * CURVE_REL_TOL)
    return _flatten(entity, tol)


def _curve_segments(entity, layer: str, flatten_mm: float, scale: float) -> list[Segment]:
    """Дуга, эллипс или сплайн → цепочка коротких отрезков."""
    pts = [(x * scale, y * scale) for x, y in _curve_points(entity, flatten_mm)]
    return [Segment(pts[i], pts[i + 1], layer) for i in range(len(pts) - 1)]


def _multileader(entity, layer: str, flatten_mm: float, scale: float) -> tuple[list[Segment], list[Text]]:
    """MULTILEADER → линии выноски и текст содержимого (стрелки HATCH не нужны для связей).

    ezdxf раскладывает выноску в виртуальные сущности. Вершины полилинии берём напрямую,
    если её разложение не дало линий.
    """
    segs: list[Segment] = []
    texts: list[Text] = []
    for sub in entity.virtual_entities():
        kind = sub.dxf.dxftype
        if kind == "LINE":
            a = sub.dxf.start
            b = sub.dxf.end
            segs.append(Segment((a[0] * scale, a[1] * scale), (b[0] * scale, b[1] * scale), layer))
        elif kind in ("LWPOLYLINE", "POLYLINE"):
            got = _polyline_virtual(sub, layer, flatten_mm, scale)
            if not got:
                if kind == "LWPOLYLINE":
                    pts = [(float(x), float(y)) for x, y, *_ in sub.get_points("xy")]
                else:
                    pts = [(float(v.dxf.location[0]), float(v.dxf.location[1])) for v in sub.vertices]
                pts = [(x * scale, y * scale) for x, y in pts]
                got = [Segment(pts[i], pts[i + 1], layer) for i in range(len(pts) - 1)]
            segs.extend(got)
        elif kind in ("TEXT", "MTEXT"):
            value = " ".join(str(sub.dxf.get("text", "") or "").split())
            if value:
                at = sub.dxf.insert
                height = float(sub.dxf.get("height", 0.0) or 0.0)
                texts.append(Text(value, (float(at[0]) * scale, float(at[1]) * scale), height * scale, layer))
    return segs, texts


def read_dxf(path: str, flatten_mm: float = FLATTEN_MM) -> Geometry:
    """Разбор DXF-файла. Бросает DrawingError('invalid_dxf') при нечитаемом файле."""
    doc, recovered_errors = _load(path)
    geo = Geometry()
    geo.dxf_version = str(doc.dxfversion)
    if recovered_errors:
        geo.warnings.append("dxf_recovered")

    insunits = int(doc.header.get("$INSUNITS", 0) or 0)
    scale = INSUNITS_TO_MM.get(insunits)
    if scale is None:
        scale = 1.0
        geo.units_assumed = True
        geo.warnings.append("units_assumed_mm")
    geo.units = {1: "in", 2: "ft", 4: "mm", 5: "cm", 6: "m", 7: "km"}.get(insunits, "mm")

    msp = doc.modelspace()
    failed = 0
    for e in msp:
        kind = e.dxf.dxftype
        layer = str(e.dxf.get("layer", "0"))
        try:
            if kind == "LINE":
                a = _wcs(e, e.dxf.start)
                b = _wcs(e, e.dxf.end)
                geo.segments.append(Segment((a[0] * scale, a[1] * scale), (b[0] * scale, b[1] * scale), layer))
            elif kind in ("LWPOLYLINE", "POLYLINE"):
                geo.segments.extend(_polyline_virtual(e, layer, flatten_mm, scale))
            elif kind in ("ARC", "ELLIPSE", "SPLINE"):
                geo.segments.extend(_curve_segments(e, layer, flatten_mm, scale))
            elif kind == "LEADER":
                # У LEADER нет атрибута экструзии (ezdxf): вершины берём как WCS, это верно для листов в плоскости XY.
                pts = [(float(v[0]) * scale, float(v[1]) * scale) for v in e.vertices]
                geo.segments.extend(Segment(pts[i], pts[i + 1], layer) for i in range(len(pts) - 1))
            elif kind == "MULTILEADER":
                segs, texts = _multileader(e, layer, flatten_mm, scale)
                geo.segments.extend(segs)
                geo.texts.extend(texts)
            elif kind == "CIRCLE":
                c = _wcs(e, e.dxf.center)
                geo.circles.append(Circle((c[0] * scale, c[1] * scale), float(e.dxf.radius) * scale, layer))
            elif kind in ("TEXT", "MTEXT"):
                value = (e.plain_text() if kind == "MTEXT" else e.dxf.text) or ""
                value = " ".join(str(value).split())
                if value:
                    at = _wcs(e, e.dxf.insert)
                    # У TEXT высота — "height", у MTEXT — "char_height"; чужой атрибут бросает исключение.
                    height_attr = "char_height" if kind == "MTEXT" else "height"
                    height = float(e.dxf.get(height_attr, 0.0) or 0.0)
                    geo.texts.append(Text(value, (at[0] * scale, at[1] * scale), height * scale, layer))
            elif kind == "INSERT":
                pts = [(x * scale, y * scale) for x, y in _entity_points(e, flatten_mm)]
                bbox: BBox | None = bbox_of(pts)
                at = _wcs(e, e.dxf.insert)
                attribs = tuple(sorted(
                    (str(a.dxf.tag), " ".join(str(a.dxf.text or "").split())) for a in e.attribs))
                geo.symbols.append(Symbol(
                    name=str(e.dxf.name), at=(at[0] * scale, at[1] * scale),
                    bbox=bbox or (at[0] * scale, at[1] * scale, at[0] * scale, at[1] * scale),
                    layer=layer, attribs=attribs))
            else:
                geo.ignored_types[kind] = geo.ignored_types.get(kind, 0) + 1
        except Exception:  # noqa: BLE001 — одна битая сущность не валит весь лист
            failed += 1

    if failed:
        geo.warnings.append(f"entities_skipped_{failed}")
    if geo.ignored_types:
        geo.warnings.append("unsupported_entities_ignored")

    extent: BBox | None = None
    for s in geo.segments:
        extent = bbox_union(extent, bbox_of([s.a, s.b]))
    for c in geo.circles:
        r = c.radius
        extent = bbox_union(extent, (c.center[0] - r, c.center[1] - r, c.center[0] + r, c.center[1] + r))
    for t in geo.texts:
        extent = bbox_union(extent, bbox_of([t.at]))
    for sym in geo.symbols:
        extent = bbox_union(extent, sym.bbox)
    geo.extent = extent
    return geo
