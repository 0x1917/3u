  /* Query params (dev fixture override) */
  var queryParams = {};
  (function () {
    var qs = String(window.location.search || '').replace(/^\?/, '');
    if (!qs) { return; }
    var parts = qs.split('&');
    for (var i = 0; i < parts.length; i++) {
      var kv = parts[i].split('=');
      if (kv[0]) { queryParams[decodeURIComponent(kv[0])] = decodeURIComponent(kv[1] || ''); }
    }
  })();
  if (queryParams['threeu-api']) {
    /* The fixture may only be a file this plugin serves: resolved against the
       document base, http(s), this origin, under /plugins/3u/. An unguarded
       override let a crafted URL feed forged rows, whose ids then reached
       StartCommand. */
    var fixtureUrl = null;
    try {
      fixtureUrl = new URL(queryParams['threeu-api'], document.baseURI || window.location.href);
    } catch (e) { fixtureUrl = null; }
    if (fixtureUrl && fixtureUrl.origin === window.location.origin
        && /^https?:$/.test(fixtureUrl.protocol)
        && fixtureUrl.pathname.indexOf('/plugins/3u/') === 0) {
      API = fixtureUrl.href;
    }
  }

  var state = {
    status: null,
    settings: null,
    settingsDigest: null,
    view: { plugins: 'updates', containers: 'updates' },
    /* the checked ids per tab, kept across repaints and filter switches */
    selection: { plugins: {}, containers: {} },
    settingsDirty: false,
    started: false
  };

  /* Small helpers */
  function esc(s) {
    return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;')
      .replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  /* defense in depth: only ids matching Updater::validId reach the runner */
  function safeId(id) {
    return /^[A-Za-z0-9][A-Za-z0-9._-]*$/.test(String(id || ''));
  }

  function num(n) { return (typeof n === 'number' && isFinite(n)) ? n : 0; }

  /* Data plane: api.php */
  function api(action, payload) {
    var d = $.Deferred();
    var body = JSON.stringify($.extend({ action: action }, payload || {}));
    /* Raw XHR, not $.ajax: the framework's prefilter would append csrf_token to
       the JSON body. The header token goes only to a URL that RESOLVES to this
       origin (a protocol-relative `//host` starts with '/' but is another host). */
    var sameOrigin = false;
    try {
      sameOrigin = new URL(API, document.baseURI || window.location.href).origin === window.location.origin;
    } catch (e) { sameOrigin = false; }
    try {
      var xhr = new XMLHttpRequest();
      xhr.open('POST', API, true);
      xhr.setRequestHeader('Content-Type', 'application/json');
      if (sameOrigin && window.csrf_token) {
        xhr.setRequestHeader('X-CSRF-Token', String(window.csrf_token));
      }
      xhr.timeout = 30000;
      xhr.onload = function () {
        var resp = null;
        try { resp = JSON.parse(xhr.responseText); } catch (e) { resp = null; }
        if (xhr.status >= 200 && xhr.status < 300 && resp && resp.ok) {
          d.resolve(resp.data);
        } else if (resp && !resp.ok && resp.error) {
          d.reject(resp.error);
        } else {
          d.reject({ code: xhr.status ? 'http_' + xhr.status : 'empty',
            message: xhr.responseText === '' || xhr.responseText === undefined
              ? 'the backend returned an empty response'
              : 'the backend returned an unexpected response' });
        }
      };
      xhr.onerror = function () {
        d.reject({ code: 'network', message: 'network error' });
      };
      xhr.ontimeout = function () {
        d.reject({ code: 'timeout', message: 'the backend did not answer in time' });
      };
      xhr.send(body);
    } catch (e) {
      d.reject({ code: 'network', message: 'the request could not be built' });
    }
    return d.promise();
  }

  function cacheStatus(doc) {
    if (doc && typeof doc === 'object') {
      try { window.localStorage.setItem(CACHE_KEY, JSON.stringify(doc)); } catch (e) { /* private mode etc. */ }
    }
    return doc;
  }

  function getStatus() {
    var d = api('get-status', {});
    d.done(function (doc) {
      var changed = state.settingsDigest !== null && doc && doc.settingsDigest !== state.settingsDigest;
      state.status = doc;
      /* an ignore the backend has not echoed back yet stays applied */
      applyIgnoredIntent('plugins', doc);
      applyIgnoredIntent('containers', doc);
      /* an update this browser just saw succeed stays applied too */
      applyUpdatedIntent('plugins', doc);
      applyUpdatedIntent('containers', doc);
      state.settingsDigest = doc ? doc.settingsDigest : null;
      if (changed) { loadSettings(false); }
    });
    d.done(cacheStatus);
    return d.promise();
  }

  /* the API takes the singular type; the rows here are plural: one choke point */
  function changelog(type, id) {
    var t = (type === 'container' || type === 'containers') ? 'container' : 'plugin';
    return api('get-changelog', { type: t, id: id });
  }

  var settings = {
    get: function () {
      var d = api('get-settings', {});
      d.done(function (data) { state.settings = data ? data.settings : null; });
      return d.promise();
    },
    save: function (s, opts) {
      var body = { settings: s };
      if (opts && opts.clearToken) { body.clearToken = true; }
      if (opts && opts.clearDockerhubToken) { body.clearDockerhubToken = true; }
      var d = api('save-settings', body);
      d.done(function () { state.settings = s; });
      return d.promise();
    },
    /* probe a typed, unsaved token; nothing is stored or logged */
    probeToken: function (kind, token, username) {
      return api('probe-token', { kind: kind, token: token, username: username || '' });
    }
  };

  function loadSettings(force) {
    if (!force && state.settings && !settingsPanelPresent()) { return; }
    if (!force && state.settingsDirty) { return; }
    settings.get().done(renderAll).fail(function (err) { setApiError(err); });
  }

  /* Formatting (ThreeU.fmt) */
  var fmt = {
    /* the last six hex digits: idempotent over the payload's own short form */
    digest: function (d) {
      if (!d) { return NIL; }
      d = String(d);
      if (d.indexOf('sha256:') === 0) { d = d.substring(7); }
      return d.length > 6 ? d.substring(d.length - 6) : d;
    },
    age: function (days, hours) {
      if (days === null || days === undefined || days === '' || isNaN(days)) { return NIL; }
      /* a future-dated release clamps to 0, never "-2d" */
      var d = Math.max(0, Number(days));
      /* under a day show hours, with a floor of "<1h" */
      if (d <= 0) {
        if (hours === null || hours === undefined || hours === '' || isNaN(hours)) { return '0d'; }
        var h = Math.max(0, Math.floor(Number(hours)));
        return h >= 1 ? h + 'h' : '<1h';
      }
      /* past a year, years: "412d" stops reading as a duration */
      if (d > 365) { return (d / 365).toFixed(1).replace(/\.0$/, '') + 'y'; }
      return d + 'd';
    },
    when: function (iso) {
      if (!iso) { return 'never'; }
      var t = Date.parse(iso);
      if (isNaN(t)) { return String(iso); }
      var then = new Date(t);
      var now = new Date();
      var mons = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
      var pad = function (n) { return (n < 10 ? '0' : '') + n; };
      var clock = mons[then.getMonth()] + ' ' + then.getDate() + ', ' + pad(then.getHours()) + ':' + pad(then.getMinutes());
      var rel = '';
      var diff = Math.floor((now.getTime() - then.getTime()) / 1000);
      /* under a minute the clock alone: a relative label would add nothing */
      if (diff >= 60) {
        if (diff < 3600) { rel = Math.floor(diff / 60) + 'm ago'; }
        else if (diff < 86400) { rel = Math.floor(diff / 3600) + 'h ago'; }
        else { rel = Math.floor(diff / 86400) + 'd ago'; }
      }
      return clock + (rel ? ' (' + rel + ')' : '');
    }
  };

