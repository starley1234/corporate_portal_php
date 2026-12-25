"""Калибровка порога auto: разбор VOC, точность/полнота, причины отказа, минимумы."""

import pytest

from prx_workers.drawing import calibrate as C


def _voc(tmp_path, name, objects):
    parts = "".join(
        f"<object><name>{n}</name><bndbox><xmin>{b[0]}</xmin><ymin>{b[1]}</ymin>"
        f"<xmax>{b[2]}</xmax><ymax>{b[3]}</ymax></bndbox></object>" for n, b in objects)
    path = tmp_path / f"{name}.xml"
    path.write_text(f"<annotation>{parts}</annotation>", encoding="utf-8")
    return path


def test_parse_voc_reads_names_and_boxes(tmp_path):
    xml = _voc(tmp_path, "s1", [("R", (10, 10, 30, 20)), ("C", (50, 50, 60, 70))])
    assert C.parse_voc(xml) == [("R", (10.0, 10.0, 30.0, 20.0)), ("C", (50.0, 50.0, 60.0, 70.0))]


def test_evaluate_precision_and_recall_on_known_case():
    # Два GT. Модель: одна верная (conf 0.9), одна ложная (conf 0.8), одна верная но слабая (0.6).
    gt = [{"label": "R", "bbox": (0, 0, 10, 10)}, {"label": "C", "bbox": (50, 50, 60, 60)}]
    dets = [
        {"label": "R", "bbox": (0, 0, 10, 10), "confidence": 0.9},
        {"label": "R", "bbox": (100, 100, 110, 110), "confidence": 0.8},   # ложная
        {"label": "C", "bbox": (50, 50, 60, 60), "confidence": 0.6},
    ]
    s = [{"dets": dets, "gt": gt}]
    row = C.evaluate(s, 0.85)   # conf ≥ 0.85 → только первая детекция
    assert (row["auto"], row["tp"]) == (1, 1) and row["precision"] == 1.0
    row = C.evaluate(s, 0.75)   # первая и вторая
    assert (row["auto"], row["tp"]) == (2, 1) and row["precision"] == 0.5
    assert row["recall"] == 0.5


def test_label_must_match_for_a_true_positive():
    gt = [{"label": "R", "bbox": (0, 0, 10, 10)}]
    dets = [{"label": "C", "bbox": (0, 0, 10, 10), "confidence": 0.99}]
    row = C.evaluate([{"dets": dets, "gt": gt}], 0.5)
    assert row["tp"] == 0 and row["precision"] == 0.0


def test_no_ground_truth_gives_reason():
    assert C.calibrate([])["reason"] == "no_ground_truth"
    assert C.calibrate([{"dets": [], "gt": []}])["reason"] == "no_ground_truth"


def test_too_few_sheets_is_not_enough_evidence():
    gt = [{"label": "R", "bbox": (0, 0, 10, 10)}]
    samples = [{"dets": [{"label": "R", "bbox": (0, 0, 10, 10), "confidence": 0.99}], "gt": gt}] * 5
    out = C.calibrate(samples, min_auto=1)
    assert out["reason"] == "insufficient_sheets"
    assert out["recommended"] is None and out["sheets"] == 5


def test_recommends_lowest_threshold_meeting_precision_with_enough_support():
    gt = [{"label": "R", "bbox": (0, 0, 10, 10)}]
    good = {"dets": [{"label": "R", "bbox": (0, 0, 10, 10), "confidence": 0.95}], "gt": gt}
    samples = [good] * 25
    out = C.calibrate(samples, min_auto=5, min_sheets=20)
    assert out["reason"] == "ok"
    assert out["recommended"] == pytest.approx(0.5)  # самый низкий порог с точностью 1.0
    assert out["precision"] == 1.0 and out["sheets"] == 25


def test_unreachable_precision_is_reported_not_forced():
    gt = [{"label": "R", "bbox": (0, 0, 10, 10)}]
    bad = {"dets": [{"label": "R", "bbox": (500, 500, 510, 510), "confidence": 0.95}], "gt": gt}
    out = C.calibrate([bad] * 25, min_auto=5, min_sheets=20)
    assert out["reason"] == "target_precision_unreachable"
    assert out["recommended"] is None


def test_samples_from_dirs_pairs_xml_with_detections(tmp_path):
    _voc(tmp_path, "sheet_a", [("R", (0, 0, 10, 10))])
    samples = C.samples_from_dirs(tmp_path, {"sheet_a": [{"label": "R", "bbox": (0, 0, 10, 10), "confidence": 0.9}]})
    assert len(samples) == 1 and samples[0]["image"] == "sheet_a"
    assert samples[0]["gt"][0]["label"] == "R"
