/*
 * Render harness for the upstream-version and error-reason presentation:
 * loads the real threeu.js against a stub DOM and
 * a canned API, then asserts
 *   - a pinned row reports the resolved upstream release even when it is NOT
 *     newer (the baikal shape), so the Upstream cell is never blank,
 *   - a pinned row with no resolved release falls back to the upstream digest,
 *   - the remaining empty upstream cell renders the ONE em-dash placeholder,
 *   - an error chip names the failure and the tooltip says why it happened
 *     (with the exact sentence for the two digest-unknown sub-reasons),
 *   - the landing banner states what the run-level code means.
 * Run by tests/UpstreamRenderTest.php under node; exits non-zero on failure.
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
    checked: false, _classes: {}, _handlers: {},
    getElementsByClassName(cls) { return this._classes[cls] || []; },
    getElementsByTagName() { return []; },
    setAttribute() {}, removeAttribute() {}, getAttribute() { return null; }, insertBefore() {}, appendChild() {},
    querySelector() { return null; }, get firstChild() { return null; }, remove() {}
  };
}

const STATUS = {
  version: '2026.10.14',
  lastCheck: '2026-10-13T00:00:00Z', checking: false, caConflict: false,
  settingsDigest: 'abc123', lastError: 'partial',
  plugins: [
    { id: 'alpha.plg', name: 'alpha', installedVersion: '2026.01.01', upstreamVersion: '2026.02.01',
      available: true, flagged: true, actionable: true, error: null, ageDays: 2 },
    /* An upstream version with NO update waiting — the value
       keeps the table's standard grey, and the Current value stays plain */
    { id: 'steady.plg', name: 'steady', installedVersion: '2026.03.01', upstreamVersion: '2026.03.01',
      available: false, flagged: false, actionable: false, error: null, ageDays: null },
    // a dead pluginURL: the upstream manifest could not be fetched ⇒ the ONE
    // placeholder in the Upstream cell, and a chip that says why
    { id: 'dead.plg', name: 'dead', installedVersion: '2026.01.01', upstreamVersion: null,
      available: false, flagged: false, actionable: false, error: 'no-upstream', ageDays: null },
    // an upstream that publishes its own placeholder version: the Upstream
    // cell must read as the ONE placeholder, never as the raw dashes
    { id: 'dashes.plg', name: 'dashes', installedVersion: '2026.01.01', upstreamVersion: '--',
      available: false, flagged: false, actionable: false, error: null, ageDays: 1 }
  ],
  containers: [
    // the baikal shape: image label 0.12.1, upstream release 0.12.1 (NOT newer
    // ⇒ no watch), digest drift ⇒ update available
    { id: 'baikal', name: 'baikal', image: 'ghcr.io/aalmenar/baikal:latest', tag: 'latest',
      scheme: 'pinned', installedVersion: '0.12.1', upstreamVersion: '0.12.1', watch: null,
      available: true, flagged: true, actionable: true, error: null, warning: null, ageDays: 1,
      running: true, manager: 'dockerman', hasTemplate: true,
      localDigest: 'e8cd5cb75116', remoteDigest: '929f8e56a089' },
    // pinned, no upstream release resolved at all, but the plane knows the
    // upstream digest ⇒ the digest fills the cell instead of a blank
    { id: 'pinned-nodata', name: 'pinned-nodata', image: 'gitlab.com/x/y:1.2.3', tag: '1.2.3',
      scheme: 'pinned', installedVersion: '1.2.3', upstreamVersion: null, watch: null,
      available: false, flagged: false, actionable: true, error: null, warning: null, ageDays: null,
      running: true, manager: 'dockerman', hasTemplate: true,
      localDigest: '112222', remoteDigest: '334444',
      remoteDigestFull: 'sha256:bbbb33334444555566667777888899990000aaaabbbbccccddddeeeeffff0000' },
    // the two fetch-failure cases the backend distinguishes: errors, not warnings
    { id: 'noentry', name: 'noentry', image: 'local/thing:1', tag: '1', scheme: 'digest',
      available: false, flagged: false, actionable: false, error: 'no-plane-entry',
      warning: null, ageDays: null, running: true, manager: 'dockerman', hasTemplate: true },
    { id: 'nodigest', name: 'nodigest', image: 'postgres17-postgis:1', tag: '1', scheme: 'digest',
      available: false, flagged: false, actionable: false, error: 'digest-missing',
      warning: null, ageDays: null, running: true, manager: 'dockerman', hasTemplate: true },
    // the reported shape: the tag carries no version scheme, the image label is
    // gone, but the row's repository published a release ⇒ the release is the
    // Upstream value, not the upstream image hash; Current falls to the local
    // digest's last six (label → fixed tag → reverse → digest; never blank)
    { id: 'digestrelease', name: 'digestrelease', image: 'nousresearch/hermes-agent:latest-desktop',
      tag: 'latest-desktop', scheme: 'digest', installedVersion: 'latest-desktop:1a37da', upstreamVersion: 'v0.22.0',
      watch: null, available: true, flagged: true, actionable: true, error: null, warning: null,
      ageDays: 0, running: true, manager: 'dockerman', hasTemplate: true,
      localDigest: '1a37da', remoteDigest: '7fd67a1490fa' },
    // the server writes a LAST-SIX token when nothing resolves, and the row
    // still holds the whole hash: the hover must rebuild it, not repeat the cut
    { id: 'digesttoken', name: 'digesttoken', image: 'acme/tokened:latest', tag: 'latest',
      scheme: 'digest', installedVersion: 'latest', upstreamVersion: 'latest:abc108',
      watch: null, available: false, flagged: false, actionable: true, error: null, warning: null,
      ageDays: 2, running: true, manager: 'dockerman', hasTemplate: true,
      localDigest: 'abc108', remoteDigest: 'abc108',
      remoteDigestFull: 'sha256:9f29' + 'ab'.repeat(30) + 'c108' },
    // ...and the same shape with nothing resolved: the tag is all there is
    { id: 'digestnorepo', name: 'digestnorepo', image: 'acme/mystery:latest', tag: 'latest',
      scheme: 'digest', installedVersion: 'latest', upstreamVersion: null, watch: null,
      available: true, flagged: true, actionable: true, error: null, warning: null, ageDays: 1,
      running: true, manager: 'dockerman', hasTemplate: true,
      localDigest: '112222', remoteDigest: '334444' },
    // a pinned row the plane knows nothing about at all: the Current cell
    // still shows the tag as-is (never a blank), every other
    // unknown column is the ONE placeholder
    { id: 'nodata', name: 'nodata', image: '', tag: 'latest', scheme: 'pinned',
      installedVersion: 'latest', upstreamVersion: null, watch: null,
      available: false, flagged: false, actionable: false, error: null, warning: null, ageDays: null,
      running: true, manager: 'dockerman', hasTemplate: true,
      localDigest: null, remoteDigest: null }
  ]
};

