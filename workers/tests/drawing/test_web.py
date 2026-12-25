"""Веб-интерфейс модуля: настоящий HTTP-сервер на свободном порту, без подмен разбора.

Проверяем: страница и API отдают то, что обещают; ошибки — стабильные коды; загрузка DXF
даёт валидный результат; XLSX не исполняет формулы из текста чертежа.
"""

import io
import json
import threading
import urllib.error
import urllib.request
import uuid
from pathlib import Path

import pytest

pytest.importorskip("ezdxf")
pytest.importorskip("openpyxl")

from prx_workers.drawing import result as result_mod  # noqa: E402
from prx_workers.drawing import web  # noqa: E402

FIX = Path(__file__).parent / "fixtures" / "mit-cad-geometry-suite"


@pytest.fixture(scope="module")
def base():
    server = web.make_server("127.0.0.1", 0)
    t = threading.Thread(target=server.serve_forever, daemon=True)
    t.start()
    yield f"http://127.0.0.1:{server.server_address[1]}"
    server.shutdown()
    server.server_close()


def _req(url, data=None, headers=None, method=None):
    req = urllib.request.Request(url, data=data, headers=headers or {}, method=method)
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            return r.status, r.headers, r.read()
    except urllib.error.HTTPError as exc:
        return exc.code, exc.headers, exc.read()


def _multipart(fields: dict, files: dict):
    boundary = uuid.uuid4().hex
    out = io.BytesIO()
    for k, v in fields.items():
        out.write(f"--{boundary}\r\nContent-Disposition: form-data; name=\"{k}\"\r\n\r\n{v}\r\n".encode())
    for k, (name, data) in files.items():
        out.write(f"--{boundary}\r\nContent-Disposition: form-data; name=\"{k}\"; filename=\"{name}\"\r\n"
                  f"Content-Type: application/octet-stream\r\n\r\n".encode())
        out.write(data + b"\r\n")
    out.write(f"--{boundary}--\r\n".encode())
    return out.getvalue(), f"multipart/form-data; boundary={boundary}"


def test_index_page_is_html_with_relative_api_only(base):
    status, headers, body = _req(base + "/")
    assert status == 200 and headers["Content-Type"].startswith("text/html")
    text = body.decode("utf-8")
    assert "Чтение чертежей" in text
    assert "localhost" not in text and "127.0.0.1" not in text  # браузер не ходит на чужие адреса
    assert "api/analyze" in text and "/api/analyze" not in text


def test_profile_template_matches_dataclass_defaults(base):
    status, _, body = _req(base + "/api/profile/template")
    data = json.loads(body)
    assert status == 200 and data["ok"] is True
    assert data["profile"]["snap_mm"] == 0.5 and data["profile"]["thresholds"]["auto_confidence"] == 0.85


def test_profile_check_accepts_and_rejects(base):
    good = json.dumps({"profile": {"snap_mm": 0.2}}).encode()
    status, _, body = _req(base + "/api/profile/check", good, {"Content-Type": "application/json"})
    assert status == 200 and json.loads(body)["profile"]["snap_mm"] == 0.2

    bad = json.dumps({"profile": {"snap_mm": 99}}).encode()
    status, _, body = _req(base + "/api/profile/check", bad, {"Content-Type": "application/json"})
    out = json.loads(body)
    assert status == 400 and out["error"] == "profile_invalid" and "snap_mm" in out["message"]

    unknown = json.dumps({"profile": {"nope": 1}}).encode()
    status, _, body = _req(base + "/api/profile/check", unknown, {"Content-Type": "application/json"})
    assert status == 400 and json.loads(body)["error"] == "profile_invalid"


def test_analyze_dxf_returns_valid_result_and_llm_text(base):
    body, ctype = _multipart({"kind": "electrical", "profile": ""},
                             {"file": ("closed_rectangle.dxf", (FIX / "closed_rectangle.dxf").read_bytes())})
    status, _, raw = _req(base + "/api/analyze", body, {"Content-Type": ctype})
    data = json.loads(raw)
    assert status == 200 and data["ok"] is True
    result_mod.validate(data["result"])
    assert data["result"]["kind"] == "electrical" and data["result"]["source"]["format"] == "dxf"
    assert isinstance(data["llm_text"], str) and data["llm_text"]


def test_analyze_errors_have_stable_codes(base):
    def post(fields, files, expect_status, code):
        body, ctype = _multipart(fields, files)
        status, _, raw = _req(base + "/api/analyze", body, {"Content-Type": ctype})
        data = json.loads(raw)
        assert status == expect_status and data["error"] == code, (status, data)

    dxf = (FIX / "closed_rectangle.dxf").read_bytes()
    post({"kind": "gears"}, {"file": ("a.dxf", dxf)}, 400, "kind_invalid")
    post({"kind": "electrical"}, {"file": ("a.txt", b"hello")}, 400, "unsupported_file_type")
    post({"kind": "electrical"}, {"file": ("a.dxf", b"\x00garbage\xff" * 20)}, 400, "invalid_dxf")
    post({"kind": "electrical", "profile": "{not json"}, {"file": ("a.dxf", dxf)}, 400, "profile_invalid")
    post({"kind": "electrical"}, {}, 400, "file_missing")


def test_analyze_requires_multipart(base):
    status, _, raw = _req(base + "/api/analyze", b"{}", {"Content-Type": "application/json"})
    assert status == 415 and json.loads(raw)["error"] == "multipart_required"


def test_unknown_route_is_404(base):
    status, _, raw = _req(base + "/api/nope")
    assert status == 404 and json.loads(raw)["error"] == "not_found"


def test_xlsx_export_is_a_workbook_and_neutralises_formulas(base):
    doc = json.loads((Path(web.__file__).with_name("schema") / "drawing-result.v1.example.json").read_text("utf-8"))
    doc["entities"][0]["label"] = "=HYPERLINK(\"http://evil\")"
    status, headers, raw = _req(base + "/api/export/xlsx", json.dumps(doc).encode(),
                                {"Content-Type": "application/json"})
    assert status == 200 and raw[:2] == b"PK"
    assert "attachment" in headers["Content-Disposition"]
    import openpyxl

    wb = openpyxl.load_workbook(io.BytesIO(raw))
    cell = wb["Сущности"]["C2"]
    assert cell.data_type == "s" and cell.value.startswith("'=")


def test_xlsx_export_rejects_invalid_result(base):
    status, _, raw = _req(base + "/api/export/xlsx", b'{"schema":"x"}', {"Content-Type": "application/json"})
    assert status == 400 and json.loads(raw)["error"] == "result_invalid"
