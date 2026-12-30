// The script of the «Sửa nhà cung cấp» dialog (`node --test tests/js/admin-ai-provider-keys.test.mjs`): a key
// typed there is sent once, before a save or a check goes on, whatever is still on its way to the server.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const blade = readFileSync(new URL('../../app/Modules/Admin/resources/views/livewire/platform/ai/partials/provider-dialog.blade.php', import.meta.url), 'utf8');
const script = /x-data="(\{[\s\S]*?\})"\s+x-effect=/.exec(blade)?.[1];

// the dialog's data with a server that answers only when the test says so
function dialog() {
    const calls = [];
    const call = (name) => (...args) => new Promise((resolve, reject) => calls.push({ name, args, answer: resolve, fail: reject }));
    const $wire = { addKey: call('addKey'), saveProvider: call('saveProvider'), testDraft: call('testDraft') };
    const data = new Function('$wire', 'document', `return (${script});`)($wire, { getElementById: () => null });
    data.$nextTick = (then) => then();

    return { data, calls, sent: () => calls.map(({ name, args }) => [name, ...args]) };
}

const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

test('a save sends the key still in the field first, and sends it once', async () => {
    const { data, calls, sent } = dialog();
    Object.assign(data, { label: 'One', secret: 'key-1' });
    const saved = data.withKey('saveProvider');
    data.withKey('saveProvider'); // a second press while the first runs
    assert.deepEqual(sent(), [['addKey', 'One', 'key-1']]);
    assert.equal(data.secret, '');
    calls[0].answer(true);
    await settle();
    assert.deepEqual(sent().slice(1), [['saveProvider']]);
    calls[1].answer();
    await saved;
    assert.equal(data.busy, false);
});

test('a save waits for the key on its way, and does not go on when that key is refused', async () => {
    const { data, calls, sent } = dialog();
    data.secret = 'key-1';
    data.add();
    const saved = data.withKey('saveProvider');
    await settle();
    assert.equal(calls.length, 1);
    calls[0].answer(false);
    await saved;
    assert.deepEqual(sent(), [['addKey', '', 'key-1']]);
    assert.equal(data.busy, false);
});

test('a second key typed while the first is on its way is sent too, before the save, under its own name', async () => {
    const { data, calls, sent } = dialog();
    Object.assign(data, { label: 'One', secret: 'key-1' });
    data.add();
    Object.assign(data, { label: 'Two', secret: 'key-2' });
    const saved = data.withKey('saveProvider');
    calls[0].answer(true);
    await settle();
    assert.deepEqual(sent(), [['addKey', 'One', 'key-1'], ['addKey', 'Two', 'key-2']]);
    calls[1].answer(true);
    await settle();
    assert.deepEqual(sent().slice(2), [['saveProvider']]);
    calls[2].answer();
    await saved;
    assert.deepEqual([data.label, data.secret], ['', '']);
});

test('a key that could not be sent comes back to the field, but never over a newer one', async () => {
    const { data, calls } = dialog();
    data.secret = 'key-1';
    const first = data.add();
    calls[0].fail(new Error('offline'));
    await assert.rejects(first);
    assert.equal(data.secret, 'key-1');

    const second = data.add();
    data.secret = 'key-2';
    calls[1].fail(new Error('offline'));
    await assert.rejects(second);
    assert.equal(data.secret, 'key-2');
});
