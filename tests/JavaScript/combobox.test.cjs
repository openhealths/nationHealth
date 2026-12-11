const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const view = readFileSync(path.join(__dirname, '../../resources/views/components/forms/combobox.blade.php'), 'utf8');
const script = view.match(/@assets\s*<script>([\s\S]*?)<\/script>\s*@endassets/)[1];
const combobox = new Function(`${script}\nreturn combobox;`)();
const inputEffect = view.match(/x-effect="([\s\S]*?)"/)[1]
    .replace(/@if\s*\(\$selectOnly\)|@endif/g, '')
    .replace(/@js\(__\('forms.select'\)\)/g, JSON.stringify('Select an option'));
const updateInputValidity = new Function('$el', `with (this) { ${inputEffect} }`);

function validationMessage(state) {
    const input = {
        classList: { toggle() {} },
        setCustomValidity(message) { this.validationMessage = message; },
    };
    updateInputValidity.call(state, input);

    return input.validationMessage;
}

function areaCombobox(value, overrides = {}) {
    const state = combobox({
        options: [{ name: 'ВІННИЦЬКА' }, { name: 'ЖИТОМИРСЬКА' }, { name: 'КИЇВСЬКА' }],
        entangled: value,
        value: 'name',
        param: 'name',
        limit: 50,
        selectOnly: true,
        ...overrides,
    });
    state.$dispatch = () => {};
    return state;
}

test('select-only initialization displays the option for an existing zero value', () => {
    const options = [{ id: 0, name: 'Numeric zero' }, { id: '0', name: 'String zero' }, { id: '', name: 'Empty option' }];
    for (const [value, label] of [[0, 'Numeric zero'], ['0', 'String zero'], [null, ''], [undefined, ''], ['', '']]) {
        const state = areaCombobox(value, { options, value: 'id' });
        state.$watch = () => {};
        state.init();

        assert.equal(state.value, value);
        assert.equal(state.search, label);
    }
});

test('select-only validation accepts a selected numeric zero', () => {
    for (const value of [0, '0', 1]) {
        const option = { id: value, name: 'Option' };
        const state = areaCombobox(null, { options: [option], value: 'id' });
        const watchers = new Map();
        state.$watch = (key, callback) => watchers.set(key, callback);
        state.init();
        state.select(option.name, 0);
        watchers.get('value')(state.value);

        assert.equal(state.value, value);
        assert.equal(state.search, option.name);
        assert.equal(validationMessage(state), '');
    }
});

test('Enter selects the next option after reopening a list with a numeric label', () => {
    for (const label of [0, 101]) {
        const options = [{ id: 1, label }, { id: 2, label: 202 }];
        const state = areaCombobox('', { options, value: 'id', param: 'label' });
        const events = [];
        state.$dispatch = (...event) => events.push(event);
        state.$nextTick = () => {};

        state.select(label, 0);
        state.focusSearch();
        state.moveActiveOption(1);
        assert.equal(state.activeOptionIndex, 1);

        state.selectFromList();

        assert.equal(state.value, 2);
        assert.equal(typeof state.value, 'number');
        assert.equal(state.search, 202);
        assert.equal(state.open, false);
        assert.deepEqual(events.at(-1), ['combobox-selected', options[1]]);
    }
});

test('Enter after reopening preserves the selected record when two records have the same label', () => {
    const options = [{ id: 1, name: 'Однакова назва' }, { id: 0, name: 'Однакова назва' }];
    const state = areaCombobox('', { options, value: 'id' });
    const events = [];
    state.$dispatch = (...event) => events.push(event);

    state.select(options[1].name, 1);
    state.focusSearch();
    state.selectFromList();

    assert.equal(state.value, 0);
    assert.equal(state.search, options[1].name);
    assert.equal(state.open, false);
    assert.deepEqual(events, [['combobox-selected', options[1]]]);
});

test('Enter after reopening keeps the remote selection when the binding stores the name', () => {
    const initial = { id: 'initial', name: 'КИЇВСЬКА' };
    const selected = { id: 'remote', name: 'КИЇВСЬКА' };
    const state = areaCombobox('', { options: [initial], fetchOptions: async () => [selected] });
    const events = [];
    state.$dispatch = (...event) => events.push(event);
    state.search = 'Київ';
    state.typing = true;
    state.searchResults = [selected];

    state.select(selected.name, 0);
    state.focusSearch();
    state.selectFromList();

    assert.equal(state.value, selected.name);
    assert.equal(state.selectedSearchOption, selected);
    assert.equal(state.open, false);
    assert.deepEqual(events, [['combobox-selected', selected]]);
});

