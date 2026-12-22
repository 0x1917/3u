/*
 * Run-state harness for threeu.js: a refresh/check run has
 * to be visible for as long as it runs, and the landing panel may never print
 * the PREVIOUS check's timestamp as if it were current.
 *
 * The module is loaded whole against a stub DOM, a controllable data plane and
 * a controllable runner channel, with the clock frozen, so every state and its
 * exact wording can be read off the real render path:
 *
 *   idle     -> "Last checked: <stamp>"  ·  control idle
 *   running  -> "Checking… started HH:MM:SS"  ·  control busy, disabled,
 *               labelled "Checking…", and the stale stamp is GONE from both the
 *               landing line and the list tabs
 *   done     -> "Check complete: last checked <this run's stamp>"
 *   failed   -> "Check failed: last checked <this run's stamp>" (state.json's
 *               lastError after the run is the verdict)
 *
 * The same state covers UPDATE runs: any run owns the
 * refresh controls (greyed, spinning, unpressable) and the list stamp says
 * what the run is doing. Since 2026-11-05 the stamp then falls back to the
 * last CHECK: an update run never moves it, because only a check can. A
 * sub-day age reads in hours.
 *
 * Run by tests/RefreshStateTest.php under node; exits non-zero on any failure.
 */
'use strict';
/* the run clock is rendered in local time: pin the zone so the expected
   strings are the same on every machine */
process.env.TZ = 'UTC';

const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');
const SRC = process.argv[2] || path.join(ROOT, 'source', 'javascript', 'threeu.js');
const src = require('./threeu-source').source();

// Clock
const RealDate = Date;
let nowMs = 0;
function setClock(iso) { nowMs = RealDate.parse(iso); }
function advance(ms) { nowMs += ms; }
function FakeDate(...args) {
  if (!(this instanceof FakeDate)) { return new RealDate(nowMs).toString(); }
  if (args.length === 0) { return new RealDate(nowMs); }
  return new RealDate(...args);
}
FakeDate.now = () => nowMs;
FakeDate.parse = RealDate.parse;
FakeDate.UTC = RealDate.UTC;
global.Date = FakeDate;
setClock('2026-10-18T09:15:03Z');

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

const POSTS = [];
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
/* StartCommand POST: parked until the harness answers with a pid */
jQuery.post = function (url, data) {
  const d = Deferred();
  POSTS.push({ url, data, deferred: d });
  return d;
};

function stubEl() {
  return {
    innerHTML: '', textContent: '', value: '', style: {}, childNodes: [], className: '',
    checked: false, _classes: {}, _handlers: {}, attributes: {},
    getElementsByClassName(cls) { return this._classes[cls] || []; },
    getElementsByTagName() { return []; },
    setAttribute(n, v) { this.attributes[n] = String(v); },
    removeAttribute(n) { delete this.attributes[n]; },
    getAttribute(n) { return this.attributes[n] === undefined ? null : this.attributes[n]; },
    insertBefore() {}, appendChild() {}, querySelector() { return null; },
    get firstChild() { return null; }, remove() {}
  };
}

/* the status document the backend returns; a run in flight is `checking` and
   the stamp is the PREVIOUS check */
function statusDoc(over) {
  return Object.assign({
    version: '2026.10.14',
    lastCheck: '2026-10-13T00:00:00Z',
    checking: false, checkingPid: null, running: false, runningMode: null, caConflict: false,
    settingsDigest: 'abc123', lastError: null, counts: { pinned: 1 },
    plugins: [
      { id: 'a.plg', name: 'a', installedVersion: '2026.01.01', upstreamVersion: '2026.02.01',
        available: true, flagged: true, actionable: true, error: null, ageDays: 3,
        changelog: { source: 'plg-changes', cached: true } }
    ],
    containers: [
      { id: 'c1', name: 'c1', image: 'library/nginx:alpine', scheme: 'digest',
        available: true, flagged: true, actionable: true, error: null, ageDays: 2,
        running: true, manager: 'dockerman', hasTemplate: true,
        changelog: { source: 'on-demand', cached: false } }
    ]
  }, over || {});
}

