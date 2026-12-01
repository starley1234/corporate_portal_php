"""Геометрия слов → строки → текст с сохранением колонок (чистые функции).

Почему это важно для спецификаций. Парсер prx400 делит строку на ячейки по
разрыву в 2+ пробела. Обычный вывод OCR/текстового слоя этих разрывов не
хранит: tesseract --psm 3 читает таблицу блоками (часто по колонкам), pypdf
склеивает ячейки одним пробелом. Если же у каждого слова есть координаты,
строку можно «напечатать» моноширинно: слово встаёт в колонку x0 / ширина
символа, и промежуток между ячейками таблицы снова становится 2+ пробелами.

Координаты внутри модуля — пиксели исходной картинки/страницы; наружу (в
артефакт стенда) уходят доли страницы 0..1, чтобы подсветка не зависела от
размера картинки в браузере.
"""
from __future__ import annotations

import statistics


def parse_tesseract_tsv(tsv: str) -> list[dict]:
    """TSV tesseract → слова {text, x0, y0, x1, y1, conf, block, par, line}.

    Пустые слова и служебные уровни (страница/блок/строка) отбрасываются.
    conf < 0 у tesseract означает «не слово» — тоже мимо.
    """
    words: list[dict] = []
    lines = (tsv or "").splitlines()
    if not lines:
        return words
    head = lines[0].split("\t")
    try:
        idx = {name: head.index(name) for name in
               ("level", "block_num", "par_num", "line_num", "left", "top", "width", "height", "conf", "text")}
    except ValueError:
        return words
    for raw in lines[1:]:
        parts = raw.split("\t")
        if len(parts) < len(head):
            continue
        text = parts[idx["text"]].strip()
        if parts[idx["level"]] != "5" or not text:
            continue
        try:
            conf = float(parts[idx["conf"]])
            left, top = int(parts[idx["left"]]), int(parts[idx["top"]])
            width, height = int(parts[idx["width"]]), int(parts[idx["height"]])
        except ValueError:
            continue
        if conf < 0:
            continue
        words.append({
            "text": text, "x0": left, "y0": top, "x1": left + width, "y1": top + height, "conf": conf,
            "block": int(parts[idx["block_num"]] or 0), "par": int(parts[idx["par_num"]] or 0),
            "line": int(parts[idx["line_num"]] or 0),
        })
    return words


def reading_order_text(words: list[dict]) -> list[dict]:
    """Строки в порядке чтения самого OCR (block/par/line tesseract) — как видит prx400 сейчас."""
    groups: dict[tuple, list[dict]] = {}
    for w in words:
        groups.setdefault((w.get("block", 0), w.get("par", 0), w.get("line", 0)), []).append(w)
    out = []
    for key in sorted(groups):  # (block, par, line) — порядок, в котором tesseract читает страницу
        ws = sorted(groups[key], key=lambda w: w["x0"])
        out.append(_line_of(ws, " ".join(w["text"] for w in ws)))
    return out


def group_lines(words: list[dict]) -> list[list[dict]]:
    """Слова → визуальные строки по геометрии (не по номерам строк OCR).

    Слово входит в строку, если его вертикальный центр попадает в полосу
    строки (с допуском в половину медианной высоты). Строки сверху вниз,
    слова в строке слева направо.
    """
    if not words:
        return []
    heights = [max(1, w["y1"] - w["y0"]) for w in words]
    tol = max(1.0, statistics.median(heights) * 0.5)
    rows: list[dict] = []
    for w in sorted(words, key=lambda w: ((w["y0"] + w["y1"]) / 2, w["x0"])):
        cy = (w["y0"] + w["y1"]) / 2
        target = None
        for row in reversed(rows[-6:]):  # строки идут сверху вниз — ищем среди последних
            if abs(cy - row["cy"]) <= tol:
                target = row
                break
        if target is None:
            rows.append({"cy": cy, "words": [w], "n": 1})
        else:
            target["words"].append(w)
            target["n"] += 1
            target["cy"] += (cy - target["cy"]) / target["n"]
    rows.sort(key=lambda r: r["cy"])
    return [sorted(r["words"], key=lambda w: w["x0"]) for r in rows]


def char_width(words: list[dict]) -> float:
    """Медианная ширина символа по словам (для перевода x в номер колонки)."""
    widths = [(w["x1"] - w["x0"]) / len(w["text"]) for w in words if len(w["text"]) >= 2 and w["x1"] > w["x0"]]
    if not widths:
        widths = [max(1.0, (w["x1"] - w["x0"]) / max(1, len(w["text"]))) for w in words] or [8.0]
    return max(1.0, statistics.median(widths))


def layout_line(words: list[dict], cw: float) -> str:
    """Одна визуальная строка → моноширинный текст: слово в колонке round(x0 / cw).

    Между словами минимум один пробел; соседние ячейки таблицы (разрыв больше
    двух символов) получают минимум два — это и есть граница колонки для
    парсера prx400.
    """
    out = ""
    prev_x1 = None
    for w in words:
        col = int(round(w["x0"] / cw))
        if out:
            gap = (w["x0"] - prev_x1) / cw if prev_x1 is not None else 1.0
            need = 2 if gap >= 2.0 else 1
            col = max(col, len(out) + need)
        out += " " * (col - len(out)) + w["text"]
        prev_x1 = w["x1"]
    return out


def lines_from_words(words: list[dict], width: float, height: float, mode: str = "layout") -> tuple[str, list[dict]]:
    """Слова страницы → (текст, строки с bbox в долях страницы).

    mode=layout — строки по геометрии, колонки сохраняются пробелами;
    mode=plain — порядок чтения OCR (block/par/line), слова через пробел.
    """
    if not words:
        return "", []
    if mode == "plain":
        lines = reading_order_text(words)
    else:
        cw = char_width(words)
        lines = [_line_of(ws, layout_line(ws, cw)) for ws in group_lines(words)]
    out = [{"text": ln["text"], "bbox": _norm_box(ln["box"], width, height),
            **({"conf": ln["conf"]} if ln["conf"] is not None else {})} for ln in lines]
    # Левый общий отступ не несёт смысла — убираем его, сохраняя относительные колонки.
    indent = min((len(ln["text"]) - len(ln["text"].lstrip(" ")) for ln in out if ln["text"].strip()), default=0)
    if indent:
        for ln in out:
            ln["text"] = ln["text"][indent:]
    return "\n".join(ln["text"] for ln in out), out


def mean_conf(words: list[dict]) -> float | None:
    values = [w["conf"] for w in words if isinstance(w.get("conf"), (int, float))]
    return round(sum(values) / len(values), 1) if values else None


def _line_of(words: list[dict], text: str) -> dict:
    confs = [w["conf"] for w in words if isinstance(w.get("conf"), (int, float))]
    return {
        "text": text,
        "box": (min(w["x0"] for w in words), min(w["y0"] for w in words),
                max(w["x1"] for w in words), max(w["y1"] for w in words)),
        "conf": round(sum(confs) / len(confs), 1) if confs else None,
    }


def _norm_box(box: tuple, width: float, height: float) -> list[float]:
    w = max(1.0, float(width))
    h = max(1.0, float(height))
    x0, y0, x1, y1 = box
    clamp = lambda v: round(min(1.0, max(0.0, v)), 4)  # noqa: E731
    return [clamp(x0 / w), clamp(y0 / h), clamp(x1 / w), clamp(y1 / h)]
