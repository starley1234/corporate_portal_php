"""Калибровка порога `auto` на размеченных листах (дизайн, раздел 6.3).

Вход: размеченные листы в PASCAL VOC (как CGHD) + детекции модели с
уверенностью. Для каждого порога t считаем по объектам с confidence ≥ t:
precision (доля верных среди auto) и recall (доля найденных GT среди всех GT).
Рекомендация — минимальный порог, при котором precision ≥ цель и при этом
набрано не меньше `min_auto` объектов (иначе оценка статистически пустая).

Если цель недостижима — возвращаем reason и не выдаём порог: это сигнал
собрать больше размеченных листов, а не подгонять порог.
"""

from __future__ import annotations

import xml.etree.ElementTree as ET
from pathlib import Path

from .raster import iou

DEFAULT_THRESHOLDS = tuple(round(0.50 + 0.01 * i, 2) for i in range(50))  # 0.50 … 0.99


def parse_voc(path: str | Path) -> list[tuple[str, tuple[float, float, float, float]]]:
    """Объекты PASCAL VOC: [(имя класса, (xmin, ymin, xmax, ymax))]."""
    root = ET.parse(path).getroot()
    out = []
    for obj in root.findall("object"):
        name = (obj.findtext("name") or "").strip()
        bb = obj.find("bndbox")
        if bb is None:
            continue
        box = tuple(float(bb.findtext(k) or 0) for k in ("xmin", "ymin", "xmax", "ymax"))
        out.append((name, box))
    return out


def _match(dets: list[dict], gts: list[dict], threshold: float, iou_thr: float) -> tuple[int, int]:
    """Возвращает (число верных auto-детекций, число найденных GT) для одного листа."""
    chosen = sorted((d for d in dets if d["confidence"] >= threshold),
                    key=lambda d: -d["confidence"])
    used: set[int] = set()
    tp = 0
    found: set[int] = set()
    for d in chosen:
        best, best_iou = None, iou_thr
        for gi, g in enumerate(gts):
            if gi in used or g["label"] != d["label"]:
                continue
            value = iou(d["bbox"], g["bbox"])
            if value >= best_iou:
                best, best_iou = gi, value
        if best is not None:
            used.add(best)
            found.add(best)
            tp += 1
    return len(chosen), tp


def evaluate(samples: list[dict], threshold: float, iou_thr: float = 0.5) -> dict:
    """samples: [{"dets": [{label, bbox, confidence}], "gt": [{label, bbox}]}] — по листам."""
    auto = tp = gt_total = 0
    for s in samples:
        n_auto, n_tp = _match(s["dets"], s["gt"], threshold, iou_thr)
        auto += n_auto
        tp += n_tp
        gt_total += len(s["gt"])
    return {
        "threshold": round(threshold, 2),
        "auto": auto,
        "tp": tp,
        "precision": round(tp / auto, 4) if auto else None,
        "recall": round(tp / gt_total, 4) if gt_total else None,
    }


def calibrate(samples: list[dict], target_precision: float = 0.98, min_auto: int = 30,
              min_sheets: int = 20, thresholds=DEFAULT_THRESHOLDS, iou_thr: float = 0.5) -> dict:
    """Порог auto. Два независимых минимума (дизайн, 6.3):
      * min_sheets — размеченных листов с объектами (≥ 20 на каждый вид чертежа);
      * min_auto  — объектов, которые модель пометила auto при пороге (статистика).
    Ниже любого минимума порог не выдаём: мало данных — собирать разметку, а не двигать порог.
    """
    sheets = sum(1 for s in samples if s.get("gt"))
    if not samples or sheets == 0:
        return {"table": [], "recommended": None, "reason": "no_ground_truth", "sheets": sheets}
    table = [evaluate(samples, t, iou_thr) for t in thresholds]
    if sheets < min_sheets:
        return {"table": table, "recommended": None, "reason": "insufficient_sheets",
                "sheets": sheets, "min_sheets": min_sheets}
    candidates = [row for row in table
                  if row["precision"] is not None and row["precision"] >= target_precision
                  and row["auto"] >= min_auto]
    if not candidates:
        reachable = [row for row in table if row["auto"] >= min_auto and row["precision"] is not None]
        reason = ("target_precision_unreachable" if reachable else "insufficient_support")
        return {"table": table, "recommended": None, "reason": reason, "sheets": sheets}
    best = min(candidates, key=lambda row: row["threshold"])
    return {"table": table, "recommended": best["threshold"], "reason": "ok", "sheets": sheets,
            "precision": best["precision"], "recall": best["recall"], "auto": best["auto"]}


def samples_from_dirs(gt_dir: str | Path, dets_by_image: dict[str, list[dict]]) -> list[dict]:
    """Склейка GT из VOC-файлов (<stem>.xml) и детекций {stem: [..]} в samples."""
    out = []
    for xml in sorted(Path(gt_dir).glob("*.xml")):
        gt = [{"label": n, "bbox": b} for n, b in parse_voc(xml)]
        dets = dets_by_image.get(xml.stem, [])
        out.append({"image": xml.stem, "dets": dets, "gt": gt})
    return out
