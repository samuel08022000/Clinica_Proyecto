import test from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';
import { build } from 'vite';

const bundle = await build({
    configFile: false,
    logLevel: 'silent',
    build: {
        write: false,
        minify: false,
        lib: { entry: fileURLToPath(new URL('../../resources/js/clinical-live.js', import.meta.url)), name: 'ClinicalLive', formats: ['iife'] },
    },
});
const source = bundle[0].output.find((entry) => entry.type === 'chunk').code;
function setup({ notices = false, cupos = false, queue = false, onFetch } = {}) {
    const live = { innerHTML: 'Confirmada', contains: () => false };
    const queueNode = { dataset: { queueKey: 'CIT1', queueEndpoint: '/paciente/seguimiento' }, counter: 15 };
    if (queue) {
        live.querySelectorAll = () => [queueNode];
        live.replaceChildren = (...children) => { live.children = children; };
    }
    const status = { hidden: true, textContent: '' };
    const events = {};
    const pendingIds = ['DER1', 'DER2', 'DER3', 'DER4'];
    const counter = { textContent: '4', toggleAttribute() {} };
    const toast = { textContent: '' };
    const toggle = { setAttribute() {} };
    const bell = { querySelector: () => toggle, addEventListener() {} };
    const header = {
        dataset: { referralNotices: '/secretaria/derivaciones/avisos', referralBaseline: JSON.stringify(pendingIds) },
        querySelector: (selector) => ({ details: bell, '[data-referral-count]': counter, '[data-referral-toast]': toast })[selector],
    };
    const referralBody = { innerHTML: '4 pendientes', contains: () => false };
    const element = () => ({
        textContent: '', hidden: false, children: [], contains: () => false, toggleAttribute() {},
        setAttribute(name, value) { this[name] = value; },
        append(...children) { this.children.push(...children); },
        replaceChildren(...children) { this.children = children; },
    });
    const cupoCounter = element();
    const cupoToast = element();
    const cupoList = element();
    const cupoStatus = element();
    const cupoSignIn = element();
    const cupoHeader = {
        dataset: { cuposNotices: '/secretaria/cupos/avisos', cuposList: '/secretaria/cupos', cuposLabel: 'Decisiones de cupos' },
        querySelector: (selector) => ({ details: bell, summary: element(), '[data-cupos-count]': cupoCounter,
            '[data-cupos-items]': cupoList, '[data-cupos-status]': cupoStatus, '[data-cupos-toast]': cupoToast,
            '[data-cupos-sign-in]': cupoSignIn })[selector],
    };
    let dirty = false;
    let refresh;
    let requests = 0;
    const windowEvents = {};
    const document = { hidden: false, querySelector(selector) {
        if (selector === '[data-clinical-live-content]') return live;
        if (selector === '[data-clinical-live-status]') return status;
        if (selector === '[data-referral-notices]') return notices ? header : null;
        if (selector === '[data-cupos-notices]') return cupos ? cupoHeader : null;
        return dirty ? {} : null;
    }, querySelectorAll: (selector) => selector === '[data-referral-body]' ? [referralBody] : [],
    createElement: element, addEventListener(type, listener) { events[type] = listener; } };
    const context = {
        document,
        window: {
            location: { href: 'https://clinic.test/paciente/citas' },
            setInterval(callback, ms) { assert.equal(refresh, undefined); refresh = callback; assert.equal(ms, 8000); },
            addEventListener(type, listener) { windowEvents[type] = listener; },
            setTimeout() {},
            clearTimeout() {},
        },
        AbortController,
        DOMParser: class { parseFromString() {
            const next = { innerHTML: 'En Espera · Registramos tu llegada' };
            if (queue) {
                const placeholder = { dataset: { ...queueNode.dataset }, replaceWith(node) { next.childNodes = [node]; } };
                next.querySelectorAll = () => [placeholder];
                next.childNodes = [placeholder];
            }
            return { querySelector: () => next };
        } },
        fetch: async (url, options) => {
            requests++;
            assert.equal(options.credentials, 'same-origin');
            return onFetch ? onFetch(url, pendingIds) : { ok: true, text: async () => '<main>En Espera</main>' };
        },
    };
    vm.runInNewContext(source, context);
    return { live, status, events, windowEvents, refresh, counter, toast, referralBody, cupoCounter, cupoToast, cupoList,
        cupoStatus, cupoSignIn, queueNode, setHidden(value) { document.hidden = value; }, setDirty(value) { dirty = value; }, requests: () => requests };
}

test('el panel abierto actualiza el estado y la notificación al consultar el servidor', async () => {
    const { refresh, live, status, requests } = setup();
    await refresh();
    assert.match(live.innerHTML, /En Espera.*llegada/);
    assert.equal(status.hidden, false);
    assert.equal(requests(), 1);
});

