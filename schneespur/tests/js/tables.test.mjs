import { test } from 'node:test';
import assert from 'node:assert/strict';
import { labelCells, rowLink } from '../../resources/js/tables.js';

test('labelCells writes each column heading to its cells, once per table', () => {
    const cells = [{ textContent: '20.12.' }, { textContent: ' ' }, { textContent: 'x' }].map((cell) => Object.assign(cell, { setAttribute(name, value) { this[name] = value; } }));
    const roles = [];
    const table = {
        querySelectorAll: (selector) => selector === 'thead th' ? [{ textContent: ' Datum ' }, { textContent: 'Fahrer' }] : [{ children: cells, setAttribute(name, value) { roles.push(value); } }],
        setAttribute(name) { this.done = name; },
    };
    labelCells({ querySelectorAll: (selector) => { assert.match(selector, /:not\(\[data-labelled\]\)/); return [table]; } });

    assert.deepEqual(cells.map((cell) => cell['data-label']), ['Datum', 'Fahrer', '']);
    assert.deepEqual(cells.map((cell) => 'data-empty' in cell), [false, true, false]);
    assert.deepEqual(roles, ['rowgroup', 'row']);
    assert.equal(table.done, 'data-labelled');
});

test('rowLink follows the row, but never a click on a button, link or dialog inside it', () => {
    const link = { href: '/ziel' };
    const inside = {}, outside = {};
    const row = { querySelector: () => link, contains: (element) => element === inside };
    const target = (control, tr = row) => ({ closest: (selector) => selector === 'tr' ? tr : control });

    assert.equal(rowLink(target(null)), link);
    assert.equal(rowLink(target(outside)), link); // z. B. ein x-data um die ganze Tabelle
    assert.equal(rowLink(target(inside)), null);
    assert.equal(rowLink(target(null, null)), null);
    assert.equal(rowLink(target(null, { ...row, querySelector: () => null })), null);
});
