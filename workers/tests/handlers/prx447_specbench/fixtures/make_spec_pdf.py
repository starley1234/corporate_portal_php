"""Генератор учебной спецификации ЕСКД (форма 1, ГОСТ 2.106) для стенда prx447.

Не зависимость воркера: нужен reportlab и шрифт DejaVu. Результат
(spec_eskd_form1.pdf) лежит рядом и используется тестами и для ручной пробы
стенда. Типичные трудности настоящих спецификаций воспроизведены специально:
нет слова «Спецификация» (якоря универсального шаблона не срабатывают), графа
«Обозначение», разделы без номера, пустые графы «Формат»/«Зона»,
многострочные наименования, количество в кг в графе «Примечание», штамп внизу,
лист-продолжение с повторной шапкой.

    python make_spec_pdf.py [выходной.pdf]
"""
import sys
from pathlib import Path

from reportlab.lib.pagesizes import A4
from reportlab.lib.units import mm
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.pdfgen import canvas

FONT = "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf"
# Графы формы 1 (мм): Формат, Зона, Поз., Обозначение, Наименование, Кол., Примечание.
COLS = [6, 6, 8, 70, 63, 10, 22]
HEAD = ["Формат", "Зона", "Поз.", "Обозначение", "Наименование", "Кол.", "Приме-\nчание"]
ROW_H = 8 * mm

PAGE1 = [
    ("section", "Документация"),
    ("A4", "", "", "КБ20.01.00.00 СБ", "Сборочный чертеж", "", ""),
    ("A4", "", "", "КБ20.01.00.00 ПЭ3", "Перечень элементов", "", ""),
    ("section", "Сборочные единицы"),
    ("A3", "", "1", "КБ20.01.01.00", "Плата управления", "1", ""),
    ("A3", "", "2", "КБ20.01.02.00", "Корпус в сборе", "1", ""),
    ("section", "Детали"),
    ("A4", "", "3", "КБ20.01.00.01", "Крышка", "1", ""),
    ("A4", "", "4", "КБ20.01.00.02", "Кронштейн", "2", ""),
    ("БЧ", "", "5", "КБ20.01.00.03", "Втулка", "4", ""),
    ("section", "Стандартные изделия"),
    ("", "", "6", "", "Болт М6-6gх20.58.019", "8", ""),
    ("", "", "", "", "ГОСТ 7798-70", "", ""),
    ("", "", "7", "", "Гайка М6-6Н.5.019 ГОСТ 5915-70", "8", ""),
    ("", "", "8", "", "Шайба 6.65Г.019 ГОСТ 6402-70", "8", ""),
    ("section", "Прочие изделия"),
    ("", "", "9", "", "Резистор С2-33Н-0,25-10 кОм", "6", "R1-R6"),
    ("", "", "", "", "±5%-А-Д-В ОЖО.467.093 ТУ", "", ""),
    ("", "", "10", "", "Конденсатор К10-17б-Н50-0,1 мкФ", "12", "C1-C12"),
    ("", "", "11", "", "Микросхема К1554ЛА3", "2", "DD1, DD2"),
]
PAGE2 = [
    ("", "", "12", "", "Диод КД522Б", "4", "VD1-VD4"),
    ("", "", "13", "", "Светодиод АЛ307БМ", "1", "HL1"),
    ("", "", "14", "", "Вилка СНП59-64/94х9В-23-В", "1", "XP1"),
    ("", "", "15", "", "Предохранитель ВП1-1-2А", "1", "FU1"),
    ("section", "Материалы"),
    ("", "", "16", "", "Припой ПОС 61 ГОСТ 21931-76", "", "0,05 кг"),
    ("", "", "17", "", "Флюс ФКСп ОСТ 4.ГО.033.200", "", "0,01 кг"),
    ("", "", "18", "", "Лак УР-231 ТУ 6-21-14-90", "", "0,02 кг"),
]


def frame(c, x0, top):
    c.setLineWidth(0.6)
    xs = [x0]
    for w in COLS:
        xs.append(xs[-1] + w * mm)
    return xs


