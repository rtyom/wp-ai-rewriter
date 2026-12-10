(function () {
    'use strict';
    // Shared pure selection rules, also exercised by the standalone tests.
    function cost(model, input, output) {
        if (model.input === null || model.output === null) return null;
        return model.type === 'text' ? (model.input * input + model.output * output) / 1000000 : model.output;
    }
    function compare(mode, input, output) {
        return function (a, b) {
            if (mode === 'name') return a.id.localeCompare(b.id);
            if (mode === 'cheap') {
                const ac = cost(a, input, output), bc = cost(b, input, output);
                const delta = (ac === null ? Infinity : ac) - (bc === null ? Infinity : bc);
                if (delta && !Number.isNaN(delta)) return delta;
            }
            const rank = (b.rank || 0) - (a.rank || 0);
            if (rank) return rank;
            const av = (a.id.match(/^gpt-(?:image-)?([0-9.]+)/) || ['', ''])[1].split('.').map(Number);
            const bv = (b.id.match(/^gpt-(?:image-)?([0-9.]+)/) || ['', ''])[1].split('.').map(Number);
            for (let i = 0; i < Math.max(av.length, bv.length); i++) {
                const delta = (bv[i] || 0) - (av[i] || 0);
                if (delta) return delta;
            }
            return a.id.localeCompare(b.id);
        };
    }
    function candidates(models, type, filter) {
        return models.filter(m => m.type === type && m.supported && m.available === true &&
            (filter === 'all' || m.generation === 'current'));
    }
    function priceStatus(model) {
        if (!model.price_origin) return 'Цена не проверена' + (model.price_error ? '. ' + model.price_error : '');
        let label = (model.price_origin === 'live' ? 'Цены OpenAI: ' : 'Резервные цены плагина: ') + model.price_checked;
        if (model.price_stale && model.price_origin === 'live') label += ' (старше двух суток)';
        if (model.price_error) label += '. Проверка ' + model.price_attempted + ': ' + model.price_error + ' Сохранена прежняя цена.';
        return label;
    }
    async function updateCatalog(initial, request, progress, receive) {
        let current = initial;
        let listError = null;
        progress('Проверка доступных моделей…');
        try {
            const result = await request('ai_refresh_model_catalog');
            const next = result.success ? result.data : result.data && result.data.catalog;
            if (!next || !Array.isArray(next.models)) throw new Error('Некорректный ответ списка моделей.');
            current = next;
            receive(current);
            if (!result.success) listError = result.data.message || 'Не удалось обновить список моделей.';
        } catch (error) { listError = 'Не удалось обновить список; используется сохранённый каталог.'; }
        const ids = current.refresh_ids || [];
        let failed = 0;
        for (let index = 0; index < ids.length; index++) {
            progress('Проверка моделей и цен ' + (index + 1) + '/' + ids.length + ': ' + ids[index] + '…');
            try {
                const result = await request('ai_refresh_model_details', ids[index]);
                if (!result || !result.data || !result.data.catalog || !Array.isArray(result.data.catalog.models)) throw new Error('Invalid catalog response');
                current = result.data.catalog;
                receive(current);
                if (!result.success) failed++;
            } catch (error) { failed++; }
        }
        return {catalog: current, total: ids.length, failed, listError};
    }
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {cost, compare, candidates, priceStatus, updateCatalog};
        return;
    }
    if (typeof AIModelCatalog === 'undefined') return;
    let catalog = AIModelCatalog.catalog;
    const pickers = Array.from(document.querySelectorAll('.ai-model-picker'));
    const status = document.getElementById('ai-catalog-status');
    const refresh = document.getElementById('ai-refresh-models');
    const priceStatusNode = document.getElementById('ai-price-status');
    let pricesUpdating = false;
    function element(tag, value) {
        const node = document.createElement(tag);
        if (value !== undefined) node.textContent = value;
        return node;
    }
    function availability(m) {
        if (m.available === null) return 'Не проверена';
        return m.available ? 'Есть в списке API' : 'Нет в списке API';
    }
    function price(value) { return value === null ? 'Нет данных' : '$' + value.toLocaleString('ru-RU', {maximumFractionDigits: 6}); }
    function counts(picker) {
        function count(selector, fallback, max) {
            const field = picker.querySelector(selector);
            return field ? Math.min(max, Math.max(1, Number(field.value) || fallback)) : fallback;
        }
        return [count('[data-input-tokens]', 2000, 1000000), count('[data-output-tokens]', 1000, 128000)];
    }
    function imageOptions() {
        const select = document.getElementById('ai_image_model');
        const model = catalog.models.find(m => m.id === select.value && m.type === 'image');
        const quality = document.querySelector('[name="ai_image_quality"]');
        if (!quality || !model || !model.qualities) return;
        Array.from(quality.options).forEach(o => { o.disabled = !model.qualities.includes(o.value); });
        quality.setCustomValidity(model.qualities.includes(quality.value) ? '' : 'Выберите качество, поддерживаемое этой моделью.');
        const size = document.querySelector('[name="ai_image_size"]');
        if (size && model.sizes) {
            Array.from(size.options).forEach(o => { o.disabled = !model.sizes.includes(o.value); });
            size.setCustomValidity(model.sizes.includes(size.value) ? '' : 'Выберите размер, поддерживаемый этой моделью.');
        }
    }
    function render(picker, rebuild) {
        const type = picker.dataset.type;
        const select = picker.querySelector('select[name]');
        const filter = picker.querySelector('[data-filter]').value;
        const mode = picker.querySelector('[data-sort]').value;
        const [input, output] = counts(picker);
        const models = catalog.models.filter(m => m.type === type);
        if (rebuild) {
            const saved = select.value;
            select.replaceChildren();
            models.forEach(m => {
                const option = element('option', m.id + ' — ' + availability(m) + (!m.supported ? '; совместимость не проверена' : ''));
                option.value = m.id;
                option.disabled = m.id !== saved && (!m.supported || m.available === false);
                select.append(option);
            });
            select.value = saved;
        }
        const body = picker.querySelector('tbody');
        body.replaceChildren();
        const shown = models.filter(m => filter === 'all' || m.generation === 'current' || m.id === select.value)
            .sort(compare(mode, input, output));
        shown.forEach(m => {
            const row = element('tr');
            const name = element('td');
            const button = element('button', (m.id === select.value ? '✓ ' : '') + m.id);
            button.type = 'button';
            button.className = 'button-link';
            button.disabled = !m.supported || m.available === false;
            button.addEventListener('click', () => {
                select.value = m.id;
                select.dispatchEvent(new Event('change', {bubbles: true}));
            });
            name.append(button);
            name.append(element('div', m.generation === 'retired' ? 'Снята с эксплуатации' : m.generation === 'legacy' ? 'Устаревшая' : m.generation === 'previous' ? 'Предыдущее поколение' : m.generation === 'unknown' ? 'Не проверена' : 'Актуальная'));
            if (m.source) {
                const link = element('a', 'Описание и тарифы');
                link.href = m.source; link.target = '_blank'; link.rel = 'noopener noreferrer';
                name.append(link);
            }
            name.append(element('div', priceStatus(m)));
            if (m.metadata_checked) name.append(element('div', 'Характеристики: ' + m.metadata_checked));
            if (m.metadata_error) name.append(element('div', m.metadata_error));
            row.append(name, element('td', price(m.input)), element('td', price(m.output)),
                element('td', type === 'text' ? price(cost(m, input, output)) + ' · ' + m.note : m.note),
                element('td', availability(m)));
            body.append(row);
        });
        picker.querySelectorAll('[data-pick]').forEach(button => {
            button.disabled = pricesUpdating || !candidates(catalog.models, type, filter).some(m =>
                button.dataset.pick === 'cheap' ? cost(m, input, output) !== null : m.rank !== null);
        });
        imageOptions();
    }
    function renderAll() {
        const unknown = catalog.models.filter(m => !m.supported && m.available).length;
        status.textContent = (catalog.updated ? 'Список проверен: ' + catalog.updated + (catalog.stale ? ' (старше суток)' : '') : 'Список ещё не проверен.') +
            (catalog.error ? ' Ошибка последней проверки: ' + catalog.error : '') +
            (unknown ? ' Новых/непроверенных версий: ' + unknown + '. См. фильтр «Все».' : '');
        pickers.forEach(p => render(p, true));
        if (!pricesUpdating) {
            const priced = catalog.models.filter(m => m.supported);
            const live = priced.filter(m => m.price_origin === 'live').length;
            const bundled = priced.filter(m => m.price_origin === 'bundled').length;
            const failed = priced.filter(m => m.price_error).length;
            priceStatusNode.textContent = 'Цены из документации: ' + live + ' из ' + priced.length +
                '. Резервные цены: ' + bundled + '. Без цены: ' + (priced.length - live - bundled) + '. Ошибки последней проверки: ' + failed + '.';
        }
    }
    pickers.forEach(picker => {
        picker.querySelector('.ai-catalog-controls').hidden = false;
        picker.addEventListener('change', () => render(picker, false));
        picker.querySelectorAll('input[type="number"]').forEach(field => field.addEventListener('input', () => render(picker, false)));
        picker.querySelectorAll('[data-pick]').forEach(button => button.addEventListener('click', () => {
            const [input, output] = counts(picker);
            const mode = button.dataset.pick;
            const available = candidates(catalog.models, picker.dataset.type, picker.querySelector('[data-filter]').value)
                .filter(m => mode === 'cheap' ? cost(m, input, output) !== null : m.rank !== null)
                .sort(compare(mode, input, output));
            if (!available.length) return;
            picker.querySelector('select[name]').value = available[0].id;
            let message = 'Выбрана ' + available[0].id + '. Нажмите Save Settings для применения.';
            if (mode === 'cheap') {
                const ties = available.filter(m => cost(m, input, output) === cost(available[0], input, output));
                if (ties.length > 1) message += ' Минимальный тариф одинаков у: ' + ties.map(m => m.id).join(', ') + '.';
            }
            picker.querySelector('.ai-pick-status').textContent = message;
            render(picker, false);
        }));
    });
    const quality = document.querySelector('[name="ai_image_quality"]');
    if (quality) quality.addEventListener('change', imageOptions);
    const size = document.querySelector('[name="ai_image_size"]');
    if (size) size.addEventListener('change', imageOptions);
    refresh.addEventListener('click', async () => {
        pricesUpdating = true;
        refresh.disabled = true;
        renderAll();
        let outcome;
        try {
            outcome = await updateCatalog(catalog, async (action, model) => {
                const controller = new AbortController();
                const timeout = setTimeout(() => controller.abort(), 40000);
                try {
                    const body = new URLSearchParams({action, nonce: AIModelCatalog.nonce});
                    if (model) body.set('model', model);
                    const response = await fetch(AIModelCatalog.url, {method: 'POST', credentials: 'same-origin', body, signal: controller.signal});
                    return await response.json();
                } finally { clearTimeout(timeout); }
            }, message => { priceStatusNode.textContent = message; }, next => {
                catalog = next;
                renderAll();
            });
        } finally {
            pricesUpdating = false;
            refresh.disabled = false;
            renderAll();
            if (outcome) {
                priceStatusNode.textContent += ' Этот запуск: полностью обновлено ' + (outcome.total - outcome.failed) + ' из ' + outcome.total +
                    (outcome.failed ? '. Ошибки: ' + outcome.failed + '; последние успешные данные сохранены.' : '.');
                if (outcome.listError) status.textContent += ' ' + outcome.listError;
            } else { priceStatusNode.textContent += ' Обновление прервано. Повторите запуск.'; }
        }
    });
    renderAll();
}());
