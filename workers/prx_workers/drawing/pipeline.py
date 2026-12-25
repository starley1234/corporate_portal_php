"""Оркестрация: файл → нейтральная модель → разбор → `drawing-result.v1`.

Два входа:
  * `analyze_dxf` — точная геометрия, без VLM, детерминированно;
  * `analyze_pdf_raster` (raster.py) — растр листа через VLM по тайлам.
"""

from __future__ import annotations

import hashlib
from pathlib import Path

from . import assembly, electrical, result
from .dxf_reader import DrawingError, read_dxf
from .model import Geometry
from .profile import Profile

KINDS = ("assembly", "electrical")


def _check_kind(kind: str) -> None:
    if kind not in KINDS:
        raise DrawingError("kind_invalid")


def sheet_from_geometry(geo: Geometry, sheet_no: int = 1) -> dict:
    """Габарит листа. Для DXF лист = внешний габарит модели (рамка обычно входит в него)."""
    extent = geo.extent
    warnings: list[str] = []
    if extent is None:
        width = height = 1.0
        warnings.append("empty_geometry")
    else:
        width = extent[2] - extent[0]
        height = extent[3] - extent[1]
    return result.sheet(sheet_no, width, height), warnings


def analyze_dxf(path: str | Path, kind: str, profile: Profile, sheet_no: int = 1) -> dict:
    _check_kind(kind)
    path = str(path)
    geo = read_dxf(path)
    if kind == "electrical":
        analysis = electrical.analyze(geo, profile)
    else:
        analysis = assembly.analyze(geo, profile)
    sheet, sheet_warnings = sheet_from_geometry(geo, sheet_no)
    source = {
        "format": "dxf",
        "dpi": None,
        "dxf_version": geo.dxf_version,
        "file_sha256": file_sha256(path),
    }
    warnings = list(geo.warnings) + list(sheet_warnings) + list(analysis.warnings)
    if geo.units_assumed:
        warnings.append("units_assumed_mm")
    # Лист DXF — габарит геометрии, а не рамка: формат и размер — оценка.
    warnings.append("sheet_size_from_geometry")
    if sheet["format_name"] == "unknown":
        warnings.append("sheet_format_unknown")
    return result.build(
        kind=kind,
        source=source,
        sheets=[sheet],
        entities=analysis.entities,
        relations=analysis.relations,
        warnings=warnings,
    )


def file_sha256(path: str | Path) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as fh:
        for block in iter(lambda: fh.read(1 << 20), b""):
            h.update(block)
    return h.hexdigest()
