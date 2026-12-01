/* Run with node --test tests/Browser/tabs.test.cjs; no Drupal site required. */
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

function fixture(fetchResponse) {
  const requests = [];
  const idle = [];
  let now = 0;
  let rendered;
  const initial = 'https://example.test/pfaffs?source=1&issue=10&page=101&tab=pages';
  const url = (tab, source = 1) => `https://example.test/pfaffs?source=${source}&issue=10&page=101&tab=${tab}`;
  function browser(source = 1) {
    const status = { textContent: '' };
    return {
      dataset: { sourceId: String(source) }, children: [], isConnected: true,
      classList: { add() {} }, setAttribute() {}, addEventListener() {}, replaceWith() {},
      querySelector(selector) {
        if (selector === '[data-source-browser-issue]') return { value: '10' };
        if (selector.includes('input[name="page"]')) return { value: '101' };
        if (selector === '[data-source-browser-status]') return status;
        return null;
      },
      querySelectorAll() { return ['index', 'transcription', 'about'].map((tab) => ({ href: url(tab, source) })); },
    };
  }
  const next = browser();
  const settings = { mirador: { viewers: {} } };
  const Drupal = { behaviors: {}, t: (text) => text, attachBehaviors() {}, detachBehaviors() {} };
  const context = vm.createContext({
    Drupal, once() {}, URL, AbortController,
    Date: class extends Date { static now() { return now; } },
    setTimeout() {},
    window: {
      location: { href: initial, assign() {} },
      history: { pushState() {} },
      requestIdleCallback: (callback) => idle.push(callback),
      drupalSettings: settings,
    },
    DOMParser: class {
      parseFromString(html) {
        rendered = html;
        return { querySelector: (selector) => selector === '[data-source-browser]' ? next : null };
      }
    },
    fetch: async (target, options) => {
      requests.push({ url: target, signal: options.signal });
      if (fetchResponse) await fetchResponse(target, options);
      return { ok: true, text: async () => `HTML ${target}` };
    },
  });
  // Expose the real closure's helpers only inside this isolated test context.
  const source = readFileSync(path.join(__dirname, '../../js/source-browser.js'), 'utf8');
  vm.runInContext(source.replace('})(Drupal, once);', 'Drupal.test = { prefetchTabs, navigate }; })(Drupal, once);'), context);
  return { helpers: Drupal.test, browser, requests, idle, url, advance: () => { now += 31000; }, rendered: () => rendered };
}

test('tab GETs run sequentially and a warmed click uses the returned HTML', async () => {
  let release;
  const blocked = new Promise((resolve) => { release = resolve; });
  const f = fixture(async () => blocked);
  const browser = f.browser();
  f.helpers.prefetchTabs(browser);
  assert.equal(f.requests.length, 0, 'Wait until the browser is idle');
  const job = f.idle.shift()();
  assert.equal(f.requests.length, 1, 'One background request at a time');
  release();
  await job;
  assert.equal(f.requests.length, 3);
  await f.helpers.navigate(browser, f.url('transcription'));
  assert.equal(f.requests.length, 3, 'No second GET when clicking a warmed tab');
  assert.equal(f.rendered(), `HTML ${f.url('transcription')}`);
  f.advance();
  await f.helpers.navigate(browser, f.url('about'));
  assert.equal(f.requests.length, 4, 'Expired HTML is fetched again');
});

test('changing sources cancels old background work and drops its HTML', async () => {
  let first = true;
  const f = fixture(async (_url, { signal }) => {
    if (!first) return;
    first = false;
    await new Promise((_resolve, reject) => signal.addEventListener('abort', () => reject(new Error('Aborted'))));
  });
  f.helpers.prefetchTabs(f.browser());
  const old = f.idle.shift()();
  assert.equal(f.requests.length, 1);
  f.helpers.prefetchTabs(f.browser(2));
  await old;
  assert.equal(f.requests[0].signal.aborted, true);
  await f.idle.shift()();
  assert.equal(f.requests.length, 4);
  assert.ok(f.requests.slice(1).every((request) => new URL(request.url).searchParams.get('source') === '2'));
});

test('failed prefetches fall back to the normal tab request', async () => {
  let fail = true;
  const f = fixture(async () => {
    if (fail) { fail = false; throw new Error('Network failure'); }
  });
  const browser = f.browser();
  f.helpers.prefetchTabs(browser);
  await f.idle.shift()();
  await f.helpers.navigate(browser, f.url('index'));
  assert.equal(f.requests.length, 4);
  assert.equal(f.rendered(), `HTML ${f.url('index')}`);
});
