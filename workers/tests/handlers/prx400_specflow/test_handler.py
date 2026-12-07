"""Протокол prx400 воркер → PHP: один отчёт об ошибке, контракт тела результата,
предел размера, vision-предупреждения. Без сети, LLM и PDF-утилит."""
import re
from pathlib import Path
from types import SimpleNamespace

import pytest

from prx_workers.base import PermanentJobError
from prx_workers.handlers.prx400_specflow import handler as h
from prx_workers.handlers.prx400_specflow import vision
from prx_workers.handlers.prx400_specflow.limits import limits

ROOT = Path(__file__).resolve().parents[4]
SPECS_PHP = ROOT / "application/modules/prx400_specflow/classes/Service/Prx400/Specs.php"
PIPELINE_PHP = ROOT / "application/modules/prx400_specflow/classes/Service/Prx400/Pipeline.php"

TPL = {
    "template_id": "spec_generic_v1",
    "template_name": "Спецификация",
    "detection_policy": {"anchor_keywords": ["спецификация"]},
    "table_rules": {"columns": {"pos": {"match": ["поз"]}, "item_name": {"match": ["наименование"]}}},
}


def php_failed_codes() -> set[str]:
    src = SPECS_PHP.read_text(encoding="utf-8")
    block = re.search(r"const FAILED_CODES = \[(.*?)\];", src, re.S).group(1)
    return set(re.findall(r"'([a-z_]+)'", block))


def test_reported_codes_are_accepted_by_php():
    """PHP превращает неизвестный код в job_failed — оператор теряет причину."""
    assert h.REPORTED_CODES <= php_failed_codes()
    # протокольные ошибки PHP не сообщаются: запись не принадлежит задаче
    assert not {"lease_lost", "worker_auth", "invalid_attempt", "worker_config"} & h.REPORTED_CODES


def test_limits_default_and_shared_with_php(monkeypatch):
    for k in ("PRX400_MAX_RESULT_BYTES", "PRX400_MAX_ROWS", "PRX400_MAX_PDF_BYTES"):
        monkeypatch.delenv(k, raising=False)
    lim = limits()
    assert lim["max_result_bytes"] == 8 * 1024 ** 2
    assert lim["max_rows"] == 2000
    monkeypatch.setenv("PRX400_MAX_RESULT_BYTES", "999")  # ниже границы → умолчание
    assert limits()["max_result_bytes"] == 8 * 1024 ** 2


def test_result_body_matches_php_contract():
    result = {
        "rows": [{"pos": 1, "raw_name": "Гайка", "flags": []}],
        "math": {"row_errors": [], "gaps": [], "totals": {"declared": None, "computed": None, "ok": None}, "summary": ""},
        "stats": {"via": "vision", "pages_processed": 2},
    }
    body = h.result_body(TPL, [], "", {"spec_number": "КБ-1"}, 3, result, ["vision_pages_truncated", "empty_page", "empty_page"])
    php = PIPELINE_PHP.read_text(encoding="utf-8")
    for key in ("rows", "template_id", "template_title", "spec_number", "department", "pages", "text_sha256",
                "math", "warnings", "stats"):
        assert key in body
        assert f"'{key}'" in php, f"PHP не читает ключ {key}"
    assert body["warnings"] == ["empty_page", "vision_pages_truncated"]
    assert body["stats"] == {"via": "vision", "pages_processed": 2}
    assert body["spec_number"] == "КБ-1"
    for w in body["warnings"]:
        assert re.fullmatch(r"[a-z0-9_]{1,48}", w), "PHP принимает только коды предупреждений"


def test_result_size_limit(monkeypatch):
    lim = {"max_result_bytes": 1024}
    h.check_result_size({"rows": []}, lim)
    with pytest.raises(PermanentJobError, match="result_too_large"):
        h.check_result_size({"rows": ["я" * 600]}, lim)  # кириллица — 2 байта UTF-8


def test_columns_hint_reads_template_match():
    hint = vision._columns_hint(TPL)
    assert "наименование" in hint and "поз" in hint
    assert "raw_name" in hint and "item_name" not in hint
    assert TPL["template_name"] in hint


def _ctx():
    async def progress(*_a, **_k):
        return None

    return SimpleNamespace(_current_job={"id": 7, "attempts": 1}, config=SimpleNamespace(api_token="t"),
                           progress=progress)


