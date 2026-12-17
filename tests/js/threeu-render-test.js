/*
 * Render harness for threeu.js: loads the real module against a stub DOM and
 * a canned API, then asserts what the table actually renders —
 *   - the default view lists only rows with a valid update,
 *   - the error view lists the error rows,
 *   - the all view lists every row and shows the uncovered/compose chips,
 *   - the Age cell carries a value, and a missing value renders the one
 *     consistent placeholder.
 * Run by tests/JsViewTest.php under node; exits non-zero on any failure.
 */
'use strict';
const fs = require('fs');
const path = require('path');

const SRC = process.argv[2]
  || path.join(__dirname, '..', '..', 'source', 'javascript', 'threeu.js');
const src = require('./threeu-source').source();
const NIL = '-';
/* the ONE placeholder markup: one span, one style, in every column */
const NILSPAN = '<span class="thu-nil">' + NIL + '</span>';
const ROOT = path.join(__dirname, '..', '..');

/* The picker's wording lives in the .page markup (t_53f76b2a): threeu.js only
   reads an option's own text once and appends the count. The harness reads the
   shipped markup, so the stub <select> below is built from the real labels and
   a wording change that never reaches the page is caught here. */
const PAGE_NAMES = ['ThreeUPlugins.page', 'ThreeUContainers.page'];
const PAGES = {};
for (const name of PAGE_NAMES) {
  PAGES[name] = fs.readFileSync(path.join(ROOT, 'source', 'pages', name), 'utf8');
}
function optionText(html, value) {
  const m = new RegExp('<option value="' + value + '">([^<]*)</option>').exec(html);
  return m ? m[1] : null;
}
const VIEW_LABELS = {};
/* every filter option the shipped markup offers, so a new view is covered by
   the harness without a second list to keep in step */
for (const m of PAGES['ThreeUContainers.page'].matchAll(/<option value="([a-z]+)">([^<]*)<\/option>/g)) {
  VIEW_LABELS[m[1]] = m[2];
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
      /* a delegated handler is keyed by selector (the harness dispatches one
         explicitly); a plain handler keeps the bare event key */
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
jQuery.post = function (url, data) { POSTS.push({ url, data }); return Deferred(); };
const POSTS = [];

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
    { id: 'a.plg', name: 'a', author: 'Example Author',
      installedVersion: '2026.01.01', upstreamVersion: '2026.02.01',
      available: true, flagged: true, actionable: true, error: null, ageDays: 3,
      changelog: { source: 'plg-changes', cached: true },
      icon: '/plugins/3u/images/3u.png', repoUrl: 'https://github.com/example/a',
      launchUrl: '/Settings/Userscripts' },
    { id: 'b.plg', name: 'b', installedVersion: '1.0.0',
      /* The shape that used to size the whole Upstream column
         — a repository publishing a long commit-sha tag instead of a version */
      upstreamVersion: 'fe65b372a4388552e9f4a1fe54251b2321f042fa-02',
      available: true, flagged: true, actionable: true, error: null, ageDays: null,
      icon: 'file-text-o', repoUrl: 'https://github.com/example/b' },
    { id: 'c.plg', name: 'c', installedVersion: '1.0.0', upstreamVersion: null,
      available: false, flagged: false, actionable: false, error: 'no-upstream', ageDays: null,
      icon: 'icon-preclear' },
    { id: 'd.plg', name: 'd', installedVersion: '2.0.0', upstreamVersion: '2.1.0',
      available: true, flagged: false, actionable: true, ignored: true, error: null, ageDays: 400 }
  ],
  containers: [
    { id: 'c1', name: 'c1', image: 'library/nginx:alpine', tag: 'alpine', scheme: 'digest', available: true,
      flagged: true, actionable: true, error: null, warning: null, ageDays: 2, running: true,
      manager: 'dockerman', hasTemplate: true,
      installedVersion: 'alpine:d4e5f6', upstreamVersion: 'alpine:0f9a8b',
      localDigest: 'd4e5f6', remoteDigest: '0f9a8b',
      localDigestFull: 'sha256:0f1e2d3c4b5a6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f6',
      remoteDigestFull: 'sha256:9a8b7c6d5e4f3a2b1c0d9e8f7a6b5c4d3e2f1a0b9c8d7e6f5a4b3c2d1e0f9a8b',
      webui: 'http://192.0.2.10:8080/',
      localCreated: '2026-01-02T03:04:05Z', watch: null,
      icon: '/state/plugins/dynamix.docker.manager/images/nginx-icon.png',
      changelog: { source: 'on-demand', cached: false } },
    { id: 'c2', name: 'c2', image: 'local/img:1', scheme: 'digest', available: false, flagged: false,
      actionable: false, error: 'docker', warning: null, ageDays: null, running: true,
      manager: 'dockerman', hasTemplate: true, icon: null },
    { id: 'c3', name: 'c3', image: 'valkey/valkey:8', scheme: 'digest', available: false, flagged: false,
      actionable: false, error: null, warning: 'digest-plane-uncovered', ageDays: null, running: true,
      manager: 'composeman', hasTemplate: false, icon: 'http://icons.example/valkey.png' },
    { id: 'c4', name: 'c4', image: 'redis:latest', scheme: 'digest', available: false, flagged: false,
      actionable: false, error: null, warning: null, ageDays: null, running: true,
      manager: 'dockerman', hasTemplate: true },
    { id: 'c5', name: 'c5', image: 'acme/thing:1', scheme: 'digest', available: true, flagged: false,
      actionable: true, ignored: true, error: null, warning: null, ageDays: 1, heldReason: 'age', running: false,
      manager: 'dockerman', hasTemplate: true }
  ]
};

function boot(source, doc, clDoc) {
  const els = {};
  const bars = {};
  for (const kind of ['plugins', 'containers']) {
    const wrap = stubEl();
    els[kind === 'plugins' ? 'threeu-table-plugins' : 'threeu-table-containers'] = wrap;
    const bar = stubEl();
    const view = stubEl(), upd = stubEl(), label = stubEl(), rfr = stubEl(), stamp = stubEl();
    const barUpd = stubEl(), barLabel = stubEl();
    /* the filter <select> as the .page ships it: one option per filter, the
       label's wording owned by the markup (threeu.js appends the count). The
       option list is live like a real <select>: the module takes an option out
       when its filter has no rows and puts it back when one returns. */
    view.options = Object.keys(VIEW_LABELS).map((v) => {
      const opt = stubEl();
      opt.value = v;
      opt.textContent = VIEW_LABELS[v];
      return opt;
    });
    view.removeChild = (opt) => {
      const i = view.options.indexOf(opt);
      if (i >= 0) { view.options.splice(i, 1); }
    };
    view.appendChild = (opt) => { view.options.push(opt); };
    upd._classes['thu-updateall-label'] = [label];
    barUpd._classes['thu-updateall-label'] = [barLabel];
    bar._classes['thu-view'] = [view];
    bar._classes['thu-refresh'] = [rfr];
    bar._classes['thu-updated'] = [stamp];
    /* The toolbar carries a bulk control too, beside Refresh */
    bar._classes['thu-updateall'] = [barUpd];
    els[kind === 'plugins' ? 'threeu-bar-plugins' : 'threeu-bar-containers'] = bar;
    /* the large bulk control lives in the tab's footer bar */
    const foot = stubEl();
    foot._classes['thu-updateall'] = [upd];
    foot._classes['thu-updateall-big'] = [upd];
    els[kind === 'plugins' ? 'threeu-foot-plugins' : 'threeu-foot-containers'] = foot;
    /* the tab's page root is where the module finds its bulk controls; a third
       control that sits outside both chrome bars still counts and disables
       from the same checked set */
    const strayUpd = stubEl(), strayLabel = stubEl();
    strayUpd._classes['thu-updateall-label'] = [strayLabel];
    const pageRoot = stubEl();
    pageRoot._classes['thu-updateall'] = [barUpd, upd, strayUpd];
    els[kind === 'plugins' ? 'threeu-tab-plugins' : 'threeu-tab-containers'] = pageRoot;
    bars[kind] = { bar, foot, view, wrap, upd, label, rfr, stamp, barUpd, barLabel, strayUpd, strayLabel, pageRoot };
  }
  /* the landing panel: the stat tiles are the summary a user reads against
     the tabs, so the harness gives them a home and the scenarios can read
     what the tiles say */
  const landing = stubEl();
  const tiles = {};
  for (const cls of ['thu-stat-cont-flag', 'thu-stat-plug-flag', 'thu-stat-cont-total',
                     'thu-stat-plug-total', 'thu-stat-pinned']) {
    tiles[cls] = stubEl();
    landing._classes[cls] = [tiles[cls]];
  }
  const lastcheck = stubEl(), lasterror = stubEl(), version = stubEl(), chk = stubEl();
  landing._classes['thu-lastcheck'] = [lastcheck];
  landing._classes['thu-lasterror'] = [lasterror];
  landing._classes['thu-app-version'] = [version];
  landing._classes['thu-check-now'] = [chk];
  els['threeu-landing'] = landing;
  const documentStub = {
    readyState: 'complete',
    body: stubEl(),
    /* page metrics for the floating footer control: the page foot is far
       below the viewport in every scenario here */
    documentElement: { scrollHeight: 2000, scrollTop: 0 },
    addEventListener() {},
    createElement() { return stubEl(); },
    getElementById(id) { return els[id] || null; }
  };
  /* the dialog the module opens (the bulk confirmation and the runs): every
     call is recorded with its callback, so a test can read the copy and answer
     it — the same shape sweetalert v1 hands the caller. v1 also exports
     swal.close(); the bulk path must NOT close the confirmation itself, or the
     library's post-callback close would hide the run's console, so the harness records close calls too. */
  const swalCalls = [];
  const swalClosed = [];
  function swalStub(opts, cb) { swalCalls.push({ opts, cb }); }
  swalStub.close = function () { swalClosed.push(true); };
  /* the nchan stream the module subscribes to: emit() pushes a runner line
     through the registered message handler, exactly as the channel does. */
  const subs = [];
  const windowStub = {
    location: { search: '' },
    localStorage: { getItem() { return null; }, setItem() {} },
    innerHeight: 800,
    pageYOffset: 0,
    swal: swalStub,
    NchanSubscriber: function (url) {
      this.url = url;
      this.running = false;
      this.on = function (evt, fn) { if (evt === 'message') { subs.push({ url, fn }); } };
      this.start = function () { this.running = true; };
      this.stop = function () { this.running = false; };
    },
    jQuery
  };

  // canned data plane: resolve synchronously with the fixture. Must exist
  // BEFORE the module loads — providing window.jQuery makes the IIFE start the
  // controller immediately (the page-load path this harness reproduces).
  const sent = [];
  const XHR = function () {};
  XHR.prototype.open = function () {};
  XHR.prototype.setRequestHeader = function () {};
  XHR.prototype.send = function (body) {
    let action = '';
    try { sent.push(JSON.parse(body)); action = JSON.parse(body).action; } catch (e) { /* ignore */ }
    this.status = 200;
    if (action === 'get-status') {
      this.responseText = JSON.stringify({ ok: true, data: doc || STATUS });
    } else if (action === 'get-settings') {
      this.responseText = JSON.stringify({ ok: true, data: { settings: {}, defaults: {} } });
    } else if (action === 'get-changelog' && clDoc !== undefined) {
      this.responseText = JSON.stringify({ ok: true, data: clDoc });
    } else {
      this.responseText = JSON.stringify({ ok: true, data: {} });
    }
    if (this.onload) { this.onload(); }
  };
  global.XMLHttpRequest = XHR;

  const code = source === undefined ? src : source;
  const api = new Function('window', 'document', code + '\n;return window.ThreeU;')(windowStub, documentStub);
  /* the runner's own narration arrives on the plugins channel */
  function emit(line) {
    subs.filter((s) => s.url === '/sub/plugins').forEach((s) => s.fn(line));
  }
  return { api, bars, sent, swalCalls, swalClosed, emit, XHR, tiles };
}

// Asserts
let pass = 0;
const failures = [];
function eq(exp, got, msg) {
  if (exp === got) { pass++; return; }
  failures.push(msg + ' — expected ' + JSON.stringify(exp) + ', got ' + JSON.stringify(got));
}
function rowsIn(html) { return Math.max(0, (html.match(/<tr>/g) || []).length - 1); } // minus the header row
/* the filter dropdown's option labels, as the browser would show them */
function optLabels(select) { return select.options.map((o) => o.textContent).join(' | '); }
/* The picker offers a filter only while a row qualifies — an option
   with nothing to list is taken out of the <select> entirely, so presence in
   `options` IS what a reader can choose. */
function showsView(select, view) {
  return select.options.some((o) => o.value === view);
}
/* the count printed beside an offered option ("Errors (2)" -> 2) */
function printedCount(select, view) {
  const opt = select.options.find((o) => o.value === view) || {};
  const m = /\((\d+)\)$/.exec(String(opt.textContent || ''));
  return m ? Number(m[1]) : -1;
}
/* 3U's log lines arrive in the canonical shape `ts:level:3u: message`
   (threeu_log_line); the harness emits them with one fixed stamp. */
/* a live line, stamped now: a page keeps only lines from its own lifetime */
function log(level, msg) {
  const d = new Date();
  const p2 = (n) => String(n).padStart(2, '0');
  return d.getFullYear() + '-' + p2(d.getMonth() + 1) + '-' + p2(d.getDate()) + ' ' +
    p2(d.getHours()) + ':' + p2(d.getMinutes()) + ':' + p2(d.getSeconds()) + ':' + level + ':3u: ' + msg;
}

const { api, bars, sent, swalCalls, swalClosed, emit } = boot();
const cont = bars.containers, plug = bars.plugins;

// Default view: valid updates only
/* a row with a changelog source renders an EXTRA <tr> after its entry: the
   changelog row. rowsIn() counts bare '<tr>', so the changelog row
   is not part of these counts */
eq(1, rowsIn(cont.wrap.innerHTML), 'containers default view renders only the row with an update');
eq(true, cont.wrap.innerHTML.indexOf('library/nginx:alpine') >= 0, 'the updating container is listed');
eq(false, cont.wrap.innerHTML.indexOf('thu-chip-error') >= 0, 'the error row is NOT in the default view');
eq(false, cont.wrap.innerHTML.indexOf('valkey/valkey:8') >= 0, 'the uncovered row is NOT in the default view');
eq(false, cont.wrap.innerHTML.indexOf('acme/thing:1') >= 0, 'the ignored container is NOT in the default view');
eq('Updates (1) | Errors (1) | Ignored (1) | Ineligible (1) | All (5)', optLabels(cont.view),
  'the filter dropdown carries one count per filter — the toolbar has no count line of its own');
eq('Updates (2) | Not offered (1) | Errors (1) | Ignored (1) | All (4)', optLabels(plug.view),
  'the plugin filter counts its own rows');
eq(' Update selected (0)', cont.label.textContent,
  'the bulk control defaults to none — it is congruent with the selection');
eq('disabled', cont.upd.attributes.disabled, 'and is greyed out while nothing is selected');

