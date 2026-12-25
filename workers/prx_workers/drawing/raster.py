"""Растровый вход (PDF-лист → VLM по тайлам). Логика без модели тестируется напрямую.

Конвейер (на каждую страницу):
  pdftoppm -gray -r DPI (один рендер) → тайлы tile_size с перекрытием
  → экстрактор (VLM) по каждому тайлу → координаты тайла в мм листа
  → объединение дублей из перекрытий → проверки → статус → результат.

Экстрактор — вызываемый объект `async (png_bytes, kind, profile) -> list[Detection]`.
В продуктиве это `vlm.extract_tile`, в тестах — заглушка. Так правила тайлинга,
склейки и статусов проверяются без GPU и без LLM.

Зависимости: poppler-utils (pdftoppm) и Pillow (нарезка, размер страницы).
"""

from __future__ import annotations

import io
import subprocess
import tempfile
from dataclasses import dataclass, field
from pathlib import Path
from typing import Awaitable, Callable

from . import result
from .checks import decide, passed_checks
from .dxf_reader import DrawingError
from .model import Grid
from .pipeline import file_sha256
from .profile import Profile

MM_PER_INCH = 25.4
ALLOWED_TYPES = {"component", "pin", "junction", "terminal", "wire", "label", "callout",
                 "spec_row", "part", "title_block", "other"}
MATCH_IOU = 0.5          # совпадение дублей: IoU в мм листа
MATCH_IOS = 0.8          # для объектов у границы: доля меньшего бокса внутри большего
MERGE_CELL_MM = 10.0     # шаг сетки поиска кандидатов для склейки


@dataclass
class Detection:
    type: str
    label: str | None
    text: str | None
    attributes: dict
    bbox_px: tuple[float, float, float, float]  # в пикселях тайла
    confidence: float


@dataclass
class Tile:
    x: int
    y: int
    w: int
    h: int
    col: int
    row: int
    # Ширина зоны перекрытия с соседями, px. 0 — соседа нет (край листа).
    ov_left: int = 0
    ov_top: int = 0
    ov_right: int = 0
    ov_bottom: int = 0


def _starts(total: int, size: int, step: int) -> list[int]:
    if total <= size:
        return [0]
    pos = list(range(0, total - size, step))
    pos.append(total - size)  # последний тайл прижат к краю, за лист не выходит
    return sorted(set(pos))


def tile_grid(width: int, height: int, size: int, overlap: float) -> list[Tile]:
    """Сетка тайлов с точными зонами перекрытия с соседями.

    Для А2 при 300 DPI (7016×4961), size=1792, overlap=0.12: 5 колонок × 4 ряда = 20 тайлов.
    Зоны считаются по реальным позициям, а не по формуле: прижатый к краю
    последний тайл перекрывает предыдущий сильнее, чем `overlap`.
    """
    if width <= 0 or height <= 0:
        raise ValueError("empty sheet")
    if size <= 0 or not 0.0 <= overlap < 1.0:
        raise ValueError("bad tile parameters")
    step = max(1, int(size * (1.0 - overlap)))
    xs = _starts(width, size, step)
    ys = _starts(height, size, step)

    def span(pos: int, total: int) -> int:
        return min(size, total - pos)

    tiles: list[Tile] = []
    for row, y in enumerate(ys):
        for col, x in enumerate(xs):
            w, h = span(x, width), span(y, height)
            ov_left = (xs[col - 1] + span(xs[col - 1], width) - x) if col > 0 else 0
            ov_right = (x + w - xs[col + 1]) if col + 1 < len(xs) else 0
            ov_top = (ys[row - 1] + span(ys[row - 1], height) - y) if row > 0 else 0
            ov_bottom = (y + h - ys[row + 1]) if row + 1 < len(ys) else 0
            tiles.append(Tile(x, y, w, h, col, row,
                              ov_left=max(0, ov_left), ov_top=max(0, ov_top),
                              ov_right=max(0, ov_right), ov_bottom=max(0, ov_bottom)))
    return tiles


def px_to_mm(value: float, dpi: int) -> float:
    return value / dpi * MM_PER_INCH


