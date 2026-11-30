"""Стенд prx447: геометрия → текст с колонками, шаблон с трассировкой, LLM-этап
и протокол воркера. Без сети, LLM и poppler/tesseract (их заменяют заглушки)."""
from __future__ import annotations

import json
import re
from pathlib import Path
from types import SimpleNamespace

import pytest

from prx_workers.base import PermanentJobError
from prx_workers.handlers.prx400_specflow import parse
from prx_workers.handlers.prx447_specbench import engines, handler as h, layout, llm, render, template
from prx_workers.handlers.prx447_specbench.limits import limits

ROOT = Path(__file__).resolve().parents[4]
TEMPLATES = sorted((ROOT / "application/modules/prx400_specflow/config/templates").glob("*.json"))
LIBRARY = [json.loads(p.read_text(encoding="utf-8")) for p in TEMPLATES]
GENERIC = next(t for t in LIBRARY if t["template_id"] == "spec_generic_v1")
FIXTURE = Path(__file__).with_name("fixtures") / "spec_eskd_form1.pdf"


def word(text, x0, y0, x1, y1, conf=95.0, block=1, par=1, line=1):
    return {"text": text, "x0": x0, "y0": y0, "x1": x1, "y1": y1, "conf": conf, "block": block, "par": par, "line": line}


def table_words():
    """Таблица 3 графы × 3 строки; ширина символа ~10 px, графы далеко друг от друга."""
    rows = [("Поз.", "Наименование", "Кол."), ("1", "Болт М6", "8"), ("2", "Гайка М6", "4")]
    out = []
    for r, (pos, name, qty) in enumerate(rows):
        y = 100 + r * 40
        out.append(word(pos, 50, y, 50 + 10 * len(pos), y + 20, block=1, line=r + 1))
        # tesseract psm 3 часто читает графу целиком отдельным блоком — номера блоков «по колонкам».
        first, *rest = name.split(" ")
        out.append(word(first, 200, y, 200 + 10 * len(first), y + 20, block=2, line=r + 1))
        if rest:
            out.append(word(rest[0], 200 + 10 * len(first) + 10, y, 200 + 10 * (len(first) + 1 + len(rest[0])), y + 20, block=2, line=r + 1))
        out.append(word(qty, 600, y, 600 + 10 * len(qty), y + 20, block=3, line=r + 1))
    return out


# --------------------------------------------------------------- layout --

def test_tesseract_tsv_parsing_skips_non_words():
    tsv = "\t".join(["level", "page_num", "block_num", "par_num", "line_num", "word_num", "left", "top", "width", "height", "conf", "text"])
    tsv += "\n1\t1\t0\t0\t0\t0\t0\t0\t1000\t1400\t-1\t"
    tsv += "\n5\t1\t1\t1\t1\t1\t10\t20\t30\t12\t91.5\tПоз."
    tsv += "\n5\t1\t1\t1\t1\t2\t60\t20\t30\t12\t-1\t "
    tsv += "\n5\t1\t1\t1\t1\t3\t90\t20\t30\tx\t90\tbad"
    words = layout.parse_tesseract_tsv(tsv)
    assert words == [{"text": "Поз.", "x0": 10, "y0": 20, "x1": 40, "y1": 32, "conf": 91.5, "block": 1, "par": 1, "line": 1}]
    assert layout.parse_tesseract_tsv("") == [] and layout.parse_tesseract_tsv("garbage\nrow") == []


def test_layout_keeps_columns_as_wide_gaps_and_plain_does_not():
    text, lines = layout.lines_from_words(table_words(), 1000, 1400, "layout")
    rows = text.splitlines()
    assert len(rows) == 3
    assert re.split(r"\s{2,}", rows[1].strip()) == ["1", "Болт М6", "8"]  # пробел внутри ячейки — один
    assert lines[1]["bbox"] == [0.05, round(140 / 1400, 4), 0.61, round(160 / 1400, 4)]
    plain, _ = layout.lines_from_words(table_words(), 1000, 1400, "plain")
    # порядок чтения по блокам tesseract: графа «Наименование» целиком, потом «Кол.» — таблица развалена
    assert plain.splitlines()[0:3] == ["Поз.", "1", "2"]


def test_layout_text_parses_with_prx400_template_and_plain_text_does_not():
    text, _ = layout.lines_from_words(table_words(), 1000, 1400, "layout")
    rows = parse.parse(text, GENERIC)["rows"]
    assert [(r["pos"], r["raw_name"], r["qty"]) for r in rows] == [(1, "Болт М6", 8.0), (2, "Гайка М6", 4.0)]
    single_spaced = "\n".join(" ".join(ln.split()) for ln in text.splitlines())
    with pytest.raises(ValueError):
        parse.parse(single_spaced, GENERIC)  # так сейчас выглядит текст prx400 — графы не делятся


