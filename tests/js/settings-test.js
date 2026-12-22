/*
 * Render/behaviour harness for threeu-settings.js: loads the real module
 * against a stub DOM, a stub jQuery and a canned data plane, then asserts what
 * the settings panel actually does —
 *   - the schedule section leads and the API Tokens section comes last,
 *   - every setting subtext is emitted inside its KEY cell (not under the value),
 *   - the frequency option reads 'Custom' and the bitmask sentence is gone,
 *   - the schedule presets are the rounded lines the backend ships,
 *   - the buy-me-a-coffee stub is not in the form (it lives in the page header),
 *     and the Save settings button (with the unsaved-changes
 *     note) closes the page in that centered bar,
 *   - the save button floats at the viewport foot while the form is dirty and
 *     the page foot is off screen, centred on its bar, exactly like the
 *     container tab's Update selected control,
 *   - the unsaved-changes note follows the DIFFERENCE from the loaded settings,
 *     and disappears again when a control is restored,
 *   - the test-notification button reaches the data plane and reports what the
 *     notify script did instead of always claiming success,
 *   - no track-list control remains: every item is tracked and the ignore
 *     action on the row is the only opt-out.
 * Run by tests/JsViewTest.php under node; exits non-zero on any failure.
 */
'use strict';
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');
const SRC = process.argv[2] || path.join(ROOT, 'source', 'javascript', 'threeu-settings.js');
const DEFAULTS = JSON.parse(fs.readFileSync(path.join(ROOT, 'source', 'default-settings.json'), 'utf8'));
const src = fs.readFileSync(SRC, 'utf8');

// Stubs
function Deferred() {
  const handlers = { done: [], fail: [], always: [] };
  let state = null, value;
  const d = {
    done(f) { if (state === 'res') { f(value); } else if (!state) { handlers.done.push(f); } return d; },
    fail(f) { if (state === 'rej') { f(value); } else if (!state) { handlers.fail.push(f); } return d; },
    always(f) { if (state) { f(state === 'res' ? value : undefined); } else { handlers.always.push(f); } return d; },
    resolve(v) { if (state) { return d; } state = 'res'; value = v; handlers.done.forEach((f) => f(v)); handlers.always.forEach((f) => f()); return d; },
    reject(v) { if (state) { return d; } state = 'rej'; value = v; handlers.fail.forEach((f) => f(v)); handlers.always.forEach((f) => f()); return d; },
    promise() { return d; }
  };
  return d;
}

function deepClone(v) {
  if (Array.isArray(v)) { return v.map(deepClone); }
  if (v && typeof v === 'object') {
    const o = {};
    Object.keys(v).forEach((k) => { o[k] = deepClone(v[k]); });
    return o;
  }
  return v;
}

function mergeInto(t, s) {
  Object.keys(s).forEach((k) => {
    if (k === '__proto__' || k === 'constructor' || k === 'prototype') { return; }
    const v = s[k];
    if (v && typeof v === 'object' && !Array.isArray(v) && t[k] && typeof t[k] === 'object' && !Array.isArray(t[k])) {
      mergeInto(t[k], v);
    } else { t[k] = deepClone(v); }
  });
  return t;
}

// Tiny DOM element model
function makeEl(tag, attrs) {
  const el = {
    tag, attributes: attrs || {}, __handlers: {}, style: {}, className: '', textContent: '',
    checked: false, disabled: false, innerHTML: '',
    type: 'text', value: ''
  };
  el.attr = function (name, val) {
    if (val === undefined) { return el.attributes[name] === undefined ? undefined : el.attributes[name]; }
    el.attributes[name] = String(val);
    return el;
  };
  el.removeAttr = function (name) { delete el.attributes[name]; return el; };
  el.addClass = function () { return el; };
  el.removeClass = function () { return el; };
  /* DOM semantics: every element answers the query; this model has no
     children, so the faithful answer is an empty match list (tests that
     model a child override the method on the parent, like the real tree) */
  el.getElementsByClassName = function () { return []; };
  el.val = function (v) { if (v === undefined) { return el.value; } el.value = v; return el; };
  el.each = function (fn) { fn.call(el); return el; };
  el.off = function () { el.__handlers = {}; return el; };
  el.on = function (type, fn) { el.__handlers[type] = fn; return el; };
  return el;
}

/* Parse the rendered panel into descriptors. Only the tags and attributes the
   module ever queries are modelled: data-path inputs/selects (with their
   selected option), the data-tu-bit checkboxes, the error spans, the cron
   preview div, the savemsg span, the save and test buttons. */
function parsePanel(html) {
  const els = [];
  /* `label` is the KEY cell of a setting row. */
  const re = /<(input|select|button|a|span|div|label)\b([^>]*)>/g;
  let m;
  while ((m = re.exec(html))) {
    const tag = m[1], raw = m[2], attrs = {};
    let a; const ar = /([A-Za-z0-9_:-]+)="([^"]*)"/g;
    while ((a = ar.exec(raw))) { attrs[a[1]] = a[2]; }
    /* bare attributes (data-tu-cronpreview, checked, disabled, …) carry no
       value: strip the quoted pairs and take the remaining words */
    (raw.replace(/[A-Za-z0-9_:-]+="[^"]*"/g, ' ').match(/[A-Za-z0-9_:-]+/g) || [])
      .forEach((name) => { if (attrs[name] === undefined) { attrs[name] = ''; } });
    if (tag === 'select') {
      const end = html.indexOf('</select>', re.lastIndex);
      const body = end === -1 ? '' : html.slice(re.lastIndex, end);
      const opts = body.match(/<option\b[^>]*>/g) || [];
      let sel = null;
      opts.forEach((o) => {
        if (!/selected/.test(o)) { return; }
        const mv = /value="([^"]*)"/.exec(o);
        if (mv && sel === null) { sel = mv[1]; }
      });
      if (sel === null && opts.length) {
        const mv = /value="([^"]*)"/.exec(opts[0]);
        if (mv) { sel = mv[1]; }
      }
      attrs.value = sel === null ? '' : sel;
    }
    const el = makeEl(tag, attrs);
    if (attrs.checked !== undefined) { el.checked = true; }
    if (attrs.disabled !== undefined) { el.disabled = true; }
    if (attrs.type) { el.type = attrs.type; }
    if ((tag === 'input' || tag === 'select') && attrs.value !== undefined) { el.value = attrs.value; }
    els.push(el);
  }
  return els;
}

function matches(el, attr, want, checked) {
  if (el.attributes[attr] === undefined) { return false; }
  if (want !== null && el.attributes[attr] !== want) { return false; }
  if (checked && !el.checked) { return false; }
  return true;
}

