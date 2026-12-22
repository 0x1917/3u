/*
 * Console pane + run dialog harness for threeu.js (
 * extended by the high-level console work): loads the real module against a
 * stub runtime and asserts —
 *   - the console PANE carries 3U's own narration (`ts:level:3u: …`) and nothing else:
 *     the container manager's install log and a foreign plugin operation's
 *     output never reach it,
 *   - the run DIALOG keeps the full log of its own operation, install steps
 *     included — it reads the docker channel's HTML payload as text instead of
 *     printing the markup,
 *   - the dialog narrates only its own run while the pane keeps the session
 *     history,
 *   - the pane's history survives a buffer trim and an explicit Clear, and the
 *     run log admits its own cut.
 * Run by tests/ConsoleLogTest.php under node; exits non-zero on failure.
 */
'use strict';
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');
const SRC = process.argv[2] || path.join(ROOT, 'source', 'javascript', 'threeu.js');
const src = require('./threeu-source').source();

/* the console pane the jQuery stub answers for (set by boot()) */
let paneRef = null;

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
  /* The console pane is a selector lookup in the module, so
     the stub answers it with the one pane this harness owns */
  if (arg === 'pre.threeu-console-body' && paneRef) {
    /* jQuery calls the callback with `this` bound to the element */
    return { each(fn) { fn.call(paneRef, 0, paneRef); return this; }, off() { return this; }, on() { return this; } };
  }
  const api = {
    off() { return api; },
    on() { return api; },
    attr() { return undefined; },
    find() { return api; },
    each() { return api; },
    slideToggle() { return api; },
    toggleClass() { return api; }
  };
  /* $(fn) is the ready hook: the page-load path this harness reproduces */
  if (typeof arg === 'function') { arg(); }
  return api;
}
jQuery.Deferred = Deferred;
jQuery.isArray = Array.isArray;
jQuery.extend = function (a, b) { return Object.assign({}, a, b); };
jQuery.each = function (obj, fn) {
  if (Array.isArray(obj)) { obj.forEach((v, i) => fn(i, v)); } else { Object.keys(obj).forEach((k) => fn(k, obj[k])); }
  return obj;
};

