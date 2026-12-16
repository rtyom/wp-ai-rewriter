(function () {
    'use strict';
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
        module.exports = {priceStatus, updateCatalog};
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
        const models = catalog.models.filter(m => m.type === type);
        if (rebuild) {
            const saved = select.value;
            select.replaceChildren();
            models.forEach(m => {
                const option = element('option', m.id);
                option.value = m.id;
                option.disabled = m.id !== saved && (!m.supported || m.available === false);
                select.append(option);
            });
            select.value = saved;
        }
        const body = document.getElementById('ai-rates-' + type);
        const rows = document.createDocumentFragment();
        models.forEach(m => {
            const row = element('tr');
            const name = element('td');
            const title = element(m.source ? 'a' : 'span', m.id);
            if (m.source) {
                title.href = m.source;
                title.target = '_blank';
                title.rel = 'noopener noreferrer';
            }
            if (m.id === select.value) title.className = 'ai-current-model';
            name.append(title);
            if (m.note) name.append(element('small', m.note));
            const state = element('td', availability(m));
            const generations = {retired: 'Снята с эксплуатации', legacy: 'Устаревшая', previous: 'Предыдущее поколение', unknown: 'Не проверена'};
            if (generations[m.generation]) state.append(element('small', generations[m.generation]));
            const checks = element('td', priceStatus(m));
            if (m.metadata_checked) checks.append(element('small', 'Характеристики: ' + m.metadata_checked));
            if (m.metadata_error) checks.append(element('small', m.metadata_error));
            row.append(name, element('td', price(m.input)), element('td', price(m.output)), state, checks);
            rows.append(row);
        });
        body.replaceChildren(rows);
        imageOptions();
    }
    function renderAll() {
        const unknown = catalog.models.filter(m => !m.supported && m.available).length;
        status.textContent = (catalog.updated ? 'Список проверен: ' + catalog.updated + (catalog.stale ? ' (старше суток)' : '') : 'Список ещё не проверен.') +
            (catalog.error ? ' Ошибка последней проверки: ' + catalog.error : '') +
            (unknown ? ' Новых/непроверенных версий: ' + unknown + '.' : '');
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
        picker.addEventListener('change', () => render(picker, false));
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
