"""Сборочный чертёж: выноски, лидеры, спецификация, неоднозначные совпадения.

Ожидаемые связи выведены из геометрии синтетической сборки (см. _synth.assembly).
"""

from prx_workers.drawing import profile as P
from prx_workers.drawing.dxf_reader import read_dxf
from prx_workers.drawing.assembly import analyze
from prx_workers.drawing.pipeline import analyze_dxf

from . import _synth


def _doc(path):
    return analyze_dxf(path, "assembly", P.default())


def _by_type(doc, typ):
    return [e for e in doc["entities"] if e["type"] == typ]


def test_callouts_found_and_bubble_numbers_are_not_spec_rows(tmp_path):
    path, exp = _synth.assembly(tmp_path)
    doc = _doc(path)
    assert {e["label"] for e in _by_type(doc, "callout")} == exp["callouts"]
    rows = _by_type(doc, "spec_row")
    # Номера выносок 1 и 2 лежат на одной линии: раньше они склеивались в строку "1 | 2".
    assert not any(e["attributes"].get("cells") == "1 | 2" for e in rows)
    assert {e["attributes"]["cells"] for e in rows} == {
        "1 | Вал | 1 | Сталь", "2 | Крепёж | 4", "5 | Шайба | 8"}


def test_leader_to_block_and_to_contour(tmp_path):
    path, _ = _synth.assembly(tmp_path)
    doc = _doc(path)
    leaders = [r for r in doc["relations"] if r["kind"] == "leader"]
    assert len(leaders) == 2
    parts = {e["id"]: e for e in _by_type(doc, "part")}
    targets = {parts[r["to"]]["attributes"].get("symbol") for r in leaders}
    assert targets == {None, "BRACKET"}


def test_spec_match_points_to_the_right_row(tmp_path):
    path, _ = _synth.assembly(tmp_path)
    doc = _doc(path)
    callout_of = {e["id"]: e["label"] for e in _by_type(doc, "callout")}
    row_of = {e["id"]: e for e in _by_type(doc, "spec_row")}
    matches = [r for r in doc["relations"] if r["kind"] == "spec_match"]
    got = {(callout_of[r["from"]], row_of[r["to"]]["attributes"]["cells"].split(" | ")[1]) for r in matches}
    assert got == {("1", "Вал"), ("2", "Крепёж")}
    assert all(r["status"] == "auto" for r in matches)


def test_unmatched_callout_and_spec_row_are_warned(tmp_path):
    path, _ = _synth.assembly(tmp_path)
    doc = _doc(path)
    assert "unmatched_callout" in doc["warnings"]     # выноска 3 без строки
    assert "unmatched_spec_row" in doc["warnings"]    # строка 5 без выноски
    assert "leader_target_unknown" in doc["warnings"]  # выноска 1 ведёт на контур без блока


def test_duplicate_position_number_is_review_not_auto(tmp_path):
    path, _ = _synth.assembly(tmp_path, duplicate_row=True)
    doc = _doc(path)
    assert "spec_match_ambiguous" in doc["warnings"]
    matches = [r for r in doc["relations"] if r["kind"] == "spec_match"]
    ambiguous = [r for r in matches if r["status"] == "review"]
    assert len(ambiguous) == 2  # выноска 1 → две строки с номером 1
    assert all(r["status"] == "review" for r in ambiguous)


def test_analyze_is_deterministic(tmp_path):
    path, _ = _synth.assembly(tmp_path)
    a = _doc(path)
    b = _doc(path)
    strip = lambda d: [ (e["id"], e["type"], e["label"]) for e in d["entities"]]  # noqa: E731
    assert strip(a) == strip(b)
    assert a["relations"] == b["relations"]