test('el sondeo conserva el seguimiento y sus contadores al actualizar la cita circundante', async () => {
    const { refresh, live, queueNode, requests } = setup({ queue: true });
    await refresh();
    assert.equal(live.children[0], queueNode);
    queueNode.counter = 23;
    await refresh();
    assert.equal(live.children[0], queueNode);
    assert.equal(live.children[0].counter, 23);
    assert.equal(requests(), 2);
});

test('la actualización no reemplaza formularios con cambios del usuario', async () => {
    const { refresh, setDirty, live, requests } = setup();
    setDirty(true);
    await refresh();
    assert.equal(live.innerHTML, 'Confirmada');
    assert.equal(requests(), 0);
});

test('una consulta lenta impide solapamientos y el aviso detecta una quinta derivación', async () => {
    let finishInitialRead;
    let initialRead = true;
    const { refresh, requests, counter, toast, referralBody } = setup({
        notices: true,
        onFetch(url, ids) {
            if (url !== '/secretaria/derivaciones/avisos') return { ok: true, text: async () => '<main>En Espera</main>' };
            if (initialRead) {
                initialRead = false;
                return new Promise((resolve) => {
                    finishInitialRead = () => resolve({ ok: true, json: async () => ({ pendingIds: ids, html: '4 pendientes' }) });
                });
            }
            return { ok: true, json: async () => ({ pendingIds: [...ids, 'DER5'], html: '5 pendientes' }) };
        },
    });

    await refresh();
    assert.equal(requests(), 1);
    finishInitialRead();
    await new Promise(setImmediate);
    assert.equal(toast.textContent, '');
    await refresh();
    assert.equal(requests(), 3);
    assert.equal(counter.textContent, 5);
    assert.equal(referralBody.innerHTML, '5 pendientes');
    assert.equal(toast.textContent, 'Llegó una nueva derivación.');
    toast.textContent = '';
    await refresh();
    assert.equal(toast.textContent, '');
});

test('un coordinador actualiza cupos y derivaciones sin solaparse y conserva el formulario con datos', async () => {
    let releaseReferral;
    let state = 'Autorizada';
    let rejected = false;
    let offline = false;
    let expired = false;
    const calls = [];
    const s = setup({ notices: true, cupos: true, onFetch(url, ids) {
        calls.push(url);
        if (url.includes('/derivaciones/')) {
            const response = { ok: true, json: async () => ({ pendingIds: ids, html: '4 pendientes' }) };
            if (calls.length === 1) return new Promise((resolve) => { releaseReferral = () => resolve(response); });
            return response;
        }
        if (offline) throw new TypeError('offline');
        if (expired) return { type: 'opaqueredirect', status: 0 };
        const keys = Array.from({ length: 55 }, (_, index) => `SCP${index}:${index === 54 ? state : 'Autorizada'}`);
        if (rejected) keys.push('SCP56:Rechazada');
        return { ok: true, json: async () => ({ data: [{ tipo: 'Extraordinario', estado: 'Autorizada', cod_sol: 'SCP0' }], meta: { claves: keys, total: keys.length } }) };
    } });
    s.setDirty(true);
    await s.refresh();
    assert.equal(calls.length, 1);
    releaseReferral();
    await new Promise(setImmediate);
    assert.equal(s.cupoCounter.textContent, 55);
    assert.equal(s.cupoToast.textContent, '');
    s.setHidden(true);
    await s.refresh();
    assert.equal(calls.length, 2);

    s.setHidden(false);
    offline = true;
    await s.events.visibilitychange();
    await new Promise(setImmediate);
    assert.equal(s.cupoCounter.textContent, 55);
    assert.match(s.cupoStatus.textContent, /últimos avisos/);
    assert.equal(s.cupoList.children[0].children[1].href, '/secretaria/cupos/SCP0');

    offline = false;
    state = 'Expirada';
    await s.windowEvents.online();
    await new Promise(setImmediate);
    assert.match(s.cupoToast.textContent, /un aviso nuevo/);
    s.cupoToast.textContent = '';
    await s.refresh();
    assert.equal(s.cupoToast.textContent, '');
    rejected = true;
    await s.refresh();
    assert.equal(s.cupoCounter.textContent, 56);
    assert.match(s.cupoToast.textContent, /un aviso nuevo/);
    s.cupoToast.textContent = '';
    await s.refresh();
    assert.equal(s.cupoToast.textContent, '');
    assert.equal(s.live.innerHTML, 'Confirmada');
    assert(calls.every((url) => url.startsWith('/secretaria/')));

    expired = true;
    await s.refresh();
    assert.equal(s.cupoList.children.length, 0);
    assert.equal(s.cupoCounter.hidden, true);
    assert.equal(s.cupoSignIn.hidden, false);
});
