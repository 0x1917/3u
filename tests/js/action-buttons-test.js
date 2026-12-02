/*
 * Action-column harness for threeu.js: loads the real module
 * against a stub DOM and a canned status, then asserts what the action cell of
 * every rendered row actually contains —
 *   - a pinned-tag row (a watched row with no update available) renders a real,
 *     disabled update button, never the bare sentence "edit tag to update",
 *   - no action cell carries loose text at all: every control in the column is
 *     a button (or the cell is empty),
 *   - the actionable row keeps its live update button,
 *   - one row per registry host renders that registry's own glyph and page,
 *     from the API's `registryLink` descriptor (never from the image string),
 *   - an unknown glyph id falls back to the generic cube,
 *   - a row carrying `supportUrl` renders no forum glyph at all, including a
 *     plugin row (which gets no registry button either).
 * Run by tests/ActionButtonTest.php under node; exits non-zero on any failure.
 */
'use strict';
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');
const SRC = path.join(ROOT, 'source', 'javascript', 'threeu.js');
const src = require('./threeu-source').source();

/* the picker's wording lives in the .page markup; renderTable rewrites each
   option as "<label> (count)", so the stub select must start from the shipped
   labels the way the browser does */
const PAGE = fs.readFileSync(path.join(ROOT, 'source', 'pages', 'ThreeUContainers.page'), 'utf8');
const VIEW_LABELS = {};
for (const v of ['updates', 'errors', 'ignored', 'all']) {
  const m = new RegExp('<option value="' + v + '">([^<]*)</option>').exec(PAGE);
  VIEW_LABELS[v] = m ? m[1] : v;
}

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
  const el = (arg && typeof arg === 'object') ? arg : {};
  const api = {
    off() { return api; },
    on(type, sel, fn) {
      el.__handlers = el.__handlers || {};
      if (typeof sel === 'function') { el.__handlers[type] = sel; }
      else { el.__handlers[type + ' ' + sel] = fn; }
      return api;
    },
    attr(name) {
      return (el.attributes && el.attributes[name] !== undefined) ? el.attributes[name] : undefined;
    },
    find() { return api; },
    each() { return api; },
    slideToggle() { return api; },
    toggleClass() { return api; }
  };
  return api;
}
jQuery.Deferred = Deferred;
jQuery.isArray = Array.isArray;
jQuery.extend = function (a, b) { return Object.assign({}, a, b); };
jQuery.each = function (obj, fn) {
  if (Array.isArray(obj)) { obj.forEach((v, i) => fn(i, v)); } else { Object.keys(obj).forEach((k) => fn(k, obj[k])); }
  return obj;
};
jQuery.post = function () { return Deferred(); };

function stubEl() {
  return {
    innerHTML: '', textContent: '', value: '', style: {}, childNodes: [], className: '',
    checked: false, _classes: {}, _handlers: {}, attributes: {},
    getElementsByClassName(cls) { return this._classes[cls] || []; },
    getElementsByTagName() { return []; },
    setAttribute(n, v) { this.attributes[n] = v; },
    removeAttribute(n) { delete this.attributes[n]; },
    getAttribute(n) { return this.attributes[n] === undefined ? null : this.attributes[n]; },
    insertBefore() {}, appendChild() {},
    querySelector() { return null; }, get firstChild() { return null; }, remove() {}
  };
}