// jQuery
function boot(userSettings, extra) {
  const registry = [];
  let panelHtml = '';
  const rootHandlers = { delegated: [], plain: {} };
  const root = makeEl('div', { id: 'threeu-settings' });
  Object.defineProperty(root, 'innerHTML', {
    get() { return panelHtml; },
    set(v) { panelHtml = String(v); registry.length = 0; parsePanel(panelHtml).forEach((e) => registry.push(e)); }
  });
  root.querySelector = function (sel) {
    const m = /\[([A-Za-z0-9_-]+)(?:="([^"]*)")?\]/.exec(sel);
    if (!m) { return null; }
    return registry.find((e) => matches(e, m[1], m[2] === undefined ? null : m[2], false)) || null;
  };
  root.off = function () { rootHandlers.delegated.length = 0; rootHandlers.plain = {}; return root; };
  root.on = function (type, sel, fn) {
    if (typeof sel === 'function') { rootHandlers.plain[type] = sel; }
    else { rootHandlers.delegated.push({ type, sel, fn }); }
    return root;
  };

  function Set(list) {
    const s = {
      list,
      each(fn) { list.forEach((el) => fn.call(el)); return s; },
      attr(name, val) {
        if (val === undefined) { return list.length ? list[0].attr(name) : undefined; }
        list.forEach((el) => el.attr(name, val)); return s;
      },
      removeAttr(name) { list.forEach((el) => el.removeAttr(name)); return s; },
      addClass() { return s; },
      removeClass() { return s; },
      val(v) { if (v === undefined) { return list.length ? list[0].val() : undefined; } list.forEach((el) => el.val(v)); return s; },
      text(v) { if (v !== undefined) { list.forEach((el) => { el.textContent = v; }); } return s; },
      on() { list.forEach((el) => el.on.apply(el, arguments)); return s; },
      off() { return s; },
      find() { return s; }
    };
    return s;
  }

  function resolve(selector) {
    const sel = String(selector);
    const checked = /:checked$/.test(sel);
    const m = /\[([A-Za-z0-9_-]+)(?:="([^"]*)")?\]/.exec(sel);
    if (!m) { return []; }
    const attr = m[1], want = m[2] === undefined ? null : m[2];
    return registry.filter((e) => matches(e, attr, want, checked));
  }

  function jQuery(arg) {
    if (typeof arg === 'function') { arg(); return Set([]); }
    if (typeof arg === 'string') {
      let out = [];
      String(arg).split(/,\s*/).forEach((p) => { out = out.concat(resolve(p)); });
      return Set(out);
    }
    return Set([arg]);
  }
  jQuery.Deferred = Deferred;
  jQuery.isArray = Array.isArray;
  jQuery.each = function (obj, fn) {
    if (Array.isArray(obj)) { obj.forEach((v, i) => fn(i, v)); } else { Object.keys(obj).forEach((k) => fn(k, obj[k])); }
    return obj;
  };
  jQuery.extend = function () {
    const args = Array.prototype.slice.call(arguments);
    const deep = args[0] === true;
    const sources = args.slice(deep ? 2 : 1);
    const target = args[deep ? 1 : 0] || {};
    if (!deep) { return Object.assign.apply(null, [target].concat(sources)); }
    sources.forEach((s) => mergeInto(target, s || {}));
    return target;
  };

  // Data plane (ThreeU)
  const sent = [];
  const dirty = { flag: false, calls: [] };
  const notify = { calls: 0, queue: [] };
  const settingsCalls = { get: 0, save: 0 };
  const probeCalls = [];
  const probeQueue = [];

  const ThreeU = {
    state: { status: null, settingsDirty: false },
    settings: {
      get() {
        settingsCalls.get++;
        const d = Deferred();
        d.resolve(Object.assign({ settings: userSettings, defaults: DEFAULTS, cronActive: null, warnings: [] },
          extra || {}));
        return d.promise();
      },
      save(s, opts) {
        settingsCalls.save++;
        sent.push({ action: 'save-settings', settings: s, opts: opts || {} });
        const d = Deferred();
        d.resolve({ cronActive: null });
        return d.promise();
      },
      probeToken(kind, token, username) {
        probeCalls.push({ kind: kind, token: token, username: username || '' });
        const d = Deferred();
        const next = probeQueue.shift();
        if (next && next.fail) { d.reject(next.fail); }
        else { d.resolve(next || { state: 'ok', text: 'Works' }); }
        return d.promise();
      }
    },
    notifyTest() {
      notify.calls++;
      const d = Deferred();
      const next = notify.queue.shift() || { data: undefined };
      if (next.fail) { d.reject(next.fail); } else { d.resolve(next.data); }
      return d.promise();
    },
    refresh() {},
    setSettingsDirty(v) { dirty.flag = !!v; dirty.calls.push(!!v); }
  };

  const documentStub = {
    readyState: 'complete',
    addEventListener() {},
    /* one element by id: the panel root, or a rendered node (the save bar the
       float logic reads) */
    getElementById(id) {
      if (id === 'threeu-settings') { return root; }
      return registry.find((e) => e.attributes.id === id) || null;
    },
    querySelector() { return null; },
    createElement() { return makeEl('div', {}); }
  };
  const windowHandlers = {};
  const windowStub = {
    location: { search: '' }, jQuery, ThreeU, innerHeight: 800,
    addEventListener(type, fn) { windowHandlers[type] = fn; }
  };

  const api = new Function('window', 'document', src + '\n;return window.ThreeUSettings;')(windowStub, documentStub);

  return {
    api, root, registry, dirty, notify, sent, settingsCalls, DEFAULTS, windowHandlers, ThreeU,
    probeCalls, probeQueue,
    /* fire a delegated change on one control, as the page wiring does: the
       generic [data-path] handler first, then the control's own handler
       (the schedule picker redraws its boxes there) */
    change(el) {
      const generic = rootHandlers.delegated.find((x) => x.sel.indexOf('[data-path]') >= 0);
      if (!generic) { throw new Error('no delegated change handler was wired'); }
      generic.fn.call(el);
      const path = el && el.attributes && el.attributes['data-path'];
      if (!path) { return; }
      const own = rootHandlers.delegated.find((x) => x.sel === '[data-path="' + path + '"]');
      if (own && own !== generic) { own.fn.call(el); }
    },
    /* fire a delegated edit on a cron box */
    changeCron(el) {
      const h = rootHandlers.delegated.find((x) => x.sel.indexOf('[data-tu-cronfield]') >= 0);
      if (!h) { throw new Error('no cron-box handler was wired'); }
      h.fn.call(el);
    },
    /* the delegated click handler registered for one selector (select-all) */
    click(sel) {
      const h = rootHandlers.delegated.find((x) => x.type.indexOf('click') === 0 && x.sel === sel);
      if (!h) { throw new Error('no delegated click handler for ' + sel); }
      return h.fn;
    },
    byPath(p) { return registry.find((e) => e.attributes['data-path'] === p); },
    byAttr(attr) { return registry.find((e) => e.attributes[attr] !== undefined); },
    saveMsg() { return registry.find((e) => e.attributes['data-tu-savemsg'] !== undefined) || null; },
    saveNote() { const el = registry.find((e) => e.attributes['data-tu-savemsg'] !== undefined); return el ? el.innerHTML : ''; }
  };
}