def header(c, xs, y):
    c.setFont("DejaVu", 7.5)
    c.line(xs[0], y, xs[-1], y)
    c.line(xs[0], y - 15 * mm, xs[-1], y - 15 * mm)
    for i, title in enumerate(HEAD):
        parts = title.split("\n")
        for j, part in enumerate(parts):
            c.drawCentredString((xs[i] + xs[i + 1]) / 2, y - 7 * mm - j * 3.2 * mm + (len(parts) - 1) * 1.6 * mm, part)
    return y - 15 * mm


def rows(c, xs, y, items, bottom):
    c.setFont("DejaVu", 9)
    for item in items:
        c.line(xs[0], y - ROW_H, xs[-1], y - ROW_H)
        base = y - ROW_H + 2.6 * mm
        if item[0] == "section":
            c.drawCentredString((xs[4] + xs[5]) / 2, base, item[1])
        else:
            for i, value in enumerate(item):
                if not value:
                    continue
                if i in (0, 1, 2, 5):
                    c.drawCentredString((xs[i] + xs[i + 1]) / 2, base, value)
                else:
                    c.drawString(xs[i] + 1.5 * mm, base, value)
        y -= ROW_H
    while y - ROW_H > bottom:  # пустые строки формы до штампа
        c.line(xs[0], y - ROW_H, xs[-1], y - ROW_H)
        y -= ROW_H
    return y


def stamp(c, x0, x1, bottom, first, sheet, sheets):
    c.setFont("DejaVu", 7)
    h = 40 * mm if first else 15 * mm
    c.rect(x0, bottom - h, x1 - x0, h)
    c.drawString(x0 + 2 * mm, bottom - 5 * mm, "Изм.  Лист    № докум.     Подп.    Дата")
    c.setFont("DejaVu", 12)
    c.drawCentredString(x0 + 120 * mm, bottom - (12 if first else 9) * mm, "КБ20.01.00.00 СП")
    c.setFont("DejaVu", 7)
    if first:
        c.drawString(x0 + 2 * mm, bottom - 14 * mm, "Разраб.   Иванов И.И.")
        c.drawString(x0 + 2 * mm, bottom - 19 * mm, "Пров.     Петров П.П.")
        c.drawString(x0 + 2 * mm, bottom - 29 * mm, "Н. контр. Сидоров С.С.")
        c.drawString(x0 + 2 * mm, bottom - 34 * mm, "Утв.      Кузнецов К.К.")
        c.setFont("DejaVu", 10)
        c.drawCentredString(x0 + 105 * mm, bottom - 25 * mm, "Блок питания")
        c.setFont("DejaVu", 7)
        c.drawString(x0 + 140 * mm, bottom - 20 * mm, f"Лит.      Лист {sheet}     Листов {sheets}")
        c.setFont("DejaVu", 9)
        c.drawCentredString(x0 + 160 * mm, bottom - 32 * mm, "ООО «Прибор»")
    else:
        c.drawString(x0 + 165 * mm, bottom - 9 * mm, f"Лист {sheet}")
    c.setFont("DejaVu", 7)
    c.drawString(x0 + 60 * mm, 4 * mm, "Копировал                          Формат A4")


def build(out: Path) -> None:
    pdfmetrics.registerFont(TTFont("DejaVu", FONT))
    c = canvas.Canvas(str(out), pagesize=A4)
    c.setTitle("КБ20.01.00.00 СП")
    w, h = A4
    x0, top = 20 * mm, h - 10 * mm
    for sheet, items in enumerate([PAGE1, PAGE2], 1):
        xs = frame(c, x0, top)
        bottom = (10 + 40) * mm if sheet == 1 else (10 + 15) * mm
        y = header(c, xs, top)
        y = rows(c, xs, y, items, bottom)
        for x in xs:
            c.line(x, top, x, bottom)
        stamp(c, xs[0], xs[-1], bottom, sheet == 1, sheet, 2)
        c.showPage()
    c.save()


if __name__ == "__main__":
    target = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(__file__).with_name("spec_eskd_form1.pdf")
    build(target)
    print(target)
