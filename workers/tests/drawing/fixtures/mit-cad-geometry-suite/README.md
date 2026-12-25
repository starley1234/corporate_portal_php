# Фикстуры DXF: OnlineCADTools cad-geometry-test-suite

Источник: https://github.com/Coreyk888/cad-geometry-test-suite (коммит HEAD на 25.12.2026).
Лицензия: MIT (файл LICENSE в этой папке). Скопированы DXF-файлы, `expected.json` (эталонные длины по слоям, число открытых
контуров и т. п.) и `manifest.json` (SHA-256 и `absolute_tolerance` = 5e-6 мм).
Полный набор STEP/JWW не включён: он вне области модуля.
Используется в `test_dxf_reader.py` как внешний эталон для ридера DXF.
