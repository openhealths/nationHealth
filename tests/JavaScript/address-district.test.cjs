const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const settlement = { id: 'settlement-id', name: 'Населений пункт', region: null, districtId: null, area: 'РІВНЕНСЬКА', settlementType: 'CITY' };
const alchevsk = {
    id: '3460020d-8b6a-47dd-9837-22af74fee80c', name: 'АЛЧЕВСЬК', region: null, districtId: null,
    area: 'ЛУГАНСЬКА', areaId: '616f1acc-7a4e-4d03-9a03-5ab3e372578f', settlementType: 'CITY',
};

function districtForm(template, address = {}, lookup = async () => null, areas = []) {
    const view = readFileSync(path.join(__dirname, '../../resources/views/components/forms', template), 'utf8');
    const parentExpression = view.match(/<div\s+x-data="([\s\S]*?)"\s+class=/)[1]
        .replace(/\{\{--[\s\S]*?--\}\}/g, '')
        .replace(/\{\{ \$readonly \? 'true' : 'false' \}\}/g, 'false')
        .replace(/areas: @js\([^\n]+\),/, `areas: ${JSON.stringify(areas)},`);
    const calls = [];
    const wire = {
        entangle: () => address,
        call: (...args) => { calls.push(args); return lookup(...args); },
    };
    const parent = new Function('$wire', `return (${parentExpression});`)(wire);
    parent.$watch = () => {};
    parent.init();
    const childExpression = view.match(/x-data="(\{\s*showTo: false,\s*districtQuery: null,[\s\S]*?)"\s*>/)[1]
        .replace(/\{\{--[\s\S]*?--\}\}/g, '')
        .replace(/areas: @js\([^\n]+\),/, `areas: ${JSON.stringify(areas)},`);
    const browser = { activeElement: null };
    const timers = new Map();
    let timerId = 0;
    const child = new Function('$wire', 'document', 'searchStartLength', 'setTimeout', 'clearTimeout', `return (${childExpression});`)(
        wire, browser, parent.searchStartLength,
        callback => { timers.set(++timerId, callback); return timerId; },
        id => timers.delete(id),
    );
    child.districts = [];
    const state = new Proxy(child, {
        has: (target, key) => key in target || key in parent,
        get: (target, key, receiver) => Reflect.get(Object.hasOwn(target, key) ? target : parent, key, receiver),
        set: (target, key, value) => Reflect.set(Object.hasOwn(target, key) ? target : parent, key, value),
    });
    return {
        parent, state, calls, browser, wire,
        async flushDistrictSearch() {
            const callbacks = [...timers.values()];
            timers.clear();
            for (const callback of callbacks) await callback();
        },
    };
}

function streetForm(template, address, lookup) {
    const form = districtForm(template, address, lookup);
    const view = readFileSync(path.join(__dirname, '../../resources/views/components/forms', template), 'utf8');
    const section = view.slice(view.indexOf('{{-- STREET --}}'));
    const expression = section.match(/x-data="([\s\S]*?)"\s*>/)[1].replace(/@js\([^\n]+\)/, '{}');
    const input = { value: address.street };
    const streetType = {};
    form.browser.activeElement = input;
    const timers = new Map();
    let timerId = 0;
    const child = new Function('$wire', 'document', 'searchStartLength', 'setTimeout', 'clearTimeout', `return (${expression});`)(
        { ...form.wire, entangle: () => [] }, form.browser, form.parent.searchStartLength,
        callback => { timers.set(++timerId, callback); return timerId; },
        id => timers.delete(id),
    );
    child.$refs = { streetInput: input, streetType };
    const state = new Proxy(child, {
        has: (target, key) => key in target || key in form.parent,
        get: (target, key, receiver) => Reflect.get(Object.hasOwn(target, key) ? target : form.parent, key, receiver),
        set: (target, key, value) => Reflect.set(Object.hasOwn(target, key) ? target : form.parent, key, value),
    });

    return {
        ...form, state, input, streetType,
        fire(event, element = input, details) {
            const handler = section.match(new RegExp(`@${event.replace('.', '[.]')}="([^"]+)"`))[1];
            new Function('$el', '$event', `with (this) { ${handler} }`).call(state, element, details);
        },
        async flushStreetSearch() {
            const callbacks = [...timers.values()];
            timers.clear();
            for (const callback of callbacks) await callback();
        },
    };
}

function settlementForm(template, address, lookup = async () => alchevsk) {
    const form = districtForm(template, address, lookup);
    const view = readFileSync(path.join(__dirname, '../../resources/views/components/forms', template), 'utf8');
    const expression = view.match(/x-data="(\{\s*showTo: false,\s*searchTimer: null,[\s\S]*?)"\s*>/)[1];
    const timers = new Map();
    let timerId = 0;
    const child = new Function('$wire', 'document', 'setTimeout', 'clearTimeout', `return (${expression});`)(
        form.wire, form.browser,
        callback => { timers.set(++timerId, callback); return timerId; },
        id => timers.delete(id),
    );
    child.settlements = [];
    child.closeSettlementDetails = () => {};
    const state = new Proxy(child, {
        has: (target, key) => key in target || key in form.parent,
        get: (target, key, receiver) => Reflect.get(Object.hasOwn(target, key) ? target : form.parent, key, receiver),
        set: (target, key, value) => Reflect.set(Object.hasOwn(target, key) ? target : form.parent, key, value),
    });
    const field = view.slice(view.indexOf('{{-- SETTLEMENT --}}')).match(/<input([\s\S]*?)\/>/)[1];
    const AsyncFunction = Object.getPrototypeOf(async function () {}).constructor;
    const inputHandler = new AsyncFunction('$el', `with (this) { ${field.match(/@input="([\s\S]*?)"/)[1]} }`);
    const input = { value: address.settlement };
    form.browser.activeElement = input;

    return {
        ...form, settlement: state, input,
        async type(value) {
            input.value = value;
            await inputHandler.call(state, input);
        },
        async focus() {
            form.browser.activeElement = input;
            const handler = field.match(/@focus="([^"]+)"/);
            if (handler) await new AsyncFunction(`with (this) { return ${handler[1]}; }`).call(state);
        },
        async blur() {
            form.browser.activeElement = null;
            await new AsyncFunction(`with (this) { ${field.match(/@blur="([^"]+)"/)[1]}; }`).call(state);
        },
        get displayedSettlement() {
            return new Function(`with (this) { return ${field.match(/:value="([^"]+)"/)[1]}; }`).call(state);
        },
        async flushSearch() {
            const callbacks = [...timers.values()];
            timers.clear();
            for (const callback of callbacks) await callback();
        },
    };
}

function pressSearchEscape(template, section, state) {
    const view = readFileSync(path.join(__dirname, '../../resources/views/components/forms', template), 'utf8');
    const field = view.slice(view.indexOf(`{{-- ${section} --}}`)).match(/<input([\s\S]*?)\/>/)[1];
    const handler = field.match(/@keydown\.escape="([^"]+)"/)[1];
    new Function(`with (this) { ${handler} }`).call(state);
}

function settlementTypeDisabled(template, state, type) {
    const view = readFileSync(path.join(__dirname, '../../resources/views/components/forms', template), 'utf8');
    const section = view.slice(view.indexOf('{{-- TYPE --}}'), view.indexOf('{{-- SETTLEMENT --}}'));
    const expression = section.match(/<option[\s\S]*?:disabled="([^"]+)"/)[1].replace('@js($key)', 'type');

    return new Function('type', `with (this) { return ${expression}; }`).call(state, type);
}

function settlementTypeField(template, state) {
    const view = readFileSync(path.join(__dirname, '../../resources/views/components/forms', template), 'utf8');
    const section = view.slice(view.indexOf('{{-- TYPE --}}'), view.indexOf('{{-- SETTLEMENT --}}'))
        .replace(/\{\{--[\s\S]*?--\}\}/g, '');
    const field = section.match(/<select([\s\S]*?)>/)[1];
    const focus = field.match(/@focus="([^"]+)"/)[1];
    const disabled = field.match(/:disabled="([^"]+)"/)[1];

    return {
        focus: () => new Function(`with (this) { return ${focus}; }`).call(state),
        disabled: () => new Function(`with (this) { return ${disabled}; }`).call(state),
    };
}