def test_group_lines_tolerates_baseline_jitter():
    ws = [word("A", 0, 100, 10, 120), word("B", 300, 104, 310, 124), word("C", 0, 140, 10, 160)]
    assert [[w["text"] for w in ln] for ln in layout.group_lines(ws)] == [["A", "B"], ["C"]]


def test_pdftotext_bbox_html():
    doc = ('<doc><page width="595.0" height="842.0">'
           '<word xMin="10.0" yMin="20.0" xMax="30.5" yMax="28.0">Болт&amp;Ко</word>'
           '<word xMin="40.0" yMin="20.0" xMax="50.0" yMax="28.0"> </word></page></doc>')
    words, width, height = render.parse_bbox_html(doc)
    assert (width, height) == (595.0, 842.0)
    assert words == [{"text": "Болт&Ко", "x0": 10.0, "y0": 20.0, "x1": 30.5, "y1": 28.0}]


def test_png_size():
    png = b"\x89PNG\r\n\x1a\n" + (13).to_bytes(4, "big") + b"IHDR" + (1600).to_bytes(4, "big") + (2263).to_bytes(4, "big")
    assert render.png_size(png) == (1600, 2263)
    with pytest.raises(PermanentJobError, match="render_unavailable"):
        render.png_size(b"GIF89a" + b"\0" * 30)


# ---------------------------------------------------------- шаблон + trace --

def test_parse_trace_does_not_change_result_and_explains_every_line():
    text, _ = layout.lines_from_words(table_words(), 1000, 1400, "layout")
    text = "ООО Ромашка\n" + text + "\nИтого\nСпецификация"
    plain = parse.parse(text, GENERIC)
    trace: dict = {}
    traced = parse.parse(text, GENERIC, trace)
    assert traced == plain
    kinds = {m["i"]: m["kind"] for m in trace["lines"]}
    assert kinds[0] == "before_header" and kinds[1] == "header"
    assert kinds[2] == "row" and kinds[3] == "row"
    assert trace["header"]["line"] == 1 and trace["header"]["mapping"]["pos"] == 0
    assert all(m["i"] < trace["lines_total"] for m in trace["lines"])


def test_template_apply_maps_rows_to_source_lines_and_pages():
    page1, _ = layout.lines_from_words(table_words(), 1000, 1400, "layout")
    page2 = "  3     Шайба 6                           10"
    out = template.apply([{"page": 2, "text": page2}, {"page": 1, "text": "Спецификация\n" + page1}], LIBRARY, None, 100)
    assert out["error"] is None and out["template"]["id"] == "spec_generic_v1" and out["template"]["how"] == "auto"
    assert [r["pos"] for r in out["rows"]] == [1, 2, 3]
    assert [r["page"] for r in out["rows"]] == [1, 1, 2]
    for row in out["rows"]:
        assert row["lines"] and all(out["trace"][i]["row"] == out["rows"].index(row) for i in row["lines"])
    assert out["header"]["page"] == 1
    chosen = [d for d in out["detection"] if d["chosen"]]
    assert len(chosen) == 1 and chosen[0]["template_id"] == "spec_generic_v1" and "спецификация" in chosen[0]["hits"]
    assert [t["page"] for t in out["trace"]][-1] == 2


def test_template_errors_are_results_not_failures():
    out = template.apply([{"page": 1, "text": "просто текст без таблицы"}], LIBRARY, None, 100)
    assert out["error"] == "template_not_detected" and out["rows"] == [] and out["trace"][0]["kind"] == "unparsed"
    out = template.apply([{"page": 1, "text": "Спецификация\nбез шапки"}], LIBRARY, GENERIC, 100)
    assert out["error"] == "header_not_found" and out["template"]["how"] == "forced"
    assert {t["kind"] for t in out["trace"]} == {"unparsed"}


def test_eskd_fixture_text_layer_diagnosis():
    """Учебная спецификация ЕСКД: как есть (prx400) — 0 строк, с колонками — строки есть."""
    if not FIXTURE.is_file():
        pytest.skip("нет fixtures/spec_eskd_form1.pdf")
    pypdf = pytest.importorskip("pypdf")
    reader = pypdf.PdfReader(str(FIXTURE))
    pages = [{"page": i, "text": p.extract_text() or ""} for i, p in enumerate(reader.pages, 1)]
    as_is = template.apply(pages, LIBRARY, None, 1000)
    assert as_is["rows"] == [] and as_is["error"] == "header_not_found"