function boot() {
  const posts = [];
  jQuery.post = function (url, body) {
    const d = Deferred();
    posts.push({ url, body, d });
    return d;
  };

  const modal = { innerHTML: '', scrollTop: 0, scrollHeight: 0 };
  let modalOpen = false;
  /* the console pane every tab page ships */
  const pane = { innerHTML: '', scrollTop: 0, scrollHeight: 0 };
  paneRef = pane;

  const documentStub = {
    readyState: 'complete',
    body: { appendChild() {}, removeChild() {} },
    addEventListener() {},
    createElement() {
      return {
        style: {}, className: '', id: '', innerHTML: '', childNodes: [],
        setAttribute() {}, getElementsByTagName() { return []; }, getElementsByClassName() { return []; }
      };
    },
    getElementById(id) {
      if (id === 'threeuModalConsole' && modalOpen) { return modal; }
      return null;
    }
  };

  /* the nchan streams: emit() pushes a payload through the handler the module
     registered for that channel, exactly as the channel delivers it */
  const subs = [];
  const swalCalls = [];
  function swalStub(opts, cb) {
    swalCalls.push({ opts, cb });
    /* the dialog's body exists from the moment the alert opens */
    if (String(opts && opts.text || '').indexOf('threeuModalConsole') >= 0) { modalOpen = true; }
  }
  swalStub.close = function () {};

  const windowStub = {
    location: { search: '' },
    localStorage: { getItem() { return null; }, setItem() {} },
    swal: swalStub,
    NchanSubscriber: function (url) {
      this.running = false;
      this.on = function (evt, fn) { if (evt === 'message') { subs.push({ url, fn }); } };
      this.start = function () { this.running = true; };
      this.stop = function () { this.running = false; };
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
    this.responseText = JSON.stringify({ ok: true, data: action === 'get-status'
      ? { lastCheck: null, checking: false, plugins: [], containers: [] }
      : { settings: {}, defaults: {} } });
    if (this.onload) { this.onload(); }
  };
  global.XMLHttpRequest = XHR;

  const api = new Function('window', 'document', src + '\n;return window.ThreeU;')(windowStub, documentStub);

  function emit(channel, payload) {
    subs.filter((s) => s.url === '/sub/' + channel).forEach((s) => s.fn(payload));
  }

  /* start a run and answer the StartCommand POST with a pid, the way the
     backend does; the dialog is open afterwards */
  function startRun(cmd, label) {
    const before = posts.length;
    api.run(cmd, label);
    const post = posts[before];
    post.d.resolve('4242');
    return post;
  }

  function closeModal() { modalOpen = false; }

  return { api, posts, modal, pane, emit, startRun, closeModal, swalCalls, subs };
}

// Asserts
let pass = 0;
const failures = [];
function eq(exp, got, msg) {
  if (exp === got) { pass++; return; }
  failures.push(msg + ' — expected ' + JSON.stringify(exp) + ', got ' + JSON.stringify(got));
}
function ok(cond, msg) { eq(true, !!cond, msg); }

const { api, emit, modal, pane, startRun, closeModal, subs } = boot();

/* the dialog is written through esc(), so its text is read back the way a
   reader sees it — the raw innerHTML is what the markup checks below inspect */
function dialogText() {
  return modal.innerHTML.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
}

/* 3U's log lines arrive in the canonical shape `ts:level:3u: message`
   (threeu_log_line). The harness emits them with one fixed stamp so pane
   lines compare exactly, and strips the block when only the message matters. */
const META_LINE = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}:(info|warn|error):3u: /;
/* a live line, stamped now: a page keeps only lines from its own lifetime */
function log(level, msg) {
  const d = new Date();
  const p2 = (n) => String(n).padStart(2, '0');
  return d.getFullYear() + '-' + p2(d.getMonth() + 1) + '-' + p2(d.getDate()) + ' ' +
    p2(d.getHours()) + ':' + p2(d.getMinutes()) + ':' + p2(d.getSeconds()) + ':' + level + ':3u: ' + msg;
}
function texts() { return api.console.lines().map((l) => String(l).replace(META_LINE, '')); }

// The two channels are subscribed
ok(subs.some((s) => s.url === '/sub/plugins'), 'the plugins channel is subscribed');
ok(subs.some((s) => s.url === '/sub/docker'), 'the docker channel is subscribed');

/* The payload update_container publishes, verbatim. It is HTML for
   the docker manager's dialog; the run dialog must show the text, not the
   markup — and none of it belongs in the console pane. */
const DOCKER_HTML = "<style>.logLine{font-family:bitstream!important;font-size:1.2rem!important;margin:0;padding:0}" +
  "fieldset.docker{border:solid thin;margin-top:8px}legend{font-size:1.1rem!important;font-weight:bold}</style>" +
  "<p class='logLine'></p>\n<p class='logLine'></p>\n" +
  "<fieldset class='docker'><legend>Pulling image: adminer:latest</legend><p class='logLine'></p>" +
  "<span id='wait-652424834'>Please wait </span></fieldset>";

startRun('3u update container adminer', 'Update adminer');
emit('docker', DOCKER_HTML);
let lines = api.console.lines();
eq(0, lines.length, 'the container install log never enters the console pane');
const dialog = modal.innerHTML;
ok(dialog.indexOf('Pulling image: adminer:latest') >= 0, 'the dialog reads the legend line as text');
ok(dialog.indexOf('Please wait') >= 0, 'the dialog keeps the wait text and drops its wrapper');
ok(dialog.indexOf('<') < 0, 'no markup survives in the dialog');
ok(dialog.indexOf('logLine') < 0, 'no class name survives in the dialog');
ok(dialog.indexOf('font-family') < 0, 'no CSS survives in the dialog');

