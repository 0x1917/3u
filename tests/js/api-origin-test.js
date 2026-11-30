/*
 * Origin harness for threeu.js. Two controls on one boundary:
 *   - the documented ?threeu-api= dev fixture is accepted only when it
 *     resolves to an http(s) URL on the page's own origin under
 *     /plugins/3u/ (10-core.js), so a crafted page URL cannot repoint the
 *     data plane at an attacker-run API or another endpoint on the server;
 *   - the admin's X-CSRF-Token header travels only when the API URL resolves
 *     to this page's origin — defense in depth behind the first control.
 * Run by tests/ApiCsrfOriginTest.php under node; exits non-zero on a failure.
 *
 * Scenarios:
 *   - default `/plugins/3u/api.php`                  -> request there, header sent
 *   - relative fixture path                          -> resolved absolute URL, header sent
 *   - absolute same-origin fixture URL               -> accepted, header sent
 *   - protocol-relative same-origin fixture URL      -> accepted, header sent
 *   - protocol-relative cross-origin (the attack)    -> refused, request on api.php
 *   - absolute cross-origin                          -> refused, request on api.php
 *   - `javascript:` value                            -> refused, request on api.php
 *   - same-origin path outside /plugins/3u/          -> refused, request on api.php
 *   - percent-encoded cross-origin                   -> refused, request on api.php
 */
'use strict';
const path = require('path');
const src = require('./threeu-source').source();

const PAGE = 'https://unraid.example/plugins/3u/ThreeUPlugins.page';
const ORIGIN = 'https://unraid.example';
const TOKEN = 'csrf-token-value';
const DEFAULT_API = '/plugins/3u/api.php';

// Stubs
function Deferred() {
  const handlers = { done: [], fail: [] };
  let state = null, value;
  const d = {
    done(f) { if (state === 'res') { f(value); } else if (!state) { handlers.done.push(f); } return d; },
    fail(f) { if (state === 'rej') { f(value); } else if (!state) { handlers.fail.push(f); } return d; },
    resolve(v) { if (state) return d; state = 'res'; value = v; handlers.done.forEach((f) => f(v)); return d; },
    reject(v) { if (state) return d; state = 'rej'; value = v; handlers.fail.forEach((f) => f(v)); return d; },
    promise() { return d; }
  };
  return d;
}

function jQuery(arg) {
  if (typeof arg === 'function') { arg(); return {}; }
  const api = {
    off() { return api; }, on() { return api; }, find() { return api; },
    each() { return api; }, attr() { return undefined; }, val() { return undefined; },
    text() { return api; }, html() { return api; }, append() { return api; },
    prop() { return api; }, slideToggle() { return api; },
    toggleClass() { return api; }, addClass() { return api; },
    removeClass() { return api; }, css() { return api; }
  };
  return api;
}
jQuery.Deferred = Deferred;
jQuery.isArray = Array.isArray;
jQuery.extend = function (a, b) { return Object.assign({}, a, b); };
jQuery.each = function (list, fn) { (list || []).forEach((v, i) => fn(i, v)); return list; };

/**
 * Boot the controller with one page URL and one CSRF token. Returns the
 * requests it issued (method, url, headers, body) captured from the XHR stub.
 */
function boot(search, token) {
  const requests = [];
  let current = null;

  function XHR() {}
  XHR.prototype.open = function (method, url) {
    current = { method: method, url: url, headers: {}, body: null };
    requests.push(current);
  };
  XHR.prototype.setRequestHeader = function (name, value) {
    if (current) { current.headers[String(name).toLowerCase()] = String(value); }
  };
  XHR.prototype.send = function (body) {
    if (current) { current.body = body; }
    let action = '';
    try { action = JSON.parse(body).action; } catch (e) { /* not JSON */ }
    this.status = 200;
    this.responseText = JSON.stringify({ ok: true, data: action === 'get-settings'
      ? { settings: {}, defaults: {} } : { plugins: [], containers: [] } });
    if (typeof this.onload === 'function') { this.onload(); }
  };

  const windowStub = {
    location: { search: search, href: PAGE, origin: ORIGIN, protocol: 'https:', host: 'unraid.example' },
    csrf_token: token,
    localStorage: { getItem() { return null; }, setItem() {} },
    innerHeight: 800,
    pageYOffset: 0,
    addEventListener() {},
    swal() {},
    open() {},
    NchanSubscriber: function () {
      this.on = function () {};
      this.start = function () {};
      this.stop = function () {};
    },
    jQuery
  };
  const documentStub = {
    readyState: 'complete',
    baseURI: PAGE,
    body: { appendChild() {} },
    documentElement: { scrollHeight: 1000, scrollTop: 0 },
    addEventListener() {},
    createElement() { return { appendChild() {}, className: '', textContent: '' }; },
    getElementById() { return null; },
    querySelector() { return null; },
    querySelectorAll() { return []; },
    getElementsByClassName() { return []; }
  };

  global.XMLHttpRequest = XHR;
  new Function('window', 'document', src + '\n;return window.ThreeU;')(windowStub, documentStub);
  return requests;
}