const STATUS = {
  lastCheck: '2026-10-13T00:00:00Z', checking: false, caConflict: false,
  settingsDigest: 'abc123',
  plugins: [
    /* a plugin declaring a support URL: the exact row that lost the forum
       control. It must render no forum glyph and no registry button (a plugin
       has no image); its repository, ignore and update controls stay. */
    { id: 'p1.plg', name: 'plugone', installedVersion: '2026.01.01',
      upstreamVersion: '2026.02.01', available: true, flagged: true, actionable: true,
      error: null, ageDays: 3, repoUrl: 'https://github.com/example/plugone',
      supportUrl: 'https://forum.example/t/plugone',
      changelog: { source: 'plg-changes', cached: true } }
  ],
  containers: [
    /* the pinned-tag row: a fixed tag: 3U cannot retag it. It carries a
       supportUrl and a ghcr registryLink: the row must render the package
       page and no forum glyph. */
    { id: 'c1', name: 'pinned', image: 'ghcr.io/example/pinned:1.4.2', scheme: 'pinned',
      available: false, flagged: false, actionable: false, error: null, warning: null,
      ageDays: null, running: true, manager: 'dockerman', hasTemplate: true,
      supportUrl: 'https://forum.example/t/pinned',
      registryLink: { host: 'ghcr.io', url: 'https://github.com/example?tab=packages&q=pinned',
        glyph: 'github', title: 'GitHub Container Registry: open the package page' },
      changelog: { source: 'on-demand', cached: false } },
    { id: 'c2', name: 'nginx', image: 'library/nginx:alpine', scheme: 'digest',
      available: true, flagged: true, actionable: true, error: null, ageDays: 2,
      running: true, manager: 'dockerman', hasTemplate: true, watch: null,
      supportUrl: 'https://forum.example/t/nginx',
      registryLink: { host: 'docker.io', url: 'https://hub.docker.com/_/nginx',
        glyph: 'docker', title: 'Docker Hub: open the image page' } },
    { id: 'c3', name: 'ignored', image: 'acme/thing:1', scheme: 'digest',
      available: true, flagged: false, actionable: true, ignored: true, error: null,
      ageDays: 1, running: false, manager: 'dockerman', hasTemplate: true, watch: null,
      registryLink: { host: 'docker.io', url: 'https://hub.docker.com/r/acme/thing',
        glyph: 'docker', title: 'Docker Hub: open the image page' } },
    /* lscr.io: the LinuxServer image page */
    { id: 'c4', name: 'plex', image: 'lscr.io/linuxserver/plex:latest', scheme: 'digest',
      available: false, flagged: false, actionable: true, error: null, ageDays: null,
      running: true, manager: 'dockerman', hasTemplate: true, watch: null,
      supportUrl: 'https://forum.example/t/plex',
      registryLink: { host: 'lscr.io', url: 'https://github.com/linuxserver/docker-plex/pkgs/container/plex',
        glyph: 'cubes', title: 'LinuxServer: open the image page' } },
    /* a host 3U knows no page shape for: the registry's own repository page */
    { id: 'c5', name: 'node-exporter', image: 'quay.io/prometheus/node-exporter:v1.8.0',
      scheme: 'digest', available: false, flagged: false, actionable: true, error: null,
      ageDays: null, running: true, manager: 'dockerman', hasTemplate: true, watch: null,
      registryLink: { host: 'quay.io', url: 'https://quay.io/prometheus/node-exporter',
        glyph: 'cube', title: 'quay.io: open the registry page' } },
    /* an id the renderer does not know: registryGlyph must take the cube,
       never interpolate the id into a Font Awesome class */
    { id: 'c6', name: 'odd-glyph', image: 'registry.example/odd/app:1',
      scheme: 'digest', available: false, flagged: false, actionable: true, error: null,
      ageDays: null, running: true, manager: 'dockerman', hasTemplate: true, watch: null,
      registryLink: { host: 'registry.example', url: 'https://registry.example/odd/app',
        glyph: 'bogus-glyph', title: 'registry.example: open the registry page' } }
  ]
};