function boot() {
  const els = {};
  const bars = {};
  for (const kind of ['plugins', 'containers']) {
    const wrap = stubEl();
    els[kind === 'plugins' ? 'threeu-table-plugins' : 'threeu-table-containers'] = wrap;
    const bar = stubEl();
    const counts = stubEl(), view = stubEl(), upd = stubEl(), label = stubEl();
    upd._classes['thu-updateall-label'] = [label];
    bar._classes['thu-counts'] = [counts];
    bar._classes['thu-view'] = [view];
    els[kind === 'plugins' ? 'threeu-bar-plugins' : 'threeu-bar-containers'] = bar;
    /* the bulk control lives in the tab's footer bar at the end of the page
, not in the toolbar */
    const foot = stubEl();
    foot._classes['thu-updateall'] = [upd];
    els[kind === 'plugins' ? 'threeu-foot-plugins' : 'threeu-foot-containers'] = foot;
    /* the tab's page root is where the module finds its bulk controls: the
       page owns the slots, so a slot that moves cannot strand a button */
    const pageRoot = stubEl();
    pageRoot._classes['thu-updateall'] = [upd];
    els[kind === 'plugins' ? 'threeu-tab-plugins' : 'threeu-tab-containers'] = pageRoot;
    bars[kind] = { bar, foot, counts, view, wrap, upd, label };
  }
  // the landing panel: the run-level error banner and the version tag live here
  const landing = stubEl();
  const lastcheck = stubEl(), lasterror = stubEl(), version = stubEl();
  landing._classes['thu-lastcheck'] = [lastcheck];
  landing._classes['thu-lasterror'] = [lasterror];
  landing._classes['thu-app-version'] = [version];
  els['threeu-landing'] = landing;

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
    jQuery
  };

  const sent = [];
  const XHR = function () {};
  XHR.prototype.open = function () {};
  XHR.prototype.setRequestHeader = function () {};
  XHR.prototype.send = function (body) {
    let action = '';
    try { sent.push(JSON.parse(body)); action = JSON.parse(body).action; } catch (e) { /* ignore */ }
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

  const api = new Function('window', 'document', src + '\n;return window.ThreeU;')(windowStub, documentStub);
  return { api, bars, sent, landing, lasterror, version };
}

