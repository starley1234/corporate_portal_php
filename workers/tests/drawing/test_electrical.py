"""Электрическая связность: цепи, T-узлы, пересечения, допуск совпадения.

Ожидаемые ответы выведены вручную из геометрии синтетических чертежей
(см. _synth.py), а не из вывода кода.
"""

from collections import defaultdict

import pytest

from prx_workers.drawing import profile as P
from prx_workers.drawing.dxf_reader import read_dxf
from prx_workers.drawing.electrical import analyze

from . import _synth


def _run(path, profile=None):
    return analyze(read_dxf(str(path)), profile or P.default())


def _components(an) -> dict[str, dict]:
    return {e["label"]: e for e in an.entities if e["type"] == "component" and e["label"]}


def _nets(an) -> list[tuple[str, frozenset]]:
    """Список (net_id, множество обозначений компонентов) по связям kind=net.

    Цепь = связная группа выводов, соединённых связями `net`. Выводы, которые
    не соединены ни с одним другим выводом, в список не попадают.
    """
    comp_of_pin: dict[str, str] = {}
    label_of = {e["id"]: e["label"] for e in an.entities if e["type"] == "component"}
    for r in an.relations:
        if r["kind"] == "contains":
            comp_of_pin[r["to"]] = label_of[r["from"]]

    parent: dict[str, str] = {}

    def find(x: str) -> str:
        parent.setdefault(x, x)
        while parent[x] != x:
            parent[x] = parent[parent[x]]
            x = parent[x]
        return x

    names: dict[str, str] = {}
    for r in an.relations:
        if r["kind"] == "net":
            parent[find(r["from"])] = find(r["to"])
            names[r["from"]] = r["net_id"]
            names[r["to"]] = r["net_id"]

    groups: dict[str, set[str]] = defaultdict(set)
    group_name: dict[str, str] = {}
    for pin in list(parent):
        root = find(pin)
        groups[root].add(pin)
        if pin in names:
            group_name[root] = names[pin]
    out = []
    for root, pins in groups.items():
        comps = frozenset(comp_of_pin[p] for p in pins if p in comp_of_pin)
        out.append((group_name.get(root, ""), comps))
    return out


def test_series_rc_components_and_three_nets(tmp_path):
    path, exp = _synth.series_rc(tmp_path)
    an = _run(path)
    assert set(_components(an)) == exp["components"]
    nets = _nets(an)
    assert {comps for _, comps in nets} == {frozenset({"R1", "R2"}), frozenset({"R1", "C1"}), frozenset({"C1", "R2"})}
    assert len(nets) == 3


def test_series_rc_net_labels_applied(tmp_path):
    path, _ = _synth.series_rc(tmp_path)
    an = _run(path)
    named = {net_id for net_id, _ in _nets(an) if not net_id.startswith("N")}
    assert named == {"VCC", "GND"}


def test_series_rc_every_component_has_two_pins(tmp_path):
    path, _ = _synth.series_rc(tmp_path)
    an = _run(path)
    per_comp: dict[str, int] = defaultdict(int)
    label_of = {e["id"]: e["label"] for e in an.entities if e["type"] == "component"}
    for r in an.relations:
        if r["kind"] == "contains":
            per_comp[label_of[r["from"]]] += 1
    assert dict(per_comp) == {"R1": 2, "R2": 2, "C1": 2}


def test_t_junction_connects_wires(tmp_path):
    """Конец провода на середине другого провода — соединение, а не пересечение."""
    an = _run(_synth.t_junction(tmp_path))
    nets = _nets(an)
    assert any(comps == frozenset({"R1", "R2"}) for _, comps in nets)


def test_crossing_wires_are_not_connected(tmp_path):
    """Пересечение без общей точки: два отдельных контура, узла нет."""
    an = _run(_synth.crossing(tmp_path))
    nets = _nets(an)
    assert {comps for _, comps in nets} == {frozenset({"S1", "S2"}), frozenset({"S3", "S4"})}
    assert not any(e["type"] == "junction" for e in an.entities)


def test_three_wires_at_one_point_make_junction(tmp_path):
    an = _run(_synth.three_way_junction(tmp_path))
    assert sum(1 for e in an.entities if e["type"] == "junction") == 1
    nets = _nets(an)
    assert any(comps == frozenset({"S1", "T1", "U1"}) for _, comps in nets)


def test_dangling_wire_is_reported(tmp_path):
    an = _run(_synth.dangling(tmp_path))
    assert "dangling_pin" in an.warnings
    assert an.stats["dangling_pins"] == 1
    assert _nets(an) == []


@pytest.mark.parametrize("gap,connected", [(0.3, True), (2.0, False)])
def test_snap_tolerance_decides_connection(tmp_path, gap, connected):
    """Допуск snap_mm = 0.5 мм: зазор 0.3 мм соединяет, 2.0 мм — нет."""
    an = _run(_synth.snap_gap(tmp_path, gap))
    nets = _nets(an)
    joined = any(comps == frozenset({"S1", "S2"}) for _, comps in nets)
    assert joined is connected


def test_snap_tolerance_is_configurable(tmp_path):
    """Тот же зазор 0.3 мм при snap_mm = 0.1 не соединяет: порог берётся из профиля."""
    profile = P.from_dict({"snap_mm": 0.1})
    an = _run(_synth.snap_gap(tmp_path, 0.3), profile)
    assert not any(comps == frozenset({"S1", "S2"}) for _, comps in _nets(an))


def test_no_wires_gives_warning(tmp_path):
    doc = _synth.new_doc()
    _synth.block_rect(doc, "RES", 10, 4)
    doc.modelspace().add_blockref("RES", (0, 0))
    path = _synth.save(doc, tmp_path, "nowires.dxf")
    an = _run(path)
    assert "no_wires_found" in an.warnings
    assert _nets(an) == []


def test_result_document_is_schema_valid(tmp_path):
    from prx_workers.drawing.pipeline import analyze_dxf

    path, _ = _synth.series_rc(tmp_path)
    doc = analyze_dxf(path, "electrical", P.default())
    assert doc["schema"] == "drawing-result.v1"
    assert doc["kind"] == "electrical"
    assert doc["stats"]["entities_auto"] == len([e for e in doc["entities"] if e["status"] == "auto"])