function boot() {
  const els = {};
  const wrap = stubEl();
  els['threeu-table-containers'] = wrap;
  const pluginWrap = stubEl();
  els['threeu-table-plugins'] = pluginWrap;
  const bar = stubEl(), view = stubEl(), upd = stubEl(), label = stubEl(), rfr = stubEl();
  view.options = Object.keys(VIEW_LABELS).map((v) => {
    const opt = stubEl();
    opt.value = v;
    opt.textContent = VIEW_LABELS[v];
    return opt;
  });
  /* a live option list, like a real <select>: the module takes an option out
     when its filter has no rows and puts it back when one returns */
  view.removeChild = (opt) => {
    const i = view.options.indexOf(opt);
    if (i >= 0) { view.options.splice(i, 1); }
  };
  view.appendChild = (opt) => { view.options.push(opt); };
  upd._classes['thu-updateall-label'] = [label];
  bar._classes['thu-view'] = [view];
  bar._classes['thu-refresh'] = [rfr];
  els['threeu-bar-containers'] = bar;
  const foot = stubEl();
  foot._classes['thu-updateall'] = [upd];
  els['threeu-foot-containers'] = foot;
  /* the tab's page root holds both chrome slots; the bulk controls are found
     from here (the page owns them, not the bar that happens to hold one) */
  const pageRoot = stubEl();
  pageRoot._classes['thu-updateall'] = [upd];
  els['threeu-tab-containers'] = pageRoot;

  const documentStub = {
    readyState: 'complete',
    body: stubEl(),
    addEventListener() {},
    createElement() { return stubEl(); },
    getElementById(id) { return els[id] || null; }
  };
  const windowStub = {
    location: { search: '' },
    localStorage: { getItem() { return null; }, setItem() {} },
    swal() {},
    NchanSubscriber: function () {
      this.on = function () {};
      this.start = function () {};
      this.stop = function () {};
    },
    jQuery
  };

  const XHR = function () {};
  XHR.prototype.open = function () {};
  XHR.prototype.setRequestHeader = function () {};
  XHR.prototype.send = function (body) {
    let action = '';
    try { action = JSON.parse(body).action; } catch (e) { /* ignore */ }
    this.status = 200;
    if (action === 'get-status') {
      this.responseText = JSON.stringify({ ok: true, data: STATUS });
    } else if (action === 'get-settings') {
      this.responseText = JSON.stringify({ ok: true, data: { settings: {}, defaults: {} } });
    } else {
      this.responseText = JSON.stringify({ ok: true, data: {} });
    }
    if (this.onload) { this.onload(); }
  };
  global.XMLHttpRequest = XHR;

  new Function('window', 'document', src + '\n;return window.ThreeU;')(windowStub, documentStub);
  return { wrap, view, pluginWrap };
}

// Asserts
let pass = 0;
const failures = [];
function eq(exp, got, msg) {
  if (exp === got) { pass++; return; }
  failures.push(msg + ' — expected ' + JSON.stringify(exp) + ', got ' + JSON.stringify(got));
}
function ok(cond, msg) { eq(true, !!cond, msg); }

/* the text an action cell shows a user: its markup with every tag removed */
function cellText(cell) {
  let s = cell, prev;
  do { prev = s; s = s.replace(/<[^>]*>/g, ''); } while (s !== prev);
  return s.trim();
}
function rowFor(html, name) {
  return html.split('<tr>').find((r) => r.indexOf('>' + name + '<') >= 0 || r.indexOf(name) >= 0) || '';
}
function cellOf(row) {
  const m = /<td data-col="Actions" class="thu-actions">([\s\S]*?)<\/td>\s*<\/tr>/.exec(row);
  return m ? m[1] : '';
}

const { wrap, view, pluginWrap } = boot();
view.__handlers.change.call({ value: 'all' });
const html = wrap.innerHTML;
const pluginHtml = pluginWrap.innerHTML;

// Sensitivity: the raw-text check really sees a bare sentence
eq('edit tag to update',
  cellText('<span class="threeu-sub">edit tag to update</span>'),
  'sensitivity: the action-cell text check exposes a bare sentence');

// The pinned-tag row renders a button
const pinnedRow = rowFor(html, 'pinned');
const pinnedCell = cellOf(pinnedRow);
ok(pinnedCell.indexOf('<button') >= 0, 'the pinned-tag row puts a button in its action cell');
ok(/thu-updbtn/.test(pinnedCell), 'the pinned-tag control is the row update button');
ok(/<button[^>]*\sdisabled/.test(pinnedCell), 'and it is disabled — there is no retag action to offer');
ok(pinnedCell.indexOf('fa-cloud-download') >= 0, 'it keeps the update glyph, like every other row update control');
ok(pinnedCell.indexOf('edit tag to update') < 0, 'the raw sentence never reaches the action column');
ok(/title="Pinned tag[^"]*change the tag where the container is defined/.test(pinnedCell),
  'the explanation moved into the button tooltip — and it says where the tag can be changed');

// No action cell carries loose text
/* split('<tr>') gives the head prefix, the header row, then one segment per
   entry row; the entries are everything after the header */
const rows = html.split('<tr>').slice(2);
eq(6, rows.length, 'the all view renders the six canned rows');
for (const row of rows) {
  const cell = cellOf(row);
  ok(cell.length > 0, 'every rendered row has an action cell');
  eq('', cellText(cell), 'an action cell holds buttons only, never visible text');
}

