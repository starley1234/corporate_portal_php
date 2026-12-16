from pathlib import Path

import pytest

from prx_workers import ocr


@pytest.mark.asyncio
async def test_generic_remote_dispatch_uses_timeout_resilient_extractor(monkeypatch, tmp_path):
    """Invoice/router/specflow channels must split multi-page OCR timeouts too."""
    path = tmp_path / "document.pdf"
    path.write_bytes(b"%PDF-test")
    limits = {
        "max_pages": 12,
        "max_text_bytes": 1024 * 1024,
        "pdf_memory_mb": 256,
        "probe_timeout_sec": 20,
    }
    progress_events = []
    calls = {}

    async def progress(phase, note=""):
        progress_events.append((phase, note))

    async def probe(_path, *, local, limits):
        assert local is False
        assert limits["max_pages"] == 12
        return {"pages": 3}

    async def resilient(_path, pages, **kwargs):
        calls.update(pages=pages, **kwargs)
        return {"text": "pages recovered", "provider": "remote"}

    monkeypatch.setattr(ocr, "provider_name", lambda: "remote")
    monkeypatch.setattr(ocr, "probe_pdf", probe)
    monkeypatch.setattr(ocr, "extract_remote_resilient", resilient)

    result = await ocr.extract_pdf(path, limits=limits, progress=progress, module="PRX398")

    assert result["text"] == "pages recovered"
    assert calls["pages"] == 3
    assert calls["max_text_bytes"] == limits["max_text_bytes"]
    assert calls["limits"] is limits
    assert calls["progress"] is progress
    assert calls["module"] == "PRX398"
    assert progress_events == [("validate_pdf", ""), ("ocr_remote", "")]
