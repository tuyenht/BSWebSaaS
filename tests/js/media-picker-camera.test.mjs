import test from 'node:test';
import assert from 'node:assert/strict';
import { createPickerCamera } from '../../resources/js/media-picker-camera.js';

function track() {
    return { readyState: 'live', stop() { this.readyState = 'ended'; } };
}

function stream() {
    const t = track();
    return { t, getTracks: () => [t] };
}

function node() {
    const listeners = {};
    return {
        hidden: false, disabled: false, textContent: '', dataset: {}, files: [], value: '',
        videoWidth: 640, videoHeight: 480, srcObject: null, clicks: 0,
        addEventListener(n, f) { listeners[n] = f; },
        fire(n) { listeners[n]?.(); },
        click() { this.clicks++; },
        play: async () => {},
        querySelectorAll: () => [],
        insertBefore() {},
        getContext: () => ({ drawImage() {} }),
        toDataURL: () => 'data:image/jpeg;base64,AAEC',
    };
}

function setup(getUserMedia) {
    const nodes = {};
    for (const k of ['video', 'wait', 'msg', 'live', 'switch', 'shoot', 'add', 'shots', 'row', 'input']) {
        nodes[k] = node();
    }
    const el = { dataset: {}, querySelector: (sel) => nodes[sel.match(/data-cam-(\w+)/)[1]] };
    Object.defineProperty(globalThis, 'navigator', {
        value: { mediaDevices: { getUserMedia, enumerateDevices: async () => [{ kind: 'videoinput' }, { kind: 'videoinput' }] } },
        configurable: true,
    });
    globalThis.document = { createElement: () => node() };
    const handed = [];
    const cam = createPickerCamera(el, (files) => handed.push(...files));

    return { nodes, cam, handed };
}

const tick = () => new Promise((r) => setTimeout(r, 0));

test('overlapping start calls leave one live track and stop the overtaken stream', async () => {
    const made = [];
    const resolvers = [];
    const { nodes, cam } = setup(() => new Promise((res) => resolvers.push(() => { const s = stream(); made.push(s); res(s); })));
    nodes.switch.disabled = false; // an enabled button racing the pending start
    nodes.switch.fire('click'); // second start while the first is pending
    resolvers.forEach((r) => r());
    await tick(); await tick();
    assert.equal(made.length, 2);
    assert.equal(made.filter((s) => s.t.readyState === 'live').length, 1);
    assert.equal(made[0].t.readyState, 'ended');
    cam.destroy();
});

test('destroy ends every track, including a stream arriving after destroy', async () => {
    const made = [];
    let late;
    const { cam } = setup(() => new Promise((res) => { late = () => { const s = stream(); made.push(s); res(s); }; }));
    cam.destroy();
    late();
    await tick(); await tick();
    assert.equal(made.length, 1);
    assert.equal(made[0].t.readyState, 'ended');

    const ok = setup(async () => { const s = stream(); made.push(s); return s; });
    await tick(); await tick();
    ok.cam.destroy();
    assert.ok(made.every((s) => s.t.readyState === 'ended'));
});

test('two quick shots give two hand-offs with distinct names', async () => {
    const { nodes, cam, handed } = setup(async () => stream());
    await tick(); await tick();
    nodes.shoot.fire('click');
    nodes.shoot.fire('click');
    assert.equal(handed.length, 2);
    assert.notEqual(handed[0].name, handed[1].name);
    cam.destroy();
});

test('file-input fallback only after a failure, never while starting', async () => {
    let rej;
    const { nodes, cam } = setup(() => new Promise((_, r) => { rej = r; }));
    nodes.shoot.fire('click');
    assert.equal(nodes.input.clicks, 0);
    rej(new Error('denied'));
    await tick(); await tick();
    nodes.shoot.fire('click');
    assert.equal(nodes.input.clicks, 1);
    cam.destroy();
});
