from __future__ import annotations

import pytest
from pydantic import ValidationError

from prx_workers.handlers.prx304_learning.handler import (
    QuestionSet, extract_docx, validate_generated,
)
from prx_workers.base import PermanentJobError


def test_docx_extracts_paragraphs_and_tables():
    from docx import Document
    from io import BytesIO

    doc = Document()
    doc.add_paragraph("Правила безопасности")
    table = doc.add_table(rows=1, cols=2)
    table.cell(0, 0).text = "Сотрудник"
    table.cell(0, 1).text = "Носит каску"
    stream = BytesIO()
    doc.save(stream)
    text = extract_docx(stream.getvalue())
    assert "Правила безопасности" in text
    assert "Сотрудник | Носит каску" in text


def test_invalid_docx_is_rejected():
    with pytest.raises(PermanentJobError):
        extract_docx(b"not a Word file")


def test_answer_index_is_converted_to_answer_text():
    result = validate_generated({"questions": [{
        "question": "Что требуется?", "options": ["Каска", "Кепка", "Ничего"],
        "correct_option": 1, "explanation": "Требование указано в источнике",
    }]}, 1)
    assert result["questions"][0]["answer"] == "Каска"


@pytest.mark.parametrize("index", [0, 4, True])
def test_invalid_correct_option_rejected(index):
    with pytest.raises(PermanentJobError):
        validate_generated({"questions": [{
            "question": "Что?", "options": ["A", "B", "C"],
            "correct_option": index,
        }]}, 1)


def test_wrong_question_count_rejected():
    with pytest.raises(PermanentJobError):
        validate_generated({"questions": []}, 1)


def test_structured_question_schema_requires_key_fields():
    with pytest.raises(ValidationError):
        QuestionSet.model_validate({"questions": [{"question": "Вопрос"}]})
