/*
 * Toolbar harness for threeu.js + threeu.css (
 * 13): loads the real module against a stub DOM and a controllable API, then
 * asserts what it wires and renders —
 *   - the toolbar Refresh control runs a CHECK — the same operation as the
 *     landing page's "Check now" — so a press reaches the backend as a runner
 *     command, the control wears the run from the click (busy, greyed,
 *     unpressable) and a second click meanwhile is refused,
 *   - the row controls are square icon buttons ordered repository, forum,
 *     ignore, wrapped in real <button> elements that open the destination in
 *     a new tab, and the changelog control sits in a column of its own,
 *   - the update control uses the cloud-download glyph: the action pulls a
 *     new image down (owner, 2026-11-05; it was cloud-upload before),
 *   - the stylesheet keeps one control height per scale, a square icon box,
 *     and no red tint on the version columns.
 * Run by tests/ToolbarFeedbackTest.php under node; exits non-zero on failure.
 */
'use strict';
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');
const SRC = process.argv[2] || path.join(ROOT, 'source', 'javascript', 'threeu.js');
const CSS = path.join(ROOT, 'source', 'sheets', 'threeu.css');
const PAGES = ['ThreeUPlugins.page', 'ThreeUContainers.page'].map((p) => path.join(ROOT, 'source', 'pages', p));
const src = require('./threeu-source').source();
const css = fs.readFileSync(CSS, 'utf8');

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
      if (el.attributes && el.attributes[name] !== undefined) { return el.attributes[name]; }
      return undefined;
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
/* StartCommand POSTs are parked here: the Refresh press starts a runner
   command, so the harness has to be able to read what was sent and to answer
   with a pid the way StartCommand does */
const POSTS = [];
jQuery.post = function (url, data) {
  const d = Deferred();
  POSTS.push({ url, data, d });
  return d;
};

function stubEl() {
  return {
    innerHTML: '', textContent: '', value: '', style: {}, childNodes: [], className: '',
    checked: false, attributes: {}, _classes: {}, _handlers: {},
    getElementsByClassName(cls) { return this._classes[cls] || []; },
    getElementsByTagName() { return []; },
    /* setAttribute / removeAttribute record, so the harness can observe the
       in-progress state the module puts on the Refresh control */
    setAttribute(n, v) { this.attributes[n] = String(v); },
    removeAttribute(n) { delete this.attributes[n]; },
    getAttribute(n) { return this.attributes[n] === undefined ? null : this.attributes[n]; },
    insertBefore() {}, appendChild() {}, querySelector() { return null; },
    get firstChild() { return null; }, remove() {}
  };
}

const STATUS = {
  lastCheck: '2026-10-13T00:00:00Z', checking: false, caConflict: false,
  settingsDigest: 'abc123',
  plugins: [
    { id: 'a.plg', name: 'a', installedVersion: '2026.01.01', upstreamVersion: '2026.02.01',
      available: true, flagged: true, actionable: true, error: null, ageDays: 3,
      repoUrl: 'https://gh.example/acme/a', supportUrl: 'https://forum.example/t/1',
      changelog: { source: 'plg-changes', cached: true } }
  ],
  containers: [
    { id: 'c1', name: 'c1', image: 'library/nginx:alpine', scheme: 'digest', available: true,
      flagged: true, actionable: true, error: null, note: null, ageDays: 2, running: true,
      manager: 'dockerman', hasTemplate: true, localDigest: 'abc123456789',
      remoteDigest: 'def456789012', localCreated: '2026-01-02T03:04:05Z', watch: null,
      repoUrl: 'https://gh.example/library/nginx', supportUrl: 'https://forum.example/t/2',
      registryLink: { host: 'docker.io', url: 'https://hub.docker.com/_/nginx',
        glyph: 'docker', title: 'Docker Hub: open the image page' },
      changelog: { source: 'on-demand', cached: false } },
    { id: 'c2', name: 'c2', image: 'ghcr.io/acme/nohub:latest', scheme: 'digest', available: true,
      flagged: true, actionable: true, error: null, note: null, ageDays: 1, running: true,
      manager: 'dockerman', hasTemplate: true, localDigest: 'ccc123456789',
      remoteDigest: 'ddd456789012', localCreated: '2026-01-02T03:04:05Z', watch: null,
      repoUrl: null, supportUrl: 'https://forum.example/t/9',
      registryLink: { host: 'ghcr.io', url: 'https://github.com/acme?tab=packages&q=nohub',
        glyph: 'github', title: 'GitHub Container Registry: open the package page' },
      changelog: null }
  ]
};

