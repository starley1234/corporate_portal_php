"""Запуск: python -m prx_workers.drawing <команда> …"""

import sys

from .cli import main

if __name__ == "__main__":
    sys.exit(main())