/* a markup-only payload has no line for anybody */
const dialogLen = modal.innerHTML.length;
emit('docker', "<p class='logLine'></p>");
eq(dialogLen, modal.innerHTML.length, 'an empty log line adds nothing to the dialog');
eq(0, api.console.lines().length, '...and nothing to the pane either');

/* The channel's control traffic is
   not a line for the reader. addToID writes a status into a named span,
   progress is a per-layer counter, and show_Wait/stop_Wait open and close one;
   read as lines they formed a second, mostly numeric stream beside 3U's
   narration. Only addLog is text. The pull's state is painted as a live BLOCK
   instead: a header for the pull and one row per layer still in flight. The old
   single line held whichever layer reported last, so a pull with two layers in
   flight flipped the visible number between their totals (720 MB, then 1 GB,
   then 720 MB) — the flicker this block removes. */
emit('docker', 'addToID\0abc123\0Downloading');
eq(true, dialogText().indexOf('Downloading') >= 0,
  'a pull that reports no log line still shows live activity');
emit('docker', 'progress\0abc123\0 45% of 12.3 GB');
ok(api.console.live().indexOf('abc123  Downloading  45% of 12.3 GB') >= 0,
  'a layer counter is shown on that layer\'s own row');
emit('docker', 'addToID\0def456\0Downloading');
emit('docker', 'progress\0def456\0 10% of 1 GB');
const live = api.console.live();
ok(live.indexOf('45% of 12.3 GB') >= 0 && live.indexOf('10% of 1 GB') >= 0,
  'two layers in flight keep two rows: the line never flips between their totals');
ok(live.indexOf('of 13.3 GB') >= 0, 'the header sums the known layer totals');
ok(/^\s*\u2026 \d+% \u00b7 /m.test(live), 'and leads with the pull-wide percent');
eq(3, live.split('\n').length, 'the block is one header line plus one row per layer');
/* a counter never moves backwards: an out-of-order event is dropped */
emit('docker', 'progress\0def456\0 5% of 1 GB');
ok(api.console.live().indexOf('10% of 1 GB') >= 0, 'an out-of-order counter is dropped');
/* a finished layer leaves the rows and is counted in the header */
emit('docker', 'addToID\0abc123\0Pull complete');
const afterLive = api.console.live();
ok(afterLive.indexOf('abc123') < 0 && afterLive.indexOf('1 layer complete') >= 0,
  'a finished layer leaves the rows and joins the header count');
/* the block is not the log: the wait-span commands change neither */
const liveBefore = api.console.live();
emit('docker', 'show_Wait\0wait-99');
emit('docker', 'stop_Wait\0wait-99');
eq(liveBefore, api.console.live(), 'the wait-span commands add no line and no row');
emit('docker', 'addLog\0<b>Error:</b> manifest unknown &amp; no retry');
ok(dialogText().indexOf('Error: manifest unknown & no retry') >= 0,
  'an addLog line is read as text with its entities decoded');
ok(api.console.lines().length === 0, 'the pane still carries none of the install log');

/* One stream: the install detail sits indented under the item heading that
   opens it, and a new item is set off by a blank line. */
ok(dialogText().split('\n').indexOf('  Pulling image: adminer:latest') >= 0,
  'docker detail is indented under the narration');
emit('docker', "addLog\0<fieldset class='docker'><legend>Stopping container: adminer</legend></fieldset>");
emit('plugins', log('info', 'updating container adminer \u2026'));
const streamed = dialogText();
ok(streamed.indexOf('\n\n' + log('info', 'updating container adminer \u2026')) >= 0,
  'a container heading starts a new block, set off by a blank line');
ok(streamed.indexOf('\n  Stopping container: adminer') >= 0,
  'and its install steps follow it, indented');

/* the plugins channel is narration, never HTML: a literal < stays */
emit('plugins', log('info', 'update start <a>'));
lines = api.console.lines();
ok(lines.indexOf(log('info', 'update start <a>')) >= 0,
  'narration on the plugins channel is left as it was written, metadata included');
ok(dialogText().indexOf('update start <a>') >= 0,
  'and it reaches the run log too');