for (const template of ['addresses-search.blade.php', 'addresses-reception.blade.php']) {
    test(`${template} preserves address details while searching and reselecting the same settlement`, async () => {
        for (const saved of [true, false]) {
            const form = settlementForm(template, saved ? {
                area: alchevsk.area, region: null, settlement: alchevsk.name,
                settlementId: alchevsk.id, settlementType: alchevsk.settlementType,
            } : {}, async () => [alchevsk]);
            if (!saved) await form.parent.selectSettlement(alchevsk);
            Object.assign(form.parent.address, {
                streetType: 'STREET', street: 'Шевченка', building: '2', apartment: '3', zip: '94200',
            });
            const originalAddress = { ...form.parent.address };

            await form.type('Алч');
            await form.flushSearch();

            assert.deepEqual(form.parent.address, originalAddress);
            assert.equal(form.displayedSettlement, 'Алч');
            await form.parent.selectSettlement(form.settlement.settlementOptions[0]);
            assert.deepEqual(form.parent.address, originalAddress);
            assert.equal(form.displayedSettlement, alchevsk.name);
        }
    });

    test(`${template} clears address details only after selecting another settlement UUID or area`, async () => {
        for (const replacement of [
            { ...alchevsk, id: 'another-city' },
            { ...alchevsk, area: 'ІНША ОБЛАСТЬ' },
        ]) {
            const address = {
                area: alchevsk.area, region: null, settlement: alchevsk.name,
                settlementId: alchevsk.id, settlementType: 'CITY',
                streetType: 'STREET', street: 'Шевченка', building: '2', apartment: '3', zip: '94200',
            };
            const form = settlementForm(template, address);
            await form.type('Алч');
            assert.equal(address.street, 'Шевченка');

            await form.parent.selectSettlement(replacement);

            assert.equal(address.settlementId, replacement.id);
            assert.equal(address.area, replacement.area);
            for (const key of ['streetType', 'street', 'building', 'apartment', 'zip']) {
                assert.equal(address[key], '');
            }
        }
    });

    test(`${template} preserves address details when the registry normalizes the same area name`, async () => {
        const address = {
            area: ' луганська ', region: 'Ручний район', settlement: alchevsk.name,
            settlementId: alchevsk.id, settlementType: 'CITY',
            streetType: 'STREET', street: 'Шевченка', building: '2', apartment: '3', zip: '94200',
        };
        const { parent } = districtForm(template, address);
        await parent.selectSettlement(alchevsk);

        assert.equal(address.area, alchevsk.area);
        assert.equal(address.region, 'Ручний район');
        assert.equal(address.street, 'Шевченка');
        assert.equal(address.building, '2');
        assert.equal(address.apartment, '3');
        assert.equal(address.zip, '94200');
    });

    test(`${template} restores the confirmed settlement on blur or Escape without changing address details`, async () => {
        for (const close of ['blur', 'escape']) {
            const address = {
                area: alchevsk.area, region: null, settlement: alchevsk.name,
                settlementId: alchevsk.id, settlementType: 'CITY',
                streetType: 'STREET', street: 'Шевченка', building: '2', apartment: '3', zip: '94200',
            };
            const originalAddress = { ...address };
            const form = settlementForm(template, address);
            await form.type('Алч');
            if (close === 'blur') await form.blur();
            else pressSearchEscape(template, 'SETTLEMENT', form.settlement);
            await form.flushSearch();

            assert.deepEqual(address, originalAddress);
            assert.equal(form.displayedSettlement, alchevsk.name);
            assert.equal(form.settlement.showTo, false);
            assert.deepEqual(form.calls, []);
        }
    });

    test(`${template} clearing the settlement explicitly clears all dependent address fields`, async () => {
        const address = {
            area: alchevsk.area, region: null, settlement: alchevsk.name,
            settlementId: alchevsk.id, settlementType: 'CITY',
            streetType: 'STREET', street: 'Шевченка', building: '2', apartment: '3', zip: '94200',
        };
        const form = settlementForm(template, address);
        await form.type('');
        await form.blur();

        assert.equal(form.displayedSettlement, '');
        for (const key of ['settlement', 'settlementId', 'settlementType', 'streetType', 'street', 'building', 'apartment', 'zip']) {
            assert.equal(address[key], '');
        }
        assert.equal(settlementTypeDisabled(template, form.parent, 'VILLAGE'), false);
    });

    test(`${template} ignores a pending search after reselecting the same settlement or leaving the input`, async () => {
        for (const finish of ['select', 'blur']) {
            let resolve;
            const response = new Promise(done => { resolve = done; });
            const address = {
                area: alchevsk.area, region: null, settlement: alchevsk.name,
                settlementId: alchevsk.id, settlementType: 'CITY',
                streetType: 'STREET', street: 'Шевченка', building: '2', apartment: '3', zip: '94200',
            };
            const originalAddress = { ...address };
            const form = settlementForm(template, address, () => response);
            await form.type('Алч');
            const search = form.flushSearch();
            assert.equal(form.calls.length, 1);

            if (finish === 'select') await form.parent.selectSettlement(alchevsk);
            else await form.blur();
            resolve([{ ...alchevsk, id: 'late-result' }]);
            await search;

            assert.deepEqual(address, originalAddress);
            assert.equal(form.displayedSettlement, alchevsk.name);
            assert.equal(form.settlement.showTo, false);
            assert.deepEqual(form.settlement.settlements, []);
        }
    });

    test(`${template} keeps an unselected new settlement query on blur and leaves a cleared query empty`, async () => {
        const form = settlementForm(template, { area: alchevsk.area });
        await form.type('Алч');
        await form.blur();
        assert.equal(form.displayedSettlement, 'Алч');
        assert.equal(form.parent.address.settlementId, undefined);

        await form.focus();
        await form.type('');
        await form.blur();
        assert.equal(form.displayedSettlement, '');
        assert.equal(form.parent.address.settlementId, '');
    });

    test(`${template} loads a missing settlement type with or without a selected district and shares the pending request`, async () => {
        for (const withDistrict of [false, true]) {
            let resolve;
            const details = new Promise(done => { resolve = done; });
            const { parent, calls } = districtForm(template, {}, () => details);

            if (withDistrict) {
                parent.selectDistrict({ id: 'district-id', name: 'РІВНЕНСЬКИЙ', area: settlement.area });
            }

            const selecting = parent.selectSettlement({ ...settlement, settlementType: null });
            const field = settlementTypeField(template, parent);
            assert.equal(field.disabled(), true);
            assert.deepEqual(calls, [['getSettlementDetails', settlement.id]]);
            const focus = field.focus();
            assert.equal(calls.length, 1);

            resolve(settlement);
            await Promise.all([selecting, focus]);
            assert.equal(parent.address.settlementType, 'CITY');
            assert.equal(parent.registeredSettlementType, 'CITY');
            assert.equal(field.disabled(), false);
            assert.equal(settlementTypeDisabled(template, parent, 'CITY'), false);
            assert.equal(settlementTypeDisabled(template, parent, 'VILLAGE'), true);

            await field.focus();
            assert.equal(calls.length, 1);
        }
    });

    test(`${template} retries a missing type on focus after a failed or incomplete selection lookup`, async () => {
        for (const withDistrict of [false, true]) {
            for (const failure of [null, new Error('Connection failed'), { ...settlement, settlementType: null }]) {
                let attempts = 0;
                const { parent, calls } = districtForm(template, {}, async () => {
                    if (++attempts > 1) return settlement;
                    if (failure instanceof Error) throw failure;
                    return failure;
                });

                if (withDistrict) {
                    parent.selectDistrict({ id: 'district-id', name: 'РІВНЕНСЬКИЙ', area: settlement.area });
                }

                await parent.selectSettlement({ ...settlement, settlementType: null });
                const field = settlementTypeField(template, parent);
                assert.equal(attempts, 1);
                assert.equal(parent.address.settlementId, settlement.id);
                assert.equal(parent.address.settlementType, '');
                assert.equal(field.disabled(), false);
                parent.address.settlementType = 'VILLAGE';

                await field.focus();
                assert.equal(attempts, 2);
                assert.deepEqual(calls, [['getSettlementDetails', settlement.id], ['getSettlementDetails', settlement.id]]);
                assert.equal(parent.address.settlementType, 'CITY');
                assert.equal(settlementTypeDisabled(template, parent, 'VILLAGE'), true);
            }
        }
    });

    test(`${template} ignores missing-type details received after selecting another settlement or changing the area`, async () => {
        for (const change of ['settlement', 'area']) {
            let resolve;
            const details = new Promise(done => { resolve = done; });
            const { parent } = districtForm(template, {}, () => details);
            const selecting = parent.selectSettlement({ ...settlement, settlementType: null });

            if (change === 'settlement') {
                await parent.selectSettlement({ ...settlement, id: 'other-settlement', settlementType: 'VILLAGE' });
            } else {
                parent.address.area = 'ІНША ОБЛАСТЬ';
                parent.clearArea();
            }

            resolve(settlement);
            await selecting;
            assert.equal(parent.address.settlementId, change === 'settlement' ? 'other-settlement' : '');
            assert.equal(parent.address.settlementType, change === 'settlement' ? 'VILLAGE' : '');
            assert.equal(parent.registeredSettlementType, change === 'settlement' ? 'VILLAGE' : null);
        }
    });

    test(`${template} restricts settlement types to the registry type and unlocks them after clearing`, async () => {
        const form = settlementForm(template, {});
        const disabled = type => settlementTypeDisabled(template, form.parent, type);
        assert.equal(disabled('CITY'), false);
        assert.equal(disabled('VILLAGE'), false);

        await form.parent.selectSettlement(alchevsk);
        assert.equal(disabled('CITY'), false);
        assert.equal(disabled('VILLAGE'), true);
        assert.equal(disabled('TOWN'), true);

        await form.type('');
        assert.equal(disabled('CITY'), false);
        assert.equal(disabled('VILLAGE'), false);
        assert.equal(disabled('TOWN'), false);

        await form.parent.selectSettlement({ ...settlement, settlementType: null });
        form.parent.address.settlementType = 'VILLAGE';
        assert.equal(disabled('CITY'), false);
        assert.equal(disabled('VILLAGE'), false);
    });

    test(`${template} applies a registry type received from settlement details`, async () => {
        let resolve;
        const details = new Promise(done => { resolve = done; });
        const { parent } = districtForm(template, {}, () => details);
        parent.selectDistrict({ id: 'district-id', name: 'РІВНЕНСЬКИЙ', area: settlement.area });
        const selecting = parent.selectSettlement({ ...settlement, settlementType: null });
        assert.equal(settlementTypeDisabled(template, parent, 'VILLAGE'), false);
        parent.address.settlementType = 'VILLAGE';

        resolve(settlement);
        await selecting;
        assert.equal(parent.address.settlementType, 'CITY');
        assert.equal(settlementTypeDisabled(template, parent, 'CITY'), false);
        assert.equal(settlementTypeDisabled(template, parent, 'VILLAGE'), true);
    });

    test(`${template} ignores a registry type received after clearing the settlement`, async () => {
        let resolve;
        const details = new Promise(done => { resolve = done; });
        const form = settlementForm(template, {}, () => details);
        form.parent.selectDistrict({ id: 'district-id', name: 'РІВНЕНСЬКИЙ', area: settlement.area });
        const selecting = form.parent.selectSettlement({ ...settlement, settlementType: null });
        await form.type('');
        resolve(settlement);
        await selecting;

        assert.equal(form.parent.address.settlementType, '');
        assert.equal(settlementTypeDisabled(template, form.parent, 'CITY'), false);
        assert.equal(settlementTypeDisabled(template, form.parent, 'VILLAGE'), false);
    });

    test(`${template} blocks saved settlement type changes during lookup and corrects the model from the registry`, async () => {
        let resolve;
        const details = new Promise(done => { resolve = done; });
        const { parent } = districtForm(template, {
            area: alchevsk.area, settlement: alchevsk.name, settlementId: alchevsk.id, settlementType: 'VILLAGE',
        }, () => details);
        const field = settlementTypeField(template, parent);
        assert.equal(field.disabled(), false);

        const focus = field.focus();
        assert.equal(parent.registeredSettlementType, null);
        assert.equal(field.disabled(), true);
        resolve(alchevsk);
        await focus;

        assert.equal(field.disabled(), false);
        assert.equal(parent.address.settlementId, alchevsk.id);
        assert.equal(parent.address.settlementType, 'CITY');
        assert.equal(settlementTypeDisabled(template, parent, 'CITY'), false);
        assert.equal(settlementTypeDisabled(template, parent, 'VILLAGE'), true);
        parent.clearArea();
        assert.equal(settlementTypeDisabled(template, parent, 'VILLAGE'), false);
    });

    test(`${template} unlocks settlement types when a saved settlement lookup fails or returns no type`, async () => {
        for (const result of [null, { ...alchevsk, settlementType: null }, new Error('Connection failed')]) {
            let complete;
            const details = new Promise((resolve, reject) => {
                complete = () => result instanceof Error ? reject(result) : resolve(result);
            });
            const { parent } = districtForm(template, {
                area: alchevsk.area, settlement: alchevsk.name, settlementId: alchevsk.id, settlementType: 'VILLAGE',
            }, () => details);
            const field = settlementTypeField(template, parent);
            const focus = field.focus();
            assert.equal(field.disabled(), true);

            complete();
            await focus;
            assert.equal(field.disabled(), false);
            assert.equal(parent.address.settlementType, 'VILLAGE');
            assert.equal(settlementTypeDisabled(template, parent, 'CITY'), false);
            assert.equal(settlementTypeDisabled(template, parent, 'VILLAGE'), false);
        }
    });

    test(`${template} unlocks types immediately after clearing a saved settlement and ignores its pending type`, async () => {
        let resolve;
        const details = new Promise(done => { resolve = done; });
        const form = settlementForm(template, {
            area: alchevsk.area, settlement: alchevsk.name, settlementId: alchevsk.id, settlementType: 'CITY',
        }, () => details);
        const field = settlementTypeField(template, form.parent);
        const focus = field.focus();
        assert.equal(field.disabled(), true);

        const clearing = form.type('');
        assert.equal(field.disabled(), false);
        assert.equal(settlementTypeDisabled(template, form.parent, 'VILLAGE'), false);
        form.parent.address.settlementType = 'VILLAGE';
        resolve(alchevsk);
        await Promise.all([focus, clearing]);

        assert.equal(form.parent.address.settlementId, '');
        assert.equal(form.parent.address.settlementType, 'VILLAGE');
        assert.equal(field.disabled(), false);
        assert.equal(settlementTypeDisabled(template, form.parent, 'CITY'), false);
        assert.equal(settlementTypeDisabled(template, form.parent, 'VILLAGE'), false);
    });

    test(`${template} keeps the latest district and settlement suggestions when responses arrive out of order`, async () => {
        for (const kind of ['district', 'settlement']) {
            const responses = new Map();
            const form = settlementForm(template, { area: alchevsk.area }, (action, property, results, query) =>
                new Promise(resolve => { responses.set(query, resolve); }));
            const state = kind === 'district' ? form.state : form.settlement;
            const input = form.input;
            const type = kind === 'district' ? async query => {
                input.value = query;
                await state.updateDistrictQuery(input);
            } : form.type;
            const flush = kind === 'district' ? form.flushDistrictSearch : form.flushSearch;
            const options = kind === 'district' ? 'districtOptions' : 'settlementOptions';

            await type('Ал');
            const older = flush();
            await type('Алч');
            const newer = flush();

            const current = { id: 'current-result', name: 'Алчевськ', area: alchevsk.area };
            responses.get('Алч')([current]);
            await newer;
            assert.equal(state.showTo, true);
            assert.deepEqual(state[options], [current]);

            responses.get('Ал')([{ id: 'old-result', name: 'Алмазна', area: alchevsk.area }]);
            await older;
            assert.equal(state.showTo, true);
            assert.deepEqual(state[options], [current]);
        }
    });

    test(`${template} Escape cancels the district timer and ignores a pending response`, async () => {
        for (const requestStarted of [false, true]) {
            let resolve;
            const response = new Promise(done => { resolve = done; });
            const { state, browser, calls, flushDistrictSearch } = districtForm(template, { area: alchevsk.area }, () => response);
            const input = { value: 'Алч' };
            browser.activeElement = input;
            await state.updateDistrictQuery(input);
            const search = requestStarted ? flushDistrictSearch() : null;

            pressSearchEscape(template, 'REGION', state);
            resolve();
            await search;
            await flushDistrictSearch();
            assert.equal(calls.length, requestStarted ? 1 : 0);
            assert.equal(state.showTo, false);
            assert.equal(state.districtQuery, 'Алч');

            input.value = 'Алче';
            await state.updateDistrictQuery(input);
            await flushDistrictSearch();
            assert.equal(calls.at(-1)[0], 'updateRegion');
            assert.equal(state.showTo, true);
        }
    });

    test(`${template} Escape cancels the settlement timer and ignores a pending response`, async () => {
        for (const requestStarted of [false, true]) {
            let resolve;
            const response = new Promise(done => { resolve = done; });
            const address = { area: alchevsk.area };
            const form = settlementForm(template, address, () => response);
            await form.type('Алч');
            const search = requestStarted ? form.flushSearch() : null;

            pressSearchEscape(template, 'SETTLEMENT', form.settlement);
            resolve();
            await search;
            await form.flushSearch();
            assert.equal(form.calls.length, requestStarted ? 1 : 0);
            assert.equal(form.settlement.showTo, false);
            assert.equal(address.settlement, 'Алч');

            await form.type('Алче');
            await form.flushSearch();
            assert.equal(form.calls.at(-1)[0], 'updateSettlement');
            assert.equal(form.settlement.showTo, true);
        }
    });

    test(`${template} Escape cancels searches waiting for settlement details`, async () => {
        for (const section of ['REGION', 'SETTLEMENT']) {
            let resolve;
            const response = new Promise(done => { resolve = done; });
            const address = { area: alchevsk.area, region: 'Ручний район', settlement: alchevsk.name, settlementId: alchevsk.id };
            const form = settlementForm(template, address, () => response);
            const isDistrict = section === 'REGION';
            const input = isDistrict ? { value: 'Алч' } : form.input;
            form.browser.activeElement = input;
            const typing = isDistrict ? form.state.updateDistrictQuery(input) : form.type('Алч');
            const search = isDistrict ? form.flushDistrictSearch() : null;
            const state = isDistrict ? form.state : form.settlement;
            assert.deepEqual(form.calls.map(call => call[0]), ['getSettlementDetails']);

            pressSearchEscape(template, section, state);
            resolve(alchevsk);
            await typing;
            await search;
            await (isDistrict ? form.flushDistrictSearch() : form.flushSearch());
            assert.deepEqual(form.calls.map(call => call[0]), ['getSettlementDetails']);
            assert.equal(state.showTo, false);
        }
    });

    test(`${template} trims manual district names while keeping spaces between words`, async () => {
        for (const query of ['  Новий  район \t', '   ']) {
            const { parent, state } = districtForm(template);
            await parent.selectSettlement(alchevsk);
            const originalAddress = { ...parent.address };

            await state.updateDistrictQuery({ value: query });
            assert.equal(state.districtQuery, query);
            assert.equal(parent.address.region, query.trim());
            await state.finishDistrictQuery();
            assert.deepEqual(parent.address, { ...originalAddress, region: query.trim() });
            assert.equal(state.districtQuery, null);
        }
    });

    test(`${template} trims manual street names on blur or Enter without losing the latest input`, () => {
        for (const event of ['blur', 'keydown.enter']) {
            for (const text of ['  Героїв  України \t', '   ']) {
                const address = {
                    area: alchevsk.area, settlement: alchevsk.name, settlementId: alchevsk.id,
                    street: 'Попередня назва', building: '2', apartment: '3', zip: '42222',
                };
                const originalAddress = { ...address };
                const form = streetForm(template, address);
                const input = { value: text };

                form.fire(event, input);
                assert.equal(input.value, text.trim());
                assert.deepEqual(address, { ...originalAddress, street: text.trim() });
            }
        }
    });

    test(`${template} waits for Backspace release without searching an erased street name`, async () => {
        for (const remaining of ['Шев', '']) {
            const address = { settlementId: alchevsk.id, street: 'Шевченка', streetType: 'STREET' };
            const form = streetForm(template, address);
            const { input } = form;
            form.fire('input', input);
            form.fire('keydown.backspace', input);
            await form.flushStreetSearch();
            assert.deepEqual(form.calls, []);

            input.value = address.street = 'Шевчен';
            form.fire('input', input);
            await form.flushStreetSearch();
            assert.deepEqual(form.calls, []);

            form.fire('keydown.backspace', input);
            input.value = address.street = remaining;
            form.fire('input', input);
            await form.flushStreetSearch();
            assert.deepEqual(form.calls, []);

            form.fire('keyup.backspace', input);
            await form.flushStreetSearch();
            assert.deepEqual(form.calls.map(call => [call[0], call.at(-1)]), remaining ? [['updateStreet', remaining]] : []);
        }
    });

    test(`${template} trims the street on blur and cancels pending suggestions`, async () => {
        for (const requestStarted of [false, true]) {
            let resolve;
            const response = new Promise(done => { resolve = done; });
            const address = { settlementId: alchevsk.id, street: 'Шевченка ' };
            const form = streetForm(template, address, () => response);
            const searchStreets = form.state.searchStreets;
            let streetSearch = null;
            form.state.searchStreets = function () {
                streetSearch = searchStreets.call(this);
                return streetSearch;
            };
            form.fire('input');
            const timer = requestStarted ? form.flushStreetSearch() : null;
            assert.deepEqual(form.calls.map(call => call[0]), requestStarted ? ['updateStreet'] : []);

            form.browser.activeElement = {};
            form.fire('blur');
            assert.equal(address.street, 'Шевченка');
            resolve();
            await timer;
            await streetSearch;
            await form.flushStreetSearch();
            assert.equal(form.calls.length, requestStarted ? 1 : 0);
            assert.equal(form.state.showTo, false);
        }
    });

    test(`${template} only shows street type suggestions while a street field has focus`, async () => {
        let resolve;
        const response = new Promise(done => { resolve = done; });
        const address = { settlementId: alchevsk.id, street: '', streetType: 'STREET' };
        const form = streetForm(template, address, () => response);
        form.browser.activeElement = form.streetType;
        const search = form.state.searchStreets();
        assert.deepEqual(form.calls.map(call => [call[0], call.at(-1)]), [['updateStreet', '']]);

        const building = {};
        form.browser.activeElement = building;
        resolve();
        await search;
        assert.equal(form.state.showTo, false);
        await form.state.searchStreets();
        assert.equal(form.calls.length, 1);

        form.browser.activeElement = form.streetType;
        await form.state.searchStreets();
        assert.equal(form.state.showTo, true);
        form.fire('focusout.document', undefined, { target: form.streetType, relatedTarget: form.input });
        assert.equal(form.state.showTo, true);
        form.browser.activeElement = building;
        form.fire('focusout.document', undefined, { target: form.streetType, relatedTarget: building });
        assert.equal(form.state.showTo, false);
    });

    test(`${template} finishing a street query keeps a street selected from the registry`, () => {
        const { parent } = districtForm(template, { street: 'Шевченка', building: '2' });
        parent.selecting = true;
        parent.finishStreetQuery({ value: '  Шев  ' });

        assert.equal(parent.address.street, 'Шевченка');
        assert.equal(parent.address.building, '2');
        assert.equal(parent.selecting, false);
    });

    test(`${template} shows and selects settlements whose area was not loaded`, async () => {
        for (const areas of [[], [{ id: 'other-area-id', name: 'РІВНЕНСЬКА' }]]) {
            const form = settlementForm(template, {});
            form.parent.areas = areas;
            form.settlement.settlements = [alchevsk, { ...alchevsk, id: 'missing-area', area: null, areaId: null }];

            assert.deepEqual(form.settlement.settlementOptions, [alchevsk]);
            await form.parent.selectSettlement(form.settlement.settlementOptions[0]);
            assert.equal(form.parent.address.area, alchevsk.area);
            assert.equal(form.parent.address.settlement, alchevsk.name);
            assert.equal(form.parent.address.settlementId, alchevsk.id);
            assert.deepEqual(form.calls, []);
        }
    });

    test(`${template} shows and selects districts whose area was not loaded`, () => {
        const district = { id: 'district-id', name: 'ЛЬВІВСЬКИЙ', area: 'ЛЬВІВСЬКА', areaId: 'area-id' };
        for (const areas of [[], [{ id: 'other-area-id', name: 'РІВНЕНСЬКА' }]]) {
            const { parent, state, calls } = districtForm(template, {}, undefined, areas);
            state.districts = [district, { ...district, id: 'missing-area', area: null, areaId: null }];

            assert.deepEqual(state.districtOptions, [district]);
            parent.selectDistrict(state.districtOptions[0]);
            assert.equal(parent.address.area, district.area);
            assert.equal(parent.address.region, district.name);
            assert.equal(parent.districtId, district.id);
            assert.deepEqual(calls, []);
        }
    });

    test(`${template} uses the loaded area name when search results match its UUID or name`, () => {
        const area = { id: 'area-id', name: 'ЛЬВІВСЬКА' };
        for (const result of [
            { id: 'result-id', name: 'Назва', areaId: area.id, area: 'Інша назва області' },
            { id: 'result-id', name: 'Назва', areaId: null, area: 'Львівська' },
        ]) {
            const form = settlementForm(template, {});
            form.parent.areas = [area];
            form.settlement.settlements = [result];
            form.state.districts = [result];

            assert.deepEqual(form.settlement.settlementOptions, [{ ...result, area: area.name }]);
            assert.deepEqual(form.state.districtOptions, [{ ...result, area: area.name }]);
            assert.equal(result.area, result.areaId ? 'Інша назва області' : 'Львівська');
        }
    });

    test(`${template} fills a saved city's missing district without clearing the rest of the address`, async () => {
        const city = {
            id: 'city-id', name: 'ДНІПРО', region: 'ДНІПРОВСЬКИЙ', area: 'ДНІПРОПЕТРОВСЬКА',
        };
        for (const region of [null, '', '-']) {
            for (const area of [city.area, 'Дніпропетровська']) {
                const address = {
                    area, region, settlement: city.name, settlementId: city.id, settlementType: 'CITY',
                    streetType: 'STREET', street: 'Шевченка', building: '2', apartment: '3', zip: '49000',
                };
                const { parent, state, calls, browser } = districtForm(template, address,
                    async action => action === 'getSettlementDetails' ? city : null);
                const originalAddress = { ...address };
                const input = { value: 'Дніп' };
                browser.activeElement = input;
                await state.updateDistrictQuery(input);
                await state.searchDistricts(input);
                const district = { id: 'district-id', name: 'Дніпровський', area: city.area };
                state.districts = [district];
                assert.equal(state.showTo, true);
                assert.equal(state.districtOptions[0].id, district.id);
                const view = readFileSync(path.join(__dirname, '../../resources/views/components/forms', template), 'utf8');
                const handler = view.match(/@mousedown\.prevent\.stop="([^"]*selectDistrictOption\(district\)[^"]*)"/)[1];
                new Function('district', `with (this) { ${handler} }`).call(state, state.districtOptions[0]);
                await state.finishDistrictQuery();
                assert.deepEqual(parent.address, { ...originalAddress, region: district.name });
                assert.equal(parent.districtId, district.id);
                assert.equal(parent.selectedSettlement.id, city.id);
                assert.deepEqual(calls.map(call => call[0]), ['getSettlementDetails', 'updateRegion']);
            }
        }
    });

    test(`${template} clears dependent fields when the chosen district does not belong to the current city`, async () => {
        const city = { id: 'city-id', name: 'ДНІПРО', region: 'ДНІПРОВСЬКИЙ', area: 'ДНІПРОПЕТРОВСЬКА' };
        for (const district of [
            { id: 'other-district', name: 'ІНШИЙ', area: city.area },
            { id: 'other-district', name: city.region, area: 'ІНША ОБЛАСТЬ' },
        ]) {
            const { parent, state } = districtForm(template, {
                area: city.area, region: null, settlement: city.name, settlementId: city.id,
                settlementType: 'CITY', streetType: 'STREET', street: 'Шевченка', building: '2', apartment: '3', zip: '49000',
            }, async () => city);
            await state.resolveDistrictMode();
            parent.selectDistrict(district);
            assert.equal(parent.address.region, district.name);
            assert.equal(parent.address.settlementId, '');
            assert.equal(parent.address.settlement, '');
            assert.equal(parent.address.street, '');
            assert.equal(parent.address.building, '');
            assert.equal(parent.districtId, district.id);
        }
    });

    test(`${template} ignores district results checked for a settlement that has since changed`, async () => {
        for (const field of ['settlement', 'settlementId']) {
            let resolve;
            const response = new Promise(complete => { resolve = complete; });
            const { parent, state, calls, browser } = districtForm(template,
                { area: alchevsk.area, settlement: alchevsk.name, settlementId: alchevsk.id },
                action => action === 'getSettlementDetails' ? Promise.resolve(alchevsk) : response);
            const input = { value: 'Алч' };
            browser.activeElement = input;
            await state.updateDistrictQuery(input);
            const search = state.searchDistricts(input);
            await Promise.resolve();
            assert.equal(calls.at(-1)[0], 'updateRegion');
            parent.address[field] = 'Інший населений пункт';
            resolve(null);
            await search;
            assert.equal(state.showTo, false);
        }
    });

    test(`${template} searches settlements when editing a saved manual district's settlement first`, async () => {
        const form = settlementForm(template, {
            area: alchevsk.area, region: 'Ручний район', settlement: alchevsk.name, settlementId: alchevsk.id,
        });
        await form.type('Алч');
        await form.flushSearch();
        assert.deepEqual(form.calls.map(call => call[0]), ['getSettlementDetails', 'updateSettlement']);
        assert.equal(form.calls[0][1], alchevsk.id);
        assert.deepEqual(form.calls[1].slice(-3), ['Алч', null, true]);
        assert.equal(form.parent.address.region, 'Ручний район');
        assert.equal(form.parent.address.settlementId, alchevsk.id);
        assert.equal(form.parent.address.settlement, alchevsk.name);
        assert.equal(form.settlement.showTo, true);
    });

    test(`${template} waits for one details lookup and searches the latest settlement query`, async () => {
        let resolve;
        const details = new Promise(complete => { resolve = complete; });
        const form = settlementForm(template, {
            area: alchevsk.area, region: 'Ручний район', settlement: alchevsk.name, settlementId: alchevsk.id,
        }, action => action === 'getSettlementDetails' ? details : Promise.resolve([]));
        const first = form.type('Ал');
        const second = form.type('Алч');
        assert.equal(form.parent.address.settlementId, alchevsk.id);
        assert.equal(form.parent.address.settlement, alchevsk.name);
        assert.deepEqual(form.calls.map(call => call[0]), ['getSettlementDetails']);
        resolve(alchevsk);
        await Promise.all([first, second]);
        await form.flushSearch();
        assert.deepEqual(form.calls.map(call => call[0]), ['getSettlementDetails', 'updateSettlement']);
        assert.deepEqual(form.calls[1].slice(-3), ['Алч', null, true]);
    });

    test(`${template} keeps a manual district only when reselecting the same settlement and area without a registry district`, async () => {
        for (const [result, expectedRegion] of [
            [alchevsk, 'Ручний район'],
            [{ ...alchevsk, id: 'other-settlement' }, null],
            [{ ...alchevsk, area: 'ІНША ОБЛАСТЬ' }, null],
            [{ ...alchevsk, region: 'АЛЧЕВСЬКИЙ', districtId: 'district-id' }, 'АЛЧЕВСЬКИЙ'],
        ]) {
            const form = settlementForm(template, { area: alchevsk.area }, async () => [result]);
            await form.parent.selectSettlement(alchevsk);
            await form.state.updateDistrictQuery({ value: 'Ручний район' });
            await form.state.finishDistrictQuery();
            await form.type('Алч');
            await form.flushSearch();

            assert.equal(form.parent.address.settlementId, alchevsk.id);
            assert.equal(form.parent.settlementSearchId, alchevsk.id);
            assert.equal(form.parent.address.region, 'Ручний район');
            assert.equal(form.settlement.showTo, true);
            await form.parent.selectSettlement(form.settlement.settlementOptions[0]);

            assert.equal(form.parent.address.settlementId, result.id);
            assert.equal(form.parent.address.area, result.area);
            assert.equal(form.parent.address.region, expectedRegion);
            assert.equal(form.parent.districtId, result.districtId);
            assert.equal(form.parent.allowsCustomDistrict, result.region === null);
        }
    });

    test(`${template} searches by district name after a failed lookup and can retry the original settlement lookup`, async () => {
        let attempts = 0;
        const form = settlementForm(template, {
            area: alchevsk.area, region: 'Ручний район', settlement: alchevsk.name, settlementId: alchevsk.id,
        }, async action => action === 'getSettlementDetails' ? (++attempts === 1 ? null : alchevsk) : []);
        await form.type('Ал');
        await form.flushSearch();
        assert.equal(form.parent.address.region, 'Ручний район');
        assert.equal(form.parent.address.settlementId, alchevsk.id);
        assert.deepEqual(form.calls.map(call => call[0]), ['getSettlementDetails', 'updateSettlement']);
        assert.deepEqual(form.calls[1].slice(-3), ['Ал', null, false]);
        await form.focus();
        await form.type('Алч');
        await form.flushSearch();
        assert.deepEqual(form.calls.map(call => call[0]), ['getSettlementDetails', 'updateSettlement', 'getSettlementDetails', 'updateSettlement']);
        assert.equal(form.calls[2][1], alchevsk.id);
        assert.deepEqual(form.calls[3].slice(-3), ['Алч', null, true]);
    });

    test(`${template} searches within the saved district when editing a saved settlement`, async () => {
        const address = {
            area: 'ІВАНО-ФРАНКІВСЬКА', region: 'НАДВІРНЯНСЬКИЙ', settlement: 'Ворохта', settlementId: 'vorokhta-id',
        };
        const details = { id: address.settlementId, area: 'Івано-Франківська', region: 'Надвірнянський', districtId: 'district-id' };
        const form = settlementForm(template, address, async action => action === 'getSettlementDetails' ? details : []);
        await form.focus();
        await form.type('На');
        await form.flushSearch();
        assert.deepEqual(form.calls.map(call => call[0]), ['getSettlementDetails', 'updateSettlement']);
        assert.deepEqual(form.calls[1].slice(-3), ['На', details.districtId, false]);
        assert.equal(address.region, 'НАДВІРНЯНСЬКИЙ');
        assert.equal(form.settlement.showTo, true);
    });

    test(`${template} allows clearing the saved district after clearing the settlement`, async () => {
        const city = { ...settlement, region: 'РІВНЕНСЬКИЙ', districtId: 'district-id' };
        for (const details of [city, null]) {
            const form = settlementForm(template, {
                area: city.area, region: city.region, settlement: city.name, settlementId: city.id,
            }, async action => action === 'getSettlementDetails' ? details : []);

            await form.focus();
            assert.equal(form.parent.districtId, details?.districtId ?? null);
            await form.type('');
            assert.equal(form.parent.address.settlementId, '');
            assert.equal(form.parent.address.region, city.region);

            const districtInput = { value: '' };
            form.browser.activeElement = districtInput;
            await form.state.updateDistrictQuery(districtInput);
            await form.state.finishDistrictQuery();
            assert.equal(form.state.districtQuery, null);
            assert.equal(form.parent.address.region, '');
            assert.equal(form.parent.selectedDistrict, null);

            form.browser.activeElement = form.input;
            await form.type('Ду');
            await form.flushSearch();
            assert.deepEqual(form.calls.map(call => call[0]), ['getSettlementDetails', 'updateSettlement']);
            assert.deepEqual(form.calls[1].slice(-3), ['Ду', null, false]);
            assert.equal(form.parent.address.area, city.area);
        }
    });

    test(`${template} searches by the saved district name when details cannot confirm its UUID`, async () => {
        const details = { ...alchevsk, region: 'АЛЧЕВСЬКИЙ', districtId: 'district-id' };
        for (const response of [
            { ...details, districtId: null },
            { ...details, region: 'ІНШИЙ' },
            { ...details, area: 'ІНША ОБЛАСТЬ' },
        ]) {
            const form = settlementForm(template, {
                area: details.area, region: details.region, settlement: details.name, settlementId: details.id,
            }, async action => action === 'getSettlementDetails' ? response : []);
            await form.type('Алч');
            await form.flushSearch();
            assert.deepEqual(form.calls.map(call => call[0]), ['getSettlementDetails', 'updateSettlement']);
            assert.deepEqual(form.calls[1].slice(-3), ['Алч', null, false]);
            assert.equal(form.parent.address.region, details.region);
            assert.equal(form.settlement.showTo, true);
        }
    });

    test(`${template} searches within a selected district in a new address without a details lookup`, async () => {
        const district = { id: 'district-id', name: 'НАДВІРНЯНСЬКИЙ', area: 'ІВАНО-ФРАНКІВСЬКА' };
        const form = settlementForm(template, { area: district.area });
        form.parent.selectDistrict(district);
        await form.type('На');
        await form.flushSearch();
        assert.deepEqual(form.calls.map(call => call[0]), ['updateSettlement']);
        assert.deepEqual(form.calls[0].slice(-3), ['На', district.id, false]);
    });

    test(`${template} ignores old settlement details after choosing another settlement`, async () => {
        let resolve;
        const details = new Promise(complete => { resolve = complete; });
        const form = settlementForm(template, {
            area: alchevsk.area, region: 'Ручний район', settlement: alchevsk.name, settlementId: alchevsk.id,
        }, () => details);
        const typing = form.type('Алч');
        await form.parent.selectSettlement({ ...alchevsk, id: 'new-settlement', name: 'Нове місто' });
        resolve(alchevsk);
        await typing;
        await form.flushSearch();
        assert.equal(form.parent.address.settlementId, 'new-settlement');
        assert.equal(form.parent.selectedSettlement.id, 'new-settlement');
        assert.deepEqual(form.calls.map(call => call[0]), ['getSettlementDetails']);
    });

    test(`${template} does not require settlement details when no district needs resolving`, async () => {
        for (const region of [null, '', '-']) {
            const form = settlementForm(template, {
                area: alchevsk.area, region, settlement: alchevsk.name, settlementId: alchevsk.id,
            }, async () => null);
            await form.focus();
            await form.type('Алч');
            await form.flushSearch();
            assert.deepEqual(form.calls.map(call => call[0]), ['updateSettlement']);
            assert.deepEqual(form.calls[0].slice(-3), ['Алч', null, false]);
        }
    });

    test(`${template} ignores pending settlement details after changing the area or selecting a district`, async () => {
        for (const change of ['area', 'district']) {
            let resolve;
            const details = new Promise(complete => { resolve = complete; });
            const form = settlementForm(template, {
                area: alchevsk.area, region: 'Ручний район', settlement: alchevsk.name, settlementId: alchevsk.id,
            }, () => details);
            const typing = form.type('Алч');
            let clearing;
            if (change === 'area') {
                form.parent.address.area = 'КИЇВСЬКА';
                form.parent.clearArea();
            } else {
                clearing = form.type('');
                form.parent.selectDistrict({ id: 'new-district', name: 'Новий район', area: alchevsk.area });
            }
            resolve(alchevsk);
            await Promise.all([typing, clearing]);
            await form.flushSearch();
            assert.equal(form.parent.selectedSettlement, null);
            assert.equal(form.parent.address.region, change === 'area' ? '' : 'Новий район');
            assert.deepEqual(form.calls.map(call => call[0]), ['getSettlementDetails']);
        }
    });

    test(`${template} waits for Backspace release before searching the remaining district text`, async () => {
        const view = readFileSync(path.join(__dirname, '../../resources/views/components/forms', template), 'utf8');
        const field = view.slice(view.indexOf('{{-- REGION --}}')).match(/<input([\s\S]*?)\/>/)[1];
        const keydown = new Function('$el', `with (this) { ${field.match(/@keydown\.backspace="([^"]+)"/)[1]} }`);
        const keyup = new Function('$el', `with (this) { ${field.match(/@keyup\.backspace="([^"]+)"/)[1]} }`);

        for (const remaining of ['Буч', 'Б', '']) {
            const { state, browser, calls, flushDistrictSearch } = districtForm(template, { area: 'КИЇВСЬКА' });
            const input = { value: 'Бучанський' };
            browser.activeElement = input;
            await state.updateDistrictQuery(input);
            keydown.call(state, input);
            await flushDistrictSearch();
            assert.deepEqual(calls, []);

            input.value = 'Бучанс';
            await state.updateDistrictQuery(input);
            await flushDistrictSearch();
            assert.deepEqual(calls, []);

            keydown.call(state, input);
            input.value = remaining;
            await state.updateDistrictQuery(input);
            keyup.call(state, input);
            await flushDistrictSearch();
            await flushDistrictSearch();

            assert.deepEqual(calls.map(call => [call[0], call.at(-2)]), remaining === 'Буч' ? [['updateRegion', 'Буч']] : []);
            assert.equal(state.districtQuery, remaining);
        }
    });

    test(`${template} keeps the saved district when settlement details cannot be loaded`, async () => {
        for (const failure of [async () => null, async () => { throw new Error('Connection failed'); }]) {
            const address = {
                area: alchevsk.area, region: 'Збережений ручний район', settlementId: alchevsk.id,
                settlement: alchevsk.name, street: 'Шевченка', building: '2',
            };
            const originalAddress = { ...address };
            const { parent, state, calls } = districtForm(template, address, failure);
            await state.resolveDistrictMode();
            await state.updateDistrictQuery({ value: 'Змінений ручний район' });
            await state.finishDistrictQuery();
            assert.deepEqual(parent.address, originalAddress);
            assert.equal(state.districtQuery, null);
            assert.equal(calls.length, 1);
            await state.updateDistrictQuery({ value: '' });
            await state.finishDistrictQuery();
            assert.deepEqual(parent.address, originalAddress);
            assert.equal(calls.length, 1);
        }
    });

    test(`${template} preserves the saved address and offers a district lookup retry after a failure`, async () => {
        const district = { id: 'district-id', name: 'НАДВІРНЯНСЬКИЙ', area: 'ІВАНО-ФРАНКІВСЬКА' };
        const address = {
            area: district.area, region: district.name, settlement: 'Ворохта', settlementId: 'city-id',
            settlementType: 'TOWN', streetType: 'STREET', street: 'Шевченка', building: '2', apartment: '3', zip: '78595',
        };
        const originalAddress = { ...address };
        const details = { id: address.settlementId, region: district.name, area: district.area, districtId: district.id };
        let attempts = 0;
        const { parent, state, calls, browser, flushDistrictSearch } = districtForm(template, address,
            async action => action === 'getSettlementDetails' && ++attempts === 2 ? details : null);
        const input = { value: 'Над' };
        browser.activeElement = input;
        state.districts = [district];

        await state.updateDistrictQuery(input);
        await flushDistrictSearch();
        assert.deepEqual(calls.map(call => call[0]), ['getSettlementDetails']);
        assert.equal(state.showTo, true);
        assert.equal(parent.canSelectDistrict, false);
        assert.deepEqual(state.districtOptions, []);
        parent.selectDistrict(district);
        assert.deepEqual(parent.address, originalAddress);

        await state.searchDistricts(input, true);
        assert.deepEqual(calls.map(call => call[0]), ['getSettlementDetails', 'getSettlementDetails', 'updateRegion']);
        assert.equal(calls.at(-1).at(-2), 'Над');
        assert.equal(parent.canSelectDistrict, true);
        state.districts = [district];
        parent.selectDistrict(state.districtOptions[0]);
        await state.finishDistrictQuery();
        assert.deepEqual(parent.address, originalAddress);
        assert.equal(parent.districtId, district.id);
    });

    test(`${template} retries a failed lookup on focus and applies the confirmed district mode`, async () => {
        for (const registryDistrict of [null, 'АЛЧЕВСЬКИЙ']) {
            let attempts = 0;
            const { parent, state, calls } = districtForm(template,
                { area: alchevsk.area, region: 'Збережений ручний район', settlementId: alchevsk.id },
                async () => ++attempts === 1 ? null : { ...alchevsk, region: registryDistrict });
            const view = readFileSync(path.join(__dirname, '../../resources/views/components/forms', template), 'utf8');
            const handler = view.match(/@focus="(resolveDistrictMode[^\"]*)"/)[1];
            const focus = new Function(`with (this) { return ${handler}; }`).bind(state);
            await focus();
            await state.updateDistrictQuery({ value: 'Перша спроба' });
            await state.finishDistrictQuery();
            assert.equal(parent.address.region, 'Збережений ручний район');
            await focus();
            assert.equal(calls.length, 2);
            await state.updateDistrictQuery({ value: 'Новий район' });
            await state.finishDistrictQuery();
            assert.equal(parent.address.region, registryDistrict === null ? 'Новий район' : 'Збережений ручний район');
            await focus();
            assert.equal(calls.length, 2);
        }
    });

    test(`${template} shares a pending failed lookup and preserves the saved district on blur`, async () => {
        let reject;
        const details = new Promise((resolve, fail) => { reject = fail; });
        const { parent, state, calls } = districtForm(template,
            { area: alchevsk.area, region: 'Збережений ручний район', settlementId: alchevsk.id },
            () => details);
        const focus = state.resolveDistrictMode(true);
        const repeatedFocus = state.resolveDistrictMode(true);
        const input = state.updateDistrictQuery({ value: 'Змінений ручний район' });
        const blur = state.finishDistrictQuery();
        assert.equal(calls.length, 1);
        reject(new Error('Connection failed'));
        await Promise.all([focus, repeatedFocus, input, blur]);
        assert.equal(parent.address.region, 'Збережений ручний район');
        assert.equal(parent.address.settlementId, alchevsk.id);
        assert.equal(state.districtLookup.pending, false);
        assert.equal(state.districtQuery, null);
    });

    test(`${template} shows empty district results for Alchevsk without a registry district`, async () => {
        for (const region of [null, '', '-', 'Збережений район']) {
            const address = {
                area: alchevsk.area, region, settlement: alchevsk.name, settlementId: alchevsk.id,
                settlementType: 'CITY', street: 'Шевченка', building: '2', apartment: '3', zip: '42222',
            };
            const originalAddress = { ...address };
            const { parent, state, calls, browser } = districtForm(template, address,
                async action => action === 'getSettlementDetails' ? alchevsk : null,
                [{ id: alchevsk.areaId, name: alchevsk.area }]);
            const input = { value: 'Ал' };
            browser.activeElement = input;
            await state.resolveDistrictMode();
            assert.deepEqual(calls, [['getSettlementDetails', alchevsk.id]]);
            assert.equal(parent.allowsCustomDistrict, true);

            await state.updateDistrictQuery(input);
            await state.searchDistricts(input);
            assert.equal(calls.length, 2);
            assert.equal(calls[1][0], 'updateRegion');
            assert.deepEqual(calls[1].slice(-2), ['Ал', alchevsk.areaId]);
            assert.equal(state.showTo, true);
            assert.deepEqual(state.districtOptions, []);
            assert.deepEqual(parent.address, { ...originalAddress, region: 'Ал' });

            input.value = 'Алч';
            await state.updateDistrictQuery(input);
            await state.searchDistricts(input);
            assert.equal(calls.length, 3);
            assert.deepEqual(calls[2].slice(-2), ['Алч', alchevsk.areaId]);
            assert.equal(state.showTo, true);
            assert.deepEqual(state.districtOptions, []);
            await state.finishDistrictQuery();
            assert.deepEqual(parent.address, { ...originalAddress, region: 'Алч' });
        }
    });

    test(`${template} can select a registry district after a settlement without a district`, async () => {
        const { parent, state, browser, calls } = districtForm(template);
        await parent.selectSettlement(alchevsk);
        const input = { value: 'Алч' };
        browser.activeElement = input;
        await state.updateDistrictQuery(input);
        await state.searchDistricts(input);
        assert.equal(calls[0]?.[0], 'updateRegion');
        const district = { id: 'district-id', name: 'АЛЧЕВСЬКИЙ', area: alchevsk.area };
        const view = readFileSync(path.join(__dirname, '../../resources/views/components/forms', template), 'utf8');
        const select = view.match(/@mousedown\.prevent\.stop="([^"]*selectDistrictOption\(district\)[^"]*)"/)[1];
        new Function('district', `with (this) { ${select} }`).call(state, district);
        await state.finishDistrictQuery();
        assert.equal(parent.address.region, district.name);
        assert.equal(parent.districtId, district.id);
        assert.equal(parent.address.settlementId, '');
        assert.equal(parent.allowsCustomDistrict, false);
    });

    test(`${template} shares the pending settlement lookup with district search`, async () => {
        let resolve;
        const details = new Promise(complete => { resolve = complete; });
        const { parent, state, calls, browser } = districtForm(template,
            { area: alchevsk.area, settlementId: alchevsk.id },
            action => action === 'getSettlementDetails' ? details : Promise.resolve(null));
        const input = { value: 'Алч' };
        browser.activeElement = input;
        const focus = state.resolveDistrictMode();
        const typing = state.updateDistrictQuery(input);
        const search = state.searchDistricts(input);
        assert.equal(calls.length, 1);
        resolve(alchevsk);
        await Promise.all([focus, typing, search]);
        assert.equal(calls.length, 2);
        assert.equal(calls[1][0], 'updateRegion');
        assert.equal(parent.address.settlementId, alchevsk.id);
        assert.equal(state.showTo, true);
    });

    test(`${template} hides district results received after leaving a custom district field`, async () => {
        let resolve;
        const response = new Promise(complete => { resolve = complete; });
        const { parent, state, calls, browser } = districtForm(template, {}, () => response);
        await parent.selectSettlement(alchevsk);
        const input = { value: 'Алч' };
        browser.activeElement = input;
        await state.updateDistrictQuery(input);
        const search = state.searchDistricts(input);
        await Promise.resolve();
        assert.equal(calls[0]?.[0], 'updateRegion');
        browser.activeElement = null;
        await state.finishDistrictQuery();
        resolve(null);
        await search;
        assert.equal(state.showTo, false);
        assert.equal(parent.address.region, 'Алч');
        assert.equal(parent.address.settlementId, alchevsk.id);
    });

    test(`${template} retains the UUID of an area selected after initial loading failed`, async () => {
        const area = { id: 'remote-area-id', name: 'ЛЬВІВСЬКА' };
        const { parent, state, calls, browser } = districtForm(template);
        const view = readFileSync(path.join(__dirname, '../../resources/views/components/forms', template), 'utf8');
        const handler = view.match(/x-on:combobox-selected\.stop="([^"]+)"/)[1];
        parent.address.area = area.name;
        new Function('$event', `with (this) { ${handler} }`).call(parent, { detail: area });
        const input = { value: 'Льв' };
        browser.activeElement = input;
        await state.updateDistrictQuery(input);
        await state.searchDistricts(input);
        assert.equal(calls.length, 1);
        assert.equal(calls[0][0], 'updateRegion');
        assert.equal(calls[0].at(-1), area.id);
        state.districts = [{ id: 'district-id', name: 'ЛЬВІВСЬКИЙ', areaId: area.id, area: area.name }];
        assert.equal(state.districtOptions.length, 1);
        assert.equal(state.districtOptions[0].area, area.name);
    });

    test(`${template} displays districts for a saved area missing from initial options`, async () => {
        const { state, calls, browser } = districtForm(template, { area: 'Львівська' });
        const input = { value: 'Льв' };
        browser.activeElement = input;
        await state.updateDistrictQuery(input);
        await state.searchDistricts(input);
        assert.equal(calls[0].at(-1), null);
        state.districts = [{ id: 'district-id', name: 'ЛЬВІВСЬКИЙ', area: 'ЛЬВІВСЬКА' }];
        assert.equal(state.districtOptions.length, 1);
        assert.equal(state.districtOptions[0].area, 'Львівська');
    });

    test(`${template} does not reuse a remote area's UUID after changing the area`, async () => {
        const { parent, state, calls, browser } = districtForm(template);
        parent.rememberArea({ id: 'remote-area-id', name: 'ЛЬВІВСЬКА' });
        parent.address.area = 'КИЇВСЬКА';
        const input = { value: 'Буч' };
        browser.activeElement = input;
        await state.updateDistrictQuery(input);
        await state.searchDistricts(input);
        assert.equal(calls[0].at(-1), null);
    });

    test(`${template} replaces a saved area name with its remotely selected UUID`, async () => {
        const { parent, state, calls, browser } = districtForm(template, { area: 'Львівська' });
        parent.rememberArea({ id: 'remote-area-id', name: 'ЛЬВІВСЬКА' });
        parent.address.area = 'ЛЬВІВСЬКА';
        const input = { value: 'Льв' };
        browser.activeElement = input;
        await state.updateDistrictQuery(input);
        await state.searchDistricts(input);
        assert.equal(calls[0].at(-1), 'remote-area-id');
        assert.equal(parent.areas.length, 1);
    });

    test(`${template} uses the initial UUID for a saved area with different letter case`, async () => {
        const area = { id: 'initial-area-id', name: 'ЛЬВІВСЬКА' };
        const { parent, state, calls, browser } = districtForm(template, { area: 'Львівська' }, async () => null, [area]);
        const input = { value: 'Льв' };
        browser.activeElement = input;
        await state.updateDistrictQuery(input);
        await state.searchDistricts(input);
        assert.equal(calls[0].at(-1), area.id);
        assert.equal(parent.areas.length, 1);
    });

    test(`${template} allows a custom district after automatically selecting Kyiv`, async () => {
        const { parent, state, calls } = districtForm(template, { area: 'М.КИЇВ' });
        parent.setKyivSettlement();
        await state.updateDistrictQuery({ value: 'Шевченківський' });
        await state.finishDistrictQuery();
        assert.equal(parent.allowsCustomDistrict, true);
        assert.equal(parent.address.region, 'Шевченківський');
        parent.address.settlementId = '';
        assert.equal(parent.allowsCustomDistrict, true);
        assert.deepEqual(calls, []);
    });

    test(`${template} restores custom district mode for a saved Kyiv address`, async () => {
        const { parent, state, calls } = districtForm(template, {
            area: 'м.київ', region: 'Шевченківський', settlementId: 'adaa4abf-f530-461c-bcbf-a0ac210d955b',
        });
        await state.resolveDistrictMode();
        assert.equal(parent.allowsCustomDistrict, true);
        assert.deepEqual(calls, []);
    });

    test(`${template} keeps a custom district after selecting a settlement without a registry district`, async () => {
        const { parent, state, calls } = districtForm(template);
        await parent.selectSettlement(settlement);
        await state.updateDistrictQuery({ value: 'Довільний район' });
        await state.finishDistrictQuery();
        assert.equal(parent.address.region, 'Довільний район');
        assert.equal(parent.address.settlementId, settlement.id);
        assert.equal(parent.allowsCustomDistrict, true);
        parent.address.settlementId = '';
        assert.equal(parent.allowsCustomDistrict, true);
        assert.deepEqual(calls, []);
    });

    test(`${template} clears an unselected district query for a settlement with a registry district`, async () => {
        const { parent, state, calls } = districtForm(template);
        await parent.selectSettlement({ ...settlement, region: 'РІВНЕНСЬКИЙ', districtId: 'district-id' });
        const originalAddress = { ...parent.address };
        for (const query of ['Інший район', '']) {
            await state.updateDistrictQuery({ value: query });
            await state.finishDistrictQuery();
            assert.equal(state.districtQuery, null);
            assert.deepEqual(parent.address, originalAddress);
            assert.equal(parent.districtId, 'district-id');
        }
        assert.equal(parent.allowsCustomDistrict, false);
        assert.deepEqual(calls, []);
    });

    test(`${template} preserves a district selected from the search results on blur`, async () => {
        const { parent, state } = districtForm(template);
        await parent.selectSettlement({ ...settlement, region: 'РІВНЕНСЬКИЙ', districtId: 'district-id' });
        await state.updateDistrictQuery({ value: 'Буч' });
        state.districtQuery = null;
        parent.selectDistrict({ id: 'new-district', name: 'БУЧАНСЬКИЙ', area: 'КИЇВСЬКА' });
        await state.finishDistrictQuery();
        assert.equal(parent.address.region, 'БУЧАНСЬКИЙ');
        assert.equal(parent.districtId, 'new-district');
        assert.equal(parent.allowsCustomDistrict, false);
        assert.equal(parent.address.settlementId, '');
    });

    test(`${template} restores manual district mode for an existing address with no district`, async () => {
        for (const region of [null, '', '-']) {
            const { parent, state, calls } = districtForm(template,
                { area: settlement.area, region, settlementId: settlement.id }, async () => settlement);
            await state.updateDistrictQuery({ value: 'Новий район' });
            await state.finishDistrictQuery();
            assert.equal(parent.address.region, 'Новий район');
            assert.equal(calls.length, 1);
        }
    });

    test(`${template} checks the registry even when a saved address has an empty district`, async () => {
        const { parent, state, calls } = districtForm(template,
            { area: settlement.area, region: null, settlementId: settlement.id },
            async () => ({ ...settlement, region: 'РІВНЕНСЬКИЙ' }));
        await state.resolveDistrictMode();
        await state.updateDistrictQuery({ value: 'Невибраний район' });
        await state.finishDistrictQuery();
        assert.equal(parent.address.region, null);
        assert.equal(parent.allowsCustomDistrict, false);
        assert.equal(calls.length, 1);
    });

    test(`${template} shares one pending details request while editing a saved custom district`, async () => {
        let resolve;
        const details = new Promise(complete => { resolve = complete; });
        const { parent, state, calls } = districtForm(template,
            { area: settlement.area, region: 'Збережений район', settlementId: settlement.id }, () => details);
        const focus = state.resolveDistrictMode();
        const input = state.updateDistrictQuery({ value: 'Змінений район' });
        const blur = state.finishDistrictQuery();
        assert.equal(calls.length, 1);
        resolve(settlement);
        await Promise.all([focus, input, blur]);
        assert.equal(parent.address.region, 'Змінений район');
        assert.equal(parent.address.settlementId, settlement.id);
        await state.resolveDistrictMode();
        assert.equal(calls.length, 1);
    });

    test(`${template} uses the registry district from details to require a selection`, async () => {
        const { parent, state, calls } = districtForm(template,
            { area: settlement.area, region: 'РІВНЕНСЬКИЙ', settlementId: settlement.id },
            async () => ({ ...settlement, region: 'РІВНЕНСЬКИЙ' }));
        await state.resolveDistrictMode();
        await state.updateDistrictQuery({ value: 'Невибраний район' });
        await state.finishDistrictQuery();
        assert.equal(state.districtQuery, null);
        assert.equal(parent.address.region, 'РІВНЕНСЬКИЙ');
        assert.equal(parent.allowsCustomDistrict, false);
        assert.equal(calls.length, 1);
    });

    test(`${template} ignores settlement details that arrive after selecting another settlement`, async () => {
        let resolve;
        const details = new Promise(complete => { resolve = complete; });
        const { parent, state } = districtForm(template,
            { area: settlement.area, region: 'Збережений район', settlementId: settlement.id }, () => details);
        const pending = state.resolveDistrictMode();
        await parent.selectSettlement({ ...settlement, id: 'other-settlement', region: 'РІВНЕНСЬКИЙ', districtId: 'district-id' });
        resolve(settlement);
        await pending;
        assert.equal(parent.selectedSettlement.id, 'other-settlement');
        assert.equal(parent.allowsCustomDistrict, false);
    });

    test(`${template} resets custom district mode when the area is cleared`, async () => {
        const { parent } = districtForm(template);
        await parent.selectSettlement(settlement);
        parent.clearArea();
        assert.equal(parent.allowsCustomDistrict, false);
        assert.equal(parent.address.settlementId, '');
    });
}

