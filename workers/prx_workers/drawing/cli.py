"""CLI модуля чертежей: запуск без PHP и очереди (разработка, отладка, пакетная обработка).

  python -m prx_workers.drawing analyze plan.dxf --kind electrical [--profile p.json] [--out r.json] [--text]
  python -m prx_workers.drawing analyze-pdf sheet.pdf --kind assembly --profile p.json   (нужен LLM воркера)
  python -m prx_workers.drawing validate r.json
  python -m prx_workers.drawing llm-text r.json
  python -m prx_workers.drawing profile-template > profile.json
  python -m prx_workers.drawing calibrate --gt-dir cghd/annotations --dets dets.json [--target 0.98]
  python -m prx_workers.drawing xlsx result.json --out result.xlsx

Коды выхода: 0 — успех; 2 — ошибка разбора (код в stderr); 3 — ошибка профиля.
"""

from __future__ import annotations

import argparse
import asyncio
import json
import sys
from pathlib import Path

from . import calibrate as calib
from . import profile as profile_mod
from . import result as result_mod
from .dxf_reader import DrawingError
from .llm_text import to_llm_text
from .pipeline import analyze_dxf
from .profile import ProfileError


def _load_profile(path: str | None):
    return profile_mod.load(path) if path else profile_mod.default()


def _dump(doc: dict, out: str | None) -> None:
    text = json.dumps(doc, ensure_ascii=False, indent=2) + "\n"
    if out:
        target = Path(out)
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(text, encoding="utf-8")
    else:
        sys.stdout.write(text)


def _cmd_analyze(args) -> int:
    doc = analyze_dxf(args.file, args.kind, _load_profile(args.profile), sheet_no=args.sheet)
    _dump(doc, args.out)
    if args.text:
        sys.stdout.write("\n" + to_llm_text(doc))
    return 0


def _cmd_analyze_pdf(args) -> int:
    from .raster import analyze_pdf_raster
    from .vlm import extract_tile, model_override_notes

    profile = _load_profile(args.profile)
    doc = asyncio.run(analyze_pdf_raster(args.file, args.kind, profile, extract_tile, sheet_no=args.sheet,
                                         notes=model_override_notes(profile)))
    _dump(doc, args.out)
    if args.text:
        sys.stdout.write("\n" + to_llm_text(doc))
    return 0


def _cmd_validate(args) -> int:
    doc = json.loads(Path(args.file).read_text(encoding="utf-8"))
    result_mod.validate(doc)
    sys.stdout.write("valid: drawing-result.v1\n")
    return 0


def _cmd_llm_text(args) -> int:
    doc = json.loads(Path(args.file).read_text(encoding="utf-8"))
    sys.stdout.write(to_llm_text(doc))
    return 0


def _cmd_profile_template(_args) -> int:
    sys.stdout.write(profile_mod.template())
    return 0


def _cmd_xlsx(args) -> int:
    from .export import to_xlsx

    doc = json.loads(Path(args.file).read_text(encoding="utf-8"))
    result_mod.validate(doc)
    target = Path(args.out)
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_bytes(to_xlsx(doc))
    sys.stdout.write(f"xlsx: {target}\n")
    return 0


def _cmd_calibrate(args) -> int:
    dets = json.loads(Path(args.dets).read_text(encoding="utf-8"))
    samples = calib.samples_from_dirs(args.gt_dir, dets)
    report = calib.calibrate(samples, target_precision=args.target, min_auto=args.min_auto)
    _dump(report, args.out)
    return 0


def build_parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(prog="prx_workers.drawing", description="Чтение инженерных чертежей (prx410)")
    sub = p.add_subparsers(dest="command", required=True)

    a = sub.add_parser("analyze", help="DXF → drawing-result.v1 (детерминированно)")
    a.add_argument("file")
    a.add_argument("--kind", required=True, choices=["assembly", "electrical"])
    a.add_argument("--profile")
    a.add_argument("--out")
    a.add_argument("--sheet", type=int, default=1)
    a.add_argument("--text", action="store_true", help="дописать текст для LLM")
    a.set_defaults(func=_cmd_analyze)

    b = sub.add_parser("analyze-pdf", help="PDF-лист → drawing-result.v1 через VLM")
    b.add_argument("file")
    b.add_argument("--kind", required=True, choices=["assembly", "electrical"])
    b.add_argument("--profile")
    b.add_argument("--out")
    b.add_argument("--sheet", type=int, default=1)
    b.add_argument("--text", action="store_true")
    b.set_defaults(func=_cmd_analyze_pdf)

    v = sub.add_parser("validate", help="проверить JSON по контракту")
    v.add_argument("file")
    v.set_defaults(func=_cmd_validate)

    t = sub.add_parser("llm-text", help="текст результата для LLM")
    t.add_argument("file")
    t.set_defaults(func=_cmd_llm_text)

    tp = sub.add_parser("profile-template", help="шаблон профиля разбора (JSON)")
    tp.set_defaults(func=_cmd_profile_template)

    x = sub.add_parser("xlsx", help="результат → XLSX (листы, сущности, связи, предупреждения)")
    x.add_argument("file")
    x.add_argument("--out", required=True)
    x.set_defaults(func=_cmd_xlsx)

    c = sub.add_parser("calibrate", help="порог auto по размеченным листам (VOC)")
    c.add_argument("--gt-dir", required=True)
    c.add_argument("--dets", required=True, help="JSON: {имя_листа: [{label, bbox, confidence}]}")
    c.add_argument("--target", type=float, default=0.98)
    c.add_argument("--min-auto", type=int, default=30)
    c.add_argument("--out")
    c.set_defaults(func=_cmd_calibrate)
    return p


def main(argv: list[str] | None = None) -> int:
    args = build_parser().parse_args(argv)
    try:
        return args.func(args)
    except ProfileError as exc:
        sys.stderr.write(f"profile_invalid: {exc}\n")
        return 3
    except DrawingError as exc:
        sys.stderr.write(f"{exc.code}\n")
        return 2
