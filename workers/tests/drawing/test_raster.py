"""Растровый путь: тайлинг A2 при 300 DPI, склейка перекрытий, статусы, страницы.

Экстрактор — имитация VLM по известной разметке листа: объект виден в тайле,
если попадает в него (обрезан по границе тайла). Так проверяется именно логика
тайлинга и склейки, а не модель. Тесты с Pillow пропускаются, если его нет.
"""

import asyncio

import pytest

pytest.importorskip("PIL")
from PIL import Image  # noqa: E402

from prx_workers.drawing import profile as P  # noqa: E402
from prx_workers.drawing import raster as R  # noqa: E402
from prx_workers.drawing.dxf_reader import DrawingError  # noqa: E402

A2_W, A2_H = 7016, 4961   # А2 при 300 DPI (594×420 мм)
DPI = 300


def _png(w: int, h: int) -> bytes:
    import io

    buf = io.BytesIO()
    Image.new("L", (w, h), 255).save(buf, format="PNG")
    return buf.getvalue()


def _profile(**vlm):
    p = P.default()
    for k, v in vlm.items():
        setattr(p.vlm, k, v)
    return p


class SheetExtractor:
    """Имитация VLM. `objects` — список (type, label, (x0,y0,x1,y1)) в пикселях листа.

    `missed` — множество индексов тайлов (порядок row-major), в которых модель
    ничего не видит: объект на границе тогда подтверждается только одним тайлом.
    """

    def __init__(self, objects, tiles, missed=(), confidence=0.95, fail_tiles=()):
        self.objects = objects
        self.tiles = tiles
        self.missed = set(missed)
        self.confidence = confidence
        self.fail_tiles = set(fail_tiles)
        self.calls = 0

    async def __call__(self, png, kind, profile):
        idx = self.calls
        self.calls += 1
        if idx in self.fail_tiles:
            raise DrawingError("vision_unavailable")
        if idx in self.missed:
            return []
        t = self.tiles[idx % len(self.tiles)]  # несколько страниц: тайлы повторяются
        dets = []
        for typ, label, (x0, y0, x1, y1) in self.objects:
            cx0, cy0 = max(x0, t.x), max(y0, t.y)
            cx1, cy1 = min(x1, t.x + t.w), min(y1, t.y + t.h)
            if cx1 - cx0 < 1 or cy1 - cy0 < 1:
                continue
            dets.append(R.Detection(typ, label, None, {}, (cx0 - t.x, cy0 - t.y, cx1 - t.x, cy1 - t.y),
                                    self.confidence))
        return dets


def _tiles(p=None):
    v = (p or P.default()).vlm
    return R.tile_grid(A2_W, A2_H, v.tile_size, v.tile_overlap)


def _pdf(tmp_path):
    pdf = tmp_path / "sheet.pdf"
    pdf.write_bytes(b"%PDF-1.4 test stub, render is monkeypatched")
    return str(pdf)


def _run(monkeypatch, tmp_path, objects, *, missed=(), fail_tiles=(), confidence=0.95, pages=(1,), p=None,
         notes=()):
    p = p or P.default()
    monkeypatch.setattr(R, "render_page_png", lambda pdf, page, dpi, timeout=180: _png(A2_W, A2_H))
    ext = SheetExtractor(objects, _tiles(p), missed=missed, fail_tiles=fail_tiles, confidence=confidence)
    doc = asyncio.run(R.analyze_pdf_raster(_pdf(tmp_path), "assembly", p, ext, pages=pages, notes=notes))
    return doc


# --- тайлинг -----------------------------------------------------------------

def test_a2_300dpi_gives_20_tiles_with_12_percent_overlap():
    tiles = R.tile_grid(A2_W, A2_H, 1792, 0.12)
    assert len(tiles) == 20
    assert max(t.col for t in tiles) == 4 and max(t.row for t in tiles) == 3
    # Сплошное покрытие и выход за лист запрещён.
    assert all(t.x + t.w <= A2_W and t.y + t.h <= A2_H for t in tiles)
    assert {(t.x + t.w == A2_W) for t in tiles if t.col == 4} == {True}