def tile_box_to_sheet_mm(tile: Tile, bbox_px, dpi: int) -> tuple[float, float, float, float]:
    x0, y0, x1, y1 = bbox_px
    return (
        px_to_mm(tile.x + x0, dpi), px_to_mm(tile.y + y0, dpi),
        px_to_mm(tile.x + x1, dpi), px_to_mm(tile.y + y1, dpi),
    )


def _inter(a, b) -> float:
    ix = max(0.0, min(a[2], b[2]) - max(a[0], b[0]))
    iy = max(0.0, min(a[3], b[3]) - max(a[1], b[1]))
    return ix * iy


def _area(a) -> float:
    return max(0.0, a[2] - a[0]) * max(0.0, a[3] - a[1])


def iou(a, b) -> float:
    inter = _inter(a, b)
    if inter <= 0.0:
        return 0.0
    return inter / (_area(a) + _area(b) - inter)


def ios(a, b) -> float:
    """Inter over smaller: доля меньшего бокса, лежащая внутри другого."""
    inter = _inter(a, b)
    small = min(_area(a), _area(b))
    return inter / small if small > 0 else 0.0


def touches_interior_border(tile: Tile, bbox_px) -> bool:
    """Объект попадает в зону перекрытия с соседним тайлом (его видно и там)."""
    x0, y0, x1, y1 = bbox_px
    return bool(
        (tile.ov_left > 0 and x0 < tile.ov_left)
        or (tile.ov_top > 0 and y0 < tile.ov_top)
        or (tile.ov_right > 0 and x1 > tile.w - tile.ov_right)
        or (tile.ov_bottom > 0 and y1 > tile.h - tile.ov_bottom)
    )


@dataclass
class Merged:
    type: str
    label: str | None
    text: str | None
    attributes: dict
    bbox_mm: tuple[float, float, float, float]
    confidence: float
    tiles: set = field(default_factory=set)
    border: bool = False


def merge(per_tile: list[tuple[Tile, list[Detection]]], dpi: int) -> list[Merged]:
    """Склейка одного объекта, найденного в нескольких тайлах (перекрытие).

    Совпадение — тот же тип и (IoU ≥ 0.5) или (объект у границы и IoS ≥ 0.8:
    обрезанный в одном тайле бокс внутри целого в другом). Атрибуты и текст берём
    из версии с большей уверенностью; подтверждения копятся по тайлам.
    """
    merged: list[Merged] = []
    grids: dict[str, Grid] = {}
    for tile, dets in per_tile:
        for d in dets:
            if d.type not in ALLOWED_TYPES:
                d = Detection("other", d.label, d.text, d.attributes, d.bbox_px, d.confidence)
            box = tile_box_to_sheet_mm(tile, d.bbox_px, dpi)
            border = touches_interior_border(tile, d.bbox_px)
            grid = grids.setdefault(d.type, Grid(MERGE_CELL_MM))
            target = None
            by_ios = False
            for idx in sorted(grid.query(box)):
                m = merged[idx]
                if m.type != d.type:
                    continue
                if iou(m.bbox_mm, box) >= MATCH_IOU:
                    target = m
                    break
                if (border or m.border) and ios(m.bbox_mm, box) >= MATCH_IOS:
                    target, by_ios = m, True
                    break
            if target is not None and by_ios:
                # Обрезанный в одном тайле бокс расширяем до целого объекта.
                target.bbox_mm = _union_box(target.bbox_mm, box)
            if target is None:
                idx = len(merged)
                merged.append(Merged(d.type, d.label, d.text, dict(d.attributes), box, d.confidence,
                                     {(tile.col, tile.row)}, border))
                grid.insert(idx, box)
            else:
                target.tiles.add((tile.col, tile.row))
                target.border = target.border and border
                if d.confidence > target.confidence:
                    target.label, target.text = d.label or target.label, d.text or target.text
                    target.attributes = {**target.attributes, **d.attributes}
                    target.confidence = d.confidence
    return merged


def _union_box(a, b):
    return (min(a[0], b[0]), min(a[1], b[1]), max(a[2], b[2]), max(a[3], b[3]))


