/* План проекта: ход обработки, фильтр строк, карточка ячейки с источником. Проверки — на сервере. */
(() => {
    'use strict';

    document.querySelectorAll('[data-prx407-submit]').forEach((form) => {
        form.addEventListener('submit', () => {
            const button = form.querySelector('[type="submit"]');
            if (button) button.disabled = true;
        });
    });
    // Слишком большой запрос сервер отбрасывает целиком: предупреждаем до отправки.
    document.querySelectorAll('[data-max-bytes]').forEach((input) => {
        input.addEventListener('change', () => {
            const total = [...input.files].reduce((sum, file) => sum + file.size, 0);
            input.setCustomValidity(total > Number(input.dataset.maxBytes) ? input.dataset.maxText : '');
            input.reportValidity();
        });
    });
    window.addEventListener('pageshow', () => {
        document.querySelectorAll('[data-prx407-submit] [type="submit"]').forEach((button) => { button.disabled = false; });
    });
    const pending = document.querySelector('[data-prx407-pending]');
    if (pending) {
        let stage = '';
        const poll = async () => {
            try {
                const response = await fetch(pending.dataset.prx407Pending, { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' });
                if ([401, 403, 404].includes(response.status)) return;
                if (response.ok) {
                    const data = await response.json();
                    // Смена этапа меняет заголовок и список файлов: проще взять готовую страницу.
                    if ((stage && data.status !== stage) || !['ingest', 'facts', 'fill'].includes(data.status)) {
                        window.location.reload();
                        return;
                    }
                    stage = data.status;
                    Object.entries(data.steps).forEach(([kind, step]) => {
                        const done = step.done + step.failed;
                        const bar = pending.querySelector(`[data-prx407-bar="${kind}"]`);
                        const count = pending.querySelector(`[data-prx407-count="${kind}"]`);
                        if (bar) { bar.max = Math.max(1, step.total); bar.value = done; }
                        if (count) count.textContent = step.total ? `${done} из ${step.total}` : '—';
                    });
                }
            } catch (_error) {
                // Сбой сети план не меняет: спросим ещё раз.
            }
            window.setTimeout(poll, 2500);
        };
        window.setTimeout(poll, 1500);
    }

    const table = document.querySelector('[data-prx407-table]');
    if (!table) return;
    const rows = [...table.querySelectorAll('tbody tr')];
    const byKey = new Map(rows.map((row) => [row.dataset.key, row]));
    const buttons = [...document.querySelectorAll('[data-prx407-filter]')];

    // Строка видна вместе с разделами, в которых она лежит: иначе непонятно, чей это пункт.
    const show = (filter) => {
        const visible = new Set();
        rows.forEach((row) => {
            if (filter !== 'all' && !row.dataset.tags.split(' ').includes(filter)) return;
            for (let node = row; node && !visible.has(node); node = byKey.get(node.dataset.parent)) visible.add(node);
        });
        rows.forEach((row) => { row.hidden = !visible.has(row); });
        buttons.forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.prx407Filter === filter)));
        try { window.sessionStorage.setItem('prx407-filter', filter); } catch (_error) { /* хранилище закрыто */ }
    };
    buttons.forEach((button) => button.addEventListener('click', () => show(button.dataset.prx407Filter)));

    const target = window.location.hash ? document.getElementById(window.location.hash.slice(1)) : null;
    let filter = buttons.find((button) => button.getAttribute('aria-pressed') === 'true').dataset.prx407Filter;
    if (target) {
        // После правки остаёмся на том же месте, даже если строка ушла из выбранного списка.
        try { filter = window.sessionStorage.getItem('prx407-filter') || filter; } catch (_error) { /* хранилище закрыто */ }
        if (!buttons.some((button) => button.dataset.prx407Filter === filter)) filter = 'all';
    }
    show(filter);
    if (target) {
        for (let node = target; node; node = byKey.get(node.dataset.parent)) node.hidden = false;
        target.scrollIntoView({ block: 'center' });
    }

    const dialog = document.querySelector('[data-prx407-dialog]');
    const slot = (name) => dialog.querySelector(`[data-slot="${name}"]`);
    const units = { norm_hour: 'н.час', machine_hour: 'маш.час', kilo_rub: 'тыс. руб.', ratio: '%' };
    table.addEventListener('click', (event) => {
        const button = event.target.closest('[data-prx407-cell]');
        if (!button) return;
        const row = button.closest('tr');
        const cell = JSON.parse(button.dataset.prx407Cell);
        const excluded = row.dataset.excluded === '1';
        slot('title').textContent = `${row.dataset.title} — ${cell.name}`;
        slot('state').textContent = [cell.label, cell.reason, cell.source && `в документе: ${cell.source}${cell.rule ? ', пересчитано' : ''}`].filter(Boolean).join(' · ');
        slot('evidence').replaceChildren(...cell.evidence.map((item) => {
            const block = document.createElement('blockquote');
            block.className = 'rounded-lg border-l-4 border-gray-300 bg-gray-50 p-3 dark:border-gray-600 dark:bg-gray-900/40';
            const quote = document.createElement('p');
            quote.textContent = `«${item.quote}»`;
            const source = document.createElement('footer');
            source.className = 'prx-hint mt-1';
            source.textContent = `${item.file}, ${item.place}${item.verified ? '' : ' · цитата в документе не найдена'}`;
            block.append(quote, source);
            return block;
        }));
        const form = dialog.querySelector('[data-prx407-edit]');
        if (form) {
            form.elements.row.value = row.dataset.key;
            form.elements.column.value = cell.column;
            form.elements.unit.value = row.dataset.unit;
            form.elements.value.value = cell.value;
            form.elements.executor.value = row.dataset.executor;
            slot('unit').textContent = units[row.dataset.unit] ? `, ${units[row.dataset.unit]}` : '';
            slot('accept').hidden = !(cell.state === 'needs_review' && cell.value !== '');
            slot('exclude').hidden = excluded;
            slot('include').hidden = !excluded;
            slot('value').hidden = excluded;
            slot('save').hidden = excluded;
        }
        dialog.showModal();
        if (form && !excluded) form.elements.value.select();
    });
})();