# ----------------------------------------------------------------- LLM --

def test_llm_prompt_modes_and_row_normalization():
    hint = llm.columns_hint(GENERIC)
    assert "pos ←" in hint and "item_name ←" in hint
    assert "Таблица — на изображении" in llm.user_prompt("vision", 1, 2, hint, "", "")
    hybrid = llm.user_prompt("hybrid", 2, 2, hint, "1  Болт  8", "кг в примечании")
    assert "Страница 2 из 2" in hybrid and "1  Болт  8" in hybrid and "кг в примечании" in hybrid
    assert "Весь документ" in llm.user_prompt("text", 0, 1, hint, "x", "")
    Row = SimpleNamespace
    rows = llm.normalize_rows([
        Row(pos=None, pos_path="1.2.", level=1, section=" Детали ", raw_name=" Втулка ", code_doc="КБ.01", qty=4.0, unit="шт", unit_price=None, total_price=None),
        Row(pos=5, pos_path="abc", level=99, section="", raw_name="Болт", code_doc="", qty=None, unit="", unit_price=None, total_price=None),
    ], 3)
    assert rows[0]["pos"] == 2 and rows[0]["pos_path"] == "1.2" and rows[0]["section"] == "Детали" and rows[0]["page"] == 3
    assert rows[1]["pos_path"] == "5" and "level" not in rows[1]


@pytest.mark.asyncio
async def test_llm_extract_keeps_raw_answer_and_page_errors(monkeypatch, tmp_path):
    import prx_workers.langchain_llm as lc

    calls = []

    async def fake(schema, messages, timeout=120):
        calls.append(messages)
        if len(calls) == 2:
            raise TimeoutError("slow")
        if len(calls) == 3:
            return {"parsed": None, "raw": "не JSON", "error": "OutputParserException", "usage": {}}
        page = schema(rows=[{"pos": 1, "raw_name": "Болт", "qty": 2, "unit_price": 10, "total_price": 20}])
        return {"parsed": page, "raw": '{"rows": [...]}', "error": None, "usage": {"total_tokens": 42}}

    monkeypatch.setattr(lc, "arun_structured_messages_raw", fake)
    monkeypatch.setattr(lc, "model_name", lambda: "qwen-test")

    async def progress(*_a):
        return None

    ocr = [{"page": p, "text": f"стр {p}"} for p in (1, 2, 3)]
    out = await llm.extract("text", tmp_path / "x.pdf", 3, ocr, GENERIC, " доп ", limits(), progress)
    assert out["model"] == "qwen-test" and out["failed_pages"] == 2 and len(out["rows"]) == 1
    assert [p["error"] for p in out["pages"]] == [None, "TimeoutError", "OutputParserException"]
    assert out["pages"][2]["raw"] == "не JSON" and out["pages"][0]["usage"] == {"total_tokens": 42}
    assert "стр 1" in out["pages"][0]["prompt"]["user"] and "доп" in out["pages"][0]["prompt"]["user"]
    assert out["math"]["row_errors"] == []
    with pytest.raises(PermanentJobError, match="source_missing"):
        await llm.extract("hybrid", tmp_path / "x.pdf", 1, None, None, "", limits(), progress)


# ------------------------------------------------------------ протокол --

def php_failed_codes() -> set[str]:
    src = (ROOT / "application/modules/prx447_specbench/classes/Service/Prx447/Bench.php").read_text(encoding="utf-8")
    block = re.search(r"const FAILED_CODES = \[(.*?)\];", src, re.S).group(1)
    return set(re.findall(r"'([a-z_]+)'", block))


def test_reported_codes_match_php():
    assert h.REPORTED_CODES == php_failed_codes()
    assert not {"lease_lost", "worker_auth", "invalid_attempt", "worker_config"} & h.REPORTED_CODES


def test_limits_shared_with_php(monkeypatch):
    for k in ("PRX447_MAX_PDF_BYTES", "PRX447_MAX_RESULT_BYTES"):
        monkeypatch.delenv(k, raising=False)
    php = (ROOT / "application/modules/prx447_specbench/config/prx447_specbench.php").read_text(encoding="utf-8")
    assert "getenv('PRX447_MAX_PDF_BYTES'), 20 * $mib" in php and limits()["max_pdf_bytes"] == 20 * 1024 ** 2
    assert "getenv('PRX447_MAX_RESULT_BYTES'), 16 * $mib" in php and limits()["max_result_bytes"] == 16 * 1024 ** 2
    monkeypatch.setenv("PRX447_MAX_PDF_BYTES", "5")
    assert limits()["max_pdf_bytes"] == 20 * 1024 ** 2