/* a FOREIGN operation on the shared channel is not 3U's log: the OS plugin
   manager narrates there whenever the server updates a plugin by any other means */
emit('plugins', 'Downloading plugin file appdata.backup.plg');
emit('plugins', 'Installing plugin: appdata.backup');
lines = api.console.lines();
ok(lines.every((l) => META_LINE.test(l)),
  'the pane keeps 3U narration only — a foreign install log is left out');
ok(modal.innerHTML.indexOf('Installing plugin: appdata.backup') >= 0,
  'the run log still carries every line of the operation');

/* The pane follows the newest line only while the reader is at the bottom */
/* scrolled up: a new line keeps the reader's place; at the bottom: it follows. */
pane.scrollHeight = 640;
pane.scrollTop = 0;
emit('plugins', log('info', 'line one'));
eq(0, pane.scrollTop, 'a pane scrolled up keeps its place when a line is appended');
pane.scrollHeight = 905;
pane.scrollTop = 905;
emit('plugins', log('info', 'line two'));
eq(905, pane.scrollTop, 'a pane at the bottom follows the newest line');
pane.scrollHeight = 950;
pane.scrollTop = 120;
emit('plugins', log('info', 'line three'));
eq(120, pane.scrollTop, 'and scrolling up again holds the view when more lines arrive');

/* warn and error lines carry their level class for colour; info lines do not,
   and every line stays escaped text */
emit('plugins', log('warn', 'rate limited <b>x</b>'));
ok(pane.innerHTML.indexOf('class="thu-console-warn"') >= 0
  && pane.innerHTML.indexOf('rate limited &lt;b&gt;x&lt;/b&gt;') >= 0,
  'a warn line is wrapped for the amber colour and stays escaped');
emit('plugins', log('error', 'network down'));
ok(pane.innerHTML.indexOf('class="thu-console-error"') >= 0
  && pane.innerHTML.indexOf('network down') >= 0, 'an error line is wrapped for the red colour');
ok(pane.innerHTML.indexOf('thu-console-info') < 0, 'info lines stay plain');

/* The dialog narrates its own run only */
/* the previous update's log is already in the pane */
const PREVIOUS_RUN_LINE = log('info', 'previous run: updating old.plg');
emit('plugins', PREVIOUS_RUN_LINE);
emit('plugins', log('info', 'DONE update'));
const history = api.console.lines().slice(0);

closeModal();
startRun('3u update plugin new.plg', 'Update new.plg');
emit('plugins', log('info', 'updating new.plg'));
emit('docker', "addLog\0<fieldset class='docker'><legend>Stopping container: adminer</legend></fieldset>");

eq(true, modal.innerHTML.indexOf('updating new.plg') >= 0, 'the dialog shows the current run');
eq(true, modal.innerHTML.indexOf('Stopping container: adminer') >= 0,
  'the dialog shows the docker step of the current run');
eq(false, modal.innerHTML.indexOf('old.plg') >= 0,
  'the dialog does NOT replay the previous update');
eq(false, modal.innerHTML.indexOf('previous run') >= 0,
  'no previous-run banner reaches the dialog');
ok(api.console.lines().length > history.length, 'the console pane keeps the session history');
/* compare against the line that was EMITTED: log() stamps the wall clock, so
   a second call can land in the next second and never match */
ok(api.console.lines().indexOf(PREVIOUS_RUN_LINE) >= 0,
  'the previous run stays in the pane');

/* a check press narrates itself before the runner is even up */
closeModal();
startRun('3u check', 'Check for updates');
ok(texts().indexOf('refresh triggered: checking for updates') >= 0,
  'a refresh press is logged as triggered, at once, with the log metadata');
eq(true, modal.innerHTML.indexOf('refresh triggered') >= 0,
  '...and the run dialog opens with that line already in it');

