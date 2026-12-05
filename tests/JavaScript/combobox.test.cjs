const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const view = readFileSync(path.join(__dirname, '../../resources/views/components/forms/combobox.blade.php'), 'utf8');
const script = view.match(/@assets\s*<script>([\s\S]*?)<\/script>\s*@endassets/)[1];
const combobox = new Function(`${script}\nreturn combobox;`)();

function areaCombobox(value, overrides = {}) {
    return combobox({
        options: [{ name: 'ВІННИЦЬКА' }, { name: 'ЖИТОМИРСЬКА' }, { name: 'КИЇВСЬКА' }],
        entangled: value,
        value: 'name',
        param: 'name',
        limit: 50,
        selectOnly: true,
        ...overrides,
    });
}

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
