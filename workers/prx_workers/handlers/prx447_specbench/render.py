"""Картинки страниц и слова текстового слоя PDF с координатами.

Основной путь — poppler (pdftoppm/pdftotext): он уже обязателен воркеру для
OCR. Запасной — pypdfium2, если пакет установлен (машина разработчика без
poppler); иначе честная ошибка render_unavailable, а не пустая страница.
"""
from __future__ import annotations

import asyncio
import html
import re
import struct
import zlib
from pathlib import Path

from ...base import PermanentJobError
from ...ocr.proc import run

_WORD_RE = re.compile(
    r'<word xMin="([\d.]+)" yMin="([\d.]+)" xMax="([\d.]+)" yMax="([\d.]+)">(.*?)</word>', re.S)
_PAGE_RE = re.compile(r'<page width="([\d.]+)" height="([\d.]+)">')


def png_size(data: bytes) -> tuple[int, int]:
    """Ширина и высота PNG из заголовка IHDR."""
    if len(data) < 24 or data[:8] != b"\x89PNG\r\n\x1a\n":
        raise PermanentJobError("render_unavailable")
    return struct.unpack(">II", data[16:24])


async def render_png(path: Path, page: int, width: int) -> bytes:
    """Страница → PNG шириной width (высота — по пропорции)."""
    stem = path.parent / f"render_{page}_{width}"
    image = stem.with_suffix(".png")
    try:
        rc, _ = await run("pdftoppm", "-f", str(page), "-l", str(page), "-singlefile",
                          "-scale-to-x", str(width), "-scale-to-y", "-1", "-png", str(path), str(stem), timeout=60)
        if rc or not image.is_file():
            raise PermanentJobError("render_unavailable")
        return image.read_bytes()
    except FileNotFoundError:
        return await asyncio.to_thread(_pdfium_png, path, page, width)
    except TimeoutError:
        raise PermanentJobError("render_unavailable") from None
    finally:
        image.unlink(missing_ok=True)


async def pdf_words(path: Path, page: int) -> tuple[list[dict], float, float]:
    """Слова текстового слоя страницы: ([{text, x0, y0, x1, y1}], ширина, высота) в пунктах PDF."""
    try:
        rc, out = await run("pdftotext", "-f", str(page), "-l", str(page), "-bbox", "-enc", "UTF-8",
                            str(path), "-", timeout=60)
        if rc:
            raise PermanentJobError("invalid_pdf")
        return parse_bbox_html(out.decode("utf-8", errors="replace"))
    except FileNotFoundError:
        return await asyncio.to_thread(_pdfium_words, path, page)
    except TimeoutError:
        raise PermanentJobError("render_unavailable") from None


def parse_bbox_html(doc: str) -> tuple[list[dict], float, float]:
    """Вывод `pdftotext -bbox` (XHTML) → слова и размер страницы."""
    page = _PAGE_RE.search(doc)
    width, height = (float(page.group(1)), float(page.group(2))) if page else (0.0, 0.0)
    words = []
    for m in _WORD_RE.finditer(doc):
        text = html.unescape(m.group(5)).strip()
        if text:
            words.append({"text": text, "x0": float(m.group(1)), "y0": float(m.group(2)),
                          "x1": float(m.group(3)), "y1": float(m.group(4))})
    return words, width, height


# ---------------------------------------------------------------------------
# Запасной путь: pypdfium2 (без Pillow — PNG кодируется здесь).


def _pdfium():
    try:
        import pypdfium2 as pdfium  # noqa: PLC0415 — необязательная зависимость
    except ImportError:
        raise PermanentJobError("render_unavailable") from None
    return pdfium


def _pdfium_png(path: Path, page: int, width: int) -> bytes:
    pdfium = _pdfium()
    doc = pdfium.PdfDocument(str(path))
    try:
        pg = doc[page - 1]
        bitmap = pg.render(scale=width / max(1.0, pg.get_width()), rev_byteorder=True)
        w, h, stride = bitmap.width, bitmap.height, bitmap.stride
        channels = 4 if bitmap.mode in ("RGBA", "RGBX", "BGRA", "BGRX") else 3
        buf = bytes(bitmap.buffer)
        raw = bytearray()
        for y in range(h):
            row = buf[y * stride: y * stride + w * channels]
            if channels == 4:
                row = b"".join(row[i:i + 3] for i in range(0, len(row), 4))
            raw += b"\x00" + row
        return _png(w, h, bytes(raw))
    finally:
        doc.close()


def _png(width: int, height: int, raw: bytes) -> bytes:
    def chunk(kind: bytes, data: bytes) -> bytes:
        return struct.pack(">I", len(data)) + kind + data + struct.pack(">I", zlib.crc32(kind + data) & 0xFFFFFFFF)

    return (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", width, height, 8, 2, 0, 0, 0))
            + chunk(b"IDAT", zlib.compress(raw, 6)) + chunk(b"IEND", b""))


def _pdfium_words(path: Path, page: int) -> tuple[list[dict], float, float]:
    pdfium = _pdfium()
    doc = pdfium.PdfDocument(str(path))
    try:
        pg = doc[page - 1]
        width, height = pg.get_width(), pg.get_height()
        tp = pg.get_textpage()
        words: list[dict] = []
        cur: dict | None = None
        for i in range(tp.count_chars()):
            ch = tp.get_text_range(i, 1).replace("\ufffe", "").replace("\u00ad", "").replace("\x02", "")
            left, bottom, right, top = tp.get_charbox(i, loose=True)
            box = (left, height - top, right, height - bottom)  # начало координат — сверху
            gap = cur is not None and (box[0] - cur["x1"] > max(1.0, (box[3] - box[1]) * 0.25)
                                       or abs(box[1] - cur["y0"]) > (box[3] - box[1]) * 0.5)
            if not ch.strip() or right <= left or gap:
                if cur is not None:
                    words.append(cur)
                cur = None
                if not ch.strip() or right <= left:
                    continue
            if cur is None:
                cur = {"text": ch, "x0": box[0], "y0": box[1], "x1": box[2], "y1": box[3]}
            else:
                cur["text"] += ch
                cur["x1"] = max(cur["x1"], box[2])
                cur["y0"] = min(cur["y0"], box[1])
                cur["y1"] = max(cur["y1"], box[3])
        if cur is not None:
            words.append(cur)
        return words, width, height
    finally:
        doc.close()