test('Enter requires an explicit choice when a typed name matches multiple records', () => {
    const options = [{ id: 1, name: 'Однакова назва' }, { id: 2, name: 'ОДНАКОВА НАЗВА' }];

    for (const limit of [1, 50]) {
        const state = areaCombobox('', { options, value: 'id', limit });
        const events = [];
        state.$dispatch = (...event) => events.push(event);
        state.$nextTick = () => {};
        state.search = 'однакова назва';
        state.startSearch(state.search);

        state.selectFromList();

        assert.equal(state.value, '');
        assert.equal(state.open, true);
        assert.deepEqual(events, []);

        state.moveActiveOption(-1);
        state.selectFromList();

        const selected = options[limit === 1 ? 0 : 1];
        assert.equal(state.value, selected.id);
        assert.equal(state.open, false);
        assert.deepEqual(events, [['combobox-selected', selected]]);
    }
});

test('select-only validation rejects typed text without a selected value', () => {
    for (const value of [null, undefined, '']) {
        const state = areaCombobox(value);
        state.search = 'Unselected option';

        assert.equal(validationMessage(state), 'Select an option');
    }
});

test('Enter after Escape opens a single-option list without selecting its hidden option', () => {
    const area = { name: 'ЛЬВІВСЬКА' };
    const state = areaCombobox('', { options: [area] });
    const events = [];
    state.$dispatch = (...event) => events.push(event);
    state.open = true;
    const escape = new Function(`with (this) { ${view.match(/@keydown\.escape\.window="([^"]+)"/)[1]} }`);
    const enter = new Function(`with (this) { ${view.match(/@keydown\.enter\.prevent="([^"]+)"/)[1]} }`);

    escape.call(state);
    assert.equal(state.open, false);
    enter.call(state);
    assert.equal(state.open, true);
    assert.equal(state.value, '');
    assert.equal(state.search, '');
    assert.deepEqual(events, []);

    enter.call(state);
    assert.equal(state.value, area.name);
    assert.equal(state.open, false);
    assert.deepEqual(events, [['combobox-selected', area]]);
});

test('Enter in a closed list keeps the selected value even when the text matches another option', () => {
    const state = areaCombobox('ВІННИЦЬКА');
    const events = [];
    state.$dispatch = (...event) => events.push(event);
    state.search = 'ЖИТОМИРСЬКА';
    state.typing = true;

    state.selectFromList();
    assert.equal(state.open, true);
    assert.equal(state.value, 'ВІННИЦЬКА');
    assert.equal(state.search, 'ЖИТОМИРСЬКА');
    assert.deepEqual(events, []);

    state.selectFromList();
    assert.equal(state.value, 'ЖИТОМИРСЬКА');
    assert.equal(state.open, false);
    assert.deepEqual(events, [['combobox-selected', { name: 'ЖИТОМИРСЬКА' }]]);
});

test('selecting a remote area reports its complete option including the UUID', () => {
    const state = areaCombobox('', { options: [], fetchOptions: async () => [] });
    const area = { id: 'remote-area-id', name: 'ЛЬВІВСЬКА' };
    const events = [];
    state.$dispatch = (...event) => events.push(event);
    state.typing = true;
    state.open = true;
    state.search = 'Льв';
    state.searchResults = [area];
    state.selectFromList();
    assert.equal(state.value, area.name);
    assert.deepEqual(events, [['combobox-selected', area]]);
});

test('blurring keeps the selected remote label when the initial option has the same ID', () => {
    const options = [{ id: 1, name: 'Стара назва' }, { id: 2, name: 'Інша назва' }];
    const remoteOption = { id: 1, name: 'Нова назва' };
    const state = areaCombobox('', { options, value: 'id', fetchOptions: async () => [remoteOption] });

    state.search = 'Нова';
    state.typing = true;
    state.searchResults = [remoteOption];
    state.select(remoteOption.name, 0);
    state.finishSearch();

    assert.equal(state.value, 1);
    assert.equal(state.search, remoteOption.name);

    state.value = 2;
    state.finishSearch();
    assert.equal(state.search, options[1].name);
});

