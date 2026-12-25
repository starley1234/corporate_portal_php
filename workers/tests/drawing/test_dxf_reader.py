"""Ридер DXF: эталоны из внешних наборов (MIT и CC0), единицы, устойчивость к мусору."""

import json
import math
from pathlib import Path

import pytest

from prx_workers.drawing.dxf_reader import DrawingError, read_dxf
from prx_workers.drawing.model import segment_length

FIX = Path(__file__).parent / "fixtures"
MIT = FIX / "mit-cad-geometry-suite"
CC0 = FIX / "cc0-dxf-test-file"
EXPECTED = json.loads((MIT / "expected.json").read_text(encoding="utf-8"))


def _length_by_layer(geo) -> dict[str, float]:
    out: dict[str, float] = {}
    for s in geo.segments:
        out[s.layer] = out.get(s.layer, 0.0) + segment_length(s)
    for c in geo.circles:
        out[c.layer] = out.get(c.layer, 0.0) + 2 * math.pi * c.radius
    return out


def _dxf_cases():
    for name, exp in EXPECTED.items():
        if name.endswith(".dxf") and exp.get("length_by_layer") is not None:
            path = MIT / name if (MIT / name).exists() else MIT / "dxf" / name
            yield pytest.param(path, exp, id=name)


@pytest.mark.parametrize("path,exp", list(_dxf_cases()))
def test_lengths_match_external_expectations(path, exp):
    """Эталон — expected.json внешнего набора. Допуск — absolute_tolerance манифеста (5e-6)."""
    geo = read_dxf(str(path))
    scale = 25.4 if geo.units == "in" else 1.0  # эталон в единицах файла
    got = {k: v / scale for k, v in _length_by_layer(geo).items()}
    for layer, want in exp["length_by_layer"].items():
        assert layer in got, f"layer {layer} missing"
        assert got[layer] == pytest.approx(want, rel=0, abs=5e-6), layer


def test_inch_units_are_converted_to_mm():
    geo = read_dxf(str(MIT / "inch_rectangle.dxf"))
    assert geo.units == "in"
    assert _length_by_layer(geo)["CUT"] == pytest.approx(120 * 25.4, rel=1e-6)


def test_unitless_file_is_assumed_mm_with_warning():
    geo = read_dxf(str(MIT / "unitless_rectangle.dxf"))
    assert geo.units_assumed is True
    assert "units_assumed_mm" in geo.warnings


def test_bulged_polyline_is_not_dropped():
    """Регрессия: полилиния с выпуклостями раньше молча терялась (entities_skipped)."""
    geo = read_dxf(str(MIT / "bulged_polyline.dxf"))
    assert not any(w.startswith("entities_skipped") for w in geo.warnings)
    assert _length_by_layer(geo)["CUT"] == pytest.approx(51.41592653589793, rel=1e-3)


def test_same_drawing_in_two_dxf_versions_has_same_geometry():
    """Описание набора CC0: base-2000 и base-2018 — одна геометрия и координаты."""
    a = read_dxf(str(CC0 / "base-2000.dxf"))
    b = read_dxf(str(CC0 / "base-2018.dxf"))
    assert a.dxf_version != b.dxf_version
    assert len(a.segments) == len(b.segments)
    assert len(a.circles) == len(b.circles)
    assert len(a.texts) == len(b.texts)
    assert sum(segment_length(s) for s in a.segments) == pytest.approx(
        sum(segment_length(s) for s in b.segments), rel=1e-9)
    assert a.extent == pytest.approx(b.extent, abs=1e-6)


def test_blocks_become_symbols_not_wires():
    """Геометрия внутри блока — символ, а не провод. Важно для электрической связности."""
    geo = read_dxf(str(CC0 / "autocad-blocchi.dxf"))
    assert geo.symbols, "INSERT-вставки должны стать symbols"
    for sym in geo.symbols:
        x0, y0, x1, y1 = sym.bbox
        assert x1 >= x0 and y1 >= y0


def test_invalid_file_raises_stable_code(tmp_path):
    bad = tmp_path / "bad.dxf"
    bad.write_bytes(b"\x00\x01 this is not a dxf file at all \xff")
    with pytest.raises(DrawingError) as info:
        read_dxf(str(bad))
    assert info.value.code == "invalid_dxf"


def test_missing_file_is_invalid_dxf(tmp_path):
    with pytest.raises(DrawingError) as info:
        read_dxf(str(tmp_path / "nope.dxf"))
    assert info.value.code == "invalid_dxf"


def test_empty_modelspace_has_no_extent():
    geo = read_dxf(str(MIT / "empty_modelspace.dxf"))
    assert geo.extent is None
    assert geo.segments == [] and geo.circles == []


def test_text_entities_are_read_without_skips(tmp_path):
    """Регрессия: TEXT с атрибутом char_height падал (DXFAttributeError) и терял весь текст."""
    from . import _synth

    doc = _synth.new_doc()
    doc.modelspace().add_text("R1", dxfattribs={"height": 2.5, "insert": (10, 20)})
    doc.modelspace().add_mtext("C1", dxfattribs={"char_height": 3.0, "insert": (30, 20)})
    path = _synth.save(doc, tmp_path, "text.dxf")
    geo = read_dxf(path)
    assert not any(w.startswith("entities_skipped") for w in geo.warnings)
    values = {t.value: t for t in geo.texts}
    assert set(values) == {"R1", "C1"}
    assert values["R1"].height == pytest.approx(2.5)
    assert values["C1"].height == pytest.approx(3.0)


CC0 = Path(__file__).parent / "fixtures" / "cc0-dxf-test-file"


def test_leader_and_multileader_are_read_as_lines_and_their_text():
    """Современные выноски AutoCAD: LEADER (вершины) и MULTILEADER (виртуальные полилинии + текст).

    Ожидаемые пары точек берём напрямую из ezdxf, а не из вывода ридера: каждая пара
    должна найтись среди отрезков ридера (без учёта направления).
    """
    import ezdxf

    path = str(CC0 / "dwg-non-gestiti-2010.dxf")
    doc = ezdxf.readfile(path)
    pairs = []
    for e in doc.modelspace():
        if e.dxf.dxftype == "LEADER":
            pts = [(float(v[0]), float(v[1])) for v in e.vertices]
            pairs += list(zip(pts, pts[1:]))
        elif e.dxf.dxftype == "MULTILEADER":
            for v in e.virtual_entities():
                if v.dxf.dxftype == "LWPOLYLINE":
                    pts = [(float(x), float(y)) for x, y, *_ in v.get_points("xy")]
                elif v.dxf.dxftype == "POLYLINE":
                    pts = [(float(w.dxf.location[0]), float(w.dxf.location[1])) for w in v.vertices]
                else:
                    continue
                pairs += list(zip(pts, pts[1:]))
    assert len(pairs) >= 3  # 2 у LEADER и хотя бы 1 у MULTILEADER

    geo = read_dxf(path)
    found = {frozenset([(round(s.a[0], 6), round(s.a[1], 6)), (round(s.b[0], 6), round(s.b[1], 6))])
             for s in geo.segments}
    missing = [p for p in pairs
               if frozenset([(round(p[0][0], 6), round(p[0][1], 6)), (round(p[1][0], 6), round(p[1][1], 6))])
               not in found]
    assert not missing, f"выноски не попали в геометрию: {missing[:3]}"

    texts = {t.value for t in geo.texts}
    assert "Multileader text ML1" in texts
    assert "Leader text line one Leader text line two" in texts
    assert "entities_skipped" not in " ".join(geo.warnings)  # ни одна сущность не упала