function statusRequest(requests) {
  return requests.filter((r) => {
    try { return JSON.parse(r.body).action === 'get-status'; } catch (e) { return false; }
  })[0] || null;
}

// Asserts
let pass = 0;
const failures = [];
function eq(exp, got, msg) {
  if (exp === got) { pass++; return; }
  failures.push(msg + ' — expected ' + JSON.stringify(exp) + ', got ' + JSON.stringify(got));
}
function ok(cond, msg) { eq(true, !!cond, msg); }

function scenario(name, search, expectedHeader, expectedUrl) {
  const req = statusRequest(boot(search, TOKEN));
  ok(req !== null, name + ': the controller issues get-status');
  if (!req) { return; }
  eq(expectedUrl, req.url, name + ': the request URL is the expected one');
  eq(expectedHeader ? TOKEN : undefined, req.headers['x-csrf-token'],
    name + ': the X-CSRF-Token header is ' + (expectedHeader ? 'sent' : 'withheld'));
  /* the token is the only credential in this request; a leaked header is the
     whole CSRF finding, so the absence must be by omission, not an empty value */
  if (expectedHeader) { eq('application/json', req.headers['content-type'], name + ': the JSON body still asks for JSON'); }
}

/**
 * A refused override must not reach the wire at all: the page keeps the
 * default data plane and no request carries the supplied URL. The token then
 * travels to api.php, which is this page's own origin — the safe destination.
 */
function refused(name, search, value) {
  const requests = boot(search, TOKEN);
  const req = statusRequest(requests);
  ok(req !== null, name + ': the controller issues get-status');
  if (!req) { return; }
  eq(DEFAULT_API, req.url, name + ': the request stays on the default api.php');
  eq(TOKEN, req.headers['x-csrf-token'], name + ': the token goes to the same-origin default only');
  ok(requests.every((r) => String(r.url).indexOf(value) === -1),
    name + ': no request carries the supplied value');
}

// Legitimate: the shipped default and an on-origin fixture
scenario('default api path', '', true, DEFAULT_API);
scenario('relative fixture path',
  '?threeu-api=' + encodeURIComponent('fixture.json'), true,
  ORIGIN + '/plugins/3u/fixture.json');
scenario('absolute same-origin fixture',
  '?threeu-api=' + encodeURIComponent(ORIGIN + DEFAULT_API), true, ORIGIN + DEFAULT_API);
scenario('protocol-relative same-origin fixture',
  '?threeu-api=' + encodeURIComponent('//unraid.example/plugins/3u/fixture.json'), true,
  'https://unraid.example/plugins/3u/fixture.json');

// Attack and alternate representations
refused('protocol-relative cross-origin override (the reported attack)',
  '?threeu-api=' + encodeURIComponent('//example.invalid/collect'), 'example.invalid');
refused('absolute cross-origin override',
  '?threeu-api=' + encodeURIComponent('https://example.invalid/collect'), 'example.invalid');
refused('javascript: scheme override',
  '?threeu-api=' + encodeURIComponent('javascript:alert(1)'), 'javascript:');
refused('same-origin path outside the plugin directory',
  '?threeu-api=' + encodeURIComponent('/webGui/redirect.php?url=/x'), 'redirect.php');

// The query parser still decodes: the value is refused, not dropped
refused('percent-encoded cross-origin override',
  '?threeu-api=%2f%2fexample.invalid%2fcollect', 'example.invalid');
const decoded = statusRequest(boot('?threeu-api=%2f%2fexample.invalid%2fcollect', TOKEN));
eq(DEFAULT_API, decoded && decoded.url, 'a %2f-encoded cross-origin value decodes and is then refused');

if (failures.length) {
  failures.forEach((f) => console.error('  FAIL: ' + f));
  console.log(pass + ' passed, ' + failures.length + ' failed');
  process.exit(1);
}
console.log(pass + ' passed, 0 failed');
process.exit(0);