function boot(doc) {
  const els = {};
  const bars = {};
  for (const kind of ['plugins', 'containers']) {
    const wrap = stubEl();
    els[kind === 'plugins' ? 'threeu-table-plugins' : 'threeu-table-containers'] = wrap;
    const bar = stubEl();
    const view = stubEl(), upd = stubEl(), label = stubEl(), rfr = stubEl(), stamp = stubEl();
    const barUpd = stubEl(), barLabel = stubEl();
    view.options = ['updates', 'errors', 'ignored', 'all'].map((v) => {
      const opt = stubEl();
      opt.value = v;
      opt.textContent = v;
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
    barUpd._classes['thu-updateall-label'] = [barLabel];
    bar._classes['thu-view'] = [view];
    bar._classes['thu-refresh'] = [rfr];
    bar._classes['thu-updated'] = [stamp];
    bar._classes['thu-updateall'] = [barUpd];
    els[kind === 'plugins' ? 'threeu-bar-plugins' : 'threeu-bar-containers'] = bar;
    const foot = stubEl();
    foot._classes['thu-updateall'] = [upd];
    els[kind === 'plugins' ? 'threeu-foot-plugins' : 'threeu-foot-containers'] = foot;
    const pageRoot = stubEl();
    pageRoot._classes['thu-updateall'] = [barUpd, upd];
    els[kind === 'plugins' ? 'threeu-tab-plugins' : 'threeu-tab-containers'] = pageRoot;
    bars[kind] = { bar, foot, view, wrap, upd, label, rfr, stamp, barUpd, barLabel };
  }
  /* the landing panel: the run state lives on this line and this control */
  const landing = stubEl();
  const lastcheck = stubEl(), lasterror = stubEl(), version = stubEl();
  const chk = stubEl();
  chk.innerHTML = '<i class="fa fa-refresh"></i> Check now';
  landing._classes['thu-lastcheck'] = [lastcheck];
  landing._classes['thu-lasterror'] = [lasterror];
  landing._classes['thu-app-version'] = [version];
  landing._classes['thu-check-now'] = [chk];
  els['threeu-landing'] = landing;

  const docHandlers = {};
  const documentStub = {
    readyState: 'complete',
    hidden: false,
    body: stubEl(),
    addEventListener(type, fn) { docHandlers[type] = fn; },
    createElement() { return stubEl(); },
    getElementById(id) { return els[id] || null; }
  };
  /* the runner's narration arrives on the 'plugins' channel; the harness keeps
     the message handler so it can publish a line exactly as nchan would */
  let runHandler = null;
  const swalCalls = [];
  function swalStub(opts, cb) { swalCalls.push({ opts, cb }); }
  swalStub.close = function () {};
  const windowStub = {
    location: { search: '' },
    localStorage: { getItem() { return null; }, setItem() {} },
    swal: swalStub,
    NchanSubscriber: function (url) {
      this.url = url;
      this.running = false;
      this.on = (evt, fn) => { if (evt === 'message' && url === '/sub/plugins') { runHandler = fn; } };
      this.start = function () { this.running = true; };
      this.stop = function () { this.running = false; };
    },
    jQuery
  };

  /* data plane: every request parks until flush() answers it, so the harness
     can inspect the panel while a round trip is in flight */
  let answer = doc;
  const sent = [];
  const pending = [];
  const XHR = function () {};
  XHR.prototype.open = function () {};
  XHR.prototype.setRequestHeader = function () {};
  XHR.prototype.send = function (body) {
    let action = '';
    try { action = JSON.parse(body).action; } catch (e) { /* ignore */ }
    sent.push(JSON.parse(body));
    pending.push({ self: this, action });
  };
  global.XMLHttpRequest = XHR;

  /* the 10 s poll is captured, so a case can fire it by hand */
  const intervals = [];
  global.setInterval = function (fn) { intervals.push(fn); return intervals.length; };
  const api = new Function('window', 'document', src + '\n;return window.ThreeU;')(windowStub, documentStub);

  function flush(next) {
    if (next) { answer = next; }
    const queue = pending.splice(0, pending.length);
    queue.forEach((req) => {
      const xhr = req.self;
      xhr.status = 200;
      if (req.action === 'get-status') {
        xhr.responseText = JSON.stringify({ ok: true, data: answer });
      } else if (req.action === 'get-settings') {
        xhr.responseText = JSON.stringify({ ok: true, data: { settings: {}, defaults: {} } });
      } else {
        xhr.responseText = JSON.stringify({ ok: true, data: {} });
      }
      if (xhr.onload) { xhr.onload(); }
    });
  }
  function emit(line) { if (runHandler) { runHandler(line); } }
  function startPost() { return POSTS[POSTS.length - 1]; }
  return { api, bars, landing, lastcheck, lasterror, chk, sent, pending, flush, emit, startPost, swalCalls,
    documentStub, docHandlers, tick() { intervals.forEach((fn) => fn()); } };
}

// Asserts
let pass = 0;
const failures = [];
function eq(exp, got, msg) {
  if (exp === got) { pass++; return; }
  failures.push(msg + ' — expected ' + JSON.stringify(exp) + ', got ' + JSON.stringify(got));
}
function ok(cond, msg) { eq(true, !!cond, msg); }

/* 3U's log lines arrive in the canonical shape `ts:level:3u: message`
   (threeu_log_line); the harness emits them with one fixed stamp. */
/* a live line, stamped now: a page keeps only lines from its own lifetime */
function log(level, msg) {
  const d = new Date();
  const p2 = (n) => String(n).padStart(2, '0');
  return d.getFullYear() + '-' + p2(d.getMonth() + 1) + '-' + p2(d.getDate()) + ' ' +
    p2(d.getHours()) + ':' + p2(d.getMinutes()) + ':' + p2(d.getSeconds()) + ':' + level + ':3u: ' + msg;
}
function absent(hay, needle, msg) {
  ok(String(hay).indexOf(needle) < 0, msg + ' — unexpected ' + JSON.stringify(needle) + ' in ' + JSON.stringify(hay));
}

const SPIN = '<i class="fa fa-refresh thu-spin"></i> ';

// =====================================================================
// one page, one run: idle -> running -> done, then failed, then the edges
// =====================================================================
const page = boot(statusDoc());
const { bars, lastcheck, chk, sent, flush, emit, swalCalls } = page;
const stamp = bars.plugins.stamp;

flush(); /* settle the init round trip (status + settings) */

// Idle
eq('Last checked: Oct 13, 00:00 (5d ago)', lastcheck.innerHTML,
  'idle: the landing line prints the last check');
eq('Last checked: Oct 13, 00:00 (5d ago)', stamp.textContent,
  'idle: the list tab dates its rows from the same stamp');
eq(null, chk.getAttribute('aria-busy'), 'idle: the check control is not busy');
eq(null, chk.getAttribute('disabled'), 'idle: the check control is pressable');
eq('<i class="fa fa-refresh"></i> Check now', chk.innerHTML, 'idle: the control reads "Check now"');
ok(!!chk.__handlers.click, 'the check control is wired');

// The press itself
sent.length = 0;
chk.__handlers.click.call(chk);
eq('3u check nchan', page.startPost().data.cmd, 'the press starts a check through StartCommand');
eq('true', chk.getAttribute('aria-busy'), 'running: the control is busy from the press onward');
eq('disabled', chk.getAttribute('disabled'), 'running: the control cannot be pressed again');
eq('<i class="fa fa-refresh thu-spin"></i> Checking\u2026', chk.innerHTML,
  'running: the control says what it is doing');
eq(SPIN + 'Checking\u2026 started 09:15:03', lastcheck.innerHTML,
  'running: the landing line reports the run and its start time');
eq('Checking\u2026 started 09:15:03', stamp.textContent,
  'running: the list tab reports the run instead of a stale stamp');
absent(lastcheck.innerHTML, 'Last checked', 'running: the landing line presents no check time at all');
absent(lastcheck.innerHTML, 'Oct 13', 'running: the previous check\'s timestamp is not shown as current');
absent(stamp.textContent, 'Last updated', 'running: the tab stamp is not a timestamp either');

// A second press while the run is in flight
sent.length = 0;
const dialogsBefore = page.swalCalls.length;
chk.__handlers.click.call(chk);
eq(0, sent.length, 'running: a second press sends nothing');
eq(dialogsBefore, page.swalCalls.length, 'running: no second run is started');

// The runner is slow: the state must not decay
advance(90000); /* 09:16:33 */
flush(); /* a 10s poll answering with the PREVIOUS check document */
eq(SPIN + 'Checking\u2026 started 09:15:03', lastcheck.innerHTML,
  'running: a poll with no new stamp leaves the run state alone');
eq('true', chk.getAttribute('aria-busy'), 'running: the control stays busy for the whole run');
absent(lastcheck.innerHTML, 'Oct 13', 'running: the stale stamp never comes back mid-run');

// The runner accepted the process
page.startPost().deferred.resolve('4242');
eq('true', chk.getAttribute('aria-busy'), '...and the control stays busy');
emit(log('info', 'check starting'));
eq(SPIN + 'Checking\u2026 started 09:15:03', lastcheck.innerHTML,
  'the runner\'s own narration does not disturb the run state');

// DONE: the run is over, the outcome is not known yet
advance(27000); /* 09:17:00 */
sent.length = 0;
emit(log('info', 'DONE check'));
eq(null, chk.getAttribute('aria-busy'), 'done: the control leaves its busy state');
eq(null, chk.getAttribute('disabled'), 'done: the control is pressable again');
eq('<i class="fa fa-refresh"></i> Check now', chk.innerHTML, 'done: the control reads "Check now" again');
eq('<i class="fa fa-check thu-ok"></i> Check complete: last checked Oct 18, 09:17', lastcheck.innerHTML,
  'done: the line reports completion and when it happened');
eq(1, sent.filter((b) => b.action === 'get-status').length,
  'done: the run triggers a fresh status read for the counts');

// The post-run read: the server's stamp is the authoritative one
advance(120000); /* 09:19:00 */
flush(statusDoc({ lastCheck: '2026-10-18T09:19:00Z' }));
eq('<i class="fa fa-check thu-ok"></i> Check complete: last checked Oct 18, 09:19', lastcheck.innerHTML,
  'done: a lastCheck from THIS run is what the line prints');
eq('Last checked: Oct 18, 09:19', stamp.textContent,
  'done: the list tab is dated with the new check');

// A run that fails
advance(60000); /* 09:20:00 */
chk.__handlers.click.call(chk);
eq(SPIN + 'Checking\u2026 started 09:20:00', lastcheck.innerHTML,
  'a new run restarts the state with its own start time');
absent(lastcheck.innerHTML, 'Oct 18, 09:19', 'the finished state is not carried into the new run');
advance(60000); /* 09:21:00 */
sent.length = 0;
emit(log('info', 'DONE check'));
advance(5000); /* 09:21:05 */
flush(statusDoc({ lastCheck: '2026-10-18T09:21:02Z', lastError: 'partial' }));
eq('<i class="fa fa-exclamation-triangle thu-warn"></i> Check failed: last checked Oct 18, 09:21', lastcheck.innerHTML,
  'failed: the run\'s lastError in state.json turns the state to failed');
eq('Last checked: Oct 18, 09:21', stamp.textContent,
  'failed: the tab keeps the run\'s stamp');

// A press StartCommand refuses
advance(55000); /* 09:22:00 */
chk.__handlers.click.call(chk);
eq('true', chk.getAttribute('aria-busy'), 'the refused run first shows as running');
page.startPost().deferred.resolve('0');
eq(null, chk.getAttribute('aria-busy'), 'a refused start (pid 0) leaves no run behind');
eq(null, chk.getAttribute('disabled'), '...and the control is pressable again');
eq('Last checked: Oct 18, 09:21', lastcheck.innerHTML,
  'a refused start falls back to the last real check, not a fake completion');
eq('Already running', (page.swalCalls[page.swalCalls.length - 1] || {}).opts.title,
  'a refused start still explains itself with the busy dialog');

// A run whose DONE line never arrives
advance(60000); /* 09:23:00 */
chk.__handlers.click.call(chk);
eq(SPIN + 'Checking\u2026 started 09:23:00', lastcheck.innerHTML, 'the missed-DONE run starts normally');
advance(95000); /* 09:24:35 */
page.api.refresh(); /* the 10s poll, triggered by hand */
flush(statusDoc({ lastCheck: '2026-10-18T09:24:30Z' }));
eq('<i class="fa fa-check thu-ok"></i> Check complete: last checked Oct 18, 09:24', lastcheck.innerHTML,
  'a poll reporting no check in flight and a new lastCheck ends the run');

// The runner refuses the lock mid-start
advance(25000); /* 09:25:00 */
chk.__handlers.click.call(chk);
emit(log('info', 'busy'));
eq(null, chk.getAttribute('aria-busy'), 'the runner\'s busy refusal does not leave the control spinning');
eq('Last checked: Oct 18, 09:24', lastcheck.innerHTML,
  'the busy refusal returns the panel to the last real check');
eq('Already running', (page.swalCalls[page.swalCalls.length - 1] || {}).opts.title,
  'the busy refusal explains itself with the busy dialog');

// An update run must not end a check run
advance(30000); /* 09:25:30 */
chk.__handlers.click.call(chk);
emit(log('info', 'DONE update'));
eq('true', chk.getAttribute('aria-busy'),
  'another mode\'s DONE line does not finish the check run');
flush();
absent(lastcheck.innerHTML, 'Check complete', 'and it does not claim the check completed');

// =====================================================================
// a page that loads in the middle of a run (reload / another tab)
// =====================================================================
setClock('2026-10-18T09:30:00Z');
const mid = boot(statusDoc({ checking: true, checkingPid: 4242, lastCheck: '2026-10-18T09:00:00Z' }));
mid.flush();
eq(SPIN + 'Checking\u2026 in progress', mid.lastcheck.innerHTML,
  'a page loaded mid-run says a check is in progress');
absent(mid.lastcheck.innerHTML, 'Last checked', 'a page loaded mid-run shows no stale stamp');
absent(mid.lastcheck.innerHTML, '09:00', '...and not the previous check\'s time either');
eq('Checking\u2026 in progress', mid.bars.plugins.stamp.textContent,
  'the list tabs make the same statement');
eq('true', mid.chk.getAttribute('aria-busy'), 'the control is busy for a run this page did not start');
eq('disabled', mid.chk.getAttribute('disabled'), 'and it cannot start a second one');

// a page that loads in the middle of an UPDATE run (reload / another tab): the
// backend marks the run, so the landing line, the list stamp and the controls
// all report it even though this tab never pressed a button
const midUpd = boot(statusDoc({ checking: false, running: true, runningMode: 'update', lastCheck: '2026-10-18T09:00:00Z' }));
midUpd.flush();
eq(SPIN + 'Updating\u2026 in progress', midUpd.lastcheck.innerHTML,
  'a page loaded mid-update says an update is in progress');
absent(midUpd.lastcheck.innerHTML, 'Last checked', 'and shows no stale stamp');
eq('Updating\u2026 in progress', midUpd.bars.plugins.stamp.textContent,
  'the list tabs say the same for an update run');
eq('Updating\u2026 in progress', midUpd.bars.containers.stamp.textContent,
  'on every tab, not only the one that started it');
eq('true', midUpd.chk.getAttribute('aria-busy'), 'the check control is busy during another tab\'s update');
eq('disabled', midUpd.chk.getAttribute('disabled'), 'and cannot start a run on top of it');
eq('true', midUpd.bars.plugins.rfr.attributes['aria-busy'],
  'the list Refresh control is busy too, like a run started here');
eq('disabled', midUpd.bars.plugins.rfr.getAttribute('disabled'),
  'and a click on it cannot start a run on top of the update');

// an update-all run names the same state; once the backend clears it, idle returns
const midAll = boot(statusDoc({ running: true, runningMode: 'update-all', lastCheck: '2026-10-18T09:00:00Z' }));
midAll.flush();
eq('Updating\u2026 in progress', midAll.bars.plugins.stamp.textContent,
  'an update-all run also reads as an update in progress');
midAll.flush(statusDoc({ running: false, runningMode: null, lastCheck: '2026-10-18T09:05:00Z' }));
midAll.tick();
midAll.flush();
eq('Last checked: Oct 18, 09:05 (25m ago)', midAll.lastcheck.innerHTML,
  'once the backend clears the run marker the landing line dates the last check again');
eq(null, midAll.chk.getAttribute('aria-busy'), 'and the control leaves its busy state');
absent(midAll.bars.plugins.stamp.textContent, 'in progress',
  'the list stamp stops saying a run is in progress');

// =====================================================================
// A sub-day age reads in hours, not in a floored "0d"
// =====================================================================
eq('5h', page.api.fmt.age(0, 5), 'a release from today reads in hours, not "0d"');
eq('<1h', page.api.fmt.age(0, 0), 'a release under an hour old reads "<1h", never "0h"');
eq('2d', page.api.fmt.age(2, 50), 'a whole day or more keeps the day count');
eq('1.1y', page.api.fmt.age(400), 'past a year the column still reads in years');
eq('-', page.api.fmt.age(null, null), 'no age is still the one placeholder');

// =====================================================================
// An UPDATE run owns the refresh controls and the
// stamp, and the stamp moves the instant the run has finished
// =====================================================================
setClock('2026-10-18T10:00:00Z');
const up = boot(statusDoc({ lastCheck: '2026-10-18T09:00:00Z' }));
up.flush();

eq('Last checked: Oct 18, 09:00 (1h ago)', up.bars.plugins.stamp.textContent,
  'idle: the tabs date the rows from the last check');
eq(undefined, up.bars.plugins.rfr.attributes['aria-busy'],
  'idle: the Refresh control is not busy');

up.api.run('3u update plugin a.plg', 'Update a');
eq('Updating\u2026 started 10:00:00', up.bars.plugins.stamp.textContent,
  'an update run says so in the stamp while it runs');
eq('Updating\u2026 started 10:00:00', up.bars.containers.stamp.textContent,
  'every tab says so, not only the one the update was started from');
eq('true', up.bars.plugins.rfr.attributes['aria-busy'],
  'the Refresh control is busy for the whole run');
eq('disabled', up.bars.plugins.rfr.attributes.disabled,
  '...and cannot start another read');
eq('true', up.bars.containers.rfr.attributes['aria-busy'],
  'the other tab\'s Refresh is busy too');
eq('true', up.chk.attributes['aria-busy'], 'the landing control wears the run as well');
eq('disabled', up.chk.attributes.disabled, '...and refuses a second operation');
eq('<i class="fa fa-refresh"></i> Check now', up.chk.innerHTML,
  'but it does not claim a CHECK is running — its label speaks about checks only');
eq('Last checked: Oct 18, 09:00 (1h ago)', up.lastcheck.innerHTML,
  'the landing line still reports the last check, which an update does not change');

up.startPost().deferred.resolve('5150');
eq('true', up.bars.plugins.rfr.attributes['aria-busy'],
  'the accepted run keeps the control busy');

advance(180000); /* 10:03:00 */
up.emit(log('info', 'DONE update'));
eq('Last checked: Oct 18, 09:00 (1h ago)', up.bars.plugins.stamp.textContent,
  'an update run does not move the stamp: it still reports the last check');
eq(undefined, up.bars.plugins.rfr.attributes['aria-busy'],
  'and the Refresh design comes back');
eq(undefined, up.bars.plugins.rfr.attributes.disabled, '...pressable again');
eq(undefined, up.chk.attributes['aria-busy'], 'the landing control is restored too');
eq('<i class="fa fa-refresh"></i> Check now', up.chk.innerHTML,
  'and reads "Check now" again');

/* the post-run read still carries the OLD lastCheck: it must not roll the
   stamp back to a time the update run has already moved past */
up.flush(statusDoc({ lastCheck: '2026-10-18T09:00:00Z' }));
eq('Last checked: Oct 18, 09:00 (1h ago)', up.bars.plugins.stamp.textContent,
  'and a status read that carries the old lastCheck leaves it alone');

/* A dropped DONE line: state.json's own record ends the run */
setClock('2026-10-18T11:00:00Z');
const rec = boot(statusDoc({ lastCheck: '2026-10-18T09:00:00Z' }));
rec.flush();
rec.api.run('3u update-all plugins --only a.plg', 'Update selected plugins');
rec.startPost().deferred.resolve('6161');
advance(60000); /* 11:01:00 */
/* the 10s poll, triggered by hand: no DONE line ever arrived */
rec.api.refresh();
rec.flush(statusDoc({
  lastCheck: '2026-10-18T09:00:00Z',
  lastUpdate: { ts: '2026-10-18T11:01:00Z', mode: 'update-all', attempted: ['a.plg'] }
}));
eq('Last checked: Oct 18, 09:00 (2h ago)', rec.bars.plugins.stamp.textContent,
  'a dropped DONE line still ends the run, and still leaves the stamp on the last check');
eq(undefined, rec.bars.plugins.rfr.attributes['aria-busy'],
  '...and the Refresh control comes back with it');

/* The closing line carries a human summary
   The runner now ends an update run with `DONE <mode> — <counts and next
   action>`. The run must still end on it: the frontend's DONE mode is the
   first token, and the sentence after it must not confuse the match. */
setClock('2026-10-18T12:00:00Z');
const sum = boot(statusDoc({ lastCheck: '2026-10-18T09:00:00Z' }));
sum.flush();
sum.api.run('3u update-all plugins --only a.plg', 'Update selected plugins');
sum.startPost().deferred.resolve('7171');
advance(45000); /* 12:00:45 */
sum.emit(log('info', 'DONE update-all: 1 of 2 updated, 1 failed. See the failure reason above, then retry that item.'));
eq('Last checked: Oct 18, 09:00 (3h ago)', sum.bars.plugins.stamp.textContent,
  'a DONE line with the human summary still ends the run it belongs to, stamp unchanged');
eq(undefined, sum.bars.plugins.rfr.attributes['aria-busy'],
  '...and hands the Refresh control back');

/* A hidden tab does not poll; showing it catches the page up */
{
  const vis = boot(statusDoc({ lastCheck: '2026-10-18T09:00:00Z' }));
  vis.flush();
  const statusReads = () => vis.sent.filter((b) => b.action === 'get-status').length;
  const before = statusReads();
  vis.tick();
  eq(before + 1, statusReads(), 'a visible tab polls get-status on the interval');
  vis.flush();
  vis.documentStub.hidden = true;
  vis.tick();
  eq(before + 1, statusReads(), 'a hidden tab skips the poll');
  vis.documentStub.hidden = false;
  ok(typeof vis.docHandlers.visibilitychange === 'function', 'the page listens for visibilitychange');
  vis.docHandlers.visibilitychange();
  eq(before + 2, statusReads(), 'showing the tab again reads the status at once');
}

if (failures.length) {
  failures.forEach((f) => console.error('  FAIL: ' + f));
  console.log(pass + ' passed, ' + failures.length + ' failed');
  process.exit(1);
}
console.log(pass + ' passed, 0 failed');
process.exit(0);