/* a second run opens a dialog that starts empty, not with run one's log */
closeModal();
startRun('3u update-all plugins --only b.plg', 'Update selected plugins');
eq('\n', modal.innerHTML, 'a new run opens with an empty dialog');
emit('plugins', log('info', 'updating second.plg'));
eq(true, modal.innerHTML.indexOf('second.plg') >= 0, 'and fills with its own lines');
eq(false, modal.innerHTML.indexOf('updating new.plg') >= 0,
  'the first run does not leak into the second dialog');

/* The pane's own history rules */
/* an explicit Clear drops the pane's history; the open dialog starts from the
   new buffer, so nothing of the cleared log is resurrected */
api.console.clear();
eq(0, api.console.lines().length, 'Clear empties the pane');
eq(true, modal.innerHTML.indexOf('second.plg') < 0, 'the cleared log is gone from the dialog too');
emit('plugins', log('info', 'after clear'));
eq(log('info', 'after clear'), api.console.lines()[0], 'the pane keeps streaming after a Clear');
eq(true, modal.innerHTML.indexOf('after clear') >= 0, 'the dialog picks the new line up');

/* the pane's tail trim must not move the dialog's window: the run's start is
   its own index in the run log, so a long run still shows its own first line */
closeModal();
startRun('3u update-all containers --force', 'Update everything');
for (let i = 0; i < 600; i++) { emit('plugins', log('info', 'line ' + i)); }
eq(true, modal.innerHTML.indexOf('line 599') >= 0,
  'the dialog follows a long run past the pane trim');
ok(api.console.lines().length <= 500, 'the pane keeps only the tail');

/* the run log is a window too, and it says so: a container pull publishes
   hundreds of lines a minute, so the dialog drops the front of a very long run
   and states the cut instead of hiding it */
closeModal();
api.console.clear();
startRun('3u update container big', 'Update big');
for (let i = 0; i < 2100; i++) { emit('docker', 'addLog\0step ' + i); }
ok(modal.innerHTML.indexOf('step 2099') >= 0, 'the dialog still ends on the newest line');
ok(/\[\d+ earlier lines of this run not shown\]/.test(modal.innerHTML),
  'the dialog admits the cut of its own log');
ok(api.console.lines().every((l) => META_LINE.test(l)),
  'even a flood of install log leaves the pane on 3U narration');

/* The live block's shape */
/* A pull with more layers than the block shows keeps LIVE_ROWS rows and counts
   the rest in one line, so the block cannot grow into the log. */
api.console.clear();
startRun('3u update container multi', 'Update multi');
for (let i = 0; i < 8; i++) {
  emit('docker', 'addToID\0layer' + i + '\0Downloading');
  emit('docker', 'progress\0layer' + i + '\0 ' + (10 + i) + '% of 2 GB');
}
const block = api.console.live();
eq(7, block.split('\n').length, 'eight layers paint a header, five rows and one summary line');
ok(block.indexOf('layer0  Downloading  10% of 2 GB') >= 0,
  'the first layer keeps the first row, whatever the others report');
ok(block.indexOf('layer4') >= 0 && block.indexOf('layer5') < 0,
  'the sixth layer is beyond the row cap');
ok(block.indexOf('\u2026 and 3 more layers') >= 0, 'and the summary line counts the hidden rows');
ok(/^\s*\u2026 \d+% \u00b7 /m.test(block), 'the header still carries the pull-wide percent');

/* A layer whose total docker does not know still gets its own row; the header
   then claims no percent, because there is nothing to divide by. */
api.console.clear();
emit('docker', 'addToID\0solo\0Downloading');
emit('docker', 'progress\0solo\0 700 MB');
const solo = api.console.live();
ok(solo.indexOf('solo  Downloading  700 MB') >= 0,
  'a layer with no known total still shows its own row');
eq(-1, solo.indexOf('%'), 'and the header claims no percent it cannot compute');

// Report
if (failures.length) {
  failures.forEach((f) => console.error('FAIL: ' + f));
  console.log(pass + ' passed, ' + failures.length + ' failed');
  process.exit(1);
}
console.log(pass + ' passed, 0 failed');
process.exit(0);