// Asserts
let pass = 0;
const failures = [];
function eq(exp, got, msg) {
  if (exp === got) { pass++; return; }
  failures.push(msg + ' — expected ' + JSON.stringify(exp) + ', got ' + JSON.stringify(got));
}
function ok(cond, msg) { eq(true, !!cond, msg); }

/* A subtext span must be closed by its key cell: every generated hint is
   "<label …>Key<span class=\"thu-hint\">…</span></label>". */
function hintsUnderKeys(html) {
  const total = (html.match(/<span class="thu-hint">/g) || []).length;
  /* A hint may carry one inline link (the rate-limit reference) and line
     breaks (the Containers Note sits two breaks down); everything else is
     plain text. Either way the span must close inside the key cell's
     </label>. */
  const inKeyCell = (html.match(/<span class="thu-hint">(?:[^<]|<br>|<a [^>]*>[^<]*<\/a>)*<\/span><\/label>/g) || []).length;
  return total > 0 && total === inKeyCell;
}

// ============================================================ 1. markup
const shipped = boot(deepClone(DEFAULTS));
const html = shipped.root.innerHTML;

ok(html.length > 0, 'the panel rendered');
ok(/data-path="github\.token"/.test(html), 'the GitHub token control rendered');
ok(html.indexOf('data-path="github.token"') > html.indexOf('data-path="schedule.preset"'),
  'the GitHub API section closes the panel');
ok(html.indexOf('data-path="github.token"') > html.indexOf('data-path="releaseAge.pluginMinDays"'),
  'the GitHub token sits after the auto-update gates');
ok(/data-tu-bit="1"/.test(html) && /data-tu-bit="4"/.test(html),
  'the delivery checkboxes render');
ok(hintsUnderKeys(html), 'every setting subtext is rendered inside its key cell');
ok(/GitHub Token<span class="thu-hint">/.test(html), 'the GitHub key carries its subtext under the key');
const legends = (html.match(/<legend>[^<]*<\/legend>/g) || []).map((l) => l.replace(/<\/?legend>/g, ''));
ok(legends.join('|') === 'Schedule|Auto-updates|Notifications|Interface|API Tokens',
  'Schedule leads and API Tokens closes the panel');
ok(/<label data-tu-key="Sidebar icon"[\s\S]*?data-path="sidebar\.enabled"/.test(html),
  'the Interface section carries the sidebar icon toggle');
ok(/data-path="releaseAge\.pluginMinDays"/.test(html) && /data-path="releaseAge\.imageMinDays"/.test(html),
  'the panel renders one release-age control per item type');

// The auto-update section owns both of its gates
const autoAt = html.indexOf('<legend>Auto-updates</legend>');
const notesAt = html.indexOf('<legend>Notifications</legend>');
ok(autoAt >= 0 && notesAt > autoAt, 'auto-update still sits before notifications');
const inAuto = (key) => {
  const at = html.indexOf('data-tu-key="' + key + '"');
  return at > autoAt && at < notesAt;
};
ok(inAuto('Plugin minimum release age'), 'the plugin age row lives inside auto-update');
ok(inAuto('Image minimum release age'), 'the image age row lives there too');
/* The two switches come first, then the two age rows (an
   interleaved order back to this one). */
const at = (key) => html.indexOf('data-tu-key="' + key + '"');
ok(at('Plugin minimum release age') > at('Auto-update containers'),
  'the plugin age row follows both auto-update switches');
ok(at('Image minimum release age') > at('Plugin minimum release age'),
  'and the image age row follows the plugin one');

/* Subtext copy is pinned WORD BY WORD: a negative pin on each retired
   sentence and a positive pin on its replacement, so a wording change can
   only land through this file. */
ok(html.indexOf('Disable auto-updates for major version releases (e.g. 2.x → 3.x). This only applies to items which follow semantic versioning.') >= 0,
  'the major-version gate states what it disables and what it applies to');
ok(html.indexOf('Leave a new major version') < 0,
  'and the old "leave it for you to update by hand" sentence is gone');
ok(html.indexOf('Same as above') >= 0,
  'the image age row refers back to the plugin one');
ok(html.indexOf('How many days old a given image release') < 0,
  'and its old sentence is gone');
ok(html.indexOf('The number of days since a plugin&#39;s release before it can qualify for an auto-update') >= 0,
  'the plugin age row still explains its own entry');

ok(/data-path="notify.enabled"/.test(html), 'one switch carries every notification');

/* The delivery channels are optional detail — hidden while Events
   is off, shown with it on. */
const offBoot = boot(mergeInto(deepClone(DEFAULTS), { notify: { enabled: false } }));
ok(offBoot.byAttr('data-tu-deliverkey').attributes.hidden !== undefined
  && offBoot.byAttr('data-tu-delivercell').attributes.hidden !== undefined,
  'with notifications off the Deliver via row is hidden');
ok(shipped.byAttr('data-tu-deliverkey').attributes.hidden !== undefined,
  'which is the shipped default: notifications start off');
const onBoot = boot(mergeInto(deepClone(DEFAULTS), { notify: { enabled: true } }));
ok(onBoot.byAttr('data-tu-deliverkey').attributes.hidden === undefined,
  'and they are visible once the switch is on');
const ev = offBoot.byPath('notify.enabled');
ev.checked = true;
offBoot.change(ev);
ok(offBoot.byAttr('data-tu-deliverkey').attributes.hidden === undefined
  && offBoot.byAttr('data-tu-delivercell').attributes.hidden === undefined,
  'ticking Events shows the row');
ev.checked = false;
offBoot.change(ev);
ok(offBoot.byAttr('data-tu-deliverkey').attributes.hidden !== undefined,
  'and unticking hides it again');

/* The delivery channels sit on ONE line — the inline flex class is
   back on the row (it read as three unrelated rows). */
const deliverRow = (html.match(/<label data-tu-key="Deliver via"[^>]*>[\s\S]*?<\/label><div class="thu-field"[\s\S]*?<\/div>/) || [])[0] || '';
ok(deliverRow !== '' && deliverRow.indexOf('thu-checks-inline') !== -1 && deliverRow.indexOf('class="thu-checks thu-checks-inline"') >= 0,
  'the delivery checkboxes sit on one line');