// Each tab dates its rows
/* Both list tabs print the last CHECK, from the same status stamp, so a reader
   can tell how fresh the list is without going back to the landing page. An
   update run never moves that stamp: only a check does. */
eq(true, String(cont.stamp.textContent).indexOf('Last checked: ') === 0,
  'the container tab dates its rows from the last check');
eq(true, String(plug.stamp.textContent).indexOf('Last checked: ') === 0,
  'the plugin tab dates its rows from the last check');
eq(false, String(cont.stamp.textContent).indexOf('never') >= 0,
  'a checked document dates the rows with the check time, never "never"');

/* The filter wording is markup-only. The module
   keys off the option's VALUE, never its visible text; the control's state
   comes from the selection, so a filter rename changes neither. */
cont.view.options[0].textContent = 'Renamed by the test';
cont.view.__handlers.change.call({ value: 'updates' });
eq(' Update selected (0)', cont.label.textContent,
  'a filter rename changes neither the count nor the state (the gating keys off the value)');
eq('Updates (1) | Errors (1) | Ignored (1) | Ineligible (1) | All (5)', optLabels(cont.view),
  'the count rewrite restores the markup wording — a count never accumulates into the label');

eq(2, rowsIn(plug.wrap.innerHTML), 'plugins default view renders both rows with an update');
eq(true, plug.wrap.innerHTML.indexOf('3d') >= 0, 'a computed age renders as 3d');
eq(true, plug.wrap.innerHTML.indexOf('data-col="Age"><span class="thu-age" title="3U has no release date for this version">?</span></td>') >= 0,
  'a row with no date renders the age placeholder, which says so on hover');
eq(false, plug.wrap.innerHTML.indexOf('d.plg') >= 0, 'the ignored plugin is NOT in the default view');

// Switch to the error view
cont.view.__handlers.change.call({ value: 'errors' });
eq(1, rowsIn(cont.wrap.innerHTML), 'errors view renders the one error row');
eq(true, cont.wrap.innerHTML.indexOf('thu-chip-error') >= 0 && cont.wrap.innerHTML.indexOf('>error</span>') >= 0,
  'the error row wears the one error pill');
eq(true, cont.wrap.innerHTML.indexOf('Docker did not answer, so this container was not checked') >= 0,
  'and the hover names the failure');
eq(' Update selected (0)', cont.label.textContent, 'the errors filter counts no selected entry');
eq('disabled', cont.upd.attributes.disabled, 'the errors filter keeps the bulk control greyed out');
eq('Updates (1) | Errors (1) | Ignored (1) | Ineligible (1) | All (5)', optLabels(cont.view),
  'the dropdown counts follow the data, not the active filter');

// Switch to the ignored view
cont.view.__handlers.change.call({ value: 'ignored' });
eq(1, rowsIn(cont.wrap.innerHTML), 'ignored view renders exactly the ignored row');
eq(true, cont.wrap.innerHTML.indexOf('acme/thing:1') >= 0, 'the ignored container is listed here');
eq(true, cont.wrap.innerHTML.indexOf('>ignored</span>') >= 0, 'the ignored row carries the ignored chip');
eq(true, cont.wrap.innerHTML.indexOf('update available') >= 0,
  'an ignored entry keeps its update-available status');
eq(false, cont.wrap.innerHTML.indexOf('min release age not met') >= 0,
  'the min-release-age pill is suppressed for an ignored entry');
eq(true, cont.wrap.innerHTML.indexOf('data-tu-ignored="1"') >= 0, 'the row offers the un-ignore control');
eq(true, cont.wrap.innerHTML.indexOf('fa-undo') >= 0, 'the un-ignore control shows the undo glyph');
const ignoredRow = cont.wrap.innerHTML.split('<tr>').find((r) => r.indexOf('acme/thing:1') >= 0) || '';
eq(true, ignoredRow.indexOf('thu-updbtn" disabled') >= 0, 'the update control is disabled on an ignored row');
eq(' Update selected (0)', cont.label.textContent,
  'the ignored filter does not preselect anything');
eq('disabled', cont.upd.attributes.disabled, 'so its bulk control stays greyed out until a row is checked');

plug.view.__handlers.change.call({ value: 'ignored' });
eq(1, rowsIn(plug.wrap.innerHTML), 'the plugins ignored view renders its ignored row');
eq(true, plug.wrap.innerHTML.indexOf('>ignored</span>') >= 0, 'the ignored plugin carries the ignored chip');
eq(true, plug.wrap.innerHTML.indexOf('update available') >= 0,
  'the ignored plugin keeps its update-available status too');
eq(true, plug.wrap.innerHTML.indexOf('data-tu-ignored="1"') >= 0, 'the ignored plugin offers the un-ignore control');
plug.view.__handlers.change.call({ value: 'updates' });

// Switch to the all view
cont.view.__handlers.change.call({ value: 'all' });
eq(5, rowsIn(cont.wrap.innerHTML), 'all view renders every detected row');
eq(true, cont.wrap.innerHTML.indexOf('>ineligible</span>') >= 0,
  'the uncovered row shows the one ineligible pill');
const uncoveredRow = cont.wrap.innerHTML.split('<tr>').find((r) => r.indexOf('>ineligible</span>') >= 0) || '';
eq(false, uncoveredRow.indexOf('thu-chip-error') >= 0, 'the uncovered row carries no red error chip');
eq(true, uncoveredRow.indexOf('thu-chip-unknown') >= 0,
  'the ineligible pill wears the unknown colour family');
eq(1, (uncoveredRow.match(/>ineligible<\/span>/g) || []).length,
  'one ineligible pill, never a second skipped pill');
eq(true, uncoveredRow.indexOf('>skipped<') < 0, 'no skipped pill beside the ineligible one');
eq(true, uncoveredRow.indexOf('title="Docker Compose runs this container; update it from the compose stack."') >= 0,
  'the compose row\'s ineligible hover says what to do about it');
eq(true, cont.wrap.innerHTML.indexOf('<td data-col="Age"><span class="thu-age" title="This version was released 2 days ago">2d</span></td>') >= 0, 'the age cell carries the value and names it on hover');
eq(true, cont.wrap.innerHTML.indexOf('data-col="Age"><span class="thu-age" title="3U has no release date for this version">?</span></td>') >= 0,
  'an undated row renders the age placeholder, never a blank cell');
const allIgnoredRow = cont.wrap.innerHTML.split('<tr>').find((r) => r.indexOf('acme/thing:1') >= 0) || '';
eq(true, allIgnoredRow.indexOf('>ignored</span>') >= 0, 'the ignored row keeps its chip in the all view');
eq(true, allIgnoredRow.indexOf('update available') >= 0,
  'and keeps its update-available status (ignore is not a status)');
eq(false, allIgnoredRow.indexOf('min release age not met') >= 0,
  'while the age pill stays suppressed');
/* The control is selection-driven on every filter, All
   included — it no longer counts (or force-updates) the whole list by itself */
eq(' Update selected (0)', cont.label.textContent,
  'the all filter does not preselect anything either');
eq('disabled', cont.upd.attributes.disabled, 'and its bulk control is greyed out too');
eq(true, /Select the containers/.test(cont.upd.attributes.title || ''),
  'the tooltip tells the user to select entries first');
eq('All (5)', optLabels(cont.view).split(' | ').pop(),
  'the All option still counts every detected row');

// Select-all and the selection-driven bulk controls
/* Every entry carries a checkbox in a column of its own at the far left, the
   Select header carries the select-all control, and BOTH bulk controls — the
   one beside Refresh and the large footer one — read the same checked set.
   With nothing checked the set is empty: both read "Update selected (0)" and
   are greyed out. They never fall back to the active filter's list. */
