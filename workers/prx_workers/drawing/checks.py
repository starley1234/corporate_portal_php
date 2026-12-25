"""Статус сущности: правило порогов из дизайна (раздел 6).

  * DXF — геометрия точная → auto без вероятностного порога;
  * VLM: уверенность < drop → сущность отбрасывается (только счётчик);
  * VLM: уверенность ≥ auto И все применимые проверки пройдены → auto;
  * иначе → review (оператор подтверждает).

Проверки VLM: `format_valid` (обозначение соответствует шаблону),
`cross_tile_confirmed` (сущность подтверждена вторым тайлом; обязательна,
если сущность лежит у границы тайла внутри перекрытия).
"""

from __future__ import annotations

from .profile import Profile


def decide(source: str, model_confidence: float, *, format_ok: bool, cross_ok: bool,
           profile: Profile) -> tuple[str | None, bool]:
    """Возвращает (status, dropped): status=None при отбрасывании."""
    if source == "dxf":
        return "auto", False
    t = profile.thresholds
    if model_confidence < t.drop_confidence:
        return None, True
    if model_confidence >= t.auto_confidence and format_ok and cross_ok:
        return "auto", False
    return "review", False


def passed_checks(*, format_ok: bool, cross_confirmed: bool, geometry_exact: bool = False,
                  text_layer_match: bool = False) -> list[str]:
    out: list[str] = []
    if geometry_exact:
        out.append("geometry_exact")
    if format_ok:
        out.append("format_valid")
    if cross_confirmed:
        out.append("cross_tile_confirmed")
    if text_layer_match:
        out.append("text_layer_match")
    return out
