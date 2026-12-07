"""prx451: кастомные правила Presidio компилируются и ведут себя по своим примерам.

Presidio исполняет ad_hoc_recognizers модулем `regex` с флагами запроса
IGNORECASE | DOTALL | MULTILINE. Тест повторяет эти условия: если `regex`
не установлен, берётся stdlib `re` (синтаксис правил совместим с обоими).
PCRE-сторону (то, что увидит PHP) проверяет tests/Contracts/prx451_detection.php.
"""
import json
import pathlib
import unittest

try:  # как в presidio_analyzer.pattern_recognizer
    import regex as re  # type: ignore
except ImportError:  # pragma: no cover - зависит от окружения
    import re  # type: ignore

ROOT = pathlib.Path(__file__).resolve().parents[2]
RULES = ROOT / 'application/modules/prx451_data_detection/rules/recognizers.json'
FLAGS = re.IGNORECASE | re.DOTALL | re.MULTILINE
CATEGORIES = {'credentials', 'tokens', 'api_keys', 'personal_data', 'financial', 'network'}


def load():
    return json.loads(RULES.read_text(encoding='utf-8'))


class Prx451RulesTest(unittest.TestCase):
    def test_schema(self):
        doc = load()
        self.assertEqual(1, doc['version'])
        ids, entities = set(), set()
        for rule in doc['rules']:
            self.assertRegex(rule['id'], r'^[a-z][a-z0-9_]{1,40}$')
            self.assertEqual('PRX451_' + rule['id'].upper(), rule['entity'])
            self.assertNotIn(rule['id'], ids)
            self.assertNotIn(rule['entity'], entities)
            ids.add(rule['id'])
            entities.add(rule['entity'])
            self.assertIn(rule['category'], CATEGORIES, rule['id'])
            self.assertRegex(rule['type'], r'^[a-z][a-z0-9_]{1,40}$')
            self.assertTrue(rule['patterns'], rule['id'])
            for pattern in rule['patterns']:
                self.assertTrue(0 < pattern['score'] <= 1, rule['id'])
                self.assertRegex(pattern['name'], r'^[a-z0-9_]{1,40}$')
            self.assertTrue(rule['examples']['match'], rule['id'] + ': нужен хотя бы один пример')
            for word in rule.get('context', []):
                self.assertEqual(word, word.lower(), 'context-слова Presidio сравнивает в нижнем регистре')

    def test_no_bare_dot(self):
        """При DOTALL '.' захватывает переносы строк — правила используют явные классы."""
        for rule in load()['rules']:
            for pattern in rule['patterns']:
                stripped = re.sub(r'\\.', '', pattern['regex'])
                stripped = re.sub(r'\[[^\]]*\]', '', stripped)
                self.assertNotIn('.', stripped, f"{rule['id']}/{pattern['name']}: голая точка")

    def test_examples(self):
        for rule in load()['rules']:
            compiled = [re.compile(p['regex'], FLAGS) for p in rule['patterns']]
            for text, value in rule['examples']['match']:
                found = [m.group(0) for c in compiled for m in c.finditer(text)]
                self.assertIn(value, found, f"{rule['id']}: {text!r} → {found!r}")
            for text in rule['examples'].get('no_match', []):
                found = [m.group(0) for c in compiled for m in c.finditer(text)]
                self.assertEqual([], found, f"{rule['id']}: ложное срабатывание на {text!r}")

    def test_linear_on_hostile_input(self):
        """Длинные base64-подобные строки и повторы не вызывают катастрофического перебора."""
        import time
        hostile = [
            'a' * 50000,
            ('password' * 3000),
            ('A1' * 30000) + '=',
            ('x=' * 20000),
            ('-' * 20000),
            ('1.' * 20000),
        ]
        for rule in load()['rules']:
            for pattern in rule['patterns']:
                compiled = re.compile(pattern['regex'], FLAGS)
                for text in hostile:
                    started = time.perf_counter()
                    for _ in compiled.finditer(text):
                        pass
                    spent = time.perf_counter() - started
                    self.assertLess(spent, 2.0, f"{rule['id']}/{pattern['name']}: {spent:.2f}s")


if __name__ == '__main__':
    unittest.main()
