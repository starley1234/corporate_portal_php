"""Лимиты стенда prx447 из env (источник истины — .env.example, раздел prx447)."""
from __future__ import annotations

import os

MIB = 1024 ** 2


def _int(name: str, default: int, lo: int, hi: int) -> int:
    raw = os.getenv(name, "").strip()
    if not raw.isdigit() or raw.startswith("0") and raw != "0":
        return default
    value = int(raw)
    return value if lo <= value <= hi else default


def limits() -> dict[str, int]:
    return {
        # Тот же предел, что у PHP (config/prx447_specbench.php max_pdf_bytes).
        "max_pdf_bytes": _int("PRX447_MAX_PDF_BYTES", 20 * MIB, MIB, 100 * MIB),
        "max_pages": _int("PRX447_MAX_PAGES", 30, 1, 200),
        "max_text_bytes": _int("PRX447_MAX_TEXT_BYTES", 4 * MIB, 65536, 64 * MIB),
        "pdf_memory_mb": _int("PRX447_PDF_MEMORY_MB", 512, 64, 4096),
        # Ширина картинки страницы для просмотра и vision (px).
        "render_width": _int("PRX447_RENDER_WIDTH", 1600, 600, 4000),
        # Ширина картинки для tesseract: мелкий шрифт спецификаций любит 300 dpi.
        "ocr_width": _int("PRX447_OCR_WIDTH", 2480, 1000, 6000),
        "max_llm_pages": _int("PRX447_MAX_LLM_PAGES", 10, 1, 60),
        "llm_timeout_sec": _int("PRX447_LLM_TIMEOUT_SEC", 300, 30, 1800),
        "max_rows": _int("PRX447_MAX_ROWS", 3000, 10, 100000),
        # Тот же предел, что у PHP (config/prx447_specbench.php max_result_bytes).
        "max_result_bytes": _int("PRX447_MAX_RESULT_BYTES", 16 * MIB, MIB, 64 * MIB),
    }