def render_page_png(pdf_path: str | Path, page: int, dpi: int, timeout: int = 180) -> bytes:
    """Одна страница PDF → серый PNG.

    Основной путь — pdftoppm из poppler-utils (как в prx400/ocr). Если бинарника нет
    (песочница, минимальный образ), берём PDFium через pypdfium2: тот же результат,
    без системного пакета. Если нет ни того, ни другого — `pdftoppm_unavailable`.
    """
    try:
        return _render_pdftoppm(pdf_path, page, dpi, timeout)
    except _NoPdftoppm:
        return _render_pdfium(pdf_path, page, dpi)


class _NoPdftoppm(Exception):
    pass


def _render_pdftoppm(pdf_path, page: int, dpi: int, timeout: int) -> bytes:
    with tempfile.TemporaryDirectory(prefix="prx410_") as tmp:
        prefix = Path(tmp) / "page"
        cmd = ["pdftoppm", "-gray", "-r", str(dpi), "-f", str(page), "-l", str(page),
               "-singlefile", "-png", str(pdf_path), str(prefix)]
        try:
            proc = subprocess.run(cmd, capture_output=True, timeout=timeout, check=False)
        except FileNotFoundError as exc:
            raise _NoPdftoppm() from exc
        except subprocess.TimeoutExpired as exc:
            raise DrawingError("render_timeout") from exc
        image = prefix.with_suffix(".png")
        if proc.returncode != 0 or not image.is_file():
            raise DrawingError("invalid_pdf")
        return image.read_bytes()


def _render_pdfium(pdf_path, page: int, dpi: int) -> bytes:
    try:
        import pypdfium2 as pdfium
    except ImportError as exc:  # нет ни pdftoppm, ни pypdfium2
        raise DrawingError("pdftoppm_unavailable") from exc
    try:
        doc = pdfium.PdfDocument(str(pdf_path))
    except Exception as exc:  # noqa: BLE001 — любой сбой разбора PDF — некорректный файл
        raise DrawingError("invalid_pdf") from exc
    try:
        if not 1 <= page <= len(doc):
            raise DrawingError("invalid_pdf")
        bitmap = doc[page - 1].render(scale=dpi / 72)
        buf = io.BytesIO()
        bitmap.to_pil().convert("L").save(buf, format="PNG")
        return buf.getvalue()
    except DrawingError:
        raise
    except Exception as exc:  # noqa: BLE001
        raise DrawingError("invalid_pdf") from exc
    finally:
        doc.close()


def page_size_px(png: bytes) -> tuple[int, int]:
    from PIL import Image

    with Image.open(io.BytesIO(png)) as im:
        return im.size


def crop_tiles(png: bytes, tiles: list[Tile]) -> list[bytes]:
    from PIL import Image

    out = []
    with Image.open(io.BytesIO(png)) as im:
        gray = im.convert("L")
        for t in tiles:
            buf = io.BytesIO()
            gray.crop((t.x, t.y, t.x + t.w, t.y + t.h)).save(buf, format="PNG", optimize=True)
            out.append(buf.getvalue())
    return out


Extractor = Callable[[bytes, str, Profile], Awaitable[list[Detection]]]


