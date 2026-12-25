"""CLI модуля: DXF → результат → XLSX; веб-сервер в воркере не предусмотрен."""
import json

import pytest

from prx_workers.drawing import cli
from prx_workers.drawing.pipeline import analyze_dxf
from prx_workers.drawing.profile import default

from ._synth import series_rc


def test_xlsx_command_writes_workbook(tmp_path, capsys):
    dxf, _ = series_rc(tmp_path)
    result = tmp_path / "result.json"
    result.write_text(json.dumps(analyze_dxf(dxf, "electrical", default()), ensure_ascii=False), encoding="utf-8")
    target = tmp_path / "out" / "result.xlsx"

    assert cli.main(["xlsx", str(result), "--out", str(target)]) == 0

    assert target.read_bytes()[:2] == b"PK"  # XLSX — это zip-контейнер
    assert "xlsx:" in capsys.readouterr().out


def test_serve_command_is_removed():
    # Веб-интерфейс принадлежит PHP-модулю (AGENTS.md): воркер его не поднимает.
    with pytest.raises(SystemExit):
        cli.build_parser().parse_args(["serve"])
