/*
 * Frontend checks for threeu.js — the view filter (Updates / Errors / All),
 * the age formatting, and the single null placeholder.
 *
 * The module is browser code (an IIFE over jQuery), so this harness loads it
 * with the smallest stubs that let the IIFE register window.ThreeU without
 * starting the controller: no jQuery (the file falls back to the
 * DOMContentLoaded path) and a document whose readyState never completes.
 * Run by tests/JsViewTest.php under node; exits non-zero on any failure.
 */
'use strict';
const fs = require('fs');
const path = require('path');

const SRC = process.argv[2]
  || path.join(__dirname, '..', '..', 'source', 'javascript', 'threeu.js');
const src = require('./threeu-source').source();

const window = { location: { search: '' } };
const document = {
  readyState: 'loading',
  addEventListener() {},
  getElementById() { return null; },
  createElement() { return {}; },
  body: null
};

// window.jQuery deliberately absent ⇒ the IIFE takes its no-jQuery path and
// defers init to a DOMContentLoaded that this harness never fires.
const ThreeU = new Function('window', 'document', src + '\n;return window.ThreeU;')(window, document);

let pass = 0;
const failures = [];
function eq(exp, got, msg) {
  if (exp === got) { pass++; return; }
  failures.push(msg + ' — expected ' + JSON.stringify(exp) + ', got ' + JSON.stringify(got));
}
function ok(cond, msg) { eq(true, !!cond, msg); }

const NIL = '-';

// The single null placeholder
eq(NIL, ThreeU.fmt.digest(null), 'digest(null) is the one placeholder');
eq(NIL, ThreeU.fmt.digest(''), 'digest("") is the one placeholder');
eq(NIL, ThreeU.fmt.age(null), 'age(null) is the one placeholder');
eq(NIL, ThreeU.fmt.age(undefined), 'age(undefined) is the one placeholder');
eq(NIL, ThreeU.fmt.age(''), 'age("") is the one placeholder');
eq(NIL, ThreeU.fmt.age('nope'), 'age(non-numeric) is the one placeholder');
ok(ThreeU.fmt.age(null) === ThreeU.fmt.digest(null) && ThreeU.fmt.digest(null) === '-',
  'one consistent placeholder across every empty projection');

// Age calculation
eq('0d', ThreeU.fmt.age(0), 'age(0) → 0d (a detected update is never empty)');
eq('3d', ThreeU.fmt.age(3), 'age(3) → 3d');
eq('12d', ThreeU.fmt.age('12'), 'age("12") numeric string → 12d');
eq('0d', ThreeU.fmt.age(-2), 'negative age clamps to 0d (no "-2d")');
eq('365d', ThreeU.fmt.age(365), 'a year exactly still reads in days');
eq('1y', ThreeU.fmt.age(366), 'past a year the column switches to years');
eq('1.1y', ThreeU.fmt.age(400), 'a partial year keeps one decimal');
eq('2y', ThreeU.fmt.age(730), 'a whole number of years drops the decimal');
eq('3y', ThreeU.fmt.age(1095), 'multi-year ages stay readable');

// Digest truncation
const d = 'sha256:0123456789abcdef0123456789abcdef';
eq('abcdef', ThreeU.fmt.digest(d), 'a long digest shortens to its last six digits');
eq('abc', ThreeU.fmt.digest('sha256:abc'), 'a short digest drops the scheme and renders whole');

// No "just now" relative label
/* A timestamp under a minute old reads as its clock alone. The changelog is
   fetched in real time, so the relative label there always said the same two
   words while the label's own bucket was empty of information. */
const whenNow = ThreeU.fmt.when(new Date().toISOString());
ok(whenNow.indexOf('just now') < 0, 'a timestamp from this second never reads "just now"');
ok(whenNow.indexOf('(') < 0, 'and carries no relative suffix at all — the clock is the whole answer');
eq('never', ThreeU.fmt.when(null), 'a missing timestamp still reads "never"');
ok(/\(5m ago\)$/.test(ThreeU.fmt.when(new Date(Date.now() - 330000).toISOString())),
  'a five-minute-old timestamp keeps its relative label');
ok(/\(2h ago\)$/.test(ThreeU.fmt.when(new Date(Date.now() - 7200000).toISOString())),
  'and so do the hour and day buckets');
/* The changelog's fetched line says "fetched just now" when the
   document was fetched during this request; the age formatter still never
   emits the phrase (the rule above), and this is the only occurrence */