function boot() {
  const els = {};
  const bars = {};
  for (const kind of ['plugins', 'containers']) {
    const wrap = stubEl();
    els[kind === 'plugins' ? 'threeu-table-plugins' : 'threeu-table-containers'] = wrap;
    const bar = stubEl();
    const counts = stubEl(), view = stubEl(), upd = stubEl(), label = stubEl(), rfr = stubEl();
    const barUpd = stubEl(), barLabel = stubEl();
    upd._classes['thu-updateall-label'] = [label];
    barUpd._classes['thu-updateall-label'] = [barLabel];
    bar._classes['thu-counts'] = [counts];
    bar._classes['thu-view'] = [view];
    bar._classes['thu-refresh'] = [rfr];
    /* The toolbar carries a bulk control beside Refresh */
    bar._classes['thu-updateall'] = [barUpd];
    els[kind === 'plugins' ? 'threeu-bar-plugins' : 'threeu-bar-containers'] = bar;
    /* the large bulk control lives in the tab's footer bar */
    const foot = stubEl();
    foot._classes['thu-updateall'] = [upd];
    els[kind === 'plugins' ? 'threeu-foot-plugins' : 'threeu-foot-containers'] = foot;
    /* the tab's page root is where the module finds its bulk controls, so a
       control rendered anywhere inside the page still gets the same state */
    const pageRoot = stubEl();
    pageRoot._classes['thu-updateall'] = [barUpd, upd];
    els[kind === 'plugins' ? 'threeu-tab-plugins' : 'threeu-tab-containers'] = pageRoot;
    bars[kind] = { bar, foot, counts, view, wrap, upd, label, rfr, barUpd, barLabel };
  }
  const documentStub = {
    readyState: 'complete',
    body: stubEl(),
    addEventListener() {},
    createElement() { return stubEl(); },
    getElementById(id) { return els[id] || null; }
  };
  /* window.open is how the repository / forum buttons reach their target */
  const opened = [];
  const windowStub = {
    location: { search: '' },
    localStorage: { getItem() { return null; }, setItem() {} },
    open(url, target, features) { opened.push({ url, target, features }); },
    jQuery
  };

  /* API stub: every request parks in `pending` until flush() answers it, so
     the harness can observe the button while the round trip is in flight */
  const sent = [];
  const pending = [];
  const XHR = function () {};
  XHR.prototype.open = function () {};
  XHR.prototype.setRequestHeader = function () {};
  XHR.prototype.send = function (body) {
    let action = '';
    try { action = JSON.parse(body).action; sent.push(JSON.parse(body)); } catch (e) { /* ignore */ }
    pending.push({ self: this, action });
  };
  global.XMLHttpRequest = XHR;

  const api = new Function('window', 'document', src + '\n;return window.ThreeU;')(windowStub, documentStub);

  function flush(fail) {
    const queue = pending.splice(0, pending.length);
    queue.forEach((req) => {
      const xhr = req.self;
      if (fail) {
        xhr.status = 500;
        xhr.responseText = 'boom';
      } else {
        xhr.status = 200;
        if (req.action === 'get-status') {
          xhr.responseText = JSON.stringify({ ok: true, data: STATUS });
        } else if (req.action === 'get-settings') {
          xhr.responseText = JSON.stringify({ ok: true, data: { settings: {}, defaults: {} } });
        } else {
          xhr.responseText = JSON.stringify({ ok: true, data: {} });
        }
      }
      if (xhr.onload) { xhr.onload(); }
    });
  }

  return { api, bars, sent, pending, flush, opened, posts: POSTS };
}