def test_engine_options_whitelist():
    assert engines.options("tesseract", {"psm": 6, "text_mode": "plain"}) == {"psm": 6, "text_mode": "plain"}
    assert engines.options("pdf_layout", {"psm": 99}) == {}
    for engine, raw in (("magic", {}), ("tesseract", {"psm": 7}), ("tesseract", {"psm": "6"}), ("tesseract", {"text_mode": "x"})):
        with pytest.raises(PermanentJobError, match="bad_payload"):
            engines.options(engine, raw)


def _ctx():
    async def progress(*_a, **_k):
        return None

    return SimpleNamespace(_current_job={"id": 9, "attempts": 1}, config=SimpleNamespace(api_token="t"), progress=progress)


@pytest.fixture
def wire(monkeypatch):
    sent = {"reports": [], "results": [], "pages": []}

    async def report_failure(headers, url, code, **extra):
        sent["reports"].append(code)

    async def download(client, url, path, max_bytes):
        assert url.endswith("/9/file")
        path.write_bytes(b"%PDF-1.4 test")

    async def probe(path, local, limits, text):
        return {"pages": 2, "text_layers": ["Поз. Наименование", ""]}

    async def post_result(client, url, body):
        assert url.endswith("/9/result")
        sent["results"].append(body)

    monkeypatch.setattr(h.job_api, "report_failure", report_failure)
    monkeypatch.setattr(h.job_api, "download_pdf", download)
    monkeypatch.setattr(h.job_api, "post_result", post_result)
    monkeypatch.setattr(h, "probe_pdf", probe)
    monkeypatch.setenv("PRX447_SPECBENCH_API_BASE", "http://php.local/prx447_specbench/worker")
    return sent


@pytest.mark.asyncio
async def test_unknown_kind_reported_once(wire):
    with pytest.raises(PermanentJobError, match="bad_payload"):
        await h.handle(_ctx(), {"kind": "magic"})
    assert wire["reports"] == ["bad_payload"]


@pytest.mark.asyncio
async def test_pages_stage_posts_png_per_page(wire, monkeypatch):
    png = b"\x89PNG\r\n\x1a\n" + (13).to_bytes(4, "big") + b"IHDR" + (800).to_bytes(4, "big") + (1131).to_bytes(4, "big")

    async def fake_render(path, page, width):
        return png

    posted = []

    class Client:
        def __init__(self, *a, **k):
            pass

        async def __aenter__(self):
            return self

        async def __aexit__(self, *a):
            return False

        async def post(self, url, content=None, headers=None):
            posted.append((url, headers["Content-Type"], len(content)))
            return SimpleNamespace(status_code=200, json=lambda: {"page": 1}, headers={}, text="")

    monkeypatch.setattr(render, "render_png", fake_render)
    monkeypatch.setattr(h.httpx, "AsyncClient", Client)
    monkeypatch.setattr(h.job_api, "check", lambda r: r.json())
    out = await h.handle(_ctx(), {"kind": "pages", "stage_id": 3, "run_id": 1, "params": {}})
    assert out["status"] == "done" and [p[0] for p in posted] == [
        "http://php.local/prx447_specbench/worker/9/page/1", "http://php.local/prx447_specbench/worker/9/page/2"]
    body = wire["results"][0]
    assert body["kind"] == "pages" and body["pages_total"] == 2
    assert body["pages"][0] == {"page": 1, "width": 800, "height": 1131, "has_text_layer": True, "text_layer_chars": 17}
    assert body["pages"][1]["has_text_layer"] is False


@pytest.mark.asyncio
async def test_template_stage_reads_source_and_applies_library(wire, monkeypatch):
    text, _ = layout.lines_from_words(table_words(), 1000, 1400, "layout")

    async def source(client, url):
        assert url.endswith("/9")
        return {"engine": "pdf_layout", "pages": [{"page": 1, "text": "Спецификация\n" + text}]}

    monkeypatch.setattr(h, "_source", source)
    await h.handle(_ctx(), {"kind": "template", "params": {}, "templates": LIBRARY})
    body = wire["results"][0]
    assert body["kind"] == "template" and body["source_engine"] == "pdf_layout" and len(body["rows"]) == 2
    with pytest.raises(PermanentJobError, match="template_missing"):
        await h.handle(_ctx(), {"kind": "template", "params": {}})
    assert wire["reports"] == ["template_missing"]