def test_interior_overlap_is_about_12_percent_and_edge_overlap_is_exact():
    tiles = R.tile_grid(A2_W, A2_H, 1792, 0.12)
    row0 = [t for t in tiles if t.row == 0]
    # Обычная зона перекрытия ≈ 12% от 1792 px.
    assert row0[1].ov_left == row0[0].ov_right == pytest.approx(1792 * 0.12, abs=2)
    # Последний тайл прижат к краю: его перекрытие с предыдущим больше 12%, и зона
    # посчитана по реальным позициям, а не по формуле.
    last = row0[-1]
    assert last.ov_left == row0[-2].x + row0[-2].w - last.x
    assert last.ov_left > 1792 * 0.12
    assert row0[0].ov_left == 0 and last.ov_right == 0


def test_overlap_zones_cover_each_seam_from_both_sides():
    tiles = R.tile_grid(A2_W, A2_H, 1792, 0.12)
    by_pos = {(t.col, t.row): t for t in tiles}
    for (c, r), t in by_pos.items():
        if (c + 1, r) in by_pos:
            right = by_pos[(c + 1, r)]
            assert t.ov_right == t.x + t.w - right.x
            assert right.ov_left == t.ov_right


def test_bad_parameters_are_rejected():
    with pytest.raises(ValueError):
        R.tile_grid(0, 10, 100, 0.1)
    with pytest.raises(ValueError):
        R.tile_grid(100, 100, 100, 1.0)


# --- склейка ----------------------------------------------------------------

def test_object_inside_overlap_is_seen_twice_and_counted_once(monkeypatch, tmp_path):
    # Компонент в зоне перекрытия колонок 0 и 1 (x ≈ 1576…1792), виден в обоих тайлах целиком.
    obj = ("component", "R1", (1600, 500, 1700, 560))
    doc = _run(monkeypatch, tmp_path, [obj])
    comps = [e for e in doc["entities"] if e["type"] == "component"]
    assert len(comps) == 1
    assert comps[0]["source"] == "merged"
    assert "cross_tile_confirmed" in comps[0]["checks"]
    assert comps[0]["status"] == "auto"


def test_object_cut_by_tile_border_is_merged_and_restored(monkeypatch, tmp_path):
    # Бокс 1760…1840 режется границей первого тайла (1792). Склейка по IoS → один объект,
    # бокс расширен до целого.
    obj = ("component", "C2", (1760, 900, 1840, 960))
    doc = _run(monkeypatch, tmp_path, [obj])
    comps = [e for e in doc["entities"] if e["type"] == "component"]
    assert len(comps) == 1
    x0, _y0, x1, _y1 = comps[0]["bbox_mm"]
    assert x1 - x0 == pytest.approx(80 / DPI * 25.4, rel=0.02)


def test_object_seen_in_one_tile_at_border_is_review(monkeypatch, tmp_path):
    # Соседний тайл промолчал: объект у границы не подтверждён → review, а не auto.
    obj = ("component", "R7", (1700, 500, 1720, 540))
    tiles = _tiles()
    neighbour = next(i for i, t in enumerate(tiles) if t.col == 1 and t.row == 0)
    doc = _run(monkeypatch, tmp_path, [obj], missed=[neighbour])
    comps = [e for e in doc["entities"] if e["type"] == "component"]
    assert len(comps) == 1
    assert comps[0]["status"] == "review"
    assert "tile_border_unconfirmed" in doc["warnings"]


def test_interior_object_seen_once_is_auto(monkeypatch, tmp_path):
    # Далеко от швов: один тайл, но граница не задевается → auto.
    obj = ("component", "R9", (400, 400, 480, 440))
    doc = _run(monkeypatch, tmp_path, [obj])
    comps = [e for e in doc["entities"] if e["type"] == "component"]
    assert comps and comps[0]["status"] == "auto"
    assert "tile_border_unconfirmed" not in doc["warnings"]


def test_low_confidence_is_dropped_and_counted(monkeypatch, tmp_path):
    obj = ("component", "R3", (400, 400, 480, 440))
    doc = _run(monkeypatch, tmp_path, [obj], confidence=0.2)
    assert doc["entities"] == []
    assert doc["stats"]["dropped"] == 1


def test_middle_confidence_is_review(monkeypatch, tmp_path):
    obj = ("component", "R4", (400, 400, 480, 440))
    doc = _run(monkeypatch, tmp_path, [obj], confidence=0.7)
    assert doc["entities"][0]["status"] == "review"