@pytest.fixture
def reports(monkeypatch):
    sent = []

    async def report_failure(headers, url, code, **extra):
        sent.append(code)

    monkeypatch.setattr(h.job_api, "report_failure", report_failure)
    monkeypatch.setenv("PRX400_SPECFLOW_API_BASE", "http://php.local/prx400_specflow/worker")
    return sent


@pytest.mark.asyncio
async def test_terminal_error_reported_exactly_once(reports):
    with pytest.raises(PermanentJobError, match="template_not_found"):
        await h.handle(_ctx(), {"templates": [TPL], "parse_mode": "ocr", "template_id": "нет_такого"})
    assert reports == ["template_not_found"]


@pytest.mark.asyncio
async def test_unknown_mode_is_bad_payload(reports):
    with pytest.raises(PermanentJobError, match="bad_payload"):
        await h.handle(_ctx(), {"templates": [TPL], "parse_mode": "magic"})
    assert reports == ["bad_payload"]


@pytest.mark.asyncio
async def test_protocol_errors_not_reported(reports, monkeypatch):
    async def lost(*_a, **_k):
        raise PermanentJobError("lease_lost")

    monkeypatch.setattr(h.job_api, "download_pdf", lost)
    with pytest.raises(PermanentJobError, match="lease_lost"):
        await h.handle(_ctx(), {"templates": [TPL], "parse_mode": "ocr"})
    assert reports == []


@pytest.mark.asyncio
async def test_vision_truncation_and_page_failures_become_warnings(monkeypatch, tmp_path):
    async def render(path, page, prefix):
        return b"png"

    calls = {"n": 0}

    async def llm(schema, messages, timeout):
        calls["n"] += 1
        if calls["n"] == 2:
            raise TimeoutError("model")
        return vision._Page(rows=[vision._Row(pos=calls["n"], raw_name="Гайка", qty=1, unit="шт")]), None

    async def progress(*_a):
        return None

    monkeypatch.setattr(vision, "_render_page", render)
    monkeypatch.setattr(vision, "arun_structured_messages", llm)
    out = await vision.extract(tmp_path / "x.pdf", 5, TPL, {"max_vision_pages": 3, "max_rows": 1}, progress)
    assert out["warnings"] == ["vision_pages_truncated", "vision_page_2_failed"]
    assert out["pages_processed"] == 2
    assert len(out["rows"]) == 2, "строки сверх max_rows не режутся молча — решает handler"


@pytest.mark.asyncio
async def test_vision_all_pages_failed_is_unavailable(monkeypatch, tmp_path):
    async def render(path, page, prefix):
        return b"png"

    async def llm(schema, messages, timeout):
        raise TimeoutError("model")

    async def progress(*_a):
        return None

    monkeypatch.setattr(vision, "_render_page", render)
    monkeypatch.setattr(vision, "arun_structured_messages", llm)
    with pytest.raises(PermanentJobError, match="vision_unavailable"):
        await vision.extract(tmp_path / "x.pdf", 2, TPL, {"max_vision_pages": 8, "max_rows": 100}, progress)


def test_payload_files_contract():
    assert h.payload_files({}) == [1], "задача до 007 — один файл по старому адресу"
    assert h.payload_files({"files": [{"file_no": 1}, {"file_no": 2}]}) == [1, 2]
    for bad in ([], [{"file_no": 0}], [{"file_no": 1}, {"file_no": 1}], [{"file_no": True}], "x"):
        with pytest.raises(PermanentJobError, match="bad_payload"):
            h.payload_files({"files": bad})


def test_paged_text_and_merge_math():
    lim = {"max_text_bytes": 1000}
    assert h.paged_text({"text": "a\n\nb", "page_texts": ["a", "b"]}, lim) == "a\fb"
    assert h.paged_text({"text": "a\n\nb"}, lim) == "a\n\nb"
    assert h.paged_text({"text": "x", "page_texts": ["y" * 2000]}, lim) == "x", "сверх лимита — без страниц"
    m1 = {"row_errors": [1], "gaps": [], "totals": {"declared": 10.0, "computed": 10.0, "ok": True}, "summary": "a"}
    m2 = {"row_errors": [], "gaps": [2], "totals": {"declared": 5.0, "computed": 4.0, "ok": False}, "summary": "b"}
    merged = h.merge_math([m1, m2])
    assert merged["row_errors"] == [1] and merged["gaps"] == [2]
    assert merged["totals"] == {"declared": 15.0, "computed": 14.0, "ok": False}
    assert h.merge_math([m1]) is m1


