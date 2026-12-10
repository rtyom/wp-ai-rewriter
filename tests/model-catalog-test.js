'use strict';
const assert = require('node:assert/strict');
const {cost, compare, candidates, priceStatus, updateCatalog} = require('../assets/model-catalog.js');
const model = (id, input, output, rank, overrides = {}) => ({id, input, output, rank, type: 'text', supported: true, available: true, generation: 'current', ...overrides});
const rows = [model('quality', 8, 40, 100), model('cheap', .1, .5, 70), model('unknown', null, null, null, {supported: false}),
    model('unavailable', 0, 0, 200, {available: false}), model('unchecked', 0, 0, 200, {available: null}),
    model('legacy', .01, .01, 20, {generation: 'legacy'})];
assert.equal(cost(rows[1], 2000, 1000), .0007);
assert.equal(cost(rows[2], 2000, 1000), null);
const eligible = candidates(rows, 'text', 'current');
assert.equal(eligible.length, 2);
assert.equal(eligible.slice().sort(compare('cheap', 2000, 1000))[0].id, 'cheap');
assert.equal(eligible.slice().sort(compare('quality', 2000, 1000))[0].id, 'quality');
assert.equal(candidates(rows, 'text', 'all').sort(compare('cheap', 2000, 1000))[0].id, 'legacy');
assert.equal(rows.slice().sort(compare('cheap', 2000, 1000)).at(-1).id, 'unknown');
const image = model('image', 5, 30, 100, {type: 'image'});
assert.equal(cost(image, 2000, 1000), 30);
assert.equal(candidates([...rows, image], 'image', 'current').length, 1);
const ratios = [model('a', 1, 10, 90), model('b', 5, 2, 80)];
assert.equal(ratios.slice().sort(compare('cheap', 10000, 100))[0].id, 'a');
assert.equal(ratios.slice().sort(compare('cheap', 100, 10000))[0].id, 'b');
assert.match(priceStatus({price_origin:'live', price_checked:'10.12.2026', price_stale:true}), /старше двух суток/);
assert.match(priceStatus({price_origin:'bundled', price_checked:'2026-12-10', price_error:'HTTP 404', price_attempted:'11.12.2026'}), /HTTP 404.*Сохранена прежняя цена/);
assert.equal(priceStatus({}), 'Цена не проверена');
assert.equal([model('gpt-6.2-astra', 8, 40, 100), model('gpt-7-astra', 8, 40, 100)].sort(compare('quality', 2000, 1000))[0].id, 'gpt-7-astra');
console.log('All catalog selection tests passed.');

(async () => {
    const calls = [], progress = [], updates = [];
    const initial = {models: [], refresh_ids: ['old']};
    const listed = {models: [model('new', null, null, null, {supported: false})], refresh_ids: ['new', 'broken']};
    const verified = {models: [model('new', .1, .5, 100)], refresh_ids: ['new', 'broken']};
    const result = await updateCatalog(initial, async (action, id) => {
        calls.push([action, id]);
        if (action === 'ai_refresh_model_catalog') return {success: true, data: listed};
        if (id === 'new') return {success: true, data: {catalog: verified}};
        return {success: false, data: {catalog: verified, message: 'HTTP 404'}};
    }, text => progress.push(text), next => updates.push(next));
    assert.deepEqual(calls, [['ai_refresh_model_catalog', undefined], ['ai_refresh_model_details', 'new'], ['ai_refresh_model_details', 'broken']]);
    assert.equal(result.failed, 1);
    assert.equal(result.total, 2);
    assert.equal(result.catalog.models[0].supported, true);
    assert.equal(result.listError, null);
    assert.equal(progress.length, 3);
    assert.equal(updates.length, 3);
    const offline = await updateCatalog(initial, async () => {throw new Error('offline');}, () => {}, () => {});
    assert.ok(offline.listError);
    assert.equal(offline.failed, 1);
    assert.equal(offline.catalog, initial);
    console.log('Unified model/price update workflow tests passed.');
})().catch(error => {console.error(error); process.exitCode = 1;});