def test_callout_and_spec_row_link_and_ambiguity(monkeypatch, tmp_path):
    objs = [
        ("callout", "1", (400, 400, 440, 440)),
        ("spec_row", "1", (400, 1000, 900, 1040)),
        ("callout", "2", (1000, 400, 1040, 440)),
        ("spec_row", "2", (400, 1100, 900, 1140)),
        ("spec_row", "2", (400, 1200, 900, 1240)),   # дубль номера 2
    ]
    doc = _run(monkeypatch, tmp_path, objs)
    matches = [r for r in doc["relations"] if r["kind"] == "spec_match"]
    by_status = {r["status"] for r in matches}
    assert "spec_match_ambiguous" in doc["warnings"]
    assert by_status <= {"auto", "review"}
    # выноска 2 → две строки с номером 2: обе связи review
    two = [r for r in matches if any(e["id"] == r["from"] and e["label"] == "2" for e in doc["entities"])]
    assert len(two) == 2 and all(r["status"] == "review" for r in two)
    one = [r for r in matches if any(e["id"] == r["from"] and e["label"] == "1" for e in doc["entities"])]
    assert len(one) == 1 and one[0]["status"] == "auto"


# --- страницы, ошибки, предупреждения -------------------------------------------

def test_each_page_is_its_own_sheet(monkeypatch, tmp_path):
    objs = [("component", "R1", (400, 400, 480, 440))]
    doc = _run(monkeypatch, tmp_path, objs, pages=(1, 2))
    assert [s["sheet_no"] for s in doc["sheets"]] == [1, 2]
    # Один и тот же объект на двух страницах — два объекта, по одному на лист.
    assert sorted(e["sheet_no"] for e in doc["entities"]) == [1, 2]


def test_failed_tile_is_warned_and_others_survive(monkeypatch, tmp_path):
    obj = ("component", "R1", (400, 400, 480, 440))
    doc = _run(monkeypatch, tmp_path, [obj], fail_tiles=[5])
    assert "sheet_1_tile_6_failed" in doc["warnings"]
    assert "vision_tiles_failed" in doc["warnings"]
    assert doc["stats"]["tiles_processed"] == 20
    assert any(e["type"] == "component" for e in doc["entities"])


def test_all_tiles_failed_is_vision_unavailable(monkeypatch, tmp_path):
    monkeypatch.setattr(R, "render_page_png", lambda pdf, page, dpi, timeout=180: _png(A2_W, A2_H))
    ext = SheetExtractor([], _tiles(), fail_tiles=range(20))
    with pytest.raises(DrawingError) as info:
        asyncio.run(R.analyze_pdf_raster(_pdf(tmp_path), "assembly", P.default(), ext))
    assert info.value.code == "vision_unavailable"


def test_config_error_is_not_swallowed(monkeypatch, tmp_path):
    monkeypatch.setattr(R, "render_page_png", lambda pdf, page, dpi, timeout=180: _png(A2_W, A2_H))

    async def broken(png, kind, profile):
        raise DrawingError("vision_config")

    with pytest.raises(DrawingError) as info:
        asyncio.run(R.analyze_pdf_raster(_pdf(tmp_path), "assembly", P.default(), broken))
    assert info.value.code == "vision_config"


def test_notes_are_passed_into_result(monkeypatch, tmp_path):
    doc = _run(monkeypatch, tmp_path, [], notes=["vlm_model_override_ignored"])
    assert "vlm_model_override_ignored" in doc["warnings"]


def test_result_validates_against_schema(monkeypatch, tmp_path):
    doc = _run(monkeypatch, tmp_path, [("component", "R1", (400, 400, 480, 440))])
    from prx_workers.drawing import result

    result.validate(doc)  # не бросает исключение
    assert doc["source"]["format"] == "pdf_raster"
    assert doc["source"]["dpi"] == DPI


def test_merge_with_no_detections_is_empty():
    assert R.merge([], DPI) == []


def test_iou_and_ios_basics():
    assert R.iou((0, 0, 10, 10), (0, 0, 10, 10)) == pytest.approx(1.0)
    assert R.iou((0, 0, 10, 10), (20, 20, 30, 30)) == 0.0
    assert R.ios((0, 0, 10, 10), (5, 0, 10, 10)) == pytest.approx(1.0)
