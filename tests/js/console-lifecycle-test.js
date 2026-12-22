/*
 * Console lifecycle harness for threeu.js:
 *
 *   - the tail trim is LOUD: when the 500-line limit drops older lines the
 *     pane says how many it no longer shows, and the note itself is never
 *     trimmed (the log used to lose its front with no trace),
 *   - the console survives a new tab: it opens on the server's stored history
 *     (scheduled checks included) and a live nchan echo is not doubled,
 *   - an explicit Clear is a clean slate and clears the stored history too,
 *   - only 3U's own `DONE` log line ends a 3U run — a bare `_DONE_` from the OS
 *     plugin manager on the shared 'plugins' channel is ignored,
 *   - the dialog's title answers the runner's RESULT line: a run that ended
 *     with failures is not painted green,
 *   - the run dialog's one button reads Minimize in flight (the press hands
 *     the run to the background banner) and Close once the run is over, and
 *     its note under the console reports the outcome (an update run in the
 *     product's own two sentences, a check run in the generic one),
 *   - the background banner the Minimize press leaves behind carries NO
 *     process id (it is the abort handle, not user information) and can
 *     re-open the very dialog it replaced; a finished banner reports the
 *     outcome first and only then dismisses itself (never vanishing the
 *     instant the run ends).
 *
 * Run by tests/ConsoleLifecycleTest.php under node; exits non-zero on failure.
 */
'use strict';
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');
const SRC = process.argv[2] || path.join(ROOT, 'source', 'javascript', 'threeu.js');
const src = require('./threeu-source').source();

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

function Element(tag) {
  return {
    tagName: tag, innerHTML: '', className: '', id: '', style: {}, type: '', title: '',
    scrollTop: 0, scrollHeight: 0, childNodes: [], parentNode: null, onclick: null,
    setAttribute() {},
    appendChild(child) { child.parentNode = this; this.childNodes.push(child); return child; },
    removeChild(child) {
      this.childNodes = this.childNodes.filter((c) => c !== child);
      child.parentNode = null;
      return child;
    },
    getElementsByTagName(t) { return this.childNodes.filter((c) => c.tagName === t); },
    /* DOM semantics: a multi-class query matches when the element carries
       every queried token (the banner's outcome icon keeps its marker class
       alongside the state classes) */
    getElementsByClassName(cn) {
      const want = String(cn).split(/\s+/).filter(Boolean);
      return this.childNodes.filter((c) => {
        const has = String(c.className || '').split(/\s+/);
        return want.every((w) => has.indexOf(w) >= 0);
      });
    }
  };
}