// Asserts
let pass = 0;
const failures = [];
function eq(exp, got, msg) {
  if (exp === got) { pass++; return; }
  failures.push(msg + ' — expected ' + JSON.stringify(exp) + ', got ' + JSON.stringify(got));
}
function ok(cond, msg) { eq(true, !!cond, msg); }
function ruleBody(selector) {
  /* Prefer the rule whose selector is EXACTLY this one (declared at the head
     of its line): a longer selector can contain it as a substring (the
     floating-control rule ends in `button.thu-updateall-big`), and the bare
     substring used to resolve to that rule instead. The substring remains
     the fallback for selectors that only appear as part of a grouped rule
     (`button.thu-btn`, `button.thu-btn-sm`, ...). */
  let at = css.indexOf('\n' + selector + ' {');
  if (at < 0) { at = css.indexOf(selector + ' {'); }
  if (at < 0) { return null; }
  const end = css.indexOf('}', at);
  return css.slice(at, end);
}

const { bars, sent, pending, flush, opened, posts, api } = boot();
const cont = bars.containers, plug = bars.plugins;

// The Refresh control shows its work in progress
flush(false); /* settle the init round trip */
ok(cont.rfr.attributes['aria-busy'] === undefined, 'the toolbar refresh control starts idle');
ok(!!cont.rfr.__handlers.click, 'the toolbar refresh control is wired');

/* The Select header has the select-all box, and BOTH
   bulk controls start greyed out because nothing is selected */
ok(cont.wrap.innerHTML.indexOf('class="thu-sel-box thu-sel-all"') >= 0,
  'the Select header carries the select-all control');
ok(cont.wrap.innerHTML.indexOf('data-tu-selall="containers"') >= 0,
  'the select-all control carries its tab scope');
ok(!!cont.wrap.__handlers['change.threeu [data-tu-selall]'],
  'the select-all control is wired as a delegated change handler');
eq(' Update selected (0)', cont.label.textContent,
  'the footer bulk control defaults to none');
eq('disabled', cont.upd.attributes.disabled, 'and is greyed out');
eq(' Update selected (0)', cont.barLabel.textContent,
  'the toolbar bulk control defaults to none');
eq('disabled', cont.barUpd.attributes.disabled, 'and is greyed out');
ok(!!cont.barUpd.__handlers.click, 'the toolbar bulk control is wired');

/* The press starts a CHECK through StartCommand — the same command the
   landing page's "Check now" sends. The tabs are separate pages, and a check
   is the only thing that changes the data they list, so a refresh that merely
   re-read the last result could never show a new update from where the user
   was standing. The control wears the run from the press. */
posts.length = 0;
cont.rfr.__handlers.click.call(cont.rfr);
eq('3u check nchan', posts.length ? posts[posts.length - 1].data.cmd : null,
  'the press starts a check through StartCommand');
eq('true', cont.rfr.attributes['aria-busy'], 'the control is busy from the press onward');
eq('disabled', cont.rfr.attributes.disabled, 'and cannot be pressed again');

posts.length = 0;
cont.rfr.__handlers.click.call(cont.rfr);
eq(0, posts.length, 'a second press while the check runs sends nothing');

/* The run ends on the backend's own record: a status read reporting no check
   in flight with a stamp past this run's start is the durable proof it is
   over (the DONE line can be missed by a backgrounded tab). */
STATUS.lastCheck = '2099-01-01T00:00:00Z';
api.refresh();
flush(false);
eq(undefined, cont.rfr.attributes['aria-busy'],
  'the control leaves its busy state once the run has finished');
eq(undefined, cont.rfr.attributes.disabled, 'and is pressable again');

// Row controls
const row = cont.wrap.innerHTML.split('<tr>').find((r) => r.indexOf('c1') >= 0) || '';
ok(!!row, 'the container row rendered');
eq(true, row.indexOf('<button type="button" class="thu-iconbtn" data-tu-open="https://gh.example/library/nginx"') >= 0,
  'the repository control is a real button');
eq(true, row.indexOf('<button type="button" class="thu-iconbtn" data-tu-open="https://hub.docker.com/_/nginx"') >= 0,
  'the second outward control opens the image page on Docker Hub');
eq(true, row.indexOf('fa-github') >= 0, 'the repository control keeps the github glyph');
eq(true, row.indexOf('fill="currentColor"') >= 0 && row.indexOf('M20.664 4') >= 0,
  'it renders the filled whale as inline SVG');