for (const template of ['addresses-search.blade.php', 'addresses-reception.blade.php']) {
    test(`${template} selects the highlighted district with ArrowDown and Enter`, async () => {
        const district = { id: 'bucha-district', name: 'БУЧАНСЬКИЙ', area: 'КИЇВСЬКА' };
        const address = { area: district.area };
        const form = districtForm(template, address, async () => [district]);
        const input = { value: 'Бучан' };
        form.browser.activeElement = input;
        await form.state.updateDistrictQuery(input);
        await form.flushDistrictSearch();
        assert.equal(form.state.activeDistrictIndex, null);
        form.state.moveDistrictOption(1);
        assert.equal(form.state.activeDistrictIndex, 0);
        form.state.selectActiveDistrict();
        assert.equal(address.region, 'БУЧАНСЬКИЙ');
        assert.equal(form.state.districtQuery, null);
        assert.equal(form.state.showTo, false);
        assert.equal(form.state.activeDistrictIndex, null);
    });

    test(`${template} navigates district suggestions in both directions and clears the highlight on editing`, async () => {
        const form = districtForm(template, { area: 'КИЇВСЬКА' });
        form.state.districts = [
            { id: 'bucha', name: 'БУЧАНСЬКИЙ', area: 'КИЇВСЬКА' },
            { id: 'brovary', name: 'БРОВАРСЬКИЙ', area: 'КИЇВСЬКА' },
        ];
        form.state.showTo = true;
        form.state.moveDistrictOption(-1);
        assert.equal(form.state.activeDistrictIndex, 1);
        form.state.moveDistrictOption(1);
        assert.equal(form.state.activeDistrictIndex, 0);
        form.state.moveDistrictOption(-1);
        assert.equal(form.state.activeDistrictIndex, 1);
        await form.state.updateDistrictQuery({ value: 'Буч' });
        assert.equal(form.state.activeDistrictIndex, null);
        assert.equal(form.state.showTo, false);
    });

    test(`${template} does not select a district from a closed or empty list`, () => {
        const address = { area: 'КИЇВСЬКА', region: 'ПОПЕРЕДНІЙ' };
        const { state } = districtForm(template, address);
        state.showTo = true;
        state.moveDistrictOption(1);
        state.selectActiveDistrict();
        assert.equal(state.activeDistrictIndex, null);
        state.districts = [{ id: 'bucha', name: 'БУЧАНСЬКИЙ', area: 'КИЇВСЬКА' }];
        state.showTo = false;
        state.activeDistrictIndex = 0;
        state.selectActiveDistrict();
        assert.equal(address.region, 'ПОПЕРЕДНІЙ');
    });
}