// Asserts
let pass = 0;
const failures = [];
function ok(cond, msg) {
  if (cond) { pass++; return; }
  failures.push(msg);
}
function contains(hay, needle, msg) { ok(String(hay).indexOf(needle) >= 0, msg + ' (looked for ' + JSON.stringify(needle) + ')'); }
function absent(hay, needle, msg) { ok(String(hay).indexOf(needle) < 0, msg + ' (unexpected ' + JSON.stringify(needle) + ')'); }

const { bars, landing, lasterror, version } = boot();
const cont = bars.containers, plug = bars.plugins;

/** The rendered <tr> that carries the given row id ('' when absent). */
function rowOf(html, id) {
  return html.split('<tr>').find((r) => r.indexOf('>' + id + '</span>') >= 0
    || r.indexOf('data-tu-id="' + id + '"') >= 0
    || r.indexOf('>' + id + '<') >= 0) || '';
}
/** The Upstream cell of the rendered row. */
function upstreamCell(html, id) {
  const row = rowOf(html, id);
  const m = /data-col="Upstream">([\s\S]*?)<\/td>/.exec(row);
  return m ? m[1] : null;
}

// Every detected row: switch both tables to the all view
cont.view.__handlers.change.call({ value: 'all' });
plug.view.__handlers.change.call({ value: 'all' });

// The Upstream column is never blank
const baikalUp = upstreamCell(cont.wrap.innerHTML, 'baikal');
ok(baikalUp !== null, 'the baikal row rendered');
contains(baikalUp, '0.12.1',
  'a pinned row reports the resolved upstream release even when it is not newer');
absent(baikalUp, NILSPAN, 'the baikal Upstream cell carries no placeholder');
contains(cont.wrap.innerHTML, 'data-col="Upstream"><span class="thu-version thu-new" title="0.12.1">0.12.1</span></td>',
  'the baikal row renders the release in the Upstream cell');

// No red on Current, Upstream green only when available
/* The installed side carries no alert colour, and an Upstream version is the
   update green only while an update is actually waiting; otherwise it keeps
   the table's standard colour. */
const steady = rowOf(plug.wrap.innerHTML, 'steady.plg');
contains(steady, 'data-col="Upstream"><span class="thu-version" title="2026.03.01">2026.03.01</span></td>',
  'an Upstream version with no update waiting keeps the standard colour');
absent(steady, 'thu-new', 'and is never painted with the update green');
contains(steady, 'data-col="Current"><span class="thu-version thu-cur" title="2026.03.01">2026.03.01</span></td>',
  'the Current value carries no alert class');
