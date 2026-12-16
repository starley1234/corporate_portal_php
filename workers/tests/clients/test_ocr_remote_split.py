"""Remote OCR is retried on smaller page ranges only after an OCR timeout."""
from __future__ import annotations

import io
from email import policy as email_policy
from email.parser import BytesParser

import httpx
import pytest
from pypdf import PdfReader, PdfWriter

from prx_workers.ocr.errors import DocumentJobError
from prx_workers.ocr.remote import extract_remote_resilient


@pytest.fixture
def pdf_path(tmp_path):
    path = tmp_path / "two-pages.pdf"
    writer = PdfWriter()
    writer.add_blank_page(width=200, height=200)
    writer.add_blank_page(width=200, height=200)
    writer.write(path)
    return path


def uploaded_page_count(request: httpx.Request) -> int:
    content_type = request.headers["content-type"]
    envelope = (f"Content-Type: {content_type}\r\nMIME-Version: 1.0\r\n\r\n").encode() + request.content
    message = BytesParser(policy=email_policy.default).parsebytes(envelope)
    for part in message.walk():
        if part.get_content_type() == "application/pdf":
            return len(PdfReader(io.BytesIO(part.get_payload(decode=True))).pages)
    raise AssertionError("multipart did not include a PDF")


def setup_remote(monkeypatch):
    for name in (
        "OCR_SERVICE_URL_PRX396", "OCR_TIMEOUT_PRX396", "OCR_API_KEY_PRX396",
        "OCR_AUTH_HEADER_NAME_PRX396", "OCR_EXTRA_PARAMS_PRX396", "OCR_EXTRA_HEADERS_PRX396",
    ):
        monkeypatch.delenv(name, raising=False)
    monkeypatch.setenv("OCR_SERVICE_URL", "http://ocr.example/parse")


@pytest.mark.asyncio
async def test_timeout_splits_pdf_and_preserves_page_order(pdf_path, monkeypatch):
    setup_remote(monkeypatch)
    requests = []
    success = 0

    def upstream(request: httpx.Request):
        nonlocal success
        pages = uploaded_page_count(request)
        requests.append(pages)
        if pages > 1:
            return httpx.Response(504, json={"error": "ocr timeout"})
        success += 1
        return httpx.Response(200, json={"content": f"Страница {success}", "pages": 1})

    events = []

    async def progress(phase, note=""):
        events.append((phase, note))

    result = await extract_remote_resilient(
        pdf_path,
        2,
        max_text_bytes=1024 * 1024,
        limits={"max_pages": 20, "max_text_bytes": 1024 * 1024, "pdf_memory_mb": 256, "probe_timeout_sec": 30},
        progress=progress,
        transport=httpx.MockTransport(upstream),
        module="PRX396",
        page_offset=20,
    )

    assert requests == [2, 1, 1]
    assert result["text"] == "Страница 1\n\nСтраница 2"
    assert result["pages_total"] == result["pages_processed"] == 2
    assert result["provider"] == "remote"
    assert any(phase == "ocr_remote_split" for phase, _ in events)
    assert any(phase == "ocr_remote_part" and note == "страницы 21-22" for phase, note in events)


@pytest.mark.asyncio
async def test_single_page_timeout_is_not_split_or_hidden(tmp_path, monkeypatch):
    setup_remote(monkeypatch)
    one_page = tmp_path / "one-page.pdf"
    writer = PdfWriter()
    writer.add_blank_page(width=200, height=200)
    writer.write(one_page)
    calls = []

    def upstream(request: httpx.Request):
        calls.append(uploaded_page_count(request))
        return httpx.Response(504, json={"error": "ocr timeout"})

    with pytest.raises(DocumentJobError, match="^ocr_timeout$"):
        await extract_remote_resilient(
            one_page,
            1,
            max_text_bytes=1024 * 1024,
            limits={"max_pages": 20, "max_text_bytes": 1024 * 1024, "pdf_memory_mb": 256, "probe_timeout_sec": 30},
            transport=httpx.MockTransport(upstream),
            module="PRX396",
        )
    assert calls == [1]


@pytest.mark.asyncio
async def test_service_unavailable_is_not_misclassified_as_a_timeout(pdf_path, monkeypatch):
    setup_remote(monkeypatch)
    calls = []

    def upstream(request: httpx.Request):
        calls.append(uploaded_page_count(request))
        return httpx.Response(503, json={"error": "upstream unavailable"})

    with pytest.raises(DocumentJobError, match="^ocr_unavailable$"):
        await extract_remote_resilient(
            pdf_path,
            2,
            max_text_bytes=1024 * 1024,
            limits={"max_pages": 20, "max_text_bytes": 1024 * 1024, "pdf_memory_mb": 256, "probe_timeout_sec": 30},
            transport=httpx.MockTransport(upstream),
            module="PRX396",
        )
    assert calls == [2]