function jQuery(arg) {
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

/* A sessionStorage stand-in: the same object can be handed to a second module
   instance, which is exactly what a page reload is. */
function Storage(seed) {
  const data = Object.assign({}, seed || {});
  return {
    getItem(k) { return Object.prototype.hasOwnProperty.call(data, k) ? data[k] : null; },
    setItem(k, v) { data[k] = String(v); },
    removeItem(k) { delete data[k]; },
    _data: data
  };
}

/* Stub runtime: one page, one console pane, one run dialog. $console is the
   server's stored console answer for get-console: {lines:[], total:N}. */
function boot(storage, consoleHistory) {
  const posts = [];
  jQuery.post = function (url, body) {
    const d = Deferred();
    posts.push({ url, body, d });
    return d;
  };

  const pane = Element('pre');
  const title = Element('span');
  const modal = Element('pre');
  const note = Element('p');
  const body = Element('body');
  /* the dialog's one button: the module renames it Minimize -> Close */
  const confirmBtn = Element('button');
  confirmBtn.textContent = '';
  let modalOpen = false;

  const documentStub = {
    readyState: 'complete',
    body,
    addEventListener() {},
    createElement(tag) { return Element(tag); },
    querySelector(sel) { return sel === '.sweet-alert button.confirm' ? confirmBtn : null; },
    getElementById(id) {
      if (id === 'threeuModalTitle') { return title; }
      if (id === 'threeuModalNote' && modalOpen) { return note; }
      if (id === 'threeuModalConsole' && modalOpen) { return modal; }
      if (id === 'threeuRunBanner') {
        return body.getElementsByTagName('div').filter((el) => el.id === 'threeuRunBanner')[0] || null;
      }
      return null;
    }
  };

  /* the panes: $( 'pre.threeu-console-body' ) resolves to this one element */
  const paneQuery = {
    each(fn) { fn.call(pane); return paneQuery; },
    off() { return paneQuery; }, on() { return paneQuery; },
    find() { return paneQuery; }, attr() { return undefined; },
    slideToggle() { return paneQuery; }, toggleClass() { return paneQuery; }
  };
  const $ = function (arg) {
    if (typeof arg === 'function') { arg(); return paneQuery; }
    if (arg === 'pre.threeu-console-body') { return paneQuery; }
    return jQuery(arg);
  };
  $.Deferred = Deferred;
  $.isArray = Array.isArray;
  $.extend = jQuery.extend;
  $.each = jQuery.each;
  $.post = jQuery.post;

  const subs = [];
  const actions = [];
  const swalCalls = [];
  function swalStub(opts, cb) {
    swalCalls.push({ opts, cb });
    if (String(opts && opts.text || '').indexOf('threeuModalConsole') >= 0) { modalOpen = true; }
  }
  swalStub.close = function () {};

  const windowStub = {
    location: { search: '' },
    localStorage: Storage(),
    sessionStorage: storage,
    swal: swalStub,
    NchanSubscriber: function (url) {
      this.running = false;
      this.on = function (evt, fn) { if (evt === 'message') { subs.push({ url, fn }); } };
      this.start = function () { this.running = true; };
      this.stop = function () { this.running = false; };
    },
    jQuery: $
  };

  const XHR = function () {};
  XHR.prototype.open = function () {};
  XHR.prototype.setRequestHeader = function () {};
  XHR.prototype.send = function (body) {
    let action = '';
    try { action = JSON.parse(body).action; } catch (e) { /* ignore */ }
    actions.push(action);
    this.status = 200;
    let data = { settings: {}, defaults: {} };
    if (action === 'get-status') {
      data = { lastCheck: null, checking: false, plugins: [], containers: [] };
    } else if (action === 'get-console') {
      data = consoleHistory || { lines: [], total: 0 };
    } else if (action === 'clear-console') {
      data = { cleared: true };
    }
    this.responseText = JSON.stringify({ ok: true, data });
    if (this.onload) { this.onload(); }
  };
  global.XMLHttpRequest = XHR;

  const api = new Function('window', 'document', src + '\n;return window.ThreeU;')(windowStub, documentStub);

  function emit(channel, payload) {
    subs.filter((s) => s.url === '/sub/' + channel).forEach((s) => s.fn(payload));
  }

  function startRun(cmd, label) {
    const before = posts.length;
    api.run(cmd, label);
    posts[before].d.resolve('4242');
  }

  function closeModal() { modalOpen = false; }

  return { api, emit, pane, title, modal, note, confirmBtn, startRun, closeModal, subs, storage, swalCalls, body, posts, actions };
}

/* The finished banner dismisses itself after a 10s product timer; the
   harness runs that timer at test speed. Any timer the module arms past 5s
   is clamped to 30ms. The harness's own wait() uses short timers and is
   unaffected. */
const realSetTimeout = global.setTimeout;
global.setTimeout = function (fn, ms) {
  return realSetTimeout(fn, (ms && ms > 5000) ? 30 : ms);
};

function wait(ms) { return new Promise((resolve) => setTimeout(resolve, ms)); }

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
/* a live line: 3U stamps its narration with the time it happened, and a page
   only keeps lines from its own lifetime */
function log(level, msg) {
  const d = new Date();
  const p2 = (n) => String(n).padStart(2, '0');
  return d.getFullYear() + '-' + p2(d.getMonth() + 1) + '-' + p2(d.getDate()) + ' ' +
    p2(d.getHours()) + ':' + p2(d.getMinutes()) + ':' + p2(d.getSeconds()) + ':' + level + ':3u: ' + msg;
}

async function main() {
  // Loud trim
  {
    const page = boot(Storage());
    /* the pane keeps 3U's own narration, so the lines that fill it here are
       narration lines — the trim contract is about the pane, whatever fills it */
    for (let i = 0; i < 520; i++) { page.emit('plugins', log('info', 'line ' + i)); }

    eq(500, page.api.console.lines().length, 'the pane keeps its 500-line tail');
    /* compare the MESSAGE half: the stamp is taken per line, so comparing a
       freshly built expectation to a line emitted a moment earlier can differ
       by a second and read as a trim bug */
    eq('info:3u: line 20', page.api.console.lines()[0].replace(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}:/, ''),
      'the oldest kept line is the 21st');
    ok(page.pane.innerHTML.indexOf('[20 earlier lines not shown; console keeps the last 500]') >= 0,
      'the pane says 20 earlier lines are not shown instead of dropping them silently');
    ok(page.pane.innerHTML.indexOf('line 0\n') < 0 && page.pane.innerHTML.indexOf('\nline 19\n') < 0,
      'the dropped lines are really gone from the pane');
    ok(page.pane.innerHTML.split('\n')[0].indexOf('[20 earlier lines not shown') === 0,
      'the note sits at the front, where the missing history would be');

    /* one more line moves the count and the note is still there — it is not
       itself part of the trimmed buffer */
    page.emit('plugins', log('info', 'line 520'));
    ok(page.pane.innerHTML.indexOf('[21 earlier lines not shown') >= 0,
      'the note follows the count as more lines leave');
    eq(500, page.api.console.lines().length, 'the buffer itself never grows past the limit');
  }

  // A new tab opens on the server's stored console
  {
    const storage = Storage();
    const first = boot(storage);
    first.emit('plugins', log('info', 'updating plugin a.plg …'));
    first.emit('plugins', log('info', 'updated a.plg'));
    first.emit('plugins', log('info', 'DONE update-all'));
    await wait(450);

    ok(!Object.prototype.hasOwnProperty.call(storage._data, 'threeu.console.v1'),
      'the console tail is never mirrored to session storage');

    const stored = first.api.console.lines().slice();
    const second = boot(storage, { lines: stored, total: stored.length });
    eq(3, second.api.console.lines().length, 'a fresh tab opens on the stored console history');
    ok(second.pane.innerHTML.indexOf('updated a.plg') >= 0, 'and paints it');

    /* a retained line replayed by nchan carries its publish time: it is history */
    second.emit('plugins', '2026-10-23 09:15:03:info:3u: DONE update: 1 of 1 updated.');
    eq(3, second.api.console.lines().length, 'a replayed nchan line is not added again');

    second.emit('plugins', log('info', 'check starting'));
    eq(4, second.api.console.lines().length, 'a live line is kept');
  }

  // Trim, history carries and admits the cut
  {
    const storage = Storage();
    const first = boot(storage);
    for (let i = 0; i < 510; i++) { first.emit('plugins', log('info', 'line ' + i)); }
    await wait(450);
    eq(500, first.api.console.lines().length, 'the pane keeps its 500-line tail');
    ok(first.pane.innerHTML.indexOf('[10 earlier lines not shown') >= 0,
      'and admits to the 10 lines the limit dropped');

    const stored = first.api.console.lines().slice();
    const second = boot(storage, { lines: stored, total: 510 });
    eq(500, second.api.console.lines().length, 'a new tab carries the stored tail');
    ok(second.pane.innerHTML.indexOf('[10 earlier lines not shown') >= 0,
      'and the trim note comes back with it');
  }

  // Stored history and a live nchan echo of the same line are never doubled
  {
    const line = log('info', 'scheduled check line');
    const page = boot(Storage(), { lines: [line], total: 1 });
    eq(1, page.api.console.lines().length, 'a stored line is shown on open');
    page.emit('plugins', line);
    eq(1, page.api.console.lines().length, 'its live echo is not shown twice');
  }

  // Clear is clean, and clears the stored history too
  {
    const page = boot(Storage());
    for (let i = 0; i < 505; i++) { page.emit('plugins', log('info', 'line ' + i)); }
    ok(page.pane.innerHTML.indexOf('earlier lines not shown') >= 0, 'the trim note is up before a Clear');
    page.api.console.clear();
    eq(0, page.api.console.lines().length, 'Clear empties the pane');
    ok(page.pane.innerHTML.indexOf('earlier lines not shown') < 0,
      'a deliberate Clear starts a clean slate — the note goes with it');
    ok(page.actions.indexOf('clear-console') >= 0, 'Clear also empties the server-side history');
  }

  // Foreign _DONE_
  {
    const page = boot(Storage());
    page.startRun('3u update-all plugins --only a.plg', 'Update selected plugins');
    page.emit('plugins', log('info', 'updating plugin a.plg'));
    page.emit('plugins', '_DONE_');
    eq(-1, page.title.innerHTML.indexOf('Finished'),
      'a bare _DONE_ from the OS plugin manager does not finish 3U\'s dialog (the title still shows the run in progress)');
    page.emit('plugins', log('info', 'DONE update-all'));
    ok(page.title.innerHTML.indexOf('Finished') >= 0,
      '3U\'s own DONE line does finish it');
  }

  // RESULT status
  {
    const page = boot(Storage());
    page.startRun('3u update-all plugins', 'Update selected plugins');
    page.emit('plugins', log('info', 'updating plugin a.plg …'));
    page.emit('plugins', log('info', 'failed b.plg exit=1: Not reinstalling same version'));
    page.emit('plugins', log('info', 'RESULT partial 1/2 failed=1'));
    page.emit('plugins', log('info', 'DONE update-all'));
    ok(page.title.innerHTML.indexOf('Finished with 1 failed') >= 0,
      'the dialog names the failures instead of painting a green "Finished"');
    eq('thu-warn', page.title.className, 'and its title is the warning colour/token');
    ok(page.title.innerHTML.indexOf('fa-exclamation-triangle') >= 0, 'with a warning icon');
  }

  {
    const page = boot(Storage());
    page.startRun('3u update plugin b.plg', 'Update b.plg');
    page.emit('plugins', log('info', 'failed b.plg exit=1: staged file missing'));
    page.emit('plugins', log('info', 'RESULT failed 0/1 failed=1'));
    page.emit('plugins', log('info', 'DONE update'));
    ok(page.title.innerHTML.indexOf('Finished with 1 failed') >= 0,
      'a run where everything failed says so too');
  }

  {
    const page = boot(Storage());
    page.startRun('3u update-all plugins', 'Update selected plugins');
    page.emit('plugins', log('info', 'updated a.plg, b.plg'));
    page.emit('plugins', log('info', 'RESULT ok 2/2'));
    page.emit('plugins', log('info', 'DONE update-all'));
    eq('Finished <i class="fa fa-check"></i>', page.title.innerHTML,
      'a run that really succeeded keeps the green check');
    eq('thu-ok', page.title.className, 'and the ok token');
  }

  {
    const page = boot(Storage());
    page.startRun('3u check', 'Check for updates');
    page.emit('plugins', log('info', 'DONE check'));
    eq('Finished <i class="fa fa-check"></i>', page.title.innerHTML,
      'a check (no RESULT line) still finishes normally');
  }

  // The dialog copy + button
  {
    const page = boot(Storage());
    page.startRun('3u update-all plugins --only a.plg', 'Update selected plugins');
    const runCall = page.swalCalls[page.swalCalls.length - 1];
    const dialogText = String(runCall.opts.text || '');
    ok(dialogText.indexOf('id="threeuModalNote"') >= 0,
      'the run dialog carries the note element (empty until the run ends)');
    eq('Minimize', runCall.opts.confirmButtonText,
      'in flight the one button reads Minimize: the press hands the run to the banner');
    /* (the LIBRARY paints the button from confirmButtonText in the real
       dialog; the stub only sees the option) */
    eq(-1, dialogText.indexOf('\\u2014'),
      'the dialog text carries no em dash');
    /* still in flight: the note stays empty until the runner's DONE line */
    page.emit('plugins', log('info', 'updating plugin a.plg'));
    eq('', page.note.innerHTML, 'the note stands empty while the run is in flight');
    /* The dialog header carries the run's progress — the
       --only set names the total, the runner's own line advances the count */
    ok(page.title.innerHTML.indexOf('In progress (1/1)') >= 0,
      'the dialog header shows the run progress');
    page.emit('plugins', log('info', 'DONE update-all'));
    eq('The update finished successfully!', page.note.innerHTML,
      'a successful update run reports exactly that under the console');
    eq('Close', page.confirmBtn.textContent,
      'and only once the run is over does the button read Close');
    eq(-1, page.note.innerHTML.indexOf('\\u2014'),
      'the finished sentence carries no em dash either');
  }

  /* a failed update run reports exactly its own sentence */
  {
    const page = boot(Storage());
    page.startRun('3u update plugin b.plg', 'Update b.plg');
    page.emit('plugins', log('info', 'RESULT failed 0/1 failed=1'));
    page.emit('plugins', log('info', 'DONE update'));
    eq('The update was unsuccessful, please review the logs above.', page.note.innerHTML,
      'the failed update run reports exactly that under the console');
  }

  /* a check run has its own outcome: it installs nothing, so "the update"
     would not be the truth; the sentence is italic */
  {
    const page = boot(Storage());
    page.startRun('3u check', 'Check for updates');
    page.emit('plugins', log('info', 'DONE check'));
    eq('<em>The refresh finished successfully!</em>', page.note.innerHTML,
      'the check dialog reports the refresh as successful, in italics');
    eq('Close', page.confirmBtn.textContent,
      'and offers Close once it is over');
  }

  // Banner: no pid + re-openable
  {
    const page = boot(Storage());
    page.startRun('3u update-all plugins --only a.plg', 'Update selected plugins');
    /* minimize: the Close press hands the run to the background banner */
    page.closeModal();
    page.swalCalls[page.swalCalls.length - 1].cb();
    const runs = () => page.body.getElementsByTagName('div').filter((c) => c.id === 'threeuRunBanner');
    const banner = runs()[0];
    ok(banner, 'closing the dialog hands the run to the background banner');
    /* While the run is in flight the banner's lead icon is
       the spinner, not a static glyph */
    const runIcon = banner.getElementsByClassName('thu-run-icon')[0];
    ok(runIcon && runIcon.className.indexOf('fa-refresh') >= 0 && runIcon.className.indexOf('thu-spin') >= 0,
      'a running banner leads with the spinning wheel');
    const span = banner.getElementsByTagName('span')[0];
    ok(span.innerHTML.indexOf('Update running in background') >= 0,
      'the banner states that an update is running in the background');
    ok(span.innerHTML.indexOf('(0/1)') >= 0,
      'and carries the run progress from the start');
    eq(-1, span.innerHTML.indexOf('['),
      'the banner carries no id in brackets');
    eq(-1, span.innerHTML.indexOf('4242'),
      'and never prints the process id');

    /* re-open: the restore control brings the very same dialog back */
    const restore = banner.getElementsByClassName('thu-run-restore')[0];
    ok(restore, 'the banner carries a re-open control');
    restore.onclick();
    const restored = page.swalCalls[page.swalCalls.length - 1];
    ok(String(restored.opts.text).indexOf('threeuModalConsole') >= 0,
      'the re-open control restores the run dialog');
    eq(0, runs().length, 'the banner steps aside while the dialog is back');
    /* the restored dialog streams the same run's log */
    page.emit('plugins', log('info', 'updating plugin a.plg'));
    ok(page.modal.innerHTML.indexOf('updating plugin a.plg') >= 0,
      'the restored dialog keeps streaming the run log');

    /* closing it again re-minimizes to the banner */
    page.closeModal();
    restored.cb();
    ok(runs().length === 1, 'closing the restored dialog returns the run to the banner');

    /* There is no abort control anywhere — a run in flight
       finishes on its own, the banner only dismisses or re-opens */
    eq(0, runs()[0].getElementsByClassName('fa fa-bomb').length,
      'the banner carries no abort control');
    ok(page.posts.every((p) => p.body.kill === undefined),
      'and nothing can post a kill for the run');
  }

  // Banner: outcome, then gone
  {
    const page = boot(Storage());
    page.startRun('3u update-all plugins --only a.plg', 'Update selected plugins');
    page.closeModal();
    page.swalCalls[page.swalCalls.length - 1].cb();
    const runs = () => page.body.getElementsByTagName('div').filter((c) => c.id === 'threeuRunBanner');
    ok(runs().length === 1, 'the minimized run lives in the banner');
    page.emit('plugins', log('info', 'updated a.plg'));
    page.emit('plugins', log('info', 'RESULT ok 1/1'));
    page.emit('plugins', log('info', 'DONE update-all'));
    ok(runs().length === 1,
      'a finished banner does not vanish the instant the run ends');
    const span = runs()[0].getElementsByTagName('span')[0];
    eq('Update finished successfully!', span.innerHTML,
      'it reports the outcome first (with the exclamation point)');
    /* The spinner hands over to the run's verdict icon */
    const doneIcon = runs()[0].getElementsByClassName('thu-run-icon')[0];
    ok(doneIcon && doneIcon.className.indexOf('fa-check') >= 0 && doneIcon.className.indexOf('thu-ok') >= 0,
      'a successful run swaps the spinner for the check');
    ok(doneIcon.className.indexOf('thu-spin') === -1, '...and the rotation stops');
    eq(0, runs()[0].getElementsByClassName('fa fa-bomb').length,
      'and there is no abort control to remove');
    ok(runs()[0].getElementsByClassName('thu-run-restore').length === 1,
      'the Re-open control stays, so the finished dialog and its log remain reachable');
    await wait(120);
    eq(0, runs().length, 'and only then the banner dismisses itself');
  }

  {
    const page = boot(Storage());
    page.startRun('3u update plugin b.plg', 'Update b.plg');
    page.closeModal();
    page.swalCalls[page.swalCalls.length - 1].cb();
    const runs = () => page.body.getElementsByTagName('div').filter((c) => c.id === 'threeuRunBanner');
    page.emit('plugins', log('info', 'RESULT failed 0/1 failed=1'));
    page.emit('plugins', log('info', 'DONE update'));
    const span = runs()[0].getElementsByTagName('span')[0];
    eq('Update finished with 1 failed', span.innerHTML,
      'a finished banner reports the failures too');
    const failIcon = runs()[0].getElementsByClassName('thu-run-icon')[0];
    ok(failIcon && failIcon.className.indexOf('fa-exclamation-triangle') >= 0,
      'a failed run swaps the spinner for the warning icon');
  }

  // Report
  if (failures.length) {
    failures.forEach((f) => console.error('FAIL: ' + f));
    console.log(pass + ' passed, ' + failures.length + ' failed');
    process.exit(1);
  }
  console.log(pass + ' passed, 0 failed');
  process.exit(0);
}

main();