@pytest.mark.asyncio
async def test_result_size_limit(wire, monkeypatch):
    async def recognize(engine, opts, path, pages, lim, progress):
        return {"pages": [{"page": 1, "text": "я" * 600, "lines": []}], "warnings": [], "provider": "x"}

    monkeypatch.setattr(engines, "recognize", recognize)
    monkeypatch.setenv("PRX447_MAX_RESULT_BYTES", str(1024 ** 2))
    await h.handle(_ctx(), {"kind": "ocr", "params": {"engine": "pdf_layout"}})
    assert wire["results"][0]["engine"] == "pdf_layout"
    monkeypatch.setattr(h, "limits", lambda: {**limits(), "max_result_bytes": 1000})
    with pytest.raises(PermanentJobError, match="result_too_large"):
        await h.handle(_ctx(), {"kind": "ocr", "params": {"engine": "pdf_layout"}})
    assert wire["reports"] == ["result_too_large"]


# ------------------------------------------------- шаблон поверх LLM --

ESKD_DRAFT = {
    **GENERIC, "template_id": "eskd_draft",
    "table_rules": {**GENERIC["table_rules"],
                    "skip_line_patterns": ["^разраб", "^пров\\."],
                    "section_patterns": ["^(документация|сборочные единицы|детали|стандартные изделия|прочие изделия|материалы)$"]},
}


def llm_rows():
    return [
        {"pos": None, "pos_path": None, "raw_name": "Детали", "page": 1},
        {"pos": 3, "pos_path": "3", "raw_name": "Крышка", "code_doc": "КБ20.01.00.01", "qty": 1, "unit": "", "page": 1},
        {"pos": 4, "pos_path": "4", "raw_name": "Кронштейн", "qty": 2, "unit": "", "page": 1},
        {"pos": None, "pos_path": None, "raw_name": "Разраб. Иванов И.И.", "page": 1},
        {"pos": 6, "pos_path": "6", "raw_name": "Болт", "qty": 8, "unit": "шт", "page": 2},
    ]


def test_template_on_llm_rows_applies_rules_and_traces_each_row():
    res = template.apply_rows({"kind": "llm", "rows": llm_rows()}, LIBRARY, ESKD_DRAFT, 100)
    assert res["source_kind"] == "llm" and res["template"]["how"] == "forced" and res["error"] is None
    assert [t["kind"] for t in res["trace"]] == ["section", "row", "row", "skip", "row"]
    assert [r["pos_path"] for r in res["rows"]] == ["3", "4", "6"]
    assert res["rows"][0]["section"] == "Детали" and res["rows"][0]["lines"] == [1]
    assert res["rows"][0]["unit"] == GENERIC["table_rules"]["columns"]["unit"].get("default", "")
    assert res["trace"][4]["page"] == 2 and res["trace"][4]["row"] == 2
    assert res["math"]["gaps"], "пропуск позиции 5 виден математикой шаблона"


def test_template_on_llm_rows_generic_rules_expose_what_template_misses():
    # Универсальный шаблон не знает разделов ЕСКД и штампа: стенд показывает это как «потеряна».
    res = template.apply_rows({"kind": "llm", "rows": llm_rows()}, LIBRARY, None, 100)
    assert res["template"] == {"id": "spec_generic_v1", "name": GENERIC.get("template_name", ""), "how": "fallback"}
    assert [t["kind"] for t in res["trace"]] == ["orphan", "row", "row", "orphan", "row"]
    assert template.apply_rows({"rows": llm_rows()}, [], None, 100)["error"] == "template_not_detected"


@pytest.mark.asyncio
async def test_template_stage_dispatches_llm_source(wire, monkeypatch):
    async def source(client, url):
        return {"kind": "llm", "mode": "hybrid", "rows": llm_rows(), "pages": [{"page": 1, "raw": "{}"}]}

    monkeypatch.setattr(h, "_source", source)
    await h.handle(_ctx(), {"kind": "template", "params": {}, "templates": LIBRARY, "template": ESKD_DRAFT})
    body = wire["results"][0]
    assert body["source_kind"] == "llm" and body["source_engine"] == "llm · hybrid" and len(body["rows"]) == 3


@pytest.mark.asyncio
async def test_prx400_engine_reports_provider_code(monkeypatch, tmp_path):
    async def fake_extract(path, *, limits, progress, module=None, provider=None):
        return {"text": "a\n\nb", "provider": "tesseract", "page_texts": ["Поз. Наименование", "1  Болт"], "warnings": []}

    monkeypatch.setattr(engines, "extract_pdf", fake_extract)
    out = await engines._prx400(tmp_path / "x.pdf", limits(), None)  # noqa: SLF001
    assert out["provider"] == "prx400.local" and [p["page"] for p in out["pages"]] == [1, 2]
    assert re.fullmatch(r"[a-z0-9_.-]{1,64}", out["provider"]), "PHP-сводка принимает только код"