const alphaUp = rowOf(plug.wrap.innerHTML, 'alpha.plg');
contains(alphaUp, 'data-col="Upstream"><span class="thu-version thu-new" title="2026.02.01">2026.02.01</span></td>',
  'an available plugin update paints the Upstream version green');
absent(alphaUp, 'thu-outdated', 'the Current value is never marked out of date');
// a pinned row with no resolved release: its digest fallback is grey too
absent(upstreamCell(cont.wrap.innerHTML, 'pinned-nodata'), 'thu-new',
  'the digest fallback of a row with no update waiting is not green');

const pinnedUp = upstreamCell(cont.wrap.innerHTML, 'pinned-nodata');
contains(pinnedUp, '<em>334444</em>',
  'a pinned row with no resolved release falls back to the digest last six, italic, no tag prefix');
absent(pinnedUp.replace(/title="[^"]*"/g, ''), NILSPAN, 'that cell is not a placeholder either');
contains(pinnedUp, 'title="sha256:bbbb33334444',
  'the digest fallback tooltips the whole hash, with no tag prefix');

// A row with no version scheme reports the release, not a hash
const digestUp = upstreamCell(cont.wrap.innerHTML, 'digestrelease');
contains(digestUp, 'v0.22.0',
  'a digest-only row reports the release its repository published (its own scheme)');
absent(digestUp, '7fd67a1490fa',
  'the Upstream cell is not the upstream image digest while a release is known');
const digestRow = rowOf(cont.wrap.innerHTML, 'digestrelease');
contains(digestRow, 'data-col="Current"><span class="thu-version thu-cur thu-old" title="latest-desktop:1a37da"><em>1a37da</em></span>',
  'the Current cell renders the local digest last six, italic, when no label and no reverse match name it');
const tokenUp = upstreamCell(cont.wrap.innerHTML, 'digesttoken');
contains(tokenUp, '<em>abc108</em>',
  'a server-built digest token renders its six digits alone, in italics');
contains(tokenUp, 'title="sha256:9f29',
  'and the hover carries the whole hash the token was cut from');
absent(tokenUp, 'title="latest:',
  'never the tag prefix, and never the cut it is already showing');
const noRepoUp = upstreamCell(cont.wrap.innerHTML, 'digestnorepo');
contains(noRepoUp, '<em>334444</em>',
  'a digest-only row with nothing resolved shows the digest last six, in italics');
contains(noRepoUp, '<em>334444</em>',
  'the digest half is italic so it never reads as a version');

// The ONE placeholder for what is genuinely unknown
const deadUp = upstreamCell(plug.wrap.innerHTML, 'dead.plg');
ok(deadUp === NILSPAN,
  'a plugin with an unreachable upstream renders the single placeholder span, got ' + JSON.stringify(deadUp));
const tables = plug.wrap.innerHTML + cont.wrap.innerHTML;
absent(tables, '>-</td>', 'no bare hyphen is used as a placeholder');
absent(tables, '\u2013', 'no en dash is used as a placeholder');
absent(tables, '\u2014\u2014', 'no doubled dash is used as a placeholder');

// the placeholder is ONE style: it never sits inside a value cell's own type,
// where `.thu-mono` (12px bold) drew a 7px dash against the table's 14px
absent(tables, 'thu-mono">' + NIL, 'the placeholder is never rendered in the monospace cell type');
absent(tables, 'thu-mono thu-cur">' + NIL, '...nor in the monospace Current cell');
absent(tables, 'thu-mono thu-new">' + NIL, '...nor in the monospace Upstream cell');
absent(tables, 'thu-version">' + NIL, '...and never smuggled back into a version cell either');

// an upstream value that is itself a dash placeholder reads as the placeholder
const dashesUp = upstreamCell(plug.wrap.innerHTML, 'dashes.plg');
ok(dashesUp === NILSPAN,
  'a version of "--" from upstream renders the placeholder, got ' + JSON.stringify(dashesUp));
const dashesRow = rowOf(plug.wrap.innerHTML, 'dashes.plg');
absent(dashesRow, '>--<', 'the raw dashes never reach the row');
contains(dashesRow, '<span class="thu-age" title="This version was released 1 day ago">1d</span>',
  'a real age beside it still renders as a value, with its tooltip');

// a row with nothing to say still names its tag: Current is never blank
const nodata = rowOf(cont.wrap.innerHTML, 'nodata');
contains(nodata, 'data-col="Current"><span class="thu-version thu-cur" title="latest">latest</span>',
  'a row with nothing else renders its tag as the Current version');
contains(nodata, 'data-col="Upstream">' + NILSPAN + '</td>', 'an unknown Upstream cell is the placeholder');
contains(nodata, 'data-col="Age"><span class="thu-age" title="3U has no release date for this version">?</span></td>', 'an undated Age cell says so instead of going blank');
contains(nodata, '<span class="thu-sub">' + NILSPAN + '</span>',
  'an entry with no image reference shows the placeholder as its subtext');

// the monospace columns of a digest row the plane cannot answer for
const noentryCells = rowOf(cont.wrap.innerHTML, 'noentry');
contains(noentryCells, 'data-col="Current"><span class="thu-version thu-cur" title="1">1</span>',
  'a digest row the plane cannot answer for still renders its tag');
contains(noentryCells, 'data-col="Upstream">' + NILSPAN + '</td>',
  'a digest row with no remote digest shows the placeholder, not a blank');

// The error entry says what failed and why
const noentry = rowOf(cont.wrap.innerHTML, 'noentry');
contains(noentry, '>error</span>', 'a row 3U cannot fetch upstream information for wears the error pill');
contains(noentry, 'Neither Unraid nor 3U could read this image',
  'the chip tooltip says, in plain words, why 3U cannot tell');
absent(noentry, 'code:', 'the raw code is not printed in the tooltip');
absent(noentry, 'no-plane-entry', '...not even as a bare code');
absent(noentry, 'digest', '...and the word a user cannot know never reaches the pill');
contains(noentry, 'data-tu-id="noentry"', 'the row still renders its controls');

const nodigest = rowOf(cont.wrap.innerHTML, 'nodigest');
contains(nodigest, '>error</span>', 'the second fetch-failure case carries the same pill');
contains(nodigest, 'Neither Unraid nor 3U could read this image',
  'and the one plain sentence covers both cases');

const dead = rowOf(plug.wrap.innerHTML, 'dead.plg');
contains(dead, '>error</span>', 'a plugin upstream failure wears the one error pill');
contains(dead, 'The plugin download address did not answer',
  'the plugin chip explains, without jargon, why the upstream was unreachable');
absent(dead, 'code:', 'the plugin chip tooltip drops the raw code as well');

// the disabled update control repeats the reason (no bare code in the title)
contains(noentry, 'disabled title="Neither Unraid nor 3U could read this image',
  'the disabled update control carries the same explanation');

// The run-level banner states what the code means
contains(lasterror.innerHTML, 'Last check reported: partial',
  'the banner still reports the run-level code');
contains(lasterror.innerHTML, 'one phase of the check could not complete',
  'the banner explains what "partial" stands for');
contains(lasterror.innerHTML, 'partial: one phase of the check could not complete',
  'the banner joins the code and the reason with the one placeholder dash');

// The plugin version is visible in the landing panel
contains(version.textContent, 'v2026.10.14',
  'the landing panel prints the installed plugin version from the status payload');

// the healthy row stays clean apart from its versions
const alpha = rowOf(plug.wrap.innerHTML, 'alpha.plg');
absent(alpha, 'thu-chip-error', 'the healthy plugin row carries no error chip');

if (failures.length) {
  failures.forEach((f) => console.error('  FAIL: ' + f));
  console.log(pass + ' passed, ' + failures.length + ' failed');
  process.exit(1);
}
console.log(pass + ' passed, 0 failed');
process.exit(0);