const repoAt = row.indexOf('data-tu-open="https://gh.example/library/nginx"');
const forumAt = row.indexOf('data-tu-open="https://hub.docker.com/_/nginx"');
/* the changelog control lives in its own column now:
   it sits after the entry name cell and before the Current cell, well outside
   the action cluster */
const clAt = row.indexOf('data-tu-cl=');
const igAt = row.indexOf('data-tu-ig=');
ok(repoAt >= 0 && forumAt > repoAt, 'the repository control leads the registry control');
ok(clAt >= 0, 'this entry has a changelog source, so its control is in the row');
ok(clAt > row.indexOf('<td data-col="Container">'), 'the changelog control follows the entry name cell');
ok(clAt < row.indexOf('<td data-col="Current">'), 'and precedes the Current cell');
ok(clAt < repoAt && clAt < igAt, 'it is outside the action cluster');
ok(row.indexOf('>Changelog</button>') >= 0, 'the control reads the word Changelog');
const rowC2 = cont.wrap.innerHTML.split('<tr>').find((r) => r.indexOf('data-tu-id="c2"') >= 0) || '';
eq(true, rowC2.indexOf('data-tu-open="https://github.com/acme?tab=packages&amp;q=nohub"') >= 0,
  'an image from another registry opens that registry\'s page for it');
eq(false, rowC2.indexOf('https://forum.example/t/9') >= 0,
  'and a row with no repository control still renders no forum link');
eq(false, rowC2.indexOf('fa-comments-o') >= 0, 'with no forum glyph');
eq(true, row.indexOf('thu-btn thu-btn-sm thu-updbtn') >= 0,
  'the update control keeps the shared square icon-button box');
eq(-1, row.indexOf('thu-btn thu-btn-sm thu-btn-primary thu-updbtn'),
  'the enabled update control wears no primary styling — it reads as a standard button');
eq(true, row.indexOf('fa-cloud-download') >= 0, 'the update control carries the download glyph');
eq(-1, row.indexOf('fa-download'), 'the update control is not the download arrow');

const plugRow = plug.wrap.innerHTML.split('<tr>').find((r) => r.indexOf('a.plg') >= 0) || '';
eq(true, plugRow.indexOf('data-tu-open="https://gh.example/acme/a"') >= 0,
  'the plugin row gets the same outward buttons');
eq(-1, plug.wrap.innerHTML.indexOf('fa-download'), 'no plugin row shows the download arrow either');

// a click on the rendered button opens the destination in a new tab
const clickOpen = cont.wrap.__handlers['click.threeu [data-tu-open]'];
eq(true, typeof clickOpen === 'function', 'the outward controls are wired as a delegated click handler');
clickOpen.call({ attributes: { 'data-tu-open': 'https://hub.docker.com/_/nginx' } });
eq(1, opened.length, 'clicking the registry button opens exactly one destination');
eq('https://hub.docker.com/_/nginx', opened[0] && opened[0].url, 'the click opens the row\'s own destination');
eq('_blank', opened[0] && opened[0].target, 'the destination opens in a new tab');

// Stylesheet shape
const curRule = ruleBody('.thu-cur');
ok(curRule === null, 'an up-to-date current value carries no tint rule');
const newRule = ruleBody('.thu-new');
ok(!!newRule && /color:\s*var\(--tu-green\)/.test(newRule),
  'the Upstream value is green when an update is available');

const iconBtn = ruleBody('.thu-iconbtn');
ok(!!iconBtn, '.thu-iconbtn is styled');
ok(/width:\s*32px/.test(iconBtn || ''), 'the icon button has a fixed 32px width');
ok(/height:\s*32px/.test(iconBtn || ''), 'the icon button has a fixed 32px height (square)');
ok(/padding:\s*0;/.test(iconBtn || ''), 'the icon button carries no width-adding padding');