async def analyze_pdf_raster(pdf_path: str | Path, kind: str, profile: Profile, extractor: Extractor,
                             pages: tuple[int, ...] = (1,), sheet_no: int = 1,
                             notes: list[str] | tuple[str, ...] = ()) -> dict:
    """PDF (растр или скан) → drawing-result.v1 через экстрактор (VLM).

    Страницы обрабатываются по отдельности: своя склейка, свой лист, свой sheet_no
    (первая страница получает `sheet_no`, следующие — по порядку). `notes` — коды
    предупреждений, найденные снаружи (например, переопределение модели).
    """
    if kind not in ("assembly", "electrical"):
        raise DrawingError("kind_invalid")
    v = profile.vlm
    warnings: list[str] = list(notes)
    sheets: list[dict] = []
    entities: list[dict] = []
    relations: list[dict] = []
    tiles_total = 0
    failed = 0
    dropped = 0
    for offset, page in enumerate(pages):
        number = sheet_no + offset
        png = render_page_png(pdf_path, page, v.dpi)
        w_px, h_px = page_size_px(png)
        tiles = tile_grid(w_px, h_px, v.tile_size, v.tile_overlap)
        crops = crop_tiles(png, tiles)
        per_tile: list[tuple[Tile, list[Detection]]] = []
        for idx, (tile, crop) in enumerate(zip(tiles, crops), start=1):
            tiles_total += 1
            try:
                dets = await extractor(crop, kind, profile)
            except DrawingError as exc:
                if exc.code.startswith(("vision_config", "pdftoppm")):
                    raise
                failed += 1
                warnings.append(f"sheet_{number}_tile_{idx}_failed")
                continue
            per_tile.append((tile, dets))

        sheet = result.sheet(number, px_to_mm(w_px, v.dpi), px_to_mm(h_px, v.dpi))
        sheets.append(sheet)
        if sheet["format_name"] == "unknown":
            warnings.append("sheet_format_unknown")
        dropped += _emit(merge(per_tile, v.dpi), profile, number, entities, relations, warnings)

    if tiles_total and failed == tiles_total:
        raise DrawingError("vision_unavailable")
    if failed:
        warnings.append("vision_tiles_failed")
    if kind == "electrical":
        warnings.append("raster_topology_not_built")

    source = {"format": "pdf_raster", "dpi": v.dpi, "dxf_version": None,
              "file_sha256": file_sha256(pdf_path)}
    return result.build(
        kind=kind, source=source, sheets=sheets, entities=entities, relations=relations,
        warnings=warnings, tiles_processed=tiles_total, dropped=dropped)


def _emit(merged: list[Merged], profile: Profile, sheet_no: int, entities: list[dict],
          relations: list[dict], warnings: list[str]) -> int:
    """Проверки и статусы склеенных объектов листа. Возвращает число отброшенных."""
    rx = profile.compiled()
    dropped = 0
    callouts: list[tuple[str, str, str]] = []  # (id, label, status)
    spec_rows: dict[str, list[tuple[str, str]]] = {}  # label → [(id, status)]
    for m in merged:
        format_ok = _format_ok(m, rx)
        cross_ok = len(m.tiles) >= 2 or not m.border
        status, is_dropped = decide("vlm", m.confidence, format_ok=format_ok, cross_ok=cross_ok, profile=profile)
        if is_dropped:
            dropped += 1
            continue
        if not cross_ok:
            warnings.append("tile_border_unconfirmed")
        eid = f"e{len(entities) + 1}"
        checks = passed_checks(format_ok=format_ok, cross_confirmed=len(m.tiles) >= 2)
        entities.append(result.make_entity(
            eid, m.type, m.label, m.text, m.attributes, m.bbox_mm,
            source="merged" if len(m.tiles) >= 2 else "vlm",
            confidence=m.confidence, checks=checks, status=status, sheet_no=sheet_no))
        if m.type == "callout" and m.label:
            callouts.append((eid, m.label, status))
        if m.type == "spec_row" and m.label:
            spec_rows.setdefault(m.label, []).append((eid, status))
    ambiguous = 0
    for cid, label, cstatus in callouts:
        rows = spec_rows.get(label)
        if not rows:
            continue
        if len(rows) == 1:
            sid, sstatus = rows[0]
            both = "auto" if cstatus == sstatus == "auto" else "review"
            relations.append(result.make_relation(cid, sid, "spec_match", sheet_no, "code", both))
            continue
        # Один номер в нескольких строках: выбирает человек, код не угадывает.
        ambiguous += 1
        for sid, _sstatus in rows:
            relations.append(result.make_relation(cid, sid, "spec_match", sheet_no, "code", "review"))
    if ambiguous:
        warnings.append("spec_match_ambiguous")
    return dropped


def _format_ok(m: Merged, rx: dict) -> bool:
    if m.type == "component":
        return bool(m.label and (rx["designation"] is None or rx["designation"].match(m.label)))
    if m.type == "callout":
        return bool(m.label and (rx["callout"] is None or rx["callout"].match(m.label)))
    return True