ok(deliverRow.indexOf('> Browser<') < deliverRow.indexOf('> Email<')
  && deliverRow.indexOf('> Email<') < deliverRow.indexOf('> Agents<'),
  'in the bit order 1-2-4 the checkboxes carry');
/* The test button lives inside the Notifications section
   it exercises, not a button row at the foot. */
const notesLegendAt = html.indexOf('<legend>Notifications</legend>');
const ghLegendAt = html.indexOf('<legend>API Tokens</legend>');
const testNotifyAt = html.indexOf('data-tu-testnotify');
ok(testNotifyAt > notesLegendAt && testNotifyAt < ghLegendAt,
  'the test notification button sits inside the Notifications section');

/* The rate-limit reference belongs in the GitHub API section and must open in
   a new tab so the settings form is not navigated away from. */
const ghDoc = (html.match(/<a [^>]*href="https:\/\/docs\.github\.com\/en\/rest\/using-the-rest-api\/rate-limits-for-the-rest-api[^"]*"[^>]*>[^<]*<\/a>/) || [])[0] || '';
ok(ghDoc !== '', 'the GitHub API section links to the published rate limits');
ok(ghDoc.indexOf('?apiVersion=2026-03-10#primary-rate-limit-for-unauthenticated-users') !== -1,
  'the link carries the rate-limit anchor the task supplied');
ok(/\starget="_blank"/.test(ghDoc) && /rel="noopener noreferrer"/.test(ghDoc),
  'the link opens in a new tab without leaking the opener');
ok(html.indexOf('docs.github.com') !== -1 && html.indexOf('docs.github.com') > html.indexOf('<legend>GitHub API</legend>'),
  'the link sits in the GitHub API section at the foot of the panel');

/* The reference is part of the API token HELPER TEXT, not a
   line of its own under the field, and the URL is never printed as text. */
const tokenRow = (html.match(/<label data-tu-key="GitHub Token">[\s\S]*?<\/label>/) || [])[0] || '';
ok(tokenRow !== '', 'the GitHub Token row renders its key cell');
const tokenHint = (tokenRow.match(/<span class="thu-hint">[\s\S]*?<\/span>/) || [])[0] || '';
ok(ghDoc !== '' && tokenHint.indexOf(ghDoc) !== -1,
  'the rate-limit hyperlink is inside the API token subtext');
let visibleText = html, prevText;
do { prevText = visibleText; visibleText = visibleText.replace(/<[^>]*>/g, ''); } while (visibleText !== prevText);
ok(visibleText.indexOf('https://') === -1 && visibleText.indexOf('docs.github.com') === -1,
  'no raw URL is left in the rendered settings text');

/* The Docker Hub Token row mirrors GitHub's: a write-only field with the Docker
   Hub rate-limit reference in its helper text, listed after GitHub Token. */
ok(/data-path="dockerhub\.token"/.test(html), 'the Docker Hub Token control rendered');
ok(/data-path="dockerhub\.username"/.test(html), 'the Docker Hub Username control rendered');
ok(html.indexOf('data-path="dockerhub.username"') < html.indexOf('data-path="dockerhub.token"'),
  'Docker Hub Username sits before its token');
ok(html.indexOf('data-path="github.token"') > html.indexOf('data-path="dockerhub.token"'),
  'GitHub Token follows the Docker Hub pair in the section');
const dhRow = (html.match(/<label data-tu-key="Docker Hub Token">[\s\S]*?<\/label>/) || [])[0] || '';
ok(dhRow !== '', 'the Docker Hub Token row renders its key cell');
ok(/100 requests per 6 hours/.test(html), 'the Docker Hub subtext states the unauthenticated pull limit');
const dhDoc = (html.match(/<a [^>]*href="https:\/\/docs\.docker\.com\/docker-hub\/usage\/pulls\/"[^>]*>[^<]*<\/a>/) || [])[0] || '';
ok(dhDoc !== '', 'the Docker Hub subtext links to the pulls doc');
ok(/\starget="_blank"/.test(dhDoc) && /rel="noopener noreferrer"/.test(dhDoc),
  'and the Docker Hub link opens in a new tab without leaking the opener');
ok(/Personal access tokens > Generate new token \(default settings\)/.test(html),
  'the Docker Hub subtext tells the user how to mint a token');
ok(/GitHub > Settings > Developer Settings > Personal access tokens > Fine-grained tokens > Generate new token \(default settings\)/.test(html),
  'the GitHub Token subtext tells the user how to mint a token');

// the default cron is the rounded preset line
eq('0 3 * * 0', shipped.api.presets.weekly, 'the weekly preset is the rounded 03:00 line');
eq('0 * * * *', shipped.api.presets.hourly, 'the hourly preset fires on the hour');
eq('0 3 * * *', shipped.api.presets.daily, 'the daily preset fires at 03:00');
eq('0 3 1 * *', shipped.api.presets.monthly, 'the monthly preset fires on the 1st at 03:00');
eq(DEFAULTS.schedule.cron, shipped.api.presets[DEFAULTS.schedule.preset],
  'the shipped schedule.cron default equals the JS preset it names');
/* The five boxes are the cron input, and the picker decides which exist */
const cronField = shipped.byPath('schedule.cron');
ok(!!cronField, 'the hidden cron field is still the form value');
eq('0 3 * * *', cronField.value, 'the schedule starts on the daily preset line');
const boxes = shipped.root.innerHTML;
/* All five boxes exist, and the whole Cron schedule row is hidden
   unless the picker says Custom — never a per-preset subset */
eq(5, (boxes.match(/data-tu-cronfield=/g) || []).length,
  'the daily preset still carries all five boxes in the markup');
const schedKey = shipped.byAttr('data-tu-cronkey');
const schedCell = shipped.byAttr('data-tu-croncell');
ok(!!schedKey && !!schedCell, 'the Cron schedule row is two grid cells');
ok(schedKey.attributes.hidden === undefined && schedCell.attributes.hidden === undefined,
  'and the row is always on screen, whatever the picker says');
const shippedBoxes = shipped.registry.filter((e) => e.attributes['data-tu-cronfield'] !== undefined);
eq(5, shippedBoxes.length, 'with all five boxes');
ok(shippedBoxes.every((e) => e.attributes.disabled !== undefined),
  'locked while a preset owns the line, because the preset writes the value');
ok(boxes.indexOf('thu-cronlabel') >= 0 && boxes.indexOf('minute') >= 0,
  'each box carries its field name underneath');

// the active schedule reads in words, whatever line the cron field carries
eq('Every Sunday at 03:37', shipped.api.describeCron('37 3 * * 0'),
  'a custom weekly line parses to its weekday and time');
eq('Every day at 06:00', shipped.api.describeCron('0 6 * * *'),
  'a daily custom line reads "Every day"');
eq('On day 15 of every month at 03:00', shipped.api.describeCron('0 3 15 * *'),
  'a day-of-month line reads in words');
eq('Every Monday, Wednesday and Friday at 09:30', shipped.api.describeCron('30 9 * * 1,3,5'),
  'a weekday list joins in words');
eq('Every Monday to Friday at 09:30', shipped.api.describeCron('30 9 * * 1-5'),
  'a weekday range reads as a range');
eq('On day 3 of January at 00:00', shipped.api.describeCron('0 0 3 1 *'),
  'a yearly line names its month');
eq('Every hour at minute 37', shipped.api.describeCron('37 * * * *'),
  'an hourly line names its minute');
eq('Every minute from 06:00 to 06:59', shipped.api.describeCron('* 6 * * *'),
  'a star-minute line inside one hour reads as that hour, in plain English');
eq('Every 15 minutes of every hour', shipped.api.describeCron('*/15 * * * *'),
  'a minute step reads as a step, never as raw cron');
eq('Every minute of every hour', shipped.api.describeCron('* * * * *'),
  'the every-minute line reads in words');
eq('Every 2 hours at minute 37', shipped.api.describeCron('37 */2 * * *'),
  'an hour step reads in words');
eq('Every day at 06:30 and 18:30', shipped.api.describeCron('30 6,18 * * *'),
  'an hour list joins in words');
eq('30 * * 1 *', shipped.api.describeCron('30 * * 1 *'),
  'a line with a day constraint the phrasing cannot carry shows as-is');
ok(shipped.api.describeCron('37 3 * * 0').indexOf('Custom schedule') === -1
  && shipped.api.describeCron('*/15 * * * *').indexOf('Custom schedule') === -1,
  'no phrase carries the old "Custom schedule:" prefix');
/* The boxes are the input, and a saved custom line loads into them */
const customSched = boot(mergeInto(deepClone(DEFAULTS), { schedule: { preset: 'custom', cron: '37 3 * * 0' } }));
eq('37 3 * * 0', customSched.byPath('schedule.cron').value,
  'a saved custom line loads into the form value untouched');
eq(5, (customSched.root.innerHTML.match(/data-tu-cronfield=/g) || []).length,
  'the custom preset shows all five boxes');
ok(customSched.byAttr('data-tu-cronkey').attributes.hidden === undefined,
  'and its row is visible');
ok(customSched.registry.filter((e) => e.attributes['data-tu-cronfield'] !== undefined)
    .every((e) => e.attributes.disabled === undefined),
  'and every box accepts typing on Custom');
const boxOf = (page, i) => {
  const m = new RegExp('data-tu-cronfield="' + i + '"[^>]*value="([^"]*)"').exec(page.root.innerHTML);
  return m ? m[1] : null;
};
eq('37', boxOf(customSched, 0), 'the minute box carries 37');
eq('3', boxOf(customSched, 1), 'the hour box carries 3');
eq('0', boxOf(customSched, 4), 'the weekday box carries 0');

/* every preset renders its own fields, and the line is the preset's */
const PRESET_PROSE = {
  hourly: 'Every hour, on the hour',
  daily: 'Every day at 03:00',
  weekly: 'Every Sunday at 03:00',
  monthly: 'On day 1 of every month at 03:00'
};
Object.keys(PRESET_PROSE).forEach((name) => {
  const p = boot(mergeInto(deepClone(DEFAULTS), { schedule: { preset: name, cron: shipped.api.presets[name] } }));
  eq(shipped.api.presets[name], p.byPath('schedule.cron').value,
    'the ' + name + ' schedule carries its preset line');
  /* The visible boxes say what the preset actually configures */
  const shown = p.registry.filter((e) => e.attributes['data-tu-cronfield'] !== undefined)
    .map((e) => e.value);
  eq(shipped.api.presets[name], shown.join(' '),
    'the ' + name + ' boxes show its own expression');
  ok(p.registry.filter((e) => e.attributes['data-tu-cronfield'] !== undefined)
      .every((e) => e.attributes.disabled !== undefined),
    'and they are locked');
});

/* the boxes the picker asks for, and how a box edit reassembles the line */
const customBoot = boot(deepClone(DEFAULTS));
eq('0 3 * * *', customBoot.byPath('schedule.cron').value,
  'a preset owns the cron value before the switch');
/* the boxes are all-or-nothing, whatever the preset */
['hourly', 'daily', 'weekly', 'monthly', 'custom'].forEach((name) => {
  eq(5, (customBoot.api.cronBoxesHtml('30 4 1 1 *').match(/data-tu-cronfield=/g) || []).length,
    'the ' + name + ' preset draws all five boxes, never a subset');
});
const dailyRow = customBoot.api.cronRowHtml('daily', '0 3 * * *');
ok(dailyRow.indexOf(' hidden') < 0, 'the daily row is rendered, never hidden');
ok((dailyRow.match(/disabled="disabled"/g) || []).length === 5,
  'with all five boxes disabled');
const customRow = customBoot.api.cronRowHtml('custom', '30 4 1 1 *');
ok(customRow.indexOf(' disabled') < 0, 'the custom row renders the same boxes editable');
eq('[0,3,*,*,*]', JSON.stringify(customBoot.api.cronParts('0 3 * * *')).replace(/"/g, ''),
  'a line splits into its five fields');
eq('* * * * *', customBoot.api.cronParts('').join(' '),
  'an empty line stars every field');
/* The Custom default IS the daily schedule, not an example line */
eq(customBoot.api.presets.daily, customBoot.api.defaultCustom,
  'the custom default equals the daily preset line');
eq('0 3 * * *', customBoot.api.defaultCustom, 'which is the 03:00 daily line');

/* switching the picker shows and hides the whole row */
const freq = customBoot.byPath('schedule.preset');
freq.value = 'custom';
customBoot.change(freq);
ok(customBoot.byAttr('data-tu-cronkey').attributes.hidden === undefined,
  'switching to Custom shows the row');
eq(5, (customBoot.root.innerHTML.match(/data-tu-cronfield=/g) || []).length,
  'with all five boxes');
/* entering Custom from a preset seeds the DAILY line */
const monthlyBoot = boot(mergeInto(deepClone(DEFAULTS), { schedule: { preset: 'monthly', cron: '0 3 1 * *' } }));
const mf = monthlyBoot.byPath('schedule.preset');
mf.value = 'custom';
monthlyBoot.change(mf);
eq('0 3 * * *', monthlyBoot.byPath('schedule.cron').value,
  'switching from monthly to Custom seeds the daily line, not the monthly one');
/* the redrawn boxes land in the element the module writes, not in the
   harness's snapshot of the page */
const redrawn = monthlyBoot.byAttr('data-tu-cronboxes').innerHTML;
eq('*', new RegExp('data-tu-cronfield="2"[^>]*value="([^"]*)"').exec(redrawn)[1],
  'so the day-of-month box shows *');
eq('3', new RegExp('data-tu-cronfield="1"[^>]*value="([^"]*)"').exec(redrawn)[1],
  'and the hour box shows the daily 03:00');

freq.value = 'weekly';
customBoot.change(freq);
eq('0 3 * * 0', customBoot.byPath('schedule.cron').value,
  'switching back to a preset restores its line');
ok(customBoot.byAttr('data-tu-cronkey').attributes.hidden === undefined,
  'the row stays on screen');
const redrawnWeekly = customBoot.byAttr('data-tu-cronboxes').innerHTML;
eq('0 3 * * 0', (redrawnWeekly.match(/value="([^"]*)"/g) || [])
    .map((v) => v.replace(/value="|"/g, '')).join(' '),
  'and its boxes show the weekly expression');
ok((redrawnWeekly.match(/disabled="disabled"/g) || []).length === 5,
  'locked again, because the preset owns the line');

/* "Off" turns the schedule off: the cron row hides and the stored line is
   kept so turning it back on resumes where it was */
const offSchedBoot = boot(mergeInto(deepClone(DEFAULTS), { schedule: { preset: 'off', cron: '37 3 * * 0' } }));
eq('off', offSchedBoot.byPath('schedule.preset').value, 'the Off option is selected');
eq('37 3 * * 0', offSchedBoot.byPath('schedule.cron').value,
  'off keeps the stored line to resume, it does not overwrite it');
ok(offSchedBoot.byAttr('data-tu-cronkey').attributes.hidden !== undefined
  && offSchedBoot.byAttr('data-tu-croncell').attributes.hidden !== undefined,
  'the Cron schedule row is hidden while the schedule is off');
const offSchedFreq = offSchedBoot.byPath('schedule.preset');
offSchedFreq.value = 'weekly';
offSchedBoot.change(offSchedFreq);
eq('0 3 * * 0', offSchedBoot.byPath('schedule.cron').value, 'leaving Off restores a real preset line');
ok(offSchedBoot.byAttr('data-tu-cronkey').attributes.hidden === undefined,
  'and the row is back on screen');

/* a box edit reassembles the line and marks the page dirty */
const customField = customBoot.byPath('schedule.cron');
const minuteBox = customBoot.root.__cron || null;
const box0 = customBoot.registry.find((e) => e.attributes['data-tu-cronfield'] === '0');
ok(!!box0, 'the minute box is in the panel');
box0.value = '15';
customBoot.changeCron(box0);
eq('15 3 * * *', customField.value, 'editing one box rewrites the line');
eq(true, customBoot.dirty.flag, 'and marks the page dirty');

// the buy-me-a-coffee stub moved to the page header (static markup in
// ThreeUSettings.page), so the form itself no longer renders one
eq(0, (html.match(/data-tu-coffee="stub"/g) || []).length,
  'the form no longer renders the buy-me-a-coffee stub (it lives in the header)');
ok(html.indexOf('threeu-donate') === -1,
  'and there is no donation row left in the form');
/* the primary action closes the page in the centred save bar, with the
   unsaved-changes note stacked under it. */
const saveMsgAt = html.indexOf('data-tu-savemsg');
ok(html.indexOf('<div class="threeu-footbar threeu-savebar" id="threeu-savebar">') >= 0,
  'the Save settings button closes the page in the centred save bar');
ok(saveMsgAt > html.indexOf('id="threeu-savebar"'),
  'the unsaved-changes note travels with the button, inside the save bar');
ok(/<button type="button" class="thu-btn thu-btn-primary thu-save-settings" data-tu-save>/.test(html),
  'the save button carries the float hook class');

/* Dev fixture: dump the rendered panel so the layout can be eyeballed in a
   browser against the real stylesheet (DUMP_PANEL=<path> node settings-test.js) */
if (process.env.DUMP_PANEL) { fs.writeFileSync(process.env.DUMP_PANEL, html); }

// ============================================================ 2. dirty state
/* a saved document from an older install: a legacy cron line, a stored
   token (served write-only: '' plus tokenSet), and a preset that owns the
   cron field */
const legacy = deepClone(DEFAULTS);
legacy.schedule.preset = 'weekly';
legacy.schedule.cron = '37 3 * * 0';
const page = boot(legacy, { tokenSet: true });

eq(false, page.dirty.flag, 'a freshly loaded panel is not dirty');
eq('', page.saveNote(), 'no save note before any interaction');

const hold = page.byPath('releaseAge.pluginMinDays');
ok(!!hold, 'the plugin release-age control rendered');
hold.value = '30';
page.change(hold);
eq(true, page.dirty.flag, 'changing a value marks the page dirty');
ok(/unsaved changes/.test(page.saveNote()), 'the unsaved-changes note appears');

/* restoring the previous value clears the note again — the item-32 behaviour */
hold.value = String(legacy.releaseAge.pluginMinDays);
page.change(hold);
eq(false, page.dirty.flag, 'restoring the value clears the page dirty flag');
eq('', page.saveNote(), 'the unsaved-changes note disappears once the value is restored');

/* a preset switch is a change; returning to the stored preset is not, even
   though the stored document carries the old 37-minute cron line */
const preset = page.byPath('schedule.preset');
preset.value = 'daily';
page.change(preset);
eq(true, page.dirty.flag, 'switching the preset frequency marks the page dirty');
eq('0 3 * * *', page.byPath('schedule.cron').value, 'the cron field follows the preset');
preset.value = 'weekly';
page.change(preset);
eq(false, page.dirty.flag, 'returning to the stored preset clears the note (legacy cron line included)');
eq('0 3 * * 0', page.byPath('schedule.cron').value, 'the cron field shows the preset line again');

/* the token field is write-only: it starts empty, whitespace alone is not a
   change (it is trimmed), and a typed token is */
const token = page.byPath('github.token');
eq('', token.value, 'the stored token never reaches the page');
eq('********', token.attributes.placeholder || '',
  'a stored token shows the asterisk mask, not a sentence');
ok(/a token is saved/i.test(page.root.innerHTML) === false,
  'no "a token is saved" wording survives in the panel');
ok(page.root.innerHTML.indexOf('A saved token is replaced') === -1,
  'the "A saved token" note is gone from the panel');
token.value = '   ';
page.change(token);
eq(false, page.dirty.flag, 'whitespace alone in the token field is not a change');
token.value = 'new token';
page.change(token);
eq(true, page.dirty.flag, 'typing a new token is a change');
token.value = '';
page.change(token);
eq(false, page.dirty.flag, 'an empty field keeps the stored token: no change');
const clearBox = page.byAttr('data-tu-cleartoken');
ok(!!clearBox, 'a stored token offers the remove checkbox');
clearBox.checked = true;
page.change(clearBox);
eq(true, page.dirty.flag, 'ticking remove-token is a change');
clearBox.checked = false;
page.change(clearBox);
eq(false, page.dirty.flag, 'unticking it is not');
ok(!boot(deepClone(DEFAULTS)).byAttr('data-tu-cleartoken'), 'no stored token, no remove checkbox');

/* an applied change is a change until it is saved */
const gate = page.byPath('autoUpdate.plugins');
const served = !!gate.checked;
gate.checked = !served;
page.change(gate);
eq(true, page.dirty.flag, 'toggling a switch marks the page dirty');
gate.checked = served;
page.change(gate);
eq(false, page.dirty.flag, 'toggling it back clears the note');

// ====================================== 2b. the floating save control
/* The same behaviour as the container tab's Update selected control: while the
   form is dirty and the foot of the page is off screen the save BOX follows the
   reader — the button and its unsaved-changes note together, centred on its
   bar's own midline (not the viewport's); at the page foot it docks again, and
   a saved form never floats. */
const floatPage = boot(deepClone(DEFAULTS));
const saveBar = floatPage.registry.find((e) => e.attributes.id === 'threeu-savebar');
ok(!!saveBar, 'the rendered panel carries the save bar');
const saveBoxStub = makeEl('div', { class: 'thu-savefloat' });
saveBar.className = 'threeu-footbar threeu-savebar';
saveBar.getElementsByClassName = (cls) => (cls === 'thu-savefloat' ? [saveBoxStub] : []);
let footTop = 2000;
saveBar.getBoundingClientRect = () => ({ top: footTop, left: 120, width: 700 });
ok(typeof floatPage.windowHandlers.scroll === 'function',
  'the panel re-decides the save control on scroll');

const ageCtl = floatPage.byPath('releaseAge.pluginMinDays');
ageCtl.value = '15';
floatPage.change(ageCtl);
ok(/\bthu-footbar-float\b/.test(saveBar.className),
  'an unsaved change floats the save box at the viewport foot');
eq('470px', saveBoxStub.style.left,
  'the floating box is centred on the save bar, not on the viewport');

footTop = 700; /* the foot of the page is on screen */
floatPage.windowHandlers.scroll();
ok(!/\bthu-footbar-float\b/.test(saveBar.className),
  'the button docks again once the page foot comes into view');
eq('', saveBoxStub.style.left,
  'the docked box drops its inline left — the footer control\'s rule: a stale left slides a positioned box right in the flow');

footTop = 2000;
floatPage.windowHandlers.scroll();
ok(/\bthu-footbar-float\b/.test(saveBar.className), 'scrolling away re-floats it');

const saveBtnEl = floatPage.byAttr('data-tu-save');
ok(!!saveBtnEl && typeof saveBtnEl.__handlers.click === 'function', 'the save button is wired');
saveBtnEl.__handlers.click.call(saveBtnEl);
eq(false, floatPage.dirty.flag, 'saving clears the dirty flag');
ok(!/\bthu-footbar-float\b/.test(saveBar.className),
  'a saved form docks the button again');

// ============================================================ 3. test notification
const btn = page.byAttr('data-tu-testnotify');
ok(!!btn, 'the send-test-notification button rendered');
const click = btn.__handlers.click;
ok(typeof click === 'function', 'the send-test-notification button is wired to a click handler');

page.notify.queue.push({ data: { sent: true, exitCode: 0 } });
click.call(btn);
eq(1, page.notify.calls, 'the click reaches the data plane (notify-test)');
ok(/Test notification sent/.test(page.saveNote()), 'a delivered test notification reports sent, capitalised');
eq(undefined, btn.attributes.disabled, 'the button is re-enabled after the call settles');

page.notify.queue.push({ data: { sent: false, exitCode: 127 } });
click.call(btn);
eq(2, page.notify.calls, 'a second click still reaches the data plane');
ok(/not sent/.test(page.saveNote()), 'a failed send is not reported as success');
ok(/127/.test(page.saveNote()), 'the failure reports the notify exit code');
ok(!/Test notification sent/.test(page.saveNote()), 'the success wording is gone after a failure');

page.notify.queue.push({ fail: { code: 'http_500', message: 'backend exploded' } });
click.call(btn);
eq(3, page.notify.calls, 'a rejected call still reached the data plane');
ok(/backend exploded/.test(page.saveNote()), 'a rejected call surfaces its message');

// the pure feedback helper is what the button uses
eq('thu-ok', page.api.testNotificationFeedback({ sent: true, exitCode: 0 }).cls,
  'the sent case is a success message');
eq('thu-warn', page.api.testNotificationFeedback({ sent: false, exitCode: 127 }).cls,
  'the failed case is a warning, never a success');
eq('thu-warn', page.api.testNotificationFeedback({ sent: false, exitCode: 0 }).cls,
  'even a zero exit without `sent` is not reported as success');

// ============================================================ 4. saving
const saved = page.byAttr('data-tu-save');
ok(!!saved && typeof saved.__handlers.click === 'function', 'the save button is wired');
page.byPath('releaseAge.pluginMinDays').value = '45';
page.byPath('releaseAge.imageMinDays').value = '12';
page.change(page.byPath('releaseAge.pluginMinDays'));
eq(true, page.dirty.flag, 'the panel is dirty before saving');
page.byPath('github.token').value = '  padded token  ';
saved.__handlers.click.call(saved);
eq(1, page.settingsCalls.save, 'save posts the settings once');
eq(false, page.dirty.flag, 'a successful save clears the dirty state');
eq(45, page.sent[0].settings.releaseAge.pluginMinDays, 'the saved object carries the new plugin value');
eq(12, page.sent[0].settings.releaseAge.imageMinDays,
  'and the container value, set independently of it');
eq(undefined, page.sent[0].settings.releaseAge.minDays, 'the shared release-age key is not posted');
eq('0 3 * * 0', page.sent[0].settings.schedule.cron,
  'the saved object carries the preset cron line, not the legacy one');
eq('padded token', page.sent[0].settings.github.token, 'the saved token is trimmed');
eq(false, !!page.sent[0].opts.clearToken, 'a plain save does not ask to remove the token');
eq('', page.byPath('github.token').value, 'after the save the token field is empty again (write-only)');
{
  const clearPage = boot(deepClone(DEFAULTS), { tokenSet: true });
  const box = clearPage.byAttr('data-tu-cleartoken');
  box.checked = true;
  clearPage.change(box);
  const btnSave = clearPage.byAttr('data-tu-save');
  btnSave.__handlers.click.call(btnSave);
  eq(true, !!clearPage.sent[0].opts.clearToken, 'ticking remove-token asks the server to remove it');
}
ok(/saved/.test(page.saveNote()), 'the save note confirms the save');
ok(!/active:/.test(page.saveNote()), 'the confirmation names no schedule — the phrase has its own row');

/* saved state is the new baseline: the same value is not a change any more */
page.change(page.byPath('releaseAge.pluginMinDays'));
eq(false, page.dirty.flag, 'after a save, re-firing an unchanged control keeps the panel clean');

// ============================================================ 5. tracking
/* Every detected item is tracked by default and the ignore action on
   the tabs is the only opt-out. The form therefore carries no track-list
   control, and a save cannot reintroduce the removed keys. */
const tracked = boot(deepClone(DEFAULTS));
ok(!tracked.registry.some((e) => /^(plugins|containers)\.(mode|selected)$/.test(e.attributes['data-path'] || '')),
  'the form has no track-list control to read');
const trackedSave = tracked.byAttr('data-tu-save');
trackedSave.__handlers.click.call(trackedSave);
const savedShape = tracked.sent[0].settings;
ok(!('mode' in savedShape.plugins) && !('selected' in savedShape.plugins),
  'a save carries no plugin track list');
ok(!('mode' in savedShape.containers) && !('selected' in savedShape.containers),
  'a save carries no container track list');

// ============================================================ Token probe feedback
/* A typed GitHub or Docker Hub token is probed as it is entered (before any save)
   and its verdict sits beside the field: green check when it works, amber when
   the service cannot answer, red when it refuses. Backend text is escaped. */
{
  const page = boot(deepClone(DEFAULTS));
  const slot = (p, kind) => p.registry.find((e) => e.attributes['data-tu-tokencheck'] === kind);
  ok(!!slot(page, 'github') && !!slot(page, 'dockerhub'), 'both token fields carry a verdict slot');

  eq('', page.api.tokenCheckHtml(null), 'no verdict: nothing beside the field');
  const good = page.api.tokenCheckHtml({ state: 'ok', text: 'Works, 5,000/hr, never expires' });
  ok(good.indexOf('fa-check-circle') >= 0 && good.indexOf('thu-ok') >= 0
    && good.indexOf('Works, 5,000/hr, never expires') >= 0, 'a working token shows a green check and its line');
  const bad = page.api.tokenCheckHtml({ state: 'error', text: 'Rejected (HTTP 401) <b>' });
  ok(bad.indexOf('fa-times-circle') >= 0 && bad.indexOf('thu-err') >= 0 && bad.indexOf('&lt;b&gt;') >= 0,
    'a refusal shows a red cross and the text is escaped');
  const warn = page.api.tokenCheckHtml({ state: 'warn', text: 'GitHub unreachable; not checked' });
  ok(warn.indexOf('fa-exclamation-triangle') >= 0 && warn.indexOf('thu-warn') >= 0, 'no verdict reads as a warning');

  // typing the token (no save) probes it once and puts the verdict beside the field
  page.byPath('github.token').value = '  TESTTOKEN0123  ';
  page.api.probeTokenNow('github');
  eq(JSON.stringify([{ kind: 'github', token: 'TESTTOKEN0123', username: '' }]), JSON.stringify(page.probeCalls),
    'the typed GitHub token is probed trimmed, before any save');
  ok(/fa-check-circle/.test(slot(page, 'github').innerHTML) && /Works/.test(slot(page, 'github').innerHTML),
    'the verdict shows beside the GitHub field');
  eq(0, page.sent.length, 'nothing was saved by the probe');

  // pasting the same token again probes again and shows the answer again
  page.probeQueue.push({ state: 'ok', text: 'Works, 5,000/hr, never expires' });
  page.api.probeTokenNow('github');
  eq(2, page.probeCalls.length, 'pasting the same token again asks again');
  ok(slot(page, 'github').innerHTML.indexOf('never expires') >= 0, 'and the verdict comes back');

  // clearing the field clears the verdict
  page.byPath('github.token').value = '';
  page.api.probeTokenNow('github');
  eq('', slot(page, 'github').innerHTML, 'an empty field shows nothing');
  eq(2, page.probeCalls.length, 'and sends no probe');

  // Docker Hub: the username is needed beside the token
  const dh = boot(deepClone(DEFAULTS));
  dh.byPath('dockerhub.token').value = 'DOCKERTOKEN1234';
  dh.api.probeTokenNow('dockerhub');
  eq(0, dh.probeCalls.length, 'a Docker Hub token without a username sends no probe');
  ok(/Enter your Docker Hub username/.test(slot(dh, 'dockerhub').innerHTML),
    'and says the username is missing');
  dh.byPath('dockerhub.username').value = 'tester';
  dh.api.probeTokenNow('dockerhub');
  eq(JSON.stringify([{ kind: 'dockerhub', token: 'DOCKERTOKEN1234', username: 'tester' }]),
    JSON.stringify(dh.probeCalls), 'with the username the Docker Hub probe carries both');
  ok(/fa-check-circle/.test(slot(dh, 'dockerhub').innerHTML)
    && /Works/.test(slot(dh, 'dockerhub').innerHTML), 'and shows the Docker Hub verdict');

  // a slow answer for an old value never overwrites the newer one
  const slow = boot(deepClone(DEFAULTS));
  const deferA = Deferred();
  const deferB = Deferred();
  let calls = 0;
  slow.ThreeU.settings.probeToken = function () { calls++; return (calls === 1 ? deferA : deferB).promise(); };
  slow.byPath('github.token').value = 'TOKEN_A';
  slow.api.probeTokenNow('github');
  slow.byPath('github.token').value = 'TOKEN_B';
  slow.api.probeTokenNow('github');
  deferB.resolve({ state: 'ok', text: 'Works B' });
  ok(/Works B/.test(slot(slow, 'github').innerHTML), 'the newer answer shows');
  deferA.resolve({ state: 'error', text: 'Rejected A' });
  ok(/Works B/.test(slot(slow, 'github').innerHTML) && !/Rejected A/.test(slot(slow, 'github').innerHTML),
    'a late answer for the old value is dropped');

  // a save message no longer carries the probe line; the field owns the verdict
  const saved = boot(deepClone(DEFAULTS));
  const btn = saved.byAttr('data-tu-save');
  btn.__handlers.click.call(btn);
  ok(/saved/.test(saved.saveNote()) && !/Works/.test(saved.saveNote()), 'the save note says only "saved"');
}

if (failures.length) {
  failures.forEach((f) => console.error('  FAIL: ' + f));
  console.log(pass + ' passed, ' + failures.length + ' failed');
  process.exit(1);
}
console.log(pass + ' passed, 0 failed');
process.exit(0);