eq(1, (src.match(/just now/g) || []).length,
  'one "just now" in the module: the changelog fetched line, never the age formatter');
ok(src.indexOf("meta.push('fetched just now')") >= 0,
  'and it is the fetched line that carries it');

// View filter
const rows = [
  { id: 'upd',  available: true,  error: null },
  { id: 'held', available: true,  error: null, heldReason: 'age' },
  { id: 'err',  available: false, error: 'digest-unknown' },
  { id: 'uncovered', available: false, error: null, note: 'digest-plane-uncovered' },
  { id: 'ok',   available: false, error: null },
  { id: 'ign',  available: true,  error: null, ignored: true },
  { id: 'ignok', available: false, error: null, ignored: true },
  /* An error row the user has ignored is STILL an error: ignoring is additive,
     so the row stays findable under the Errors filter. */
  { id: 'errign', available: false, error: 'no-upstream', ignored: true },
  /* A compose-managed row 3U cannot update: the ineligible pill, its own view */
  { id: 'comp', available: false, error: null, manager: 'composeman' }
];
const ids = (a) => a.map((r) => r.id);
eq('upd,held', ids(ThreeU.rowsForView(rows, 'updates')).join(','),
  'default view lists valid updates only (held updates included, errors/uncovered/ignored/up-to-date excluded)');
eq('err,errign', ids(ThreeU.rowsForView(rows, 'errors')).join(','),
  'errors view lists every error row, an ignored one included');
eq('ign,ignok,errign', ids(ThreeU.rowsForView(rows, 'ignored')).join(','),
  'ignored view lists the ignored rows (with or without an update)');
eq('comp', ids(ThreeU.rowsForView(rows, 'ineligible')).join(','),
  'ineligible view lists the compose-managed rows (manager composeman)');
eq('upd,held,err,uncovered,ok,ign,ignok,errign,comp', ids(ThreeU.rowsForView(rows, 'all')).join(','),
  'all view lists every detected row, ignored ones included');
eq(ids(rows).join(','), ids(ThreeU.rowsForView(rows, 'bogus')).join(','),
  'unknown view falls back to all');
ok(ThreeU.VIEWS.indexOf('updates') === 0, 'the first view is the default');
ok(ThreeU.VIEWS.indexOf('ignored') >= 0, 'an ignored view is offered');
ok(ThreeU.VIEWS.indexOf('ineligible') >= 0, 'an ineligible view is offered');
ok(ThreeU.rowsForView(rows, 'updates') !== rows, 'the filter returns a copy, not the state array');
ok(ThreeU.setIgnored && typeof ThreeU.setIgnored === 'function', 'the ignore toggle is on the public surface');

if (failures.length) {
  failures.forEach((f) => console.error('  FAIL: ' + f));
  console.log(pass + ' passed, ' + failures.length + ' failed');
  process.exit(1);
}
// History tab
{
  const h = [
    { ts: '2026-11-30T10:00:00Z', trigger: 'auto', type: 'container', id: 'sonarr', name: 'sonarr', from: '4.0.1', to: '4.0.2', result: 'updated', reason: null },
    { ts: '2026-11-29T10:00:00Z', trigger: 'manual', type: 'plugin', id: 'x.plg', name: 'X <b>', from: '1.0.0', to: '2.0.0', result: 'failed', reason: 'download failed' }
  ];
  const all = ThreeU.historyHtml(h, 'all');
  ok(all.indexOf('sonarr') >= 0 && all.indexOf('x.plg') < 0 && all.indexOf('X &lt;b&gt;') >= 0, 'history rows show the item name, escaped');
  ok(all.indexOf('>updated</span>') >= 0 && all.indexOf('thu-chip-error') >= 0 && all.indexOf('download failed') >= 0,
    'an update reads updated; a failure reads failed, its reason on the hover');
  ok(all.indexOf('Automatic') >= 0 && all.indexOf('Manual') >= 0, 'the trigger says whether the schedule or a person started it');
  ok(ThreeU.historyHtml(h, 'failed').indexOf('sonarr') < 0, 'the Failed filter hides successful updates');
  ok(ThreeU.historyHtml([], 'all').indexOf('No updates yet') >= 0, 'an empty history says so');
  ok(ThreeU.historyHtml(h, 'all').indexOf('<td data-col="From">4.0.1</td>') >= 0, 'the version it came from');
}

console.log(pass + ' passed, 0 failed');