// The registry button: one row per host
/* Each row's glyph and destination come from the API's registryLink
   descriptor; the harness supplies a descriptor per host, so the assertions
   below pin what the renderer does with it. */
function cellNamed(name) { return cellOf(rowFor(html, name)); }
function openUrl(cell) {
  const m = /data-tu-open="([^"]*)"/.exec(cell);
  return m ? m[1].replace(/&amp;/g, '&') : null;
}
function titleOf(cell) {
  const m = /title="([^"]*)"/.exec(cell);
  return m ? m[1] : null;
}

const dockerCell = cellNamed('nginx');
eq('https://hub.docker.com/_/nginx', openUrl(dockerCell),
  'a docker.io row opens the image page on Docker Hub');
ok(dockerCell.indexOf('M20.664 4') >= 0 && dockerCell.indexOf('fill="currentColor"') >= 0,
  '...wearing the embedded Docker whale, not a font glyph');
eq('Docker Hub: open the image page', titleOf(dockerCell), '...and the tooltip names Docker Hub');

const ghcrCell = cellNamed('pinned');
eq('https://github.com/example?tab=packages&q=pinned', openUrl(ghcrCell),
  'a ghcr.io row opens the owner\'s package list on GitHub');
eq(true, ghcrCell.indexOf('<i class="fa fa-github"></i>') >= 0,
  '...wearing the GitHub glyph');
eq('GitHub Container Registry: open the package page', titleOf(ghcrCell),
  '...and the tooltip names the GitHub Container Registry');

const lscrCell = cellNamed('plex');
eq('https://github.com/linuxserver/docker-plex/pkgs/container/plex', openUrl(lscrCell),
  'an lscr.io row opens the LinuxServer package page on GitHub Packages');
eq(true, lscrCell.indexOf('<i class="fa fa-cubes"></i>') >= 0,
  '...wearing the packages glyph, the same one a ghcr row wears');
eq('LinuxServer: open the image page', titleOf(lscrCell), '...and the tooltip names LinuxServer');

const otherCell = cellNamed('node-exporter');
eq('https://quay.io/prometheus/node-exporter', openUrl(otherCell),
  'any other host opens that host\'s own repository page');
eq(true, otherCell.indexOf('<i class="fa fa-cube"></i>') >= 0,
  '...wearing the generic cube glyph');
eq('quay.io: open the registry page', titleOf(otherCell), '...and the tooltip names the host');

/* an unknown glyph id takes the generic cube: the id is never interpolated
   into the class, so a descriptor cannot name an arbitrary icon */
const oddCell = cellNamed('odd-glyph');
eq(true, oddCell.indexOf('<i class="fa fa-cube"></i>') >= 0,
  'an unknown glyph id falls back to the generic cube');
eq(false, oddCell.indexOf('bogus-glyph') >= 0,
  '...and the unchecked id never reaches the markup');

/* The plugin row */
/* A plugin has no image, so it has no registry button; it declared a support
   URL and must not render it. Repository, ignore and update stay. */
const plugRow = rowFor(pluginHtml, 'plugone');
const plugCell = cellOf(plugRow);
ok(plugCell.length > 0, 'the plugin row renders an action cell');
eq('https://github.com/example/plugone', openUrl(plugCell),
  'the plugin row keeps its repository button');
eq(1, (plugCell.match(/data-tu-open=/g) || []).length,
  '...and it is the row\'s only outward control: a plugin gets no registry button');
eq(3, (plugCell.match(/<button/g) || []).length,
  'the plugin row has repository, ignore and update');
ok(plugCell.indexOf('data-tu-ig="plugins"') >= 0, '...with its ignore control');
ok(plugCell.indexOf('data-tu-up="plugins" data-tu-id="p1.plg"') >= 0, '...and its update control');

// The actionable row keeps its live control
const liveRow = rowFor(html, 'nginx');
const liveCell = cellOf(liveRow);
ok(/<button[^>]*data-tu-up="containers" data-tu-id="c2"/.test(liveCell),
  'an actionable row still renders its live update button');

if (failures.length) {
  failures.forEach((f) => console.error('  FAIL: ' + f));
  console.log(pass + ' passed, ' + failures.length + ' failed');
  process.exit(1);
}
console.log(pass + ' passed, 0 failed');
process.exit(0);
