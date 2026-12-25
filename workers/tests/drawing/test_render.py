"""Рендер страницы PDF: реальный путь без подмен, а также отказы.

pdftoppm (poppler) может отсутствовать; тогда работает PDFium через pypdfium2.
Тесты pdftoppm пропускаются, если бинарника нет.
"""

import io
import shutil
import sys

import pytest

pytest.importorskip("PIL")
pytest.importorskip("pypdfium2")
from PIL import Image  # noqa: E402

from prx_workers.drawing import raster as R  # noqa: E402
from prx_workers.drawing.dxf_reader import DrawingError  # noqa: E402

A2_W_MM, A2_H_MM = 594, 420


def _a2_pdf(path, dpi=150):
    """Лист A2 как PDF (Pillow), размер страницы — 594×420 мм."""
    w, h = round(A2_W_MM / 25.4 * dpi), round(A2_H_MM / 25.4 * dpi)
    im = Image.new("RGB", (w, h), "white")
    im.save(path, resolution=float(dpi))
    return path


def _no_pdftoppm(monkeypatch):
    def missing(*_a, **_k):
        raise FileNotFoundError("pdftoppm")

    monkeypatch.setattr(R.subprocess, "run", missing)


def test_pdfium_renders_a2_at_300dpi_as_grayscale(monkeypatch, tmp_path):
    _no_pdftoppm(monkeypatch)
    png = R.render_page_png(_a2_pdf(tmp_path / "a2.pdf"), 1, 300)
    im = Image.open(io.BytesIO(png))
    assert im.mode == "L"
    # 594×420 мм при 300 DPI = 7016×4961 px; округление размера страницы в PDF даёт расхождение в пару пикселей.
    assert abs(im.size[0] - 7016) <= 4 and abs(im.size[1] - 4961) <= 4


def test_pdfium_rejects_garbage_as_invalid_pdf(monkeypatch, tmp_path):
    _no_pdftoppm(monkeypatch)
    bad = tmp_path / "bad.pdf"
    bad.write_bytes(b"this is not a pdf at all")
    with pytest.raises(DrawingError) as info:
        R.render_page_png(bad, 1, 300)
    assert str(info.value) == "invalid_pdf"


def test_page_out_of_range_is_invalid_pdf(monkeypatch, tmp_path):
    _no_pdftoppm(monkeypatch)
    pdf = _a2_pdf(tmp_path / "one.pdf", dpi=72)
    with pytest.raises(DrawingError) as info:
        R.render_page_png(pdf, 5, 300)
    assert str(info.value) == "invalid_pdf"


def test_no_renderer_at_all_is_pdftoppm_unavailable(monkeypatch, tmp_path):
    _no_pdftoppm(monkeypatch)
    monkeypatch.setitem(sys.modules, "pypdfium2", None)  # import → ImportError
    with pytest.raises(DrawingError) as info:
        R.render_page_png(_a2_pdf(tmp_path / "a2.pdf", dpi=72), 1, 300)
    assert str(info.value) == "pdftoppm_unavailable"


@pytest.mark.skipif(shutil.which("pdftoppm") is None, reason="poppler-utils не установлен")
def test_pdftoppm_path_matches_pdfium_size(tmp_path):
    pdf = _a2_pdf(tmp_path / "a2.pdf")
    png = R.render_page_png(pdf, 1, 300)
    assert Image.open(io.BytesIO(png)).size[0] > 7000