test('refocusing a remote combobox resumes the unfinished search', async ({ mock }) => {
    mock.timers.enable({ apis: ['setTimeout'] });
    const matches = [{ name: 'ЛЬВІВСЬКА' }];
    const queries = [];
    const state = areaCombobox('', {
        selectOnly: false,
        fetchOptions: async query => {
            queries.push(query);
            return matches;
        },
    });
    const input = {};
    const browser = { activeElement: input };
    const focus = new Function(`with (this) { ${view.match(/@focus="([^"]+)"/)[1]} }`);
    const blur = new Function('$el', 'document', `with (this) { ${view.match(/@blur="([^"]+)"/)[1]} }`);

    focus.call(state);
    state.search = 'Льв';
    state.startSearch(state.search);
    mock.timers.tick(400);
    await Promise.resolve();
    assert.deepEqual(state.activeOptions, matches);

    browser.activeElement = null;
    blur.call(state, input, browser);
    assert.equal(state.search, 'Льв');
    browser.activeElement = input;
    focus.call(state);
    assert.equal(state.searching, true);
    assert.deepEqual(state.activeOptions, []);

    mock.timers.tick(400);
    await Promise.resolve();
    assert.deepEqual(queries, ['Льв', 'Льв']);
    assert.deepEqual(state.activeOptions, matches);
    assert.equal(state.open, true);
});

test('refocusing a remote combobox keeps the default options for an empty field or selection', async ({ mock }) => {
    mock.timers.enable({ apis: ['setTimeout'] });
    const options = [{ id: 0, name: 'КИЇВСЬКА' }];
    const fetchOptions = mock.fn(async () => []);
    const focus = new Function(`with (this) { ${view.match(/@focus="([^"]+)"/)[1]} }`);
    for (const [value, selectOnly] of [['', false], [0, false], [0, true]]) {
        const state = areaCombobox(value, { options, value: 'id', selectOnly, fetchOptions });
        state.$watch = () => {};
        state.init();
        state.finishSearch();
        focus.call(state);
        assert.deepEqual(state.activeOptions, options);
        assert.equal(state.value, value);
        assert.equal(state.open, true);
    }
    mock.timers.tick(400);
    await Promise.resolve();
    assert.equal(fetchOptions.mock.callCount(), 0);
});

test('case-insensitive selection restores uppercase labels while retaining the received value', () => {
    for (const value of ['ЖИТОМИРСЬКА', 'Житомирська', 'житомирська']) {
        const state = areaCombobox(value, { caseInsensitive: true });
        state.restoreSearch();
        assert.equal(state.search, 'ЖИТОМИРСЬКА');
        assert.equal(state.value, value);
        state.search = 'Жито';
        state.finishSearch();
        assert.equal(state.search, 'ЖИТОМИРСЬКА');
        assert.equal(state.value, value);
    }
});

test('keyboard navigation starts from the selected option even when its spelling has a different case', () => {
    const state = areaCombobox('Житомирська', { caseInsensitive: true });
    state.$nextTick = () => {};
    state.moveActiveOption(1);
    assert.equal(state.activeOptionIndex, 2);
    state.selectFromList();
    assert.equal(state.value, 'КИЇВСЬКА');
    assert.equal(state.search, 'КИЇВСЬКА');
});

test('a selected remote option can restore its label with case-insensitive value matching', () => {
    const state = areaCombobox('полтавська', { caseInsensitive: true, fetchOptions: async () => [] });
    state.selectedSearchOption = { name: 'ПОЛТАВСЬКА' };
    state.restoreSearch();
    assert.equal(state.search, 'ПОЛТАВСЬКА');
    assert.equal(state.value, 'полтавська');
});

test('a saved area stays visible when the registry has no matching option', () => {
    const state = areaCombobox('Київська', { options: [], caseInsensitive: true, showUnlistedValue: true });
    state.$watch = () => {};
    state.init();
    assert.equal(state.search, 'Київська');

    state.search = 'Довільна назва';
    state.startSearch(state.search);
    state.finishSearch();
    assert.equal(state.search, 'Київська');
    assert.equal(state.value, 'Київська');

    state.options = [{ name: 'КИЇВСЬКА' }];
    state.restoreSearch();
    assert.equal(state.search, 'КИЇВСЬКА');
    assert.equal(state.value, 'Київська');
});

test('default value matching remains strict for identifiers and their types', () => {
    const state = areaCombobox('record-a', {
        options: [{ id: 'RECORD-A', label: 'First' }, { id: 1, label: 'Second' }],
        value: 'id', param: 'label',
    });
    assert.equal(state.selectedLabel, '');
    state.value = 'RECORD-A';
    assert.equal(state.selectedLabel, 'First');
    state.value = '1';
    assert.equal(state.selectedLabel, '');
    state.value = 1;
    assert.equal(state.selectedLabel, 'Second');
});

test('case-insensitive matching keeps numeric types distinct and leaves unknown names unselected', () => {
    const state = areaCombobox('1', { caseInsensitive: true });
    assert.equal(state.matchesValue(1), false);
    state.value = null;
    assert.equal(state.matchesValue(''), false);
    state.value = 'Невідома область';
    assert.equal(state.selectedLabel, '');
});