const btn = ruleBody('.thu-btn');
ok(/height:\s*36px/.test(btn || ''), 'every button has one control height (36px)');
const btnSm = ruleBody('.thu-btn-sm');
ok(/height:\s*32px/.test(btnSm || ''), 'the small button scale is 32px');
const updBtn = ruleBody('.thu-btn-sm.thu-updbtn');
ok(/width:\s*32px/.test(updBtn || ''), 'the row update control is as wide as the row icon controls');
ok(/padding:\s*0;/.test(updBtn || ''), 'the row update control carries no width-adding padding');
const rfrRule = ruleBody('.thu-btn.thu-refresh');
ok(/width:\s*36px/.test(rfrRule || ''), 'the toolbar refresh control is 36px wide');
ok(!/height:/.test(rfrRule || ''),
  'the toolbar refresh control takes its height from .thu-btn — equal to the bulk controls');
const busy = ruleBody('button.thu-btn.thu-refresh[aria-busy="true"] i.fa');
ok(/animation:\s*thu-spin/.test(busy || ''), 'a busy refresh control spins its glyph');
ok(ruleBody('.thu-btn[aria-busy="true"] i.fa') === null,
  'the update glyph never rotates: no generic busy-spin rule survives');

/* The selection column and the footer bulk control */
/* The row checkbox owns a column at the far left of the table, and the one
   bulk control is centred at the end of the tab, a full scale above the
   toolbar's controls. */