@pytest.mark.asyncio
async def test_multi_file_rows_tagged_and_soft_failure_skipped(reports, monkeypatch):
    downloaded, posted = [], {}

    async def download(client, url, path, max_bytes):
        downloaded.append(url.rsplit("/", 2)[-2:])
        path.write_bytes(b"%PDF")

    async def parse_file(ctx, path, mode, templates, forced, fallback, lim):
        n = int(path.stem.rsplit("_", 1)[1])
        if n == 2:
            raise PermanentJobError("header_not_found")
        assert (fallback is None) == (n == 1), "шаблон первого файла — подсказка для продолжений"
        rows = [{"pos": 1, "pos_path": "1", "raw_name": f"Позиция файла {n}", "code_doc": "", "qty": 1.0, "unit": "шт",
                 "unit_price": None, "total_price": None, "flags": [], "section": None, "page": 1}]
        math = {"row_errors": [], "gaps": [], "totals": {"declared": None, "computed": None, "ok": None}, "summary": "ok"}
        return {"tpl": TPL, "hits": ["спецификация"], "info": {}, "text": f"СПЕЦИФИКАЦИЯ {n}", "warnings": [],
                "result": {"rows": rows, "math": math, "stats": {"via": "ocr", "pages_processed": 1}}, "pages": 1}

    async def post(client, url, body):
        posted.update(body)

    monkeypatch.setattr(h.job_api, "download_pdf", download)
    monkeypatch.setattr(h.job_api, "post_result", post)
    monkeypatch.setattr(h, "_parse_file", parse_file)
    payload = {"templates": [TPL], "parse_mode": "ocr", "files": [{"file_no": 1}, {"file_no": 2}, {"file_no": 3}]}
    out = await h.handle(_ctx(), payload)
    assert out["files"] == 2
    assert downloaded == [["file", "1"], ["file", "2"], ["file", "3"]]
    assert [r["file_no"] for r in posted["rows"]] == [1, 3]
    assert "file_2_header_not_found" in posted["warnings"]
    assert posted["pages"] == 2 and reports == []


@pytest.mark.asyncio
async def test_single_file_content_error_still_terminal(reports, monkeypatch):
    async def download(client, url, path, max_bytes):
        path.write_bytes(b"%PDF")

    async def parse_file(*_a):
        raise PermanentJobError("no_rows")

    monkeypatch.setattr(h.job_api, "download_pdf", download)
    monkeypatch.setattr(h, "_parse_file", parse_file)
    with pytest.raises(PermanentJobError, match="no_rows"):
        await h.handle(_ctx(), {"templates": [TPL], "parse_mode": "ocr", "files": [{"file_no": 1}]})
    assert reports == ["no_rows"]


@pytest.mark.asyncio
@pytest.mark.parametrize("pos_path", ["1.2", None])
async def test_vision_keeps_pdf_path_after_rows_on_first_page(monkeypatch, tmp_path, pos_path):
    """Регрессия: номер позиции не должен подменять Path PDF перед второй страницей."""
    from prx_workers.ocr import proc

    pdf = tmp_path / "source.pdf"
    pdf.write_bytes(b"%PDF")
    rendered = []

    async def run(*args, **kwargs):
        assert args[-2] == str(pdf)
        rendered.append(int(args[args.index("-f") + 1]))
        Path(args[-1]).with_suffix(".png").write_bytes(b"png")
        return 0, b""

    async def llm(schema, messages, timeout):
        return vision._Page(rows=[vision._Row(pos=2, pos_path=pos_path, raw_name="Гайка", qty=1)]), None

    monkeypatch.setattr(proc, "run", run)
    monkeypatch.setattr(vision, "arun_structured_messages", llm)
    out = await vision.extract(pdf, 2, TPL, {"max_vision_pages": 8}, _ctx().progress)
    assert rendered == [1, 2]
    assert [r["page"] for r in out["rows"]] == [1, 2]
    assert [r["pos_path"] for r in out["rows"]] == [pos_path or "2"] * 2
    assert not list(tmp_path.glob("*.png"))