function selAttrs(html, id) {
  const row = html.split('<tr>').find((r) => r.indexOf('data-tu-sel=') >= 0
    && r.indexOf('data-tu-id="' + id + '"') >= 0) || '';
  const m = /data-tu-sel="([^"]*)" data-tu-id="([^"]*)"( checked="checked")?( disabled="disabled")?/.exec(row);
  return m ? { scope: m[1], id: m[2], checked: !!m[3], disabled: m[4] ? 'disabled' : undefined } : null;
}
cont.view.__handlers.change.call({ value: 'updates' });
const c1Row = cont.wrap.innerHTML.split('<tr>').find((r) => r.indexOf('data-tu-sel=') >= 0
  && r.indexOf('data-tu-id="c1"') >= 0) || '';
eq(true, /<th class="thu-sel-col"><input type="checkbox" class="thu-sel-box thu-sel-all" data-tu-selall="containers"/.test(cont.wrap.innerHTML),
  'the Select header carries the select-all control');
eq(true, c1Row.indexOf('<td class="thu-sel-col"') >= 0 &&
  c1Row.indexOf('<td class="thu-sel-col"') < c1Row.indexOf('<td data-col="Container"'),
  'the checkbox is the leftmost cell of the entry row');
const box = selAttrs(cont.wrap.innerHTML, 'c1');
eq(true, !!box, 'every entry renders a selection checkbox');
eq('containers', box.scope, 'the checkbox carries its tab scope');
eq(false, box.checked, 'and starts unchecked');
eq(true, /class="thu-sel-box"/.test(c1Row), 'the box is the styled selection control');

/* The default is none; BOTH buttons read that state */
eq(' Update selected (0)', cont.label.textContent, 'the footer control defaults to none');
eq('disabled', cont.upd.attributes.disabled, 'and is greyed out');
eq(' Update selected (0)', cont.barLabel.textContent, 'the toolbar control defaults to none too');
eq('disabled', cont.barUpd.attributes.disabled, 'and is greyed out as well');
eq(true, typeof cont.barUpd.__handlers.click === 'function', 'the toolbar control is wired');
eq(true, typeof cont.upd.__handlers.click === 'function', 'the footer control is wired');
const clickBulk = cont.barUpd.__handlers.click;
swalCalls.length = 0;
POSTS.length = 0;
clickBulk.call(cont.barUpd);
eq(0, swalCalls.length, 'clicking a greyed-out bulk control opens no dialog');
eq(0, POSTS.length, 'and starts nothing');

/* checking one entry lights both controls */
const changeSel = cont.wrap.__handlers['change.threeu [data-tu-sel]'];
eq(true, typeof changeSel === 'function', 'the checkboxes are wired as a delegated change handler');
POSTS.length = 0;
swalCalls.length = 0;
changeSel.call({ attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c1' }, checked: true });
eq(' Update selected (1)', cont.label.textContent,
  'checking an entry switches the footer control to the selected count');
eq(undefined, cont.upd.attributes.disabled, 'and it is live');
eq(true, /only the entries you checked/.test(cont.upd.attributes.title || ''),
  'the tooltip says the run touches the checked entries only');
eq(' Update selected (1)', cont.barLabel.textContent,
  'the toolbar control shows the same count');
eq(undefined, cont.barUpd.attributes.disabled, 'and is live as well');
/* The controls are found under the tab's page root, so a control the
   page renders outside both chrome bars is not left counting the old state */
eq(' Update selected (1)', cont.strayLabel.textContent,
  'every bulk control in the tab follows the checked set, wherever it sits');
eq(undefined, cont.strayUpd.attributes.disabled, 'and turns live with the selection');
eq(true, selAttrs(cont.wrap.innerHTML, 'c1').checked,
  'the repaint keeps the box checked — the state owns it, not the DOM');
eq(true, selAttrs(cont.wrap.innerHTML, 'c5') === null,
  'an entry outside the filter is not rendered, so it cannot be checked either');

/* the checked set outranks the filter: switching filters keeps counting it */
cont.view.__handlers.change.call({ value: 'ignored' });
eq(' Update selected (1)', cont.label.textContent,
  'a checked set survives a filter switch and still drives both controls');

/* The confirmation hands the dialog to the run instead of closing it
   first — v1 closes a dialog AFTER its callback, which would hide the run's
   brand-new console and leave a dead modal behind */
POSTS.length = 0;
swalCalls.length = 0;
swalClosed.length = 0;
clickBulk.call(cont.barUpd);
eq(1, swalCalls.length, 'the toolbar control asks for confirmation before it runs');
eq(true, /selected/i.test(swalCalls[0].opts.title || ''), 'the dialog names the selected set');
eq(0, POSTS.length, 'nothing runs before the user confirms');
eq(true, swalCalls[0].opts.showCancelButton === true, 'the dialog is cancellable');
eq(true, swalCalls[0].opts.closeOnConfirm === false,
  'the confirmation keeps its dialog open for the run to repaint');
swalCalls[0].cb(false);
eq(0, POSTS.length, 'cancelling runs nothing');
eq(0, swalClosed.length, 'cancelling closes nothing from the module side');
swalCalls[0].cb(true);
eq(0, swalClosed.length,
  'confirming never closes the dialog itself — run() repaints it in place');
eq(true, /^3u update-all containers --only c1( nchan)?$/.test(
  String((POSTS[POSTS.length - 1] || {}).data && (POSTS[POSTS.length - 1] || {}).data.cmd)),
  'confirming posts exactly the checked ids — the run touches those entries only');

/* A run in flight greys every row
   update control WITHOUT rotating its glyph; only the row the runner is ON
   swaps the cloud-download glyph for the spinning refresh arrows. The view
   switches back to Updates first: the run started from the Ignored view
   above, where c1 is not rendered. */
cont.view.__handlers.change.call({ value: 'updates' });
const rowHtml = (id) => cont.wrap.innerHTML.split('<tr>').find((r) => r.indexOf('data-tu-id="' + id + '"') >= 0) || '';
let busyRow = rowHtml('c1');
eq(true, busyRow.indexOf('thu-blocked') >= 0 && busyRow.indexOf('aria-busy') === -1,
  'a run in flight greys the row update control without spinning it');
eq('disabled', (selAttrs(cont.wrap.innerHTML, 'c1') || {}).disabled,
  'and its selection checkbox is disabled for the run');
emit(log('info', 'updating container c1 …'));
busyRow = rowHtml('c1');
eq(true, busyRow.indexOf('thu-updating') >= 0 && busyRow.indexOf('fa fa-refresh thu-spin') >= 0
  && busyRow.indexOf('fa-cloud-download') === -1,
  'the row the runner is on swaps its glyph for the spinning refresh arrows');
emit(log('info', 'DONE update-all'));
eq(true, rowHtml('c1').indexOf('data-tu-up=') >= 0,
  'the control is live again once the run has finished');

/* the same swap through the row's own Update button (the single-update
   path: no confirmation, the run starts from the click) */
{
  const clickUpd = cont.wrap.__handlers['click.threeu [data-tu-up]'];
  eq(true, typeof clickUpd === 'function', 'the row update control is wired as a delegated click handler');
  clickUpd.call({ attributes: { 'data-tu-up': 'containers', 'data-tu-id': 'c1' } });
  emit(log('info', 'updating container c1 …'));
  const single = rowHtml('c1');
  eq(true, single.indexOf('thu-updating') >= 0 && single.indexOf('fa fa-refresh thu-spin') >= 0,
    'a single row update swaps the glyph too (single path)');
  emit(log('info', 'DONE update'));
}

/* unchecking the last entry returns both controls to none */
cont.view.__handlers.change.call({ value: 'updates' });
changeSel.call({ attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c1' }, checked: false });
eq(' Update selected (0)', cont.label.textContent,
  'unchecking the last entry returns the footer control to none');
eq('disabled', cont.upd.attributes.disabled, 'and greys it out');
eq(' Update selected (0)', cont.barLabel.textContent, 'the toolbar control follows');
eq('disabled', cont.barUpd.attributes.disabled, 'and greys out too');

/* a checked ignored entry with an update waiting is still an explicit target */
cont.view.__handlers.change.call({ value: 'ignored' });
eq(' Update selected (0)', cont.label.textContent, 'the ignored filter preselects nothing');
eq(true, !!selAttrs(cont.wrap.innerHTML, 'c5'), 'the ignored row carries its checkbox');
changeSel.call({ attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' }, checked: true });
eq(' Update selected (1)', cont.label.textContent,
  'checking the ignored row counts it — a check is an explicit per-item choice');
POSTS.length = 0;
swalCalls.length = 0;
cont.upd.__handlers.click.call(cont.upd);
swalCalls[0].cb(true);
eq(true, /^3u update-all containers --only c5( nchan)?$/.test(
  String((POSTS[POSTS.length - 1] || {}).data && (POSTS[POSTS.length - 1] || {}).data.cmd)),
  'the checked ignored entry is updated on request, and nothing else');
/* That run owns the page from the click until its DONE
   line — the Refresh control is busy meanwhile — so the run is finished here
   before the section below clicks Refresh. */
emit(log('info', 'DONE update-all'));
changeSel.call({ attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' }, checked: false });

/* select-all: the header box checks or clears every listed row */
cont.view.__handlers.change.call({ value: 'all' });
const changeAll = cont.wrap.__handlers['change.threeu [data-tu-selall]'];
eq(true, typeof changeAll === 'function', 'the select-all box is wired as a delegated change handler');
const allIds = ['c1', 'c2', 'c3', 'c4', 'c5'];
eq(0, allIds.filter((id) => (selAttrs(cont.wrap.innerHTML, id) || {}).checked).length,
  'nothing is checked before select-all runs');
/* a row with no update to apply carries a box it cannot check (the bulk run
   could never include it): c2 (error), c3 (unverifiable) and c4 (up to date) */
eq(true, ['c2', 'c3', 'c4'].every((id) => (selAttrs(cont.wrap.innerHTML, id) || {}).disabled === 'disabled'),
  'a row with no update offers a disabled box, before any select-all');
eq(undefined, (selAttrs(cont.wrap.innerHTML, 'c1') || {}).disabled,
  'and a row with an update keeps an enabled box');
changeAll.call({ attributes: { 'data-tu-selall': 'containers' }, checked: true });
eq(2, allIds.filter((id) => (selAttrs(cont.wrap.innerHTML, id) || {}).checked).length,
  'select-all checks only the rows that can be updated (c1 and the ignored c5)');
eq(true, /<th class="thu-sel-col"><input[^>]*checked="checked"/.test(cont.wrap.innerHTML),
  'the header box itself reads checked');
eq(' Update selected (2)', cont.label.textContent,
  'the control counts the selected entries 3U can update (c1 and the ignored c5)');
eq(undefined, cont.upd.attributes.disabled, 'and is live');
changeAll.call({ attributes: { 'data-tu-selall': 'containers' }, checked: false });
eq(0, allIds.filter((id) => (selAttrs(cont.wrap.innerHTML, id) || {}).checked).length,
  'clearing the header box clears every row again');
eq(' Update selected (0)', cont.label.textContent, 'and both controls return to none');

/* The checkbox is the bulk run's input, so a row it could never
   reach must not offer one. The gate is the same predicate the bulk set uses,
   and it holds against a change event as well as the rendered attribute. */
{
  const c1Box = (selAttrs(cont.wrap.innerHTML, 'c1') || {});
  const c4Box = (selAttrs(cont.wrap.innerHTML, 'c4') || {});
  eq(undefined, c1Box.disabled, 'a row with an update keeps an enabled box');
  eq('disabled', c4Box.disabled, 'an up-to-date row carries a disabled box');
  /* c4 is both up to date and without a template; the blocking reason named is
     the one the row's own update button carries, so the two never disagree */
  eq(true, /data-tu-id="c4"[^>]*title="Not updatable by 3U \(no Unraid template\)"/.test(cont.wrap.innerHTML),
    'and the tooltip says why it cannot be checked');
  const nobox = cont.wrap.innerHTML.split('<tr>').find((r) => r.indexOf('data-tu-id="c4"') >= 0) || '';
  eq(true, nobox.indexOf('thu-sel-off') >= 0, 'and the box is dimmed, not silently missing');
  /* the event the browser would fire if it could: the module still refuses */
  const before = cont.label.textContent;
  changeSel.call({ checked: true, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c4' } });
  eq(before, cont.label.textContent,
    'a change event on the disabled row cannot enter the bulk set either');
  eq(false, (selAttrs(cont.wrap.innerHTML, 'c4') || {}).checked,
    'and the row is painted unchecked after it');
}

/* the Errors filter lists rows 3U cannot install anything for: the control
   says so instead of promising a run it cannot make */
cont.view.__handlers.change.call({ value: 'errors' });
eq(' Update selected (0)', cont.label.textContent,
  'the Errors filter counts no attemptable entry (the check itself failed)');
eq('disabled', cont.upd.attributes.disabled, 'so the control stays inert there');
eq(true, !!selAttrs(cont.wrap.innerHTML, 'c2'), 'the error row still carries its checkbox');
cont.view.__handlers.change.call({ value: 'all' });
eq(' Update selected (0)', cont.label.textContent,
  'switching filters re-reads the control: the selection is still none');

// One icon vocabulary for containers and plugins
const rowFor = (html, id) => html.split('<tr>').find((r) => r.indexOf('data-tu-id="' + id + '"') >= 0) || '';
eq(true, cont.wrap.innerHTML.indexOf('<img src="/state/plugins/dynamix.docker.manager/images/nginx-icon.png"') >= 0,
  'a container renders the icon image docker.json names for it');
eq(true, cont.wrap.innerHTML.indexOf('<img src="http://icons.example/valkey.png"') >= 0,
  'an absolute icon URL renders as an image');
eq(true, rowFor(cont.wrap.innerHTML, 'c2').indexOf('fa fa-cube') >= 0,
  'a container with no icon keeps the generic cube glyph');

// the plugins are all in view here: one row per icon shape a manifest can carry
plug.view.__handlers.change.call({ value: 'all' });
eq(true, rowFor(plug.wrap.innerHTML, 'a.plg').indexOf('<img src="/plugins/3u/images/3u.png"') >= 0,
  'a plugin whose manifest names a .png renders that artwork');
eq(true, rowFor(plug.wrap.innerHTML, 'b.plg').indexOf('fa fa-file-text-o') >= 0,
  'a glyph manifest icon renders as a Font Awesome glyph');
eq(true, rowFor(plug.wrap.innerHTML, 'c.plg').indexOf('<i class="icon-preclear"></i>') >= 0,
  'an icon- manifest value renders the Unraid icon font');
eq(true, rowFor(plug.wrap.innerHTML, 'd.plg').indexOf('fa fa-puzzle-piece') >= 0,
  'a plugin with no icon and nothing on disk falls back to the generic puzzle glyph');

// The entry link rides the icon, never the title
/* The row's own link — a container's WebUI, a plugin's project page — used to
   sit on the title. The title is plain text now and the anchor wraps the
   artwork, with a name a screen reader and a hover can both read. */
eq(true, c1Row.indexOf('<a class="thu-iconlink" href="http://192.0.2.10:8080/" target="_blank" rel="noreferrer"') >= 0,
  'the container icon opens the row WebUI instead');
eq(true, c1Row.indexOf('aria-label="Open the WebUI for c1"') >= 0,
  'the icon link names its destination for assistive tech');
eq(true, c1Row.indexOf('<span class="thu-label thu-update-name">c1</span>') >= 0,
  'the title itself stays plain text, never a link carrying the run dot');
eq(false, rowFor(cont.wrap.innerHTML, 'c4').indexOf('thu-iconlink') >= 0,
  'a row with no WebUI keeps a plain, non-interactive icon');

const aPlugRow = rowFor(plug.wrap.innerHTML, 'a.plg');
eq(false, aPlugRow.indexOf('thu-namelink') >= 0, 'the plugin title carries no link either');
/* The icon opens the page the OS Plugins page's own icon opens —
   the manifest's launch page — not the project's GitHub page. */
eq(true, aPlugRow.indexOf('<a class="thu-iconlink" href="/Settings/Userscripts" target="_blank" rel="noreferrer"') >= 0,
  'the plugin icon opens the plugin\'s own page (its launch destination)');
eq(true, aPlugRow.indexOf('aria-label="Open the plugin page for a"') >= 0,
  'the plugin icon link names its destination too');
eq(false, aPlugRow.indexOf('href="https://github.com/example/a"') >= 0,
  'the plugin icon never opens the GitHub page');
eq(false, rowFor(plug.wrap.innerHTML, 'b.plg').indexOf('thu-iconlink') >= 0,
  'a plugin with no launch page keeps a plain icon, even when it names a repository');

// A long version names its whole self on hover
/* Version cells wrap instead of being cut; a long value still
   carries its whole self in the title — a short one gets none. A digest token
   (`alpine:d4e5f6`) prints only its six digits, in italics, and the whole hash
   rides the title, in BOTH columns. */
eq(true, c1Row.indexOf('<span class="thu-version thu-cur thu-old" title="sha256:0f1e2d3c4b5a6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f6"><em>d4e5f6</em></span>') >= 0,
  'a rolling row with no version renders the local digest last six, italic, no tag prefix');
eq(true, c1Row.indexOf('<span class="thu-version thu-new" title="sha256:9a8b7c6d5e4f3a2b1c0d9e8f7a6b5c4d3e2f1a0b9c8d7e6f5a4b3c2d1e0f9a8b"><em>0f9a8b</em></span>') >= 0,
  'an Upstream digest renders its six digits alone, in italics');
eq(true, /<em>0f9a8b<\/em>/.test(c1Row),
  'the digest half is italic so it cannot read as a version');
eq(true, rowFor(plug.wrap.innerHTML, 'c.plg').indexOf('<span class="thu-version thu-cur" title="1.0.0">1.0.0</span>') >= 0,
  'every version cell carries its whole self as the title, short or long');

/* A renderer that still prints the build date under the Current value fails
   every assertion below; the pattern is the one the removed subtext used. */
const SUBTEXT = /<span class="threeu-sub" title="When the installed image was built[^"]*">[^<]+<\/span>/;

// The Current cell shows no build date
/* The installed image's build date used to ride under the Current value. It is
   gone across the board: a row that holds the date in its status document still
   renders the installed identity alone, so nothing on screen dates the current
   version. The column head explains the one value the cell holds. */
eq(false, SUBTEXT.test(c1Row),
  'the Current cell carries no build-date subtext');
eq(true, cont.wrap.innerHTML.indexOf('<th title="Installed version or image ID">Current</th>') >= 0,
  'the Current column head explains the one value the cell holds');
eq(false, /builtSubtext/.test(src),
  'the renderer keeps no build-date subtext builder');

// Red Current on an update; Upstream green only then
/* The Current column carries no alert colour, with one exception:
   puts it back for the one case that column is about: while an update is on
   offer the installed value renders red, matching the red entry name, and the
   Upstream value renders the update green. A quiet row keeps both plain. */
eq(true, c1Row.indexOf('<span class="thu-version thu-cur thu-old"') >= 0,
  'an update-on-offer row renders its Current value in the red class');
eq(false, rowFor(cont.wrap.innerHTML, 'c4').indexOf('thu-old') >= 0,
  'a row with nothing to install keeps its Current value plain');
eq(true, c1Row.indexOf('<span class="thu-version thu-new"') >= 0,
  'an available container update paints its Upstream value with the update class');
const TINT_CSS = fs.readFileSync(path.join(path.dirname(SRC), '..', 'sheets', 'threeu.css'), 'utf8');
eq(true, /\.thu-old\s*\{[^}]*color:\s*var\(--tu-red\)/.test(TINT_CSS),
  'the red Current class takes the same red token the update name wears');
eq(false, /\.thu-cur\.thu-outdated\s*\{/.test(TINT_CSS),
  'no Current tint rule exists — the colour rides its own class');
eq(true, /\.thu-new\s*\{[^}]*color:\s*var\(--tu-green\)/.test(TINT_CSS),
  'the Upstream update class is the update green');

// Bulk-control tooltips

/* The row tables are not the only tooltip surface: both bulk controls of both
   tabs sit in the tab page's chrome, outside the two table wraps scanned
   above, and setBulkButton() rewrites their title on every selection. Select a
   row on each tab, then read every bulk control the page root owns — toolbar,
   footer, and anything else the page places in that tab. The selected-state
   tooltip joins its label and its explanation with a colon, never an em-dash. */
const selHandler = {
  plugins: plug.wrap.__handlers['change.threeu [data-tu-sel]'],
  containers: cont.wrap.__handlers['change.threeu [data-tu-sel]']
};
function selectRow(kind, id, checked) {
  selHandler[kind].call({ attributes: { 'data-tu-sel': kind, 'data-tu-id': id }, checked });
}
selectRow('plugins', 'a.plg', true);
selectRow('containers', 'c1', true);
const bulkTitles = [];
for (const kind of ['plugins', 'containers']) {
  const ctrls = bars[kind].pageRoot.getElementsByClassName('thu-updateall');
  for (let i = 0; i < ctrls.length; i++) { bulkTitles.push(String(ctrls[i].attributes.title)); }
}
eq(6, bulkTitles.length,
  'both tabs expose their bulk controls under the page root, so all of them are checked');
/* leave the suite in the no-selection state it relies on below */
selectRow('plugins', 'a.plg', false);
selectRow('containers', 'c1', false);

// Every long Upstream value is cut to the same width
/* The crafty shape: a release tag long enough to size the column. It is cut
   like the digests beside it, and the whole tag rides the hover. */
const bRow = rowFor(plug.wrap.innerHTML, 'b.plg');
eq(true, bRow.indexOf('<span class="thu-version thu-new" title="fe65b372a4388552e9f4a1fe54251b2321f042fa-02">fe65b372a4388552e9f4a1fe54251b2321f042fa-02</span>') >= 0,
  'a long upstream tag renders whole, wrapped in its column, with a title');
eq(true, rowFor(plug.wrap.innerHTML, 'a.plg').indexOf('<span class="thu-version thu-new" title="2026.02.01">2026.02.01</span>') >= 0,
  'a short upstream version renders whole, its own value on the hover');

// The row subtext names the entry
/* the plugin subtext is the
   repository path alone, in the `owner/repo` form the container tab's image
   line already uses — never the manifest author in front of it, and never the
   full URL. A row with no repository keeps its raw id. */
eq(true, rowFor(plug.wrap.innerHTML, 'a.plg').indexOf('<span class="thu-sub">example/a</span>') >= 0,
  'the plugin subtext is its repository path');
eq(false, rowFor(plug.wrap.innerHTML, 'a.plg').indexOf('https://github.com/example/a<') >= 0,
  'the subtext never prints the repository as a URL');
eq(true, rowFor(plug.wrap.innerHTML, 'c.plg').indexOf('>c.plg</span>') >= 0,
  'a plugin with no repository keeps its raw id as the subtext');
eq(true, rowFor(plug.wrap.innerHTML, 'd.plg').indexOf('<td data-col="Age"><span class="thu-age" title="This version was released 400 days ago">1.1y</span></td>') >= 0,
  'a release older than a year renders in years');
eq(true, plug.wrap.innerHTML.indexOf(NILSPAN + '</td>') >= 0,
  'a missing value still renders the single placeholder');
plug.view.__handlers.change.call({ value: 'updates' });

// The CTR view carries no run-state dot
/* The green/red dot beside the entry icon is gone: run state belongs to
   Unraid's Docker tab, and the Status column carries policy. No row markup —
   on either tab — and no stylesheet rule draws it. */
cont.view.__handlers.change.call({ value: 'all' });
eq(-1, cont.wrap.innerHTML.indexOf('thu-rundot'),
  'no container row renders a run-state dot');
eq(-1, cont.wrap.innerHTML.indexOf('fa-circle'),
  'nor any other run-state glyph');
eq(-1, plug.wrap.innerHTML.indexOf('thu-rundot'),
  'the plugins tab never carried one, and still carries none');
eq(true, rowFor(cont.wrap.innerHTML, 'c1').indexOf('library/nginx:alpine') >= 0,
  'the container subtext stays its image');
eq(-1, cont.wrap.innerHTML.indexOf('>stopped</span>'),
  'the status column still does not repeat the run state');

// The name and the subtext share one left edge
/* Nothing inline precedes either text line: the icon is a box of its own, and
   the name and its subtext are the only two children of the text block. */
const c1Now = rowFor(cont.wrap.innerHTML, 'c1');
const c1Label = /<span class="thu-label[^"]*">([\s\S]*?)<\/span>/.exec(c1Now);
eq(true, c1Label !== null, 'the container row renders its name in a .thu-label span');
eq(-1, String(c1Label && c1Label[1]).indexOf('<i'),
  'no glyph sits inline in the name text');
const textAt = c1Now.indexOf('<div style="min-width:0">');
const labelAt = c1Now.search(/<span class="thu-label[^"]*">/);
const subAt = c1Now.indexOf('<span class="thu-sub">');
eq(true, textAt >= 0 && labelAt > textAt && subAt > labelAt,
  'the name and its subtext are the one block after the icon, in that order');

// The stylesheet: icon size, the select gutter, the row gap
const CSS = fs.readFileSync(path.join(path.dirname(SRC), '..', 'sheets', 'threeu.css'), 'utf8');
function cssRule(sel) {
  const m = new RegExp(sel.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*\\{([^}]*)\\}').exec(CSS);
  return m ? m[1] : '';
}
/* The entry icon is a 28px box on every shape it can
   take, with a 14px gutter to its right */
eq(true, /\.thu-name img,\s*\n\.thu-name i\.fa,\s*\n\.thu-name i\[class\^="icon-"\]\s*\{[^}]*width:\s*28px[^}]*height:\s*28px[^}]*\}/.test(CSS),
  'the entry icon box is 28px');
eq(true, /\.thu-name i\.fa,\s*\n\.thu-name i\[class\^="icon-"\]\s*\{[^}]*font-size:\s*28px/.test(CSS),
  'a glyph is sized to the same 28px box');
const iconLink = cssRule('.thu-name a.thu-iconlink');
eq(true, /width:\s*28px/.test(iconLink) && /height:\s*28px/.test(iconLink),
  'the icon link is the same 28px box, so the row geometry does not move');
/* A gutter between the Select head/box and the entry column */
eq(true, /table\.threeu-table th\.thu-sel-col,\s*\ntable\.threeu-table td\.thu-sel-col\s*\{[^}]*padding-right:\s*calc\(2 \* var\(--tu-space\)\)/.test(CSS),
  'the selection column keeps a gutter before the entry column head');
eq(true, /gap:\s*14px/.test(cssRule('.thu-name')), 'the row icon stands clear of its title (14px gutter)');

// The filter wording, the italic subtext, no clipping
/* Every claim below is a function over the source text, so the same assertions
   can be re-run against a deliberately mutated copy — the sensitivity probes
   at the end of this file prove each one can fail. */
function cssRuleIn(cssText, sel) {
  const m = new RegExp(sel.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/\s+/g, '\\s+') + '\\s*\\{([^}]*)\\}').exec(cssText);
  return m ? m[1] : null;
}
function px(body, prop) {
  const m = new RegExp('(?:^|[;{])\\s*' + prop + '\\s*:\\s*([\\d.]+)px').exec(';' + String(body));
  return m ? parseFloat(m[1]) : null;
}
/* The .page markup owns the wording; the other options keep theirs.
   The two alert filters are named by their plural nouns. */
function wordingProblems(pages) {
  const want = { updates: 'Updates', errors: 'Errors', ignored: 'Ignored', all: 'All' };
  const bad = [];
  PAGE_NAMES.forEach((name) => {
    Object.keys(want).forEach((v) => {
      const got = optionText(pages[name], v);
      if (got !== want[v]) {
        bad.push(name + ' <option value="' + v + '"> reads ' + JSON.stringify(got) + ', want ' + JSON.stringify(want[v]));
      }
    });
  });
  return bad;
}
/* The repo subtext is italic and one step under the entry name */
function subtextProblems(cssText) {
  const sub = cssRuleIn(cssText, '.thu-name .thu-sub');
  if (sub === null) { return ['.thu-name .thu-sub rule is missing']; }
  const bad = [];
  if (!/font-style:\s*italic/.test(sub)) { bad.push('.thu-sub is not italic'); }
  const namePx = px(cssRuleIn(cssText, '.threeu'), 'font-size');
  const subPx = px(sub, 'font-size');
  if (!(namePx && subPx && subPx < namePx)) {
    bad.push('the subtext size (' + subPx + 'px) is not below the entry name size (' + namePx + 'px)');
  }
  return bad;
}
/* Nothing clips the entry name or its repo */
function noClipProblems(cssText) {
  const name = cssRuleIn(cssText, '.thu-name');
  if (name === null) { return ['.thu-name rule is missing']; }
  const bad = [];
  if (/\bmax-width\s*:/.test(name)) { bad.push('.thu-name still caps the name column (' + name.trim() + ')'); }
  const wrap = /\.thu-name\s+\.thu-label\s*,\s*\.thu-name\s+\.thu-sub\s*\{([^}]*)\}/.exec(cssText);
  if (!wrap) {
    bad.push('the .thu-label/.thu-sub rule is missing');
  } else {
    const body = wrap[1];
    /* the framework inherits nowrap into table cells: without resetting it a
       long value cannot wrap and the column pushes the table wide */
    if (!/white-space:\s*normal/.test(body)) { bad.push('the inherited nowrap is not reset, so a long value cannot wrap'); }
    if (!/overflow-wrap:\s*anywhere/.test(body)) { bad.push('a long value cannot break to wrap into view'); }
    if (/text-overflow\s*:\s*ellipsis/.test(body) || /overflow\s*:\s*hidden/.test(body)) {
      bad.push('the name/subtext is still clipped (' + body.trim() + ')');
    }
  }
  return bad;
}

const wording = wordingProblems(PAGES), subtext = subtextProblems(CSS), clipping = noClipProblems(CSS);
eq(true, wording.length === 0,
  'both .page shells ship the filter wording: ' + (wording.join('; ') || 'ok'));
eq(VIEW_LABELS.updates, optionText(PAGES['ThreeUPlugins.page'], 'updates'),
  'the harness stub mirrors the shipped option wording (threeu.js appends the count only)');
eq(true, subtext.length === 0,
  'the repo subtext is italic and one step under the entry name: ' + (subtext.join('; ') || 'ok'));
eq(true, clipping.length === 0,
  'a long entry name and its repo wrap into view instead of clipping: ' + (clipping.join('; ') || 'ok'));
/* the two sizes the real-browser render must show, in px */
eq(14, px(cssRuleIn(CSS, '.threeu'), 'font-size'), 'the entry name renders at 14px');
eq(12, px(cssRuleIn(CSS, '.thu-name .thu-sub'), 'font-size'), 'the repo subtext renders at 12px');

// The ignore toggle reaches the data plane
eq(true, api.state.view.containers === 'all', 'the view state is tracked per tab');
sent.length = 0;
swalCalls.length = 0;
api.setIgnored('container', 'c5', true);
eq(0, swalCalls.length, 'the ignore toggle opens no dialog — no confirmation, no toast');
const ignoreCall = sent.filter((b) => b.action === 'set-ignore').pop() || {};
eq('set-ignore', ignoreCall.action, 'the toggle posts the set-ignore action');
eq('container', ignoreCall.type, 'a container toggle sends the container type');
eq('c5', ignoreCall.id, 'the toggle names the row id');
eq(true, ignoreCall.ignored, 'the toggle carries the new state');
sent.length = 0;
api.setIgnored('plugins', 'd.plg', false);
const unignoreCall = sent.filter((b) => b.action === 'set-ignore').pop() || {};
eq('plugin', unignoreCall.type, 'a plugin toggle sends the plugin type (singular)');
eq(false, unignoreCall.ignored, 'un-ignore posts ignored:false');

// An ignore leaves the list at once
/* The row must be gone the moment the toggle is answered — not on the next
   status read (the browser otherwise kept it for a poll interval, and a hard
   refresh only helped once the backend echoed the change). */
cont.view.__handlers.change.call({ value: 'updates' });
eq(true, cont.wrap.innerHTML.indexOf('library/nginx:alpine') >= 0, 'c1 is listed under the updates filter to start with');
sent.length = 0;
api.setIgnored('container', 'c1', true);
eq(false, cont.wrap.innerHTML.indexOf('library/nginx:alpine') >= 0,
  'the ignored row leaves the list immediately, with no status read and no hard refresh');
eq('Updates (0) | Errors (1) | Ignored (2) | Ineligible (1) | All (5)', optLabels(cont.view),
  'the dropdown count follows the row out');
eq(' Update selected (0)', cont.label.textContent, 'and so does the bulk count');
/* a status document that predates the click (a poll already in flight) must
   not resurrect the row */
STATUS.containers.find((r) => r.id === 'c1').ignored = false;
api.refresh();
eq(false, cont.wrap.innerHTML.indexOf('library/nginx:alpine') >= 0,
  'a stale status document does not bring the ignored row back');
/* un-ignore is the same, the other way */
sent.length = 0;
api.setIgnored('container', 'c1', false);
eq(true, cont.wrap.innerHTML.indexOf('library/nginx:alpine') >= 0, 'un-ignore returns the row at once');
eq(' Update selected (0)', cont.label.textContent, 'and the control stays at none — no entry is checked');
STATUS.containers.find((r) => r.id === 'c1').ignored = false;
cont.view.__handlers.change.call({ value: 'all' });

// An update leaves the list on its own success line
/* The runner narrates `updated <id>` the instant an update returns 0, and
   the row is on its way out in that same beat — no status read, no refresh, no
   waiting out a poll interval. That matters most for a PLUGIN update, where the
   post-update path leaves the stored document untouched: a read taken
   right afterwards still says `available:true`, and it must not bring the row
   back. */
cont.view.__handlers.change.call({ value: 'updates' });
eq(true, cont.wrap.innerHTML.indexOf('library/nginx:alpine') >= 0, 'the updating row is listed before its update runs');
emit(log('info', 'updated c1'));
eq(false, cont.wrap.innerHTML.indexOf('library/nginx:alpine') >= 0,
  'the updated row leaves the list on the runner\'s own success line');
eq('Updates (0) | Errors (1) | Ignored (1) | Ineligible (1) | All (5)', optLabels(cont.view),
  'the filter counts follow it out in the same beat');
eq(' Update selected (0)', cont.label.textContent, 'and so does the bulk count');
/* Backend documents still carry the pre-update row (available:true) — as they
   now do until the next scheduled check: the guard has to keep it gone. */
const staleRow = STATUS.containers.find((r) => r.id === 'c1');
staleRow.available = true; staleRow.flagged = true;
api.refresh();
eq(false, cont.wrap.innerHTML.indexOf('library/nginx:alpine') >= 0,
  'a stale status document does not bring the updated row back');
/* ...and the guard lets go the moment the backend agrees the item is current */
staleRow.available = false; staleRow.flagged = false;
api.refresh();
cont.view.__handlers.change.call({ value: 'all' });
eq(true, cont.wrap.innerHTML.indexOf('library/nginx:alpine') >= 0,
  'the backend row is what the tab shows once the backend agrees the item is current');
staleRow.available = true; staleRow.flagged = true;
api.refresh();
eq(true, cont.wrap.innerHTML.indexOf('update available') >= 0,
  'the update intent is not sticky: the backend row speaks again');
eq('Updates (1) | Errors (1) | Ignored (1) | Ineligible (1) | All (5)', optLabels(cont.view),
  'the counts follow the backend again');

// The toolbar click starts a check and wears it in progress
/* The tabs are separate pages, and a check is the only thing that changes the
   data they list — state.json moves when a check runs (a press, or cron), so a
   refresh that merely re-read the last result could never show a new update
   from where the user was standing. The toolbar click therefore starts the
   same check the landing page's "Check now" starts, and the control wears it
   from the click. */
cont.view.__handlers.change.call({ value: 'updates' });
POSTS.length = 0;
cont.rfr.__handlers.click.call(cont.rfr);
eq('3u check nchan', String((POSTS[POSTS.length - 1] || {}).data && POSTS[POSTS.length - 1].data.cmd),
  'the toolbar refresh click starts a check through StartCommand');
eq('true', cont.rfr.attributes['aria-busy'], 'and the control is visibly in progress while it runs');
eq('disabled', cont.rfr.attributes.disabled, 'and cannot start a second one');
cont.view.__handlers.change.call({ value: 'all' });

// The single definitions the button and the lists share
/* One definition per decision: bulkTargets() for what a bulk run attempts,
   countsFor() for the numbers the landing panel reads, rowsForView() for what
   a filter lists. A second copy is exactly how a button count drifts away from
   the list it acts on. */
eq(1, (src.match(/function bulkTargets/g) || []).length,
  'bulkTargets() is the one rule both bulk controls and the run read');
eq(1, (src.match(/function countsFor/g) || []).length, 'countsFor() is defined exactly once');
eq(1, (src.match(/function rowsForView/g) || []).length, 'rowsForView() is the one filter definition');
eq(1, (src.match(/function applyIgnoredIntent/g) || []).length,
  'the ignore intent guard is the one stale-document guard for ignores');
eq(1, (src.match(/function applyUpdatedIntent/g) || []).length,
  'and update removal rides the same guard shape');
eq(1, (src.match(/function rowLink/g) || []).length,
  'the row link is defined exactly once — the icon and any later affordance share it');
eq(1, (src.match(/function fullTitle/g) || []).length,
  'and fullTitle is the one place a truncated value names its whole self');
/* The control no longer counts the filter list — a filter
   switch only changes what is listed, never the (still empty) selection */
cont.view.__handlers.change.call({ value: 'updates' });
eq(' Update selected (0)', cont.label.textContent,
  'switching the filter leaves the selection count at 0');
cont.view.__handlers.change.call({ value: 'all' });

// The rendered control is what the click handler reads
function ignoreAttrs(html, id) {
  const row = html.split('<tr>').find((r) => r.indexOf('data-tu-id="' + id + '"') >= 0
    && r.indexOf('data-tu-ig=') >= 0) || '';
  const m = /data-tu-ig="([^"]*)" data-tu-id="([^"]*)" data-tu-ignored="([^"]*)"/.exec(row);
  return m ? { 'data-tu-ig': m[1], 'data-tu-id': m[2], 'data-tu-ignored': m[3] } : null;
}
const clickIgnore = cont.wrap.__handlers['click.threeu [data-tu-ig]'];
eq(true, typeof clickIgnore === 'function', 'the ignore control is wired as a delegated click handler');
const ignoredAttrs = ignoreAttrs(cont.wrap.innerHTML, 'c5');
eq(true, !!ignoredAttrs, 'the rendered ignored row carries the ignore-control data attributes');
sent.length = 0;
clickIgnore.call({ attributes: ignoredAttrs });
let clickCall = sent.filter((b) => b.action === 'set-ignore').pop() || {};
eq('c5', clickCall.id, 'clicking the rendered un-ignore control names that row');
eq(false, clickCall.ignored, 'and posts ignored:false (un-ignore)');
const normalAttrs = ignoreAttrs(cont.wrap.innerHTML, 'c1');
eq(true, !!normalAttrs, 'a normal row carries the same control');
sent.length = 0;
clickIgnore.call({ attributes: normalAttrs });
clickCall = sent.filter((b) => b.action === 'set-ignore').pop() || {};
eq('c1', clickCall.id, 'clicking the rendered ignore control names that row');
eq('container', clickCall.type, 'and posts the container type');
eq(true, clickCall.ignored, 'and posts ignored:true (ignore)');

// The changelog control has a column of its own
/* The control no longer rides the action cluster: it is a column between the
   entry name and Current, and it reads "Changelog" instead of carrying a
   glyph. A row with no changelog source keeps the one placeholder, so the
   column holds its width and every row stays aligned. */
const a1Row = plug.wrap.innerHTML.split('<tr>').find((r) => r.indexOf('a.plg') >= 0) || '';
eq(false, cont.wrap.innerHTML.indexOf('thu-cl-row') >= 0, 'no entry gets a changelog row of its own');
eq(false, plug.wrap.innerHTML.indexOf('thu-cl-row') >= 0, 'neither table renders one');
const contHead = /<thead><tr>[\s\S]*?<\/tr><\/thead>/.exec(cont.wrap.innerHTML)[0];
const thName = contHead.indexOf('<th>Container</th>');
const thCl = contHead.indexOf('<th class="thu-cl-col">Changelog</th>');
const thCur = contHead.search(/<th[^>]*>Current<\/th>/);
eq(true, thCl > thName && thCur > thCl,
  'the Changelog column heads a column between the entry name and Current');
const clCellAt = c1Row.indexOf('<td class="thu-cl-col" data-col="Changelog">');
eq(true, clCellAt > c1Row.indexOf('<td data-col="Container">')
  && clCellAt < c1Row.indexOf('<td data-col="Current">'),
  'the changelog cell sits between the name cell and the Current cell');
eq(true, clCellAt >= 0 && clCellAt < c1Row.indexOf('thu-act-links'),
  'and outside the action cluster');
const clBtn = /<button type="button" class="thu-cl-btn" data-tu-cl="containers" data-tu-id="c1"[^>]*>([\s\S]*?)<\/button>/.exec(c1Row);
eq(true, !!clBtn, 'the container entry row carries the changelog control');
eq('Changelog', clBtn && clBtn[1], 'the control reads "Changelog", not a glyph');
eq(true, !!clBtn && clBtn[0].indexOf('<i ') < 0, 'and carries no icon');
eq(true, a1Row.indexOf('data-tu-cl="plugins" data-tu-id="a.plg"') >= 0,
  'the plugin entry row carries it too');
const c4Row = cont.wrap.innerHTML.split('<tr>').find((r) => r.indexOf('data-tu-id="c4"') >= 0) || '';
eq(true, c4Row.indexOf('<span class="thu-cl-err" data-tu-clerr="containers" data-tu-id="c4"') >= 0,
  'a row with no changelog source shows the error chip, not a silent placeholder');
eq(false, /<button[^>]*thu-cl-err/.test(c4Row),
  'the chip is not a button: its styling is the span the column always drew');
const errTitle = /<span class="thu-cl-err"[^>]*title="([^"]*)"/.exec(c4Row);
eq(true, !!errTitle, 'the chip keeps the hover text');
eq(true, !!errTitle && errTitle[1].indexOf('Project Page') >= 0,
  'the hover names the Docker template field to fill in');
/* ONE sentence: the template-authoring tail was removed from both the hover
   and the dialog, so the instruction ends where it names the field. */
eq(false, !!errTitle && errTitle[1].indexOf('Template Authoring Mode') >= 0,
  'and carries no second sentence about Template Authoring Mode');
eq(true, !!errTitle && errTitle[1].indexOf('Advanced View') >= 0,
  'and where that field lives (Advanced View)');
eq(true, !!errTitle && errTitle[1].indexOf('GitHub or Codeberg URL') >= 0,
  'and what to put in it');
eq('No source', (/<span class="thu-cl-err"[^>]*>([^<]*)</.exec(c4Row) || [])[1],
  'the chip reads "No source"');
eq(false, c4Row.indexOf('data-tu-cl=') >= 0, 'the chip is not the changelog control itself');
/* The click shows the same text, with no request behind it */
const errClick = cont.wrap.__handlers['click.threeu [data-tu-clerr]'];
eq(true, typeof errClick === 'function', 'the chip has a click handler');
const sentBefore = sent.length;
const dlgBefore = swalCalls.length;
if (typeof errClick === 'function') {
  errClick.call({ attributes: { 'data-tu-clerr': 'containers', 'data-tu-id': 'c4' } });
}
eq(sentBefore, sent.length, 'the click sends no request');
eq(dlgBefore + 1, swalCalls.length, 'and opens the explanation at once');
const hintDlg = String(((swalCalls[swalCalls.length - 1] || {}).opts || {}).text || '');
eq(true, hintDlg.indexOf('Project Page field') >= 0, 'the dialog carries the field name');
eq(true, hintDlg.indexOf("container's Docker template") >= 0,
  'the dialog names the Docker template, as the plugin copy does elsewhere');
eq(false, /container's Unraid template/.test(hintDlg), 'and not the Unraid template');
eq(false, /<code>|`/.test(hintDlg), 'and it reads as plain text, with no code markup');
eq(false, hintDlg.indexOf('<br>') >= 0,
  'the explanation is one paragraph: no second sentence sits below it');
eq(true, hintDlg.indexOf('Advanced View') >= 0, 'and where it lives');
eq(1, (plug.wrap.innerHTML.match(/data-tu-cl=/g) || []).length,
  'only the plugin WITH a changelog source gets the control');
eq(1, (cont.wrap.innerHTML.match(/data-tu-cl=/g) || []).length,
  'only the container WITH a changelog source gets the control');

// The changelog control reaches the data plane
/* api.php's get-changelog accepts ONLY the singular type ('plugin'|
   'container' — its allow-list, mirrored here); the row scope the DOM
   carries is plural. A click that posts the plural dies with
   invalid_payload and the dialog never opens — regression: assert the
   posted body for a simulated click on the RENDERED control. */
const API_TYPES = ['plugin', 'container'];
function clAttrs(html, id) {
  const row = html.split('<tr>').find((r) => r.indexOf('data-tu-id="' + id + '"') >= 0
    && r.indexOf('data-tu-cl=') >= 0) || '';
  const m = /data-tu-cl="([^"]*)" data-tu-id="([^"]*)"/.exec(row);
  return m ? { 'data-tu-cl': m[1], 'data-tu-id': m[2] } : null;
}
const clickClCont = cont.wrap.__handlers['click.threeu [data-tu-cl]'];
eq(true, typeof clickClCont === 'function', 'the changelog control is wired as a delegated click handler');
const contCl = clAttrs(cont.wrap.innerHTML, 'c1');
eq(true, !!contCl, 'a container row with a changelog source renders the changelog control');
sent.length = 0;
clickClCont.call({ attributes: contCl });
let clCall = sent.filter((b) => b.action === 'get-changelog').pop() || {};
eq('c1', clCall.id, 'clicking the rendered changelog control names that container');
eq(true, API_TYPES.indexOf(clCall.type) >= 0,
  'the container click posts a type api.php accepts (got ' + JSON.stringify(clCall.type) + ')');
eq('container', clCall.type, 'the container click posts the singular type');
const clickClPlug = plug.wrap.__handlers['click.threeu [data-tu-cl]'];
const plugCl = clAttrs(plug.wrap.innerHTML, 'a.plg');
eq(true, !!plugCl, 'a plugin row with a pluginURL renders the changelog control');
sent.length = 0;
clickClPlug.call({ attributes: plugCl });
clCall = sent.filter((b) => b.action === 'get-changelog').pop() || {};
eq('a.plg', clCall.id, 'clicking the rendered changelog control names that plugin');
eq(true, API_TYPES.indexOf(clCall.type) >= 0,
  'the plugin click posts a type api.php accepts (got ' + JSON.stringify(clCall.type) + ')');
eq('plugin', clCall.type, 'the plugin click posts the singular type');

// Ignoring is ADDITIVE: an error row stays in the Errors view
/* The ignore action adds the Ignored view and takes the row out of the update
   list. It never removes the row from the filter that describes what is
   wrong: an ignored row that is failing is still failing, and ignoring the
   only such row used to make the Errors option vanish from the picker. */
cont.view.__handlers.change.call({ value: 'errors' });
eq(1, rowsIn(cont.wrap.innerHTML), 'the error row is listed in the Errors view to start with');
const clickIgnoreErr = cont.wrap.__handlers['click.threeu [data-tu-ig]'];
eq(true, typeof clickIgnoreErr === 'function', 'the ignore control is wired');
clickIgnoreErr.call({ attributes: { 'data-tu-ig': 'containers', 'data-tu-id': 'c2', 'data-tu-ignored': '0' } });
eq(true, cont.wrap.innerHTML.indexOf('thu-chip-error') >= 0,
  'the ignored error row stays in the Errors view');
eq(true, cont.wrap.innerHTML.indexOf('thu-chip-ignored') >= 0,
  'wearing its ignored pill beside the error pill');
eq(true, showsView(cont.view, 'errors'),
  'and the Errors option stays in the picker');
eq('errors', cont.view.value, 'the picker keeps the filter that is in force');
cont.view.__handlers.change.call({ value: 'all' });
eq(true, cont.wrap.innerHTML.indexOf('acme/thing:1') >= 0, 'the ignored rows are still in the All view');
eq(true, cont.wrap.innerHTML.indexOf('thu-chip-error') >= 0, 'so is the ignored error row');
cont.view.__handlers.change.call({ value: 'updates' });

// The floating footer control and the update -> remove row flow
/* The centred bulk control follows the reader only while checked entries are
   still listed. The update -> remove-row flow drops the entry's checked
   handle together with its row (the row leaves the list on its own success
   line), so the floating control must leave the screen with it: a stale
   selection used to keep it up. */
{
  const page = boot();
  const c = page.bars.containers;
  page.emit(log('info', 'check starting')); // settle the view plumbing
  const check = c.wrap.__handlers['change.threeu [data-tu-sel]'];
  eq(true, typeof check === 'function', 'the row checkbox is wired');
  eq('', c.foot.className, 'nothing checked: the footer control sits in the page flow');
  check.call({ checked: true, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c1' } });
  eq('thu-footbar-float', c.foot.className,
    'the first checked entry floats the centred control to the viewport bottom');
  eq(true, !!page.api.state.selection.containers.c1, 'the checked entry is in the selection');
  page.emit(log('info', 'updated c1'));
  eq(undefined, page.api.state.selection.containers.c1,
    'the update -> remove-row process deselects the entry with its row');
  eq('', c.foot.className,
    'and the floating control leaves the screen with it');
  check.call({ checked: true, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' } });
  eq('thu-footbar-float', c.foot.className, 'checking an entry floats it again');
  /* The control docks when the footbar's own place in the
     layout scrolls into view — the old document-height arithmetic could
     never reach the threshold while the button floated */
  c.foot.getBoundingClientRect = () => ({ top: 100 });
  check.call({ checked: false, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' } });
  check.call({ checked: true, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' } });
  eq('', c.foot.className,
    'with the page foot on screen, a checked entry leaves the control docked');
  c.foot.getBoundingClientRect = () => ({ top: 5000 });
  check.call({ checked: false, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' } });
  check.call({ checked: true, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' } });
  eq('thu-footbar-float', c.foot.className,
    'and with the page foot below the viewport, it floats again');
  /* the floating button is centred on the BAR, not the viewport: left: 50%
     of the screen is half a scrollbar away from the docked button's centre,
     which read as a sideways jump on the float-to-dock transition */
  c.foot.getBoundingClientRect = () => ({ top: 5000, left: 200, width: 800 });
  check.call({ checked: false, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' } });
  check.call({ checked: true, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' } });
  eq('600px', c.upd.style.left,
    'the floating control takes the bar\'s centre line, so dock and float align exactly');
  c.foot.getBoundingClientRect = () => ({ top: 5000, left: 300, width: 800 });
  check.call({ checked: false, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' } });
  check.call({ checked: true, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' } });
  eq('700px', c.upd.style.left, 'and the centre follows the bar when it moves');
  /* the reported bug: scrolling the page foot INTO VIEW with an entry still
     checked docks the control — and the inline left must go with the float
     class. The button is position: relative (the cursor overlay's containing
     block), so a stale left slides it half a page to the right in the flow. */
  c.foot.getBoundingClientRect = () => ({ top: 100, left: 300, width: 800 });
  check.call({ checked: false, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' } });
  check.call({ checked: true, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' } });
  eq('', c.foot.className,
    'the page foot on screen docks the control with an entry still checked');
  eq('', c.upd.style.left,
    'the docked control drops its inline left — a positioned button would slide it right in the flow');
  c.foot.getBoundingClientRect = () => ({ top: 5000, left: 300, width: 800 });
  check.call({ checked: false, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' } });
  check.call({ checked: true, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' } });
  eq('700px', c.upd.style.left, 're-floating re-asserts the bar centre');
  c.foot.getBoundingClientRect = () => ({ top: 5000 });
  check.call({ checked: false, attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c5' } });
  eq('', c.foot.className, 'deselecting the entry anchors the control back in the page flow');
  eq('', c.upd.style.left, 'and leaves no inline left behind');
}

// Sensitivity probes for the selection assertions
/* Each probe hands the check a copy of the real source with one rule reverted
   to its earlier text: a check that still passes the mutant is not
   testing the rule it claims to test. */
const renamedPages = Object.assign({}, PAGES, {
  'ThreeUPlugins.page': PAGES['ThreeUPlugins.page'].replace('>Updates<', '>Outdated<')
});
eq(true, wordingProblems(renamedPages).length > 0,
  'sensitivity: the wording check fails a page that still reads Outdated');
const clippedCss = CSS.replace('white-space: normal;', 'white-space: nowrap; text-overflow: ellipsis; overflow: hidden;');
eq(true, noClipProblems(clippedCss).length > 0,
  'sensitivity: the no-truncation check fails the old nowrap + ellipsis clip');
const romanCss = CSS.replace('font-style: italic;', '');
eq(true, subtextProblems(romanCss).length > 0,
  'sensitivity: the subtext check fails a stylesheet with no italic');

// Sensitivity probe for the "default none" bulk rule
/* Boot the module a second time with the old "nothing checked ⇒ the active
   filter's list" fallback restored: the pinned "default is none" assertion
   must be able to fail, or it is not testing the shipped rule. */
const MUTANT_SELECTION_ONLY = 'var checked = checkedRows(type), i, r, out = [];';
const fallbackSource = src.replace(MUTANT_SELECTION_ONLY,
  MUTANT_SELECTION_ONLY + ' if (!checked.length) { return visibleRows(type); }');
eq(true, fallbackSource !== src, 'sensitivity: the default-none probe finds its target in the source');
const fallback = boot(fallbackSource);
fallback.bars.containers.view.__handlers.change.call({ value: 'all' });
eq(' Update selected (5)', fallback.bars.containers.label.textContent,
  'sensitivity: a module with the filter fallback cannot pass the "default none" assertion');

// Sensitivity probe for the checked-set rule
/* Same idea for the selection: a module that ignores the checked set must fail
   the pinned "Update selected (n)" assertion. */
/* the shipped rule is now one predicate (selectableRow), so the probe removes
   the filter itself rather than re-spelling its conditions */
const MUTANT_CHECKED_SET = 'if (selectableRow(r)) { out.push(r); }';
const checklessSource = src.replace(MUTANT_CHECKED_SET, 'if (false) { out.push(r); }');
eq(true, checklessSource !== src, 'sensitivity: the selection probe finds its target in the source');
const checkless = boot(checklessSource);
checkless.bars.containers.view.__handlers.change.call({ value: 'updates' });
checkless.bars.containers.wrap.__handlers['change.threeu [data-tu-sel]']
  .call({ attributes: { 'data-tu-sel': 'containers', 'data-tu-id': 'c1' }, checked: true });
eq(' Update selected (0)', checkless.bars.containers.label.textContent,
  'sensitivity: a module that drops the checked set cannot pass the selected-count assertion');

// Sensitivity probes for the icon-link and digest-tooltip rules
/* Revert the icon link to plain artwork (no
   anchor) and the pinned icon-link assertion has to fail. */
const unlinked = src.replace('var href = rowLink(row, type);', 'var href = null;');
eq(true, unlinked !== src, 'sensitivity: the icon-link probe finds its target in the source');
const mutant18 = boot(unlinked);
mutant18.bars.containers.view.__handlers.change.call({ value: 'all' });
eq(false, mutant18.bars.containers.wrap.innerHTML.indexOf('thu-iconlink') >= 0,
  'sensitivity: a module with the icon link reverted cannot pass the icon-link assertion');

/* Drop the untruncated digest and the tooltip assertion has to fail. */
const untooltipped = src.replace(
  "var f = (full === null || full === undefined) ? '' : String(full);", "var f = '';");
eq(true, untooltipped !== src, 'sensitivity: the digest-tooltip probe finds its target in the source');
const mutant19 = boot(untooltipped);
mutant19.bars.containers.view.__handlers.change.call({ value: 'all' });
eq(false, mutant19.bars.containers.wrap.innerHTML.indexOf('title="sha256:0f1e2d3c4b5a') >= 0,
  'sensitivity: a module that drops the whole digest cannot pass the digest-tooltip assertion');

// Sensitivity probes for the version-cell colour rules
/* Drop the availability gate on the Upstream colour and the
   green assertion for an available row has to fail. */
const neverGreen = src.replace(
  "var newCls = row.available ? ' thu-new' : '';", "var newCls = '';");
eq(true, neverGreen !== src, 'sensitivity: the Upstream-colour probe finds its target in the source');
const mutant22 = boot(neverGreen);
mutant22.bars.plugins.view.__handlers.change.call({ value: 'all' });
const availableRow = mutant22.bars.plugins.wrap.innerHTML.split('<tr>')
  .find((r) => r.indexOf('b.plg') >= 0) || '';
eq(false, availableRow.indexOf('thu-version thu-new') >= 0,
  'sensitivity: a module that never marks an available Upstream value cannot pass the Upstream-colour assertion');

// The landing tiles count what the tab's Updates filter lists
/* A held row is a pending update the Updates filter lists (with its held
   badge) but policy does not flag — counting policy-flagged rows on the
   landing made the tile disagree with the tab (live: 4 tiles vs 13 rows with
   a 7-day age gate). The tile and the filter option now read the same set. */
STATUS.containers.push({ id: 'c6', name: 'c6', image: 'acme/held:2', scheme: 'pinned',
  available: true, flagged: false, heldReason: 'age', ageDays: 2,
  actionable: true, ignored: false, error: null, warning: null, running: true,
  manager: 'dockerman', hasTemplate: true });
const sync = boot();
eq('2', String(sync.tiles['thu-stat-cont-flag'].innerHTML),
  'the container tile counts the held row too — it is a pending update');
eq('2', String(sync.tiles['thu-stat-plug-flag'].innerHTML),
  'the plugin tile counts its two available rows (the ignored one stays out)');
eq('6', String(sync.tiles['thu-stat-cont-total'].innerHTML), 'the container total counts every row');
eq('4', String(sync.tiles['thu-stat-plug-total'].innerHTML), 'the plugin total counts every row');
eq('Updates (2) | Errors (1) | Ignored (1) | Ineligible (1) | All (6)', optLabels(sync.bars.containers.view),
  'and the tab filter agrees with the tile, row for row');
STATUS.containers.pop();

// The pinned pill rides every pinned row, exactly once
/* The pin is a property of the row, not a status: a pinned row that carries
   an error (a locally built image has no digest-plane entry), an update, or
   no resolvable release must still show it — and a watched row must not show
   it twice. */
STATUS.containers.push(
  { id: 'pw', name: 'pw', image: 'x/pw:1.0', tag: '1.0', scheme: 'pinned',
    available: false, flagged: false, actionable: true, error: 'digest-unknown',
    note: 'digest-missing', ageDays: null, running: true, manager: 'dockerman',
    hasTemplate: true, watch: { latest: 'v9.0', repoUrl: 'https://github.com/x/pw' } },
  { id: 'pp', name: 'pp', image: 'x/pp:2.0', tag: '2.0', scheme: 'pinned',
    available: false, flagged: false, actionable: true, error: null, warning: null,
    ageDays: null, running: true, manager: 'dockerman', hasTemplate: true, watch: null });
const pinHarness = boot();
pinHarness.bars.containers.view.__handlers.change.call({ value: 'all' });
const pinHtml = pinHarness.bars.containers.wrap.innerHTML;
const rowOf = (id) => pinHtml.split('<tr>').find((r) => r.indexOf('data-tu-id="' + id + '"') >= 0) || '';
const countPills = (row) => (row.match(/>pinned<\/span>/g) || []).length;
eq(1, countPills(rowOf('pw')),
  'a pinned row with an error still carries the pill, exactly once');
eq(1, countPills(rowOf('pp')), 'a pinned row with no resolved release carries the pill');
eq(0, countPills(rowOf('c2')), 'a mutable row carries no pill');
STATUS.containers.pop(); STATUS.containers.pop();

/* Pill copy, pill colours, and plugin/container parity
   One status family per meaning, each with its own colour, its label in plain
   words and one plain hover sentence. The plugin tab reads the same statuses
   the container tab does: a plugin has no Unraid template and no update plane,
   so running the container test against it used to print "unmanaged" on every
   quiet plugin and never "up to date". */
const CHIP_FAMILIES = ['update', 'held', 'pending', 'unknown', 'pinned', 'error', 'ok', 'ignored', 'warning', 'major'];
const JARGON = ['digest', 'plane', 'pluginurl', 'semver', 'calver', 'scheme', 'policy'];
function statusCellOf(html, id) {
  const row = html.split('<tr>').find((r) => r.indexOf('data-tu-id="' + id + '"') >= 0) || '';
  const m = /<td data-col="Status">([\s\S]*?)<\/td>/.exec(row);
  return m ? m[1] : '';
}
function titlesIn(cell) { return (cell.match(/title="[^"]*"/g) || []).map((t) => t.slice(7, -1)); }

STATUS.plugins.push(
  /* an up to date plugin: the old code called this one "unmanaged" */
  { id: 'utd.plg', name: 'utd', installedVersion: '1.0.0', upstreamVersion: '1.0.0',
    available: false, flagged: false, actionable: true, error: null, warning: null,
    ageDays: null, icon: null },
  /* a plugin the installed manifest gives no download address */
  { id: 'nourl.plg', name: 'nourl', installedVersion: '2.0.0', upstreamVersion: null,
    available: false, flagged: false, actionable: true, error: null,
    warning: 'no-pluginURL', ageDays: null, icon: null },
  /* A major bump (the backend's majorBump) wears the major chip BESIDE its
     status pill; a minor or patch bump wears the plain update pill alone */
  { id: 'maj.plg', name: 'maj', installedVersion: '1.2.3', upstreamVersion: '2.0.0',
    available: true, flagged: true, actionable: true, error: null, ageDays: 5, majorBump: true },
  { id: 'pat.plg', name: 'pat', installedVersion: '1.2.3', upstreamVersion: '1.2.4',
    available: true, flagged: true, actionable: true, error: null, ageDays: 4 });
STATUS.containers.push(
  /* an update the age gate holds */
  { id: 'held1', name: 'held1', image: 'acme/held:1', scheme: 'digest', available: true,
    flagged: false, heldReason: 'age', ageDays: 1, actionable: true, error: null,
    warning: null, running: true, manager: 'dockerman', hasTemplate: true },
  /* a major bump still inside the minimum release age: major, not pending */
  { id: 'majyoung', name: 'majyoung', image: 'acme/young:latest', scheme: 'digest', available: true,
    flagged: true, heldReason: 'age', majorBump: true, installedVersion: '8.39.0', upstreamVersion: '9.11.0', ageDays: 1,
    actionable: true, error: null, warning: null, running: true, manager: 'dockerman', hasTemplate: true },
  /* the same row the instant it is un-ignored, before the backend echoes flagged */
  { id: 'majunign', name: 'majunign', image: 'acme/unign:latest', scheme: 'digest', available: true,
    flagged: false, ignored: false, heldReason: 'age', majorBump: true, ageDays: 1,
    actionable: true, error: null, warning: null, running: true, manager: 'dockerman', hasTemplate: true },
  /* a major bump "Exclude major versions" leaves to the user */
  { id: 'major1', name: 'major1', image: 'acme/major:latest', scheme: 'digest', available: true,
    flagged: true, heldReason: 'major', installedVersion: '1.9.4', upstreamVersion: '2.0.0', ageDays: 9,
    actionable: true, error: null, warning: null, running: true, manager: 'dockerman', hasTemplate: true },
  /* a container the plane answered for with no usable update data: an ERROR
     state now, red pill and a plain reason */
  { id: 'nodig', name: 'nodig', image: 'acme/local:1', scheme: 'digest', available: false,
    flagged: false, actionable: false, error: 'no-plane-entry', warning: null,
    ageDays: null, running: true, manager: 'dockerman', hasTemplate: true },
  /* two pinned rows, both quiet — the pin is the only pill they wear */
  { id: 'pinnew', name: 'pinnew', image: 'acme/pin:1.9.0', tag: '1.9.0', scheme: 'pinned',
    available: false, flagged: false, actionable: false, error: null, warning: null,
    ageDays: null, running: true, manager: 'dockerman', hasTemplate: true },
  { id: 'pinq', name: 'pinq', image: 'acme/q:3.0.0', tag: '3.0.0', scheme: 'pinned',
    available: false, flagged: false, actionable: false, error: null, warning: null,
    ageDays: null, running: true, manager: 'dockerman', hasTemplate: true },
  /* The no-template case of the merged pill */
  { id: 'notpl', name: 'notpl', image: 'local/notpl:1', scheme: 'digest', available: false,
    flagged: false, actionable: false, error: 'unmanaged', warning: 'digest-plane-uncovered',
    ageDays: null, running: true, manager: 'none', hasTemplate: false },
  /* Docker labels this one dockerMan-managed, but its template file is gone:
     the OS owns the container, so the missing template is a WARNING, not the
     unmanaged error — 3U cannot check it, but nothing failed. */
  { id: 'lostpl', name: 'lostpl', image: 'local/lost:1', scheme: 'digest', available: false,
    flagged: false, actionable: false, error: null, warning: 'template-missing',
    ageDays: null, running: true, manager: 'dockerman', hasTemplate: false });
STATUS.counts = { pinned: 2 };

const pills = boot();
pills.bars.plugins.view.__handlers.change.call({ value: 'all' });
pills.bars.containers.view.__handlers.change.call({ value: 'all' });
const plugHtml = pills.bars.plugins.wrap.innerHTML;
const contHtml = pills.bars.containers.wrap.innerHTML;

eq(true, statusCellOf(plugHtml, 'utd.plg').indexOf('>up to date</span>') >= 0,
  'an up to date plugin says so, exactly as a container does');
eq(false, plugHtml.indexOf('unmanaged') >= 0,
  'no plugin is labelled unmanaged: plugins have no templates to be managed by');
eq(false, plugHtml.indexOf('>ineligible</span>') >= 0,
  'and no plugin wears the container-only ineligible pill');
eq(true, statusCellOf(plugHtml, 'nourl.plg').indexOf('>no update source</span>') >= 0,
  'a plugin with no download address says so');
eq(false, statusCellOf(plugHtml, 'nourl.plg').indexOf('no-pluginURL') >= 0,
  'and its hover never prints the raw warning code');
eq(true, statusCellOf(contHtml, 'held1').indexOf('>pending</span>') >= 0,
  'the age-gated pill reads "pending", in the one-word pattern the other pills use');
eq(true, statusCellOf(contHtml, 'held1').indexOf('thu-chip-pending') >= 0,
  'the pending pill wears its own colour family (orange)');
eq(true, statusCellOf(contHtml, 'major1').indexOf('>major</span>') >= 0,
  'a major bump held by "Exclude major versions" reads "major"');
eq(true, statusCellOf(contHtml, 'major1').indexOf('>update available</span>') >= 0,
  'and still wears its status pill: the major chip never stands in for "update available"');
eq(1, (statusCellOf(contHtml, 'major1').match(/>major<\/span>/g) || []).length,
  'exactly one major chip, beside the status pill');
eq(true, statusCellOf(plugHtml, 'maj.plg').indexOf('>major</span>') >= 0
  && statusCellOf(plugHtml, 'maj.plg').indexOf('thu-chip-major') >= 0,
  'every major version update wears the teal major pill, held or not');
eq(true, statusCellOf(plugHtml, 'maj.plg').indexOf('>update available</span>') >= 0,
  'and the plain update pill beside it, exactly as a non-major update wears');
eq(true, statusCellOf(plugHtml, 'pat.plg').indexOf('>update available</span>') >= 0,
  'a patch bump keeps the plain update pill');
eq(true, statusCellOf(contHtml, 'majyoung').indexOf('>major</span>') >= 0
  && statusCellOf(contHtml, 'majyoung').indexOf('>pending</span>') >= 0,
  'a major update the release age still holds wears both: pending for the age, major regardless of it');
eq(true, statusCellOf(contHtml, 'majunign').indexOf('>major</span>') >= 0
  && statusCellOf(contHtml, 'majunign').indexOf('>pending</span>') >= 0,
  'un-ignoring a major update keeps the major chip and the pending pill, before and after the backend catches up');
eq(true, statusCellOf(contHtml, 'major1').indexOf('thu-chip-major') >= 0,
  'in the major family, held or not');
eq(true, statusCellOf(contHtml, 'nodig').indexOf('>error</span>') >= 0,
  'a row 3U cannot fetch upstream information for reads "error"');
eq(false, contHtml.indexOf('>no digest<') >= 0, 'the word digest never labels a pill');
eq(true, statusCellOf(contHtml, 'c5').indexOf('thu-chip-ignored') >= 0,
  'an ignored row wears the ignore pill\'s own colour');
eq('2', String(pills.tiles['thu-stat-pinned'].innerHTML),
  'the landing tile counts the pinned rows (counts.pinned)');

/* Every pill in both tabs belongs to one of the nine colour families, and no
   hover sentence carries a word only the implementation knows. */
const chipBad = [], titleBad = [];
let hoveredPills = 0;
for (const html of [contHtml, plugHtml]) {
  for (const row of html.split('<tr>')) {
    const m = /<td data-col="Status">([\s\S]*?)<\/td>/.exec(row);
    if (!m) continue;
    const fams = (m[1].match(/thu-chip-[a-z-]+/g) || []).map((c) => c.slice(9));
    for (const f of fams) { if (CHIP_FAMILIES.indexOf(f) < 0) chipBad.push(f); }
    for (const t of titlesIn(m[1])) {
      hoveredPills++;
      const low = t.toLowerCase();
      for (const w of JARGON) { if (low.indexOf(w) >= 0) titleBad.push(w + ' in "' + t + '"'); }
    }
  }
}
eq(true, hoveredPills >= 10,
  'the hover sweep reads the pills of both tabs (a vacuous pass would prove nothing)');
eq('', chipBad.join(','), 'every rendered pill uses one of the nine status colour families');
eq('', titleBad.join(' | '), 'no pill hover carries an internal word (digest, plane, pluginURL, scheme, policy)');

/* The entry name of a row with an update on offer reads red; a quiet row keeps
   the plain name colour. */
eq(true, contHtml.indexOf('<span class="thu-label thu-update-name">c1</span>') >= 0,
  'a row with an update on offer renders its name in the red class');
eq(true, contHtml.indexOf('<span class="thu-label">c4</span>') >= 0,
  'a row with nothing to install keeps the plain name colour');
eq(true, plugHtml.indexOf('<span class="thu-label thu-update-name">a</span>') >= 0,
  'the plugin tab marks its updating rows the same way');

/* The pinned hover says what pinned MEANS
   Pinned is a tag choice, not a refusal: the container tracks one fixed tag
   instead of a rolling one, so the tag has to be changed to move it. */
const pinNewCell = statusCellOf(contHtml, 'pinnew');
eq(true, pinNewCell.indexOf('title="This container tracks a fixed tag instead of a rolling one such as &quot;latest&quot;."') >= 0,
  'the pinned pill explains the fixed tag, not a 3U limit; "such as" and quoted "latest"');
eq(false, pinNewCell.indexOf('3U cannot') >= 0,
  'the pinned hover never frames the pin as something 3U refuses');

/* Pinned rows: the pin is the only pill they wear */
/* The cross-tag "newer release" pill is gone: a pinned row's upstream is its
   own tag, so there is nothing to watch. */
eq(1, (pinNewCell.match(/>pinned<\/span>/g) || []).length,
  'the pinned row carries exactly one pinned pill');
eq(0, (pinNewCell.match(/>newer release<\/span>/g) || []).length,
  'no pinned row wears a newer-release pill');
eq(false, pinNewCell.indexOf('change the tag') >= 0,
  'the pinned hover says nothing about how or where to change the tag');
eq(false, pinNewCell.indexOf('title="This container tracks a fixed tag instead of a rolling one such as &quot;latest&quot;. A newer release') >= 0,
  'the pinned hover grows no second sentence');
const pinQuietCell = statusCellOf(contHtml, 'pinq');
eq(1, (pinQuietCell.match(/>pinned<\/span>/g) || []).length,
  'a quiet pinned row keeps its pinned pill');
eq(false, pinQuietCell.indexOf('>newer release</span>') >= 0,
  '...and gets no newer-release pill to go with it');

/* One error pill, a hover per case */
/* Every error state wears the same word in the same colour; only the hover
   differs, so a reader scans the column for "error" and hovers for the reason.
   A container that is neither in a Compose stack nor managed by an Unraid
   template has no update path at all — that is one of those error states. */
const notplCell = statusCellOf(contHtml, 'notpl');
eq(1, (notplCell.match(/>error<\/span>/g) || []).length,
  'the unmanaged, no-template row wears the one error pill');
eq(true, notplCell.indexOf('thu-chip-error') >= 0,
  'and it wears the error colour family');
eq(true, notplCell.indexOf('This container has no Unraid template and is not part of a Docker Compose stack') >= 0,
  'its hover explains the unmanaged/no-template error');
eq(false, notplCell.indexOf('>ineligible</span>') >= 0,
  'the unmanaged row no longer reads ineligible');
eq(true, contHtml.indexOf('disabled title="This container has no Unraid template and is not part of a Docker Compose stack') >= 0,
  'the disabled update control repeats that reason');

/* the other error states keep the same pill, with their own hover */
const deadCell = statusCellOf(plugHtml, 'c.plg');
eq(deadCell.indexOf('thu-chip-error') >= 0 && deadCell.indexOf('>error</span>') >= 0, true,
  'a plugin check failure wears the same word and colour');
eq(true, deadCell.indexOf('The plugin download address did not answer') >= 0,
  'its hover names that failure');
eq(true, contHtml.indexOf('Docker did not answer, so this container was not checked') >= 0,
  'a container check failure differs only in its hover');

/* rows that do have an update path are not errors */
eq(1, (statusCellOf(contHtml, 'c3').match(/>ineligible<\/span>/g) || []).length,
  'a Compose row keeps the ineligible pill (its update path is the stack)');
eq(true, statusCellOf(contHtml, 'c3').indexOf('Docker Compose runs this container; update it from the compose stack') >= 0,
  'the compose case says to update from the compose stack');
/* The no-data case names the real situation — neither Unraid nor 3U could read
   the image from its registry — instead of the "has no update data" shorthand. */
const nodigCell = statusCellOf(contHtml, 'nodig');
eq(true, nodigCell.indexOf('Neither Unraid nor 3U could read this image') >= 0,
  'the no-data case says neither Unraid nor 3U could read the image');
/* a row 3U cannot check wears the red error pill: it IS an error state */
eq(true, nodigCell.indexOf('>error</span>') >= 0,
  'a template-managed row with nothing to check wears the error pill');
eq(true, nodigCell.indexOf('thu-chip-error') >= 0,
  '...in the error family, not the ineligible one');
eq(false, statusCellOf(contHtml, 'c3').indexOf('thu-chip-error') >= 0,
  'a Compose row is not an error');
eq(false, statusCellOf(contHtml, 'c4').indexOf('thu-chip-error') >= 0,
  'a template-managed quiet row is not flagged either');
const lostCell = statusCellOf(contHtml, 'lostpl');
eq(true, lostCell.indexOf('thu-chip-warning') >= 0,
  'a container whose template file is gone wears the warning family');
eq(1, (lostCell.match(/>warning<\/span>/g) || []).length,
  'one pink warning pill, the same word for every warning');
eq(true, lostCell.indexOf('its template file is missing') >= 0,
  'its hover says the template is missing and how to restore it');
eq(false, lostCell.indexOf('thu-chip-error') >= 0,
  'it is NOT an error: the OS manages it, nothing failed');
eq(false, lostCell.indexOf('>up to date</span>') >= 0,
  'and it claims no status it never checked');
/* The pill and the filter agree — an unmanaged row joins Errors */
pills.bars.containers.view.__handlers.change.call({ value: 'errors' });
eq(true, pills.bars.containers.wrap.innerHTML.indexOf('data-tu-id="notpl"') >= 0,
  'the unmanaged row shows up in the Errors view');
eq(false, pills.bars.containers.wrap.innerHTML.indexOf('data-tu-id="lostpl"') >= 0,
  '...but a warning row does not: no error stands behind it');
eq(false, pills.bars.containers.wrap.innerHTML.indexOf('data-tu-id="c3"') >= 0,
  'a Compose row is not an error for the filter either');
pills.bars.containers.view.__handlers.change.call({ value: 'all' });

STATUS.plugins.pop(); STATUS.plugins.pop(); STATUS.plugins.pop(); STATUS.plugins.pop();
STATUS.containers.pop(); STATUS.containers.pop(); STATUS.containers.pop();
STATUS.containers.pop(); STATUS.containers.pop();
delete STATUS.counts;

/* The filter picker offers only filters with rows
   A filter that would list nothing is no longer an option: the picker follows
   the document (no error rows -> no Errors), Updates and All are the spine and
   stay, and the view falls back to Updates when the active filter loses its
   last row. The counts come from rowsForView, so an offered option always has
   the rows its count promises. */
function filterRow(id, extra) {
  return Object.assign({
    id, name: id, image: 'acme/' + id + ':1', scheme: 'digest', available: false,
    flagged: false, actionable: false, error: null, ignored: false, warning: null,
    ageDays: null, running: true, manager: 'dockerman', hasTemplate: true,
    localCreated: null
  }, extra || {});
}
function filterDoc(rows) {
  return { lastCheck: '2026-10-13T00:00:00Z', checking: false, caConflict: false,
    settingsDigest: 'abc123', plugins: [], containers: rows };
}
/* one row of each kind: an update, a quiet row, an error, an ignored one */
const LIVE_ROWS = [
  filterRow('u1', { available: true, actionable: true, ageDays: 1 }),
  filterRow('q1'),
  filterRow('e1', { error: 'docker' }),
  filterRow('i1', { available: true, actionable: true, ignored: true, ageDays: 1 })
];
/* the same document, quiet: no errors, nothing ignored, nothing to update */
const QUIET_ROWS = [filterRow('u1'), filterRow('q1'), filterRow('e1'), filterRow('i1')];

const livePage = boot(undefined, filterDoc(LIVE_ROWS));
const liveView = livePage.bars.containers.view;
eq('Updates (1) | Not offered (2) | Errors (1) | Ignored (1) | All (4)', optLabels(liveView),
  'every filter is offered while a row of its kind exists, with its count');
eq(true, showsView(liveView, 'errors') && showsView(liveView, 'ignored'),
  'a document with an error row and an ignored row offers both filters');

const quietPage = boot(undefined, filterDoc(QUIET_ROWS));
const quietView = quietPage.bars.containers.view;
eq(false, showsView(quietView, 'errors'),
  'a document with no error rows offers no Errors filter');
eq(false, showsView(quietView, 'ignored'),
  'a document with nothing ignored offers no Ignored filter');
eq('Updates (0) | All (4)', optLabels(quietView),
  'Updates and All are the navigation spine: offered even when nothing is updateable');
eq('Updates (0) | All (0)', optLabels(quietPage.bars.plugins.view),
  'the plugin tab obeys the same rule (no rows at all: only the spine)');
/* the count beside an option is the number of rows that filter lists, and a
   filter the picker took out lists none — the two read the same predicate */
for (const v of ['updates', 'errors', 'ignored', 'all']) {
  liveView.__handlers.change.call({ value: v });
  eq(printedCount(liveView, v), rowsIn(livePage.bars.containers.wrap.innerHTML),
    'the ' + v + ' count is the number of rows that filter lists (' + v + ')');
}
for (const v of ['errors', 'ignored']) {
  eq(0, quietPage.api.rowsForView(QUIET_ROWS, v).length,
    'a filter the picker hides would list no row through rowsForView (' + v + ')');
}

/* the active filter loses its last row on a refresh: fall back to Updates */
const fbDoc = filterDoc(LIVE_ROWS.map((r) => Object.assign({}, r)));
const fbPage = boot(undefined, fbDoc);
fbPage.bars.containers.view.__handlers.change.call({ value: 'errors' });
eq(1, rowsIn(fbPage.bars.containers.wrap.innerHTML),
  'the Errors filter lists the one error row before it clears');
fbDoc.containers.find((r) => r.id === 'e1').error = null;
fbPage.api.refresh();
eq('updates', fbPage.api.state.view.containers,
  'the active filter falls back to Updates when its last row clears');
eq(false, showsView(fbPage.bars.containers.view, 'errors'),
  'and the emptied Errors option leaves the picker');
eq('Updates (1) | Not offered (2) | Ignored (1) | All (4)', optLabels(fbPage.bars.containers.view),
  'the picker offers what the refreshed document has');
eq('updates', fbPage.bars.containers.view.value,
  'the picker shows the filter now in force, not the vanished one');
eq(true, fbPage.bars.containers.wrap.innerHTML.indexOf('data-tu-id="u1"') >= 0,
  'the fallback lists the update row instead of an empty table');
/* the error returns on a later check: the option comes back in its markup place
   with a count that matches the rows behind it */
fbDoc.containers.find((r) => r.id === 'e1').error = 'docker';
fbPage.api.refresh();
eq(true, showsView(fbPage.bars.containers.view, 'errors'),
  'a returning error row puts the Errors option back in the picker');
eq('Updates (1) | Not offered (2) | Errors (1) | Ignored (1) | All (4)', optLabels(fbPage.bars.containers.view),
  'the restored option sits in its markup position, with a truthful count');

/* The Updates filter lists every row with an update except ignored ones: a
   Compose row joins it (its update is real, only the update path is the
   stack's), and an ignored row with an update stays out. */
const compRow = () => filterRow('comp', { available: true, actionable: false, manager: 'composeman', hasTemplate: false });
const compPage = boot(undefined, filterDoc([compRow(), filterRow('q1'),
  filterRow('ign', { available: true, ignored: true, flagged: false })]));
compPage.bars.containers.view.__handlers.change.call({ value: 'updates' });
eq(true, compPage.bars.containers.wrap.innerHTML.indexOf('data-tu-id="comp"') >= 0,
  'a Compose row with an update is in the Updates filter');
eq(false, compPage.bars.containers.wrap.innerHTML.indexOf('data-tu-id="ign"') >= 0,
  'an ignored row with an update is not');

/* A rate-limited row wears the pink `warning` pill
   A registry 429 leaves the version cell on a digest or a stale label; the
   row shows one pink warning pill with hover text, and no error chip. */
const rlPage = boot(undefined, filterDoc([filterRow('rl', { rateLimited: true })]));
rlPage.bars.containers.view.__handlers.change.call({ value: 'all' });
eq(true, rlPage.bars.containers.wrap.innerHTML.indexOf('>warning</span>') >= 0,
  'a rate-limited row renders the warning pill');
eq(false, rlPage.bars.containers.wrap.innerHTML.indexOf('>rate limited</span>') >= 0,
  'and no rate limited status');
eq(true, rlPage.bars.containers.wrap.innerHTML.indexOf('thu-chip-warning') >= 0,
  'in the warning (pink) colour family');
eq(true, rlPage.bars.containers.wrap.innerHTML.indexOf('rate-limited 3U while checking this entry') >= 0,
  'the pill hover says the version may be stale');
eq(false, rlPage.bars.containers.wrap.innerHTML.indexOf('thu-chip-error') >= 0,
  'a rate-limited row carries no error chip');
/* neither the warning nor the age-held status has a filter of its own */
const rlView = rlPage.bars.containers.view;
eq(0, rlView.options.filter((o) => o.value === 'warning' || o.value === 'pending').length,
  'the picker offers no Rate limited, Warning, or Pending filter');

/* The Current cell shows no build date, on either identity
   The date the installed image was built used to ride under the Current value —
   first on the digest fallback, then on a version label too. The
   removes it across the board: these rows carry the date in their status
   document and must still render the installed identity alone. */

/* Warnings are not a filter group
   A row that carries a warning keeps it on its chip; the picker offers
   Updates / Errors / Ignored / All only. */
const WARN_ROWS = [
  filterRow('w1', { warning: 'digest-plane-uncovered' }),
  filterRow('e1', { error: 'no-plane-entry' }),
  filterRow('wi', { warning: 'digest-plane-uncovered', ignored: true }),
  filterRow('u2', { available: true, actionable: true, ageDays: 1 })
];
const warnPage = boot(undefined, filterDoc(WARN_ROWS));

// The other-updaters banner: one line per tool with how to turn it off. Every
// tool, CA Auto Update included, is listed in the one banner.
{
  const html = warnPage.api.othersBannerHtml;
  const others = [
    { name: "Unraid's Docker update check", action: 'Settings > Notification Settings > Docker update notification: Never check' },
    { name: 'Auto Update Applications Plugin', action: 'Settings > Auto Update Applications> Update check frequency > Disabled' }
  ];
  eq('', html({ otherUpdaters: [] }), 'no other tool: no banner');
  eq('', html(null), 'no status yet: no banner');
  const banner = html({ otherUpdaters: others });
  eq(true, banner.indexOf("Unraid&#39;s Docker update check") >= 0 || banner.indexOf("Unraid's Docker update check") >= 0,
    'the banner names Unraid\'s own Docker check');
  eq(true, banner.indexOf('Never check') >= 0, 'and says how to turn it off');
  eq(true, banner.indexOf('Auto Update Applications Plugin') >= 0,
    'CA Auto Update is listed in the same banner, never as its own box');
}
// The token banner: shown when the saved GitHub token needs action, escaped
{
  const html = warnPage.api.tokenBannerHtml;
  eq('', html({ tokenAlert: null }), 'no alert: no banner');
  eq('', html(null), 'no status yet: no banner');
  const b = html({ tokenAlert: { state: 'error', line: 'GitHub rejected the saved GitHub token (HTTP 401) <x>.' } });
  eq(true, b.indexOf('HTTP 401') >= 0 && b.indexOf('&lt;x&gt;') >= 0, 'the line is shown, escaped');
  eq(true, b.indexOf('href="/ThreeUSettings"') >= 0, 'and links to where to change it');
}
const warnView = warnPage.bars.containers.view;
eq('Updates (1) | Not offered (1) | Errors (1) | Ignored (1) | All (4)', optLabels(warnView),
  'the picker offers no Warnings group');
eq(0, warnView.options.filter((o) => o.value === 'warnings').length,
  'and never lists that value as an option');
eq('updates,notoffered,nosource,errors,ignored,ineligible,all', warnPage.api.VIEWS.join(','),
  'VIEWS lists the picker options, in order');
eq(1, warnView.options.filter((o) => o.value === 'errors').length,
  '...and the error row still offers the Errors filter (fetch failures are errors)');

function currentCellOf(html, id) {
  const row = html.split('<tr>').find((r) => r.indexOf('data-tu-id="' + id + '"') >= 0) || '';
  const m = /<td data-col="Current">([\s\S]*?)<\/td>/.exec(row);
  return m ? m[1] : '';
}
const buildPage = boot(undefined, filterDoc([
  filterRow('v1', { installedVersion: '1.4.2', localCreated: '2026-03-04T05:06:07Z' }),
  filterRow('d1', { localDigest: '0f1e2d3c4b5a', localDigestFull: 'sha256:0f1e2d3c4b5a',
    localCreated: '2026-02-02T00:00:00Z' }),
  filterRow('n1', { installedVersion: '2.0.0', localCreated: null })
]));
buildPage.bars.containers.view.__handlers.change.call({ value: 'all' });
const buildHtml = buildPage.bars.containers.wrap.innerHTML;
eq(true, currentCellOf(buildHtml, 'v1').indexOf('>1.4.2<') >= 0,
  'a version row still shows its installed version');
eq(false, SUBTEXT.test(currentCellOf(buildHtml, 'v1')),
  'a version row shows no build date under the version');
eq(false, SUBTEXT.test(currentCellOf(buildHtml, 'd1')),
  'a digest row shows no build date under the digest');
eq(false, currentCellOf(buildHtml, 'd1').indexOf('threeu-sub') >= 0,
  'and no subtext element at all');
eq(false, currentCellOf(buildHtml, 'n1').indexOf('threeu-sub') >= 0,
  'a row with no recorded build date shows no subtext either');

// A row the payload knows is empty answers itself
/* The cause rides in row.changelog.empty, and the payload's answer must read
   exactly like a get-changelog answer that carries the same reason — that is
   the invariant a user sees: the SAME row, clicked twice, with the cache cold
   and then warm, must not change its wording. */
function emptyDialog(clDoc, id, changelog, extra) {
  const row = filterRow(id, Object.assign({ changelog }, extra || {}));
  const page2 = boot(undefined, filterDoc([row]), clDoc);
  page2.bars.containers.view.__handlers.change.call({ value: 'all' });
  const attrs = clAttrs(page2.bars.containers.wrap.innerHTML, id);
  const before = page2.sent.length;
  page2.bars.containers.wrap.__handlers['click.threeu [data-tu-cl]'].call({ attributes: attrs });
  const dlg = String(((page2.swalCalls[page2.swalCalls.length - 1] || {}).opts || {}).text || '');
  return { dlg, sent: page2.sent.length - before };
}
{
  const REPO = { repoUrl: 'https://github.com/postgres/postgres' };
  /* a live repository that publishes no release: name it, and do not send the
     reader to the template for a fact about the project */
  const known = emptyDialog(undefined, 'zz',
    { source: 'on-demand', cached: true, empty: 'noreleases' }, REPO);
  eq(0, known.sent, 'a known-empty row sends no request at all');
  eq(true, known.dlg.indexOf('No release notes found for') >= 0,
    'saying there is nothing to show');
  eq(true, known.dlg.indexOf('postgres/postgres') >= 0,
    'and naming the repository it read');
  eq(false, known.dlg.indexOf('Project field') >= 0,
    'a repository that publishes no releases is not a template mistake');

  /* the same row answered by get-changelog (cache just warmed by that request) */
  const live = emptyDialog({ text: null, reason: 'noreleases', url: null,
      fetchedAt: '2026-11-12T00:00:00Z' }, 'zz',
    { source: 'on-demand', cached: false }, REPO);
  eq(1, live.sent, 'the live answer asks the server');
  eq(true, live.dlg.indexOf('No release notes found for') >= 0,
    'and says the same thing');
  eq(true, live.dlg.indexOf('postgres/postgres') >= 0,
    'naming the same repository: the cold and the warm answer agree');
  /* the invariant, exactly: the empty-state paragraph is byte-identical on
     both paths (the live dialog wraps it in meta/header chrome) */
  const bodyOf = (s) => (s.match(/<p class="threeu-empty">[\s\S]*?<\/p>/) || [''])[0];
  eq(true, bodyOf(known.dlg) !== '', 'the known-empty answer renders the empty state');
  eq(bodyOf(known.dlg), bodyOf(live.dlg),
    'the cold answer and the warm answer render the SAME paragraph');

  /* the 404 shape keeps the template advice, because there it IS the fix */
  const dead = emptyDialog(undefined, 'zz',
    { source: 'on-demand', cached: true, empty: 'notfound' }, REPO);
  eq(true, dead.dlg.indexOf('Project field') >= 0,
    'a dead repository points at the template Project field');

  eq(true, known.dlg.indexOf('version pair') < 0,
    'and no answer mentions a version-pair diff');
  eq(true, known.dlg.indexOf('reads GitHub releases') >= 0,
    'a GitHub repository is named as GitHub');
}
{
  /* a Codeberg repository is named as Codeberg, never as GitHub */
  const CB = { repoUrl: 'https://codeberg.org/forgejo/forgejo' };
  const none = emptyDialog(undefined, 'cb',
    { source: 'on-demand', cached: true, empty: 'noreleases' }, CB);
  eq(true, none.dlg.indexOf('reads Codeberg releases') >= 0,
    'a Codeberg repository that publishes no releases is named as Codeberg');
  eq(true, none.dlg.indexOf('forgejo/forgejo') >= 0, 'with its owner/repo');
  const dead = emptyDialog(undefined, 'cb',
    { source: 'on-demand', cached: true, empty: 'notfound' }, CB);
  eq(true, dead.dlg.indexOf('The Codeberg repository 3U reads') >= 0,
    'a dead Codeberg repository is named as Codeberg');
  const limited = emptyDialog({ text: null, reason: 'ratelimited', forge: 'Codeberg', tokenSet: false,
      url: null, fetchedAt: '2026-11-12T00:00:00Z' }, 'cb', { source: 'on-demand', cached: false }, CB);
  eq(true, limited.dlg.indexOf('Codeberg is rate limiting 3U') >= 0,
    'a Codeberg rate limit names Codeberg');
  eq(true, limited.dlg.indexOf('GitHub token') < 0 && limited.dlg.indexOf('token') < 0,
    'and does not send the reader to the GitHub token, which Codeberg never sees');
  const page3 = boot(undefined, filterDoc([filterRow('cb', Object.assign({
    registryLink: { host: 'codeberg.org', url: 'https://codeberg.org/forgejo/-/packages/container/forgejo',
      glyph: 'codeberg', title: 'Codeberg: open the package page' } }, CB))]));
  page3.bars.containers.view.__handlers.change.call({ value: 'all' });
  const cbRow = page3.bars.containers.wrap.innerHTML.split('<tr>')
    .find((r) => r.indexOf('data-tu-id="cb"') >= 0) || '';
  eq(true, cbRow.indexOf('<i class="fa fa-git"></i>') >= 0,
    'a Codeberg repository button wears the git glyph, not GitHub\'s');
  const regBtn = (cbRow.match(/<button[^>]*title="Codeberg: open the package page"[^>]*>([\s\S]*?)<\/button>/) || [])[1] || '';
  eq(true, regBtn.indexOf('<svg') === 0 && regBtn.indexOf('M11.955.49A12') >= 0,
    'a Codeberg registry button draws Codeberg\'s mountain mark');
  eq(true, regBtn.indexOf('fa-cube') < 0, 'not the generic cube');
}

/* Sensitivity: the filter-option and build-date assertions can fail */
/* 1. a module that never takes a filter option out must fail the "no Errors
   with no error rows" assertion */
const MUTANT_HIDE = "if (offersView(view, counts)) { shown.push(opt); }";
const noHide = src.replace(MUTANT_HIDE, "shown.push(opt);");
eq(true, noHide !== src, 'sensitivity: the filter-option probe finds its target in the source');
const alwaysOffers = boot(noHide, filterDoc(QUIET_ROWS));
eq(true, showsView(alwaysOffers.bars.containers.view, 'errors'),
  'sensitivity: a module that never drops an option cannot pass the Errors-option assertion');
/* 2. a module that puts the build-date subtext back under the version must fail
   the build-date absence assertion */
const MUTANT_CUR = [
  "      cur = !missing(curv)",
  "        ? cellDigest(curv, 'thu-version thu-cur' + oldCls,",
  "            curTok !== null && !missing(row.localDigestFull)",
  "              ? String(row.localDigestFull) : curv)",
  "        : nilSpan();"
].join("\n");
const readdedDate = src.replace(MUTANT_CUR, [
  "      cur = !missing(curv)",
  "        ? cell(curv, 'thu-version thu-cur' + oldCls, null, curv)",
  "          + '<span class=\"threeu-sub\" title=\"When the installed image was built, from the date Unraid records for the local copy\">x</span>'",
  "        : nilSpan();"
].join("\n"));
eq(true, readdedDate !== src, 'sensitivity: the build-date probe finds its target in the source');
const readdedPage = boot(readdedDate, filterDoc([
  filterRow('v1', { installedVersion: '1.4.2', localCreated: '2026-03-04T05:06:07Z' })
]));
readdedPage.bars.containers.view.__handlers.change.call({ value: 'all' });
eq(true, SUBTEXT.test(currentCellOf(readdedPage.bars.containers.wrap.innerHTML, 'v1')),
  'sensitivity: a renderer that puts the build date back cannot pass the build-date assertion');

const TCSS = fs.readFileSync(path.join(path.dirname(SRC), '..', 'sheets', 'threeu.css'), 'utf8');
eq(true, /\.thu-version\s*\{[^}]*white-space:\s*normal/.test(TCSS),
  'the version cell wraps');
eq(true, /\.thu-version\s*\{[^}]*overflow-wrap:\s*anywhere/.test(TCSS),
  'and breaks anywhere, so a tag without spaces still fits');
eq(true, /\.thu-version\s*\{[^}]*max-width/.test(TCSS),
  'inside a bounded column, so the wrap never stretches the table');
eq(true, /\.thu-mono\s*\{[^}]*overflow-wrap:\s*anywhere/.test(TCSS),
  'the mono cell wraps the tag-prefixed digest instead of clipping it');
eq(true, /\.thu-mono\s*\{[^}]*max-width/.test(TCSS),
  'inside the same bounded column, so it never stretches the table');

if (failures.length) {
  failures.forEach((f) => console.error('  FAIL: ' + f));
  console.log(pass + ' passed, ' + failures.length + ' failed');
  process.exit(1);
}
console.log(pass + ' passed, 0 failed');
process.exit(0);