ok(/table\.threeu-table td\.thu-sel-col\s*[,{]/.test(css),
  '.thu-sel-col is styled — the selection column has a rule');
const selBox = ruleBody('input.thu-sel-box');
ok(!!selBox, 'the row checkbox has a rule of its own');
ok(/width:\s*15px/.test(selBox || '') && /height:\s*15px/.test(selBox || ''),
  'the checkbox is a sized box, not the framework default');
const footBar = ruleBody('.threeu-footbar');
ok(!!footBar, '.threeu-footbar is styled');
ok(/justify-content:\s*center/.test(footBar || ''), 'the footer control is centred');
const big = ruleBody('button.thu-updateall-big');
ok(!!big, 'the large bulk control has a rule of its own');
ok(/height:\s*40px/.test(big || ''),
  'the bulk control is a scale above the shared 32px control height — it reads as the big action');

/* The geometry above only holds while the payload's button
   rules WIN the cascade. The webGUI's own stylesheet carries

     input[type="button"]:where(:not(.unapi *)), button:where(:not(.unapi *)),
     button[type="button"]:where(:not(.unapi *)), a.button:where(:not(.unapi *))
       { font-size: 1.1rem; letter-spacing: 1.8px; text-transform: uppercase;
         min-width: 86px; margin: 10px 12px 10px 0; padding: 8px; ... }

   whose button[type="button"] arm is specificity (0,1,1) — :where() counts for
   nothing, the attribute for one. A bare class rule is (0,1,0) and loses, which
   is how the square icon boxes really rendered 86px wide (measured in Chromium
   against the framework sheets). So every button rule must name its element
   (button.<class>): that is (0,1,1) too, and the .page emits this stylesheet's
   <link> after the framework's sheets, so the payload wins the tie — and the
   vocabulary must reset the four properties it never declares. */
const FW_BUTTON = 'button[type="button"]:where(:not(.unapi *))';
function spec(sel) {
  const s = sel.replace(/:where\([^)]*\)/g, ''); /* :where() adds no weight */
  const ids = (s.match(/#[A-Za-z0-9_-]+/g) || []).length;
  const cls = (s.match(/\.[A-Za-z0-9_-]+|\[[^\]]*\]|:(?!:)[a-z-]+/g) || []).length;
  const el = (s.match(/(?:^|[\s,>+~])[a-z][a-z0-9-]*/g) || []).length;
  return ids * 100 + cls * 10 + el;
}
function rules() {
  const out = [];
  const src = css.replace(/\/\*[\s\S]*?\*\//g, '');
  const re = /([^{}]+)\{([^{}]*)\}/g;
  let m;
  while ((m = re.exec(src)) !== null) {
    m[1].split(',').forEach((s) => out.push({ selector: s.trim().replace(/\s+/g, ' '), body: m[2] }));
  }
  return out;
}
const fwScore = spec(FW_BUTTON);
['thu-iconbtn', 'thu-btn', 'thu-btn-primary', 'thu-btn-sm', 'thu-run-close', 'thu-updateall-big', 'thu-cl-btn'].forEach((cls) => {
  const arm = new RegExp('(^|[\\s>+~])button\\.' + cls + '(?![A-Za-z0-9_-])');
  const hit = rules().filter((r) => arm.test(r.selector))
    .sort((a, b) => spec(b.selector) - spec(a.selector))[0];
  ok(!!hit, '.' + cls + ': stated as button.' + cls + ', so the webGUI rule cannot out-specify it');
  ok(!!hit && spec(hit.selector) >= fwScore,
    '.' + cls + ': its rule reaches the webGUI button rule\'s specificity (' + FW_BUTTON + ')');
});
const reset = rules().find((r) => r.selector === 'button.thu-run-close');
ok(!!reset, 'the button vocabulary declares the shared framework-reset rule');
ok(/min-width:\s*0/.test((reset || {}).body || ''),
  'the reset drops the webGUI min-width: 86px that clamped the square boxes');
ok(/margin:\s*0/.test((reset || {}).body || ''), 'the reset drops the webGUI button margin');
ok(/letter-spacing:\s*normal/.test((reset || {}).body || ''),
  'the reset drops the webGUI 1.8px label tracking');
ok(/text-transform:\s*none/.test((reset || {}).body || ''),
  'the reset drops the webGUI uppercase label transform');

for (const page of PAGES) {
  const html = fs.readFileSync(page, 'utf8');
  const name = path.basename(page);
  ok(html.indexOf('class="thu-btn thu-refresh"') >= 0, name + ': the toolbar carries the refresh control');
  ok(html.indexOf('fa-cloud-download') >= 0, name + ': the bulk controls carry the download glyph');
  eq(-1, html.indexOf('fa-download'), name + ': no download glyph left in the toolbar');
  /* A second bulk control sits in the toolbar, beside Refresh,
     greyed out until something is selected */
  ok(/<button type="button" class="thu-btn thu-btn-primary thu-updateall thu-toolbar-update" disabled/.test(html),
    name + ': the toolbar carries a greyed-out bulk control beside Refresh');
  ok(html.indexOf('thu-refresh') < html.indexOf('thu-toolbar-update'),
    name + ': the toolbar leads with Refresh, the bulk control beside it');
  ok(html.indexOf('thu-toolbar-update') > html.indexOf('id="threeu-bar-'),
    name + ': and inside the toolbar, not the footer');
  /* the large bulk control keeps its footer home */
  ok(/<div class="threeu-footbar" id="threeu-foot-(plugins|containers)">/.test(html),
    name + ': the tab ends in a footer bar');
  ok(html.indexOf('threeu-footbar') > html.indexOf('id="threeu-table-'),
    name + ': the large bulk control sits after the entry list, at the end of the tab');
  ok(/<button type="button" class="thu-btn thu-btn-primary thu-updateall thu-updateall-big" disabled/.test(html),
    name + ': the footer carries the large bulk control, greyed out by default');
  eq(2, (html.match(/\bthu-updateall(?![-\w])/g) || []).length,
    name + ': exactly two Update selected controls in the tab — toolbar and footer');
  ok((html.match(/ Update selected \(0\)/g) || []).length === 2,
    name + ': both controls ship reading "Update selected (0)" — the default is none');
}

function report() {
  if (failures.length) {
    failures.forEach((f) => console.error('  FAIL: ' + f));
    console.log(pass + ' passed, ' + failures.length + ' failed');
    process.exit(1);
  }
  console.log(pass + ' passed, 0 failed');
  process.exit(0);
}

/* The control comes back for the next run
   The busy state is the RUN, not a timer: it ends when the run does, and the
   control starts the next one (no read-floor to wait out, nothing to clear). */
posts.length = 0;
plug.rfr.__handlers.click.call(plug.rfr);
eq('3u check nchan', posts.length ? posts[posts.length - 1].data.cmd : null,
  'the control starts the next check as soon as the previous run is over');
eq('true', plug.rfr.attributes['aria-busy'], 'and wears that run too');
api.refresh();
flush(false);
eq(undefined, plug.rfr.attributes['aria-busy'],
  'the button never sticks: a finished run hands it back');

report();