@pytest.mark.asyncio
@pytest.mark.parametrize("mode", ["vision", "ocr_vision"])
async def test_forced_template_reaches_vision_without_auto_detection(monkeypatch, tmp_path, mode):
    async def probe(*args, **kwargs):
        return {"pages": 2}

    async def ocr(*args, **kwargs):
        return {"text": "Текст без распознаваемой шапки таблицы. " * 3}

    def no_header(*args, **kwargs):
        raise ValueError("header_not_found")

    async def no_detect(*args, **kwargs):
        pytest.fail("Явно выбранный шаблон нельзя заменять автодетекцией VLM")

    async def extract(path, pages, tpl, lim, progress):
        assert tpl is TPL
        return {"rows": [{"pos": 1, "raw_name": "Гайка", "qty": 1, "unit": "шт", "unit_price": None, "total_price": None, "flags": []}],
                "warnings": [], "pages_processed": pages}

    monkeypatch.setattr(h, "probe_pdf", probe)
    monkeypatch.setattr(h, "extract_pdf", ocr)
    monkeypatch.setattr(h.parse, "parse", no_header)
    monkeypatch.setattr(h.vision, "detect", no_detect)
    monkeypatch.setattr(h.vision, "extract", extract)
    out = await h._parse_file(_ctx(), tmp_path / "x.pdf", mode, [TPL], TPL, None, limits())
    assert out["tpl"] is TPL
    assert out["result"]["stats"]["via"] == "vision"


@pytest.mark.asyncio
async def test_forced_template_reaches_ocr_parser(monkeypatch, tmp_path):
    async def probe(*args, **kwargs):
        return {"pages": 1}

    async def ocr(*args, **kwargs):
        return {"text": "Текст таблицы для проверки передачи выбранного шаблона. " * 2}

    def parse_text(text, tpl):
        assert tpl is TPL
        return {"rows": [{"pos": 1, "raw_name": "Гайка"}]}

    def no_detect(*args, **kwargs):
        pytest.fail("Принудительный шаблон OCR не требует автодетекции")

    async def no_vision(*args, **kwargs):
        pytest.fail("OCR не вызывает VLM")

    monkeypatch.setattr(h, "probe_pdf", probe)
    monkeypatch.setattr(h, "extract_pdf", ocr)
    monkeypatch.setattr(h.parse, "parse", parse_text)
    monkeypatch.setattr(h.parse, "detect_template", no_detect)
    monkeypatch.setattr(h.vision, "extract", no_vision)
    out = await h._parse_file(_ctx(), tmp_path / "x.pdf", "ocr", [TPL], TPL, None, limits())
    assert out["tpl"] is TPL and out["hits"] == ["forced"]
    assert out["result"]["stats"]["via"] == "ocr"


# --- Header многофайловой спецификации ---------------------------------------

def test_merge_header_takes_first_non_empty_and_joins_people():
    """Реквизиты напечатаны на первом листе; поля не теряются из-за пустого файла."""
    merged = h.merge_header([
        {},
        {"designation": "АБВГ.301412.001", "name": "", "mass": None, "mass_unit": None,
         "people": [{"role": "Разраб.", "name": "Иванов И.И.", "signed": None}]},
        {"name": "Корпус прибора", "mass": 1.45, "mass_unit": "kg",
         "people": [{"role": "Пров.", "name": "Петров П.П.", "signed": None}]},
    ])
    assert merged["designation"] == "АБВГ.301412.001" and merged["name"] == "Корпус прибора"
    assert merged["mass"] == 1.45 and merged["mass_unit"] == "kg"
    assert [p["name"] for p in merged["people"]] == ["Иванов И.И.", "Петров П.П."]
    assert "mass" not in h.merge_header([{"mass": None}]), "нет массы — нет поля с единицей"
    assert h.merge_header([{"mass": 2.0}])["mass_unit"] == "kg", "масса без единицы — килограммы"


def test_result_body_always_has_header_block():
    """Header есть в теле результата всегда: пустой блок не ломает приёмник."""
    body = h.result_body(TPL, ["спецификация"], "текст", {}, 1, {"rows": [], "math": {}}, [])
    assert body["header"] == {}
    body = h.result_body(TPL, [], "", {}, 1, {"rows": [], "math": {}, "header": {"mass": 1.0}}, [])
    assert body["header"] == {"mass": 1.0}
