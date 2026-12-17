/*
 * 3U (Unraid Update Utility) — settings page controller, loaded by
 * ThreeUSettings.page after threeu.js. The form is merged over the last LOADED
 * settings, so unknown top-level keys survive a save. Field paths (data-path)
 * match the dotted keys the backend reports in error.fields.
 *
 * Layout: one `thu-grid` row per setting, the key and its hint left, the
 * control right; sections most-used first, the GitHub API last.
 */
(function ($) {
  if (window.ThreeUSettings) { return; }

  /* mirrors Cron::PRESETS: on the hour, readable at a glance */
  var PRESETS = { hourly: '0 * * * *', daily: '0 3 * * *', weekly: '0 3 * * 0', monthly: '0 3 1 * *' };

  /* Custom's fallback line: the daily preset's, so the two never disagree */
  var DEFAULT_CUSTOM = '0 3 * * *';

  var GH_RATE_DOC = 'https://docs.github.com/en/rest/using-the-rest-api/rate-limits-for-the-rest-api?apiVersion=2026-03-10#primary-rate-limit-for-unauthenticated-users';

  var DOCKER_PULLS_DOC = 'https://docs.docker.com/docker-hub/usage/pulls/';

  /* a stored token shows a fixed mask, never anything that implies its length */
  var TOKEN_MASK = '********';
  /* GitHub's new fine-grained token page with the name, the description and the
     longest expiry it offers (366 days) filled in; repository access and
     permissions stay at their defaults, which is all 3U needs */
  var GH_NEW_TOKEN = 'https://github.com/settings/personal-access-tokens/new' +
    '?name=3U+release+notes&description=Reads+public+release+notes+for+3U+on+Unraid&expires_in=366';
  var GH_PAT_DOC = 'https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/managing-your-personal-access-tokens';
  var GH_SCOPES_DOC = 'https://docs.github.com/en/apps/oauth-apps/building-oauth-apps/scopes-for-oauth-apps';

  var DOW_FULL = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  var MONTH_FULL = ['January', 'February', 'March', 'April', 'May', 'June',
                    'July', 'August', 'September', 'October', 'November', 'December'];

  function pad2(n) { return (n < 10 ? '0' : '') + n; }

  /* one weekday atom (0-7, both 0 and 7 Sunday, or a 3-letter name) as its full name, else null */
  function dowFullName(tok) {
    if (/^\d+$/.test(tok)) {
      var n = parseInt(tok, 10);
      return (n >= 0 && n <= 7) ? DOW_FULL[n % 7] : null;
    }
    var low = tok.toLowerCase().substr(0, 3);
    for (var i = 0; i < DOW_FULL.length; i++) {
      if (DOW_FULL[i].toLowerCase().substr(0, 3) === low) { return DOW_FULL[i]; }
    }
    return null;
  }

  function monthFullName(tok) {
    if (/^\d+$/.test(tok)) {
      var n = parseInt(tok, 10);
      return (n >= 1 && n <= 12) ? MONTH_FULL[n - 1] : null;
    }
    var low = tok.toLowerCase().substr(0, 3);
    for (var i = 0; i < MONTH_FULL.length; i++) {
      if (MONTH_FULL[i].toLowerCase().substr(0, 3) === low) { return MONTH_FULL[i]; }
    }
    return null;
  }

  function joinWords(list) {
    if (list.length === 1) { return list[0]; }
    return list.slice(0, -1).join(', ') + ' and ' + list[list.length - 1];
  }

  /* The active schedule in words, derived from the line itself (no phrase map
     to drift from it): weekday and month names, the time as HH:MM. A line it
     cannot phrase is shown as is. */
  /* the five cron boxes, all shown or none; short names keep the gaps even */
  var CRON_FIELDS = ['minute', 'hour', 'day', 'month', 'weekday'];

  /** Five parts; a malformed line keeps what it has and stars the rest. */
  function cronParts(expr) {
    var line = String(expr || '').replace(/\s+/g, ' ').trim();
    var f = line === '' ? [] : line.split(' ');
    while (f.length < 5) { f.push('*'); }
    return f.slice(0, 5);
  }

  /** The five boxes; a preset owns the line, so they render disabled but visible. */
  function cronBoxesHtml(expr, editable) {
    var parts = cronParts(expr);
    var off = editable === false ? ' disabled="disabled"' : '';
    var html = '<div class="thu-cronmap">';
    for (var i = 0; i < CRON_FIELDS.length; i++) {
      html += '<label class="thu-cronfield"><input type="text" class="thu-croninput" data-tu-cronfield="' + i +
        '" value="' + esc(parts[i]) + '" spellcheck="false" autocomplete="off"' + off + '>' +
        '<span class="thu-cronlabel">' + CRON_FIELDS[i] + '</span></label>';
    }
    html += '</div>';
    return html;
  }

  /* the delivery channels, shown only while notifications are on; both grid cells hide together */
  function deliverRowHtml(enabled, bitmask) {
    var bm = (bitmask === null || bitmask === undefined) ? 5 : bitmask;
    var hid = enabled ? '' : ' hidden';
    /* three checkboxes on one line read as one choice */
    return '<label data-tu-key="Deliver via" data-tu-deliverkey="1"' + hid + '>Deliver via</label>' +
      '<div class="thu-field" data-tu-delivercell="1"' + hid + '>' +
      '<div class="thu-checks thu-checks-inline">' +
      '<label><input type="checkbox" data-tu-bit="1"' + ((bm & 1) ? ' checked' : '') + '> Browser</label>' +
      '<label><input type="checkbox" data-tu-bit="2"' + ((bm & 2) ? ' checked' : '') + '> Email</label>' +
      '<label><input type="checkbox" data-tu-bit="4"' + ((bm & 4) ? ' checked' : '') + '> Agents</label>' +
      '</div>' + errSpan('notify.bitmask') + '</div>';
  }

  /* the cron row: both grid cells hide together */
  function cronRowHtml(preset, expr) {
    return '<label data-tu-key="Cron schedule" data-tu-cronkey="1">Cron schedule</label>' +
      '<div class="thu-field" data-tu-croncell="1">' +
      '<div data-tu-cronboxes>' + cronBoxesHtml(expr, preset === 'custom') + '</div>' +
      errSpan('schedule.cron') + '</div>';
  }

  function describeCron(expr) {
    var e = String(expr || '').replace(/\s+/g, ' ').trim();
    if (!e) { return 'Not scheduled'; }
    var f = e.split(' ');
    if (f.length !== 5) { return e; }
    var min = f[0], hour = f[1], dom = f[2], month = f[3], dow = f[4];
    var hh = null, hours = null, time = null, stepMin = null, everyHour = false, everyHourStep = null;

    if (/^\d+$/.test(hour)) {
      hh = parseInt(hour, 10);
    } else if (/^\*\/\d+$/.test(hour)) {
      everyHourStep = parseInt(hour.slice(2), 10);
    } else if (hour.split(',').every(function (t) { return /^\d+$/.test(t); })) {
      hours = hour.split(',').map(function (t) { return parseInt(t, 10); });
    } else if (hour !== '*') {
      return e;
    }

    if (/^\d+$/.test(min)) {
      var mm = pad2(parseInt(min, 10));
      if (hh !== null) { time = 'at ' + pad2(hh) + ':' + mm; }
      else if (hours !== null) {
        time = 'at ' + joinWords(hours.map(function (h) { return pad2(h) + ':' + mm; }));
      }
    } else if (/^\*\/\d+$/.test(min)) {
      stepMin = parseInt(min.slice(2), 10);
    } else if (min === '*') {
      everyHour = true;
    } else {
      return e;
    }

    if (everyHour || stepMin !== null) {
      if (month !== '*' || dom !== '*' || dow !== '*') { return e; }
      if (hh !== null) {
        var from = pad2(hh) + ':00 to ' + pad2(hh) + ':59';
        return min === '*' ? 'Every minute from ' + from
                           : 'Every ' + stepMin + ' minutes from ' + from;
      }
      if (everyHourStep !== null) {
        return min === '*' ? 'Every minute, every ' + everyHourStep + ' hours'
                           : 'Every ' + everyHourStep + ' hours at minute ' + pad2(parseInt(min, 10));
      }
      return min === '*' ? 'Every minute of every hour'
                         : 'Every ' + stepMin + ' minutes of every hour';
    }

    if (time === null) {
      if (month !== '*' || dom !== '*' || dow !== '*') { return e; }
      var m2 = parseInt(min, 10);
      if (everyHourStep !== null) return 'Every ' + everyHourStep + ' hours at minute ' + pad2(m2);
      return m2 === 0 ? 'Every hour, on the hour' : 'Every hour at minute ' + m2;
    }
    if (month !== '*') {
      var mn = monthFullName(month);
      if (mn === null || !/^\d+$/.test(dom) || dow !== '*') { return e; }
      return 'On day ' + parseInt(dom, 10) + ' of ' + mn + ' ' + time;
    }
    if (dom !== '*') {
      if (!/^\d+$/.test(dom) || dow !== '*') { return e; }
      return 'On day ' + parseInt(dom, 10) + ' of every month ' + time;
    }
    if (dow !== '*') {
      var toks = dow.split(','), names = [], i;
      for (i = 0; i < toks.length; i++) {
        var rm = /^(\d+)-(\d+)$/.exec(toks[i]);
        if (rm) {
          var lo = dowFullName(rm[1]), hi = dowFullName(rm[2]);
          if (lo === null || hi === null) { return e; }
          names.push(lo + ' to ' + hi);
          continue;
        }
        var nm = dowFullName(toks[i]);
        if (nm === null) { return e; }
        names.push(nm);
      }
      return 'Every ' + joinWords(names) + ' ' + time;
    }
    return 'Every day ' + time;
  }

  var LOADED = null;      /* the last settings object the backend served */
  var TOKEN_SET = false;  /* a token is stored; its value never reaches the page */
  var DOCKERHUB_TOKEN_SET = false; /* the Docker Hub token is stored; likewise write-only */
  var TOKEN_STATUS = null; /* what GitHub last said about the saved token (api GithubToken::view) */
  var CRON_ACTIVE = null; /* the cron line active on this server */
  var DIRTY_SHOWN = false;/* the "unsaved changes" note is on screen */
  var SAVE_FLOAT = false; /* the save button floats at the viewport foot */
  var FLOAT_WIRED = false;/* the scroll/resize listeners are registered once */

  function esc(s) {
    return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;')
      .replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function get(obj, path) {
    var parts = path.split('.');
    var cur = obj;
    for (var i = 0; i < parts.length; i++) {
      if (cur === null || cur === undefined) { return undefined; }
      cur = cur[parts[i]];
    }
    return cur;
  }

  /* a data-path comes from the page's markup; a key that reaches an object's
     prototype is never a setting */
  function setPath(obj, path, value) {
    var parts = String(path).split('.');
    for (var j = 0; j < parts.length; j++) {
      if (parts[j] === '__proto__' || parts[j] === 'constructor' || parts[j] === 'prototype') { return; }
    }
    var cur = obj;
    for (var i = 0; i < parts.length - 1; i++) {
      if (typeof cur[parts[i]] !== 'object' || cur[parts[i]] === null) { cur[parts[i]] = {}; }
      cur = cur[parts[i]];
    }
    cur[parts[parts.length - 1]] = value;
  }

  /* Dirty state */
  /* "Unsaved changes" means the form differs from the settings last served,
     both sides canonicalised (a legacy cron line, an untrimmed token), so
     restoring every control clears the note. */
  function sortedList(v) {
    var a = $.isArray(v) ? v.slice() : [];
    a.sort();
    return a;
  }

  function canonical(src) {
    var s = $.extend(true, {}, src || {});
    s.version = 1;
    var preset = get(s, 'schedule.preset') || 'weekly';
    if (preset !== 'custom' && preset !== 'off') { setPath(s, 'schedule.cron', PRESETS[preset] || PRESETS.weekly); }
    setPath(s, 'github.token', String(get(s, 'github.token') || '').trim());
    setPath(s, 'dockerhub.token', String(get(s, 'dockerhub.token') || '').trim());
    setPath(s, 'dockerhub.username', String(get(s, 'dockerhub.username') || '').trim());
    setPath(s, 'plugins.ignored', sortedList(get(s, 'plugins.ignored')));
    setPath(s, 'containers.ignored', sortedList(get(s, 'containers.ignored')));
    return s;
  }

  /* order-independent: setPath may add a key the served document lacked */
  function deepEqual(a, b) {
    if (a === b) { return true; }
    if (typeof a !== typeof b) { return false; }
    if (a === null || b === null || typeof a !== 'object') { return false; }
    if ($.isArray(a) !== $.isArray(b)) { return false; }
    var ka = Object.keys(a), kb = Object.keys(b), i;
    if (ka.length !== kb.length) { return false; }
    ka.sort(); kb.sort();
    for (i = 0; i < ka.length; i++) {
      if (ka[i] !== kb[i] || !deepEqual(a[ka[i]], b[kb[i]])) { return false; }
    }
    return true;
  }

  function clearTokenChecked() {
    var root = document.getElementById('threeu-settings');
    var box = root ? root.querySelector('[data-tu-cleartoken]') : null;
    return !!(box && box.checked);
  }

  function clearDockerhubTokenChecked() {
    var root = document.getElementById('threeu-settings');
    var box = root ? root.querySelector('[data-tu-cleardockerhubtoken]') : null;
    return !!(box && box.checked);
  }

  function isDirty() {
    if (LOADED === null) { return false; }
    return clearTokenChecked() || clearDockerhubTokenChecked()
      || !deepEqual(canonical(readForm()), canonical(LOADED));
  }

  /* Cron validation (a client mirror; the backend decides) */
  var MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];
  var DOWS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

  function cronFieldOk(tok, min, max, names) {
    if (tok === '*') { return true; }
    var atoms = tok.split(',');
    for (var i = 0; i < atoms.length; i++) {
      var a = atoms[i];
      if (!/^[0-9A-Za-z*\/\-]+$/.test(a)) { return false; }
      var step = null;
      if (a.indexOf('/') !== -1) {
        var bits = a.split('/');
        if (bits.length !== 2) { return false; }
        a = bits[0];
        step = bits[1];
        if (!/^\d+$/.test(step) || parseInt(step, 10) < 1) { return false; }
      }
      if (a === '*') { continue; }
      var lo = a, hi = null;
      if (a.indexOf('-') !== -1) {
        var r = a.split('-');
        if (r.length !== 2) { return false; }
        lo = r[0]; hi = r[1];
      }
      var check = function (v) {
        if (/^\d+$/.test(v)) {
          var n = parseInt(v, 10);
          return n >= min && n <= max;
        }
        if (names) {
          var low = String(v).toLowerCase().substr(0, 3);
          for (var k = 0; k < names.length; k++) { if (names[k] === low) { return true; } }
        }
        return false;
      };
      if (!check(lo)) { return false; }
      if (hi !== null && !check(hi)) { return false; }
    }
    return true;
  }

  function validCron(expr) {
    var fields = String(expr || '').trim().split(/\s+/);
    if (fields.length !== 5) { return 'must be 5 whitespace-separated fields'; }
    if (!cronFieldOk(fields[0], 0, 59, null)) { return 'minute field out of range (0-59)'; }
    if (!cronFieldOk(fields[1], 0, 23, null)) { return 'hour field out of range (0-23)'; }
    if (!cronFieldOk(fields[2], 1, 31, null)) { return 'day-of-month field out of range (1-31)'; }
    if (!cronFieldOk(fields[3], 1, 12, MONTHS)) { return 'month field out of range (1-12)'; }
    if (!cronFieldOk(fields[4], 0, 7, DOWS)) { return 'day-of-week field out of range (0-7)'; }
    return null;
  }

  /* Form construction */
  function errSpan(path) {
    return '<span class="thu-field-error" data-err="' + esc(path) + '"></span>';
  }

  /* One setting, one grid row: key and hint left, control right. rowHtml()
     takes trusted markup in the hint (the token link);
     row() escapes. */
  function row(key, hint, control) {
    return rowHtml(key, hint ? esc(hint) : '', control);
  }

  function rowHtml(key, hintHtml, control) {
    return '<label data-tu-key="' + esc(key) + '">' + esc(key) +
      (hintHtml ? '<span class="thu-hint">' + hintHtml + '</span>' : '') +
      '</label><div class="thu-field">' + control + '</div>';
  }

  /* What GitHub said about the saved token, under its field: works or not, the
     expiry, and each classic scope 3U does not need. Text from the backend is
     escaped; the state picks the colour. */
  function tokenStatusHtml(v) {
    if (!v || !v.line) { return ''; }
    var icon = { ok: 'fa-check-circle', warn: 'fa-exclamation-triangle', error: 'fa-times-circle' }[v.state] || 'fa-question-circle';
    var cls = { ok: 'thu-ok', warn: 'thu-warn', error: 'thu-err' }[v.state] || '';
    var html = '<div class="thu-token-status" data-tu-tokenstatus="' + esc(v.state) + '">' +
      '<span class="' + cls + '"><i class="fa ' + icon + '"></i> ' + esc(v.line) + '</span>';
    if (v.advice) { html += '<span class="thu-token-note">' + esc(v.advice) + '</span>'; }
    if (v.remind) {
      html += '<span class="thu-token-note">It ends in ' + esc(v.daysLeft) + ' day(s): create a new token and save it here.</span>';
    }
    if (v.scopeWarnings && v.scopeWarnings.length) {
      html += '<span class="thu-warn thu-token-scopes">This token has scopes 3U does not need (<a href="' + GH_SCOPES_DOC +
        '" target="_blank" rel="noopener noreferrer">GitHub\'s scope list</a>):</span><ul class="thu-token-scopes">';
      for (var i = 0; i < v.scopeWarnings.length; i++) { html += '<li>' + esc(v.scopeWarnings[i]) + '</li>'; }
      html += '</ul><span class="thu-token-note">' + esc(v.scopeFix || '') + '</span>';
    }
    return html + '</div>';
  }

  function buildForm() {
    var root = document.getElementById('threeu-settings');
    if (!root) { return; }
    var s = LOADED || {};

    var preset = get(s, 'schedule.preset') || 'weekly';
    var bm = get(s, 'notify.bitmask');
    if (bm === null || bm === undefined) { bm = 5; }
    var html = '';

    html += '<div data-tu-warnings style="display:none"></div>';

    /* Schedule: the one cron line runs `check --auto`, so it drives the
       check and the auto-update phase ---- */
    html += '<fieldset><legend>Schedule</legend><div class="thu-grid">' +
      row('Frequency', 'How often 3U checks for updates.',
        '<input type="hidden" data-path="schedule.cron" value="' +
          esc(effectiveCron(s)) + '">' +
        '<select data-path="schedule.preset" class="thu-inline">' +
        '<option value="off"' + (preset === 'off' ? ' selected' : '') + '>Off</option>' +
        '<option value="hourly"' + (preset === 'hourly' ? ' selected' : '') + '>Hourly</option>' +
        '<option value="daily"' + (preset === 'daily' ? ' selected' : '') + '>Daily</option>' +
        '<option value="weekly"' + (preset === 'weekly' ? ' selected' : '') + '>Weekly</option>' +
        '<option value="monthly"' + (preset === 'monthly' ? ' selected' : '') + '>Monthly</option>' +
        '<option value="custom"' + (preset === 'custom' ? ' selected' : '') + '>Custom</option>' +
        '</select>') +
      cronRowHtml(preset, effectiveCron(s)) +
      '</div></fieldset>';

    /* Auto-update: the two switches and the minimum age each type answers to */
    html += '<fieldset><legend>Auto-updates</legend><div class="thu-grid">' +
      row('Auto-update plugins', '',
        '<label class="thu-check"><input type="checkbox" data-path="autoUpdate.plugins" data-bool="1"' + (get(s, 'autoUpdate.plugins') ? ' checked' : '') + '>Update plugins automatically</label>') +
      row('Auto-update containers', '',
        '<label class="thu-check"><input type="checkbox" data-path="autoUpdate.containers" data-bool="1"' + (get(s, 'autoUpdate.containers') ? ' checked' : '') + '>Update containers automatically</label>') +
      row('Exclude major versions',
        'Disable auto-updates for major version releases (e.g. 2.x → 3.x). This only applies to items which follow semantic versioning.',
        '<label class="thu-check"><input type="checkbox" data-path="autoUpdate.skipMajor" data-bool="1"' + (get(s, 'autoUpdate.skipMajor') ? ' checked' : '') + '>Never auto-update to a new major version</label>') +
      /* box, unit and error on one line (thu-days) */
      row('Plugin minimum release age',
        'The number of days since a plugin\'s release before it can qualify for an auto-update.',
        '<span class="thu-days"><input type="number" class="thu-narrow" min="0" max="365" step="1" data-path="releaseAge.pluginMinDays" value="' + esc(get(s, 'releaseAge.pluginMinDays') || 0) + '">' +
        '<span class="thu-days-unit">day(s)</span>' + errSpan('releaseAge.pluginMinDays') + '</span>') +
      row('Image minimum release age',
        'Same as above.',
        '<span class="thu-days"><input type="number" class="thu-narrow" min="0" max="365" step="1" data-path="releaseAge.imageMinDays" value="' + esc(get(s, 'releaseAge.imageMinDays') || 0) + '">' +
        '<span class="thu-days-unit">day(s)</span>' + errSpan('releaseAge.imageMinDays') + '</span>') +
      '</div>' +
      '</fieldset>';

    /* Notifications */
    html += '<fieldset><legend>Notifications</legend><div class="thu-grid">' +
      row('Events', '',
        '<div class="thu-checks">' +
        '<label class="thu-check"><input type="checkbox" data-path="notify.enabled" data-bool="1"' + (get(s, 'notify.enabled') ? ' checked' : '') + '>Notify me about new updates</label>' +
        '</div>') +
      deliverRowHtml(!!get(s, 'notify.enabled'), bm) +
      row('Test notification', '',
        '<button type="button" class="thu-btn" data-tu-testnotify><i class="fa fa-bell-o"></i> Send test notification</button>') +
      '</div>' +
      '</fieldset>';

    /* API Tokens (both are optional, both write-only). */
    html += '<fieldset><legend>API Tokens</legend><div class="thu-grid thu-grid-tokens">' +
      rowHtml('Docker Hub Username', '',
        /* the username is visible (not write-only); only the token is masked */
        '<input type="text" autocomplete="off" class="thu-token" data-path="dockerhub.username"' +
        ' value="' + esc(get(s, 'dockerhub.username') || '') + '" placeholder="your Docker Hub username">' +
        errSpan('dockerhub.username')) +
      rowHtml('Docker Hub Token',
        'Docker Hub limits unauthenticated clients to <a href="' + DOCKER_PULLS_DOC + '" target="_blank" rel="noopener noreferrer">100 requests per 6 hours</a>.' +
        ' To generate a token, go to Docker Hub > Account Settings > Personal access tokens > Generate new token (default settings).',
        '<input type="password" autocomplete="off" class="thu-token" data-path="dockerhub.token" value=""' +
        ' placeholder="' + (DOCKERHUB_TOKEN_SET ? TOKEN_MASK : 'optional: raises the pull rate limit') + '">' +
        (DOCKERHUB_TOKEN_SET ? ' <label class="thu-cleartoken"><input type="checkbox" data-tu-cleardockerhubtoken>Remove the saved token</label>' : '') +
        errSpan('dockerhub.token')) +
      rowHtml('GitHub Token',
        'GitHub limits unauthenticated clients to <a href="' + GH_RATE_DOC + '" target="_blank" rel="noopener noreferrer">60 requests per hour</a>.' +
        ' To generate a token, go to GitHub > Settings > Developer Settings > Personal access tokens > Fine-grained tokens > Generate new token (default settings),' +
        ' or open <a href="' + GH_NEW_TOKEN + '" target="_blank" rel="noopener noreferrer">a new token with the name and a 366-day expiry filled in</a>.' +
        ' It needs no permissions: release notes are public, and <a href="' + GH_PAT_DOC + '" target="_blank" rel="noopener noreferrer">every token can read public repositories</a>.' +
        ' With a classic token, tick no scopes: public_repo is not needed and grants write access to your public repositories.' +
        ' A token expires after 30 days unless you pick another length; after that 3U reads release notes without it, at 60 an hour, until you save a new one.',
        /* write-only: the field starts empty and empty keeps the stored token; a
           stored token shows the mask */
        '<input type="password" autocomplete="off" class="thu-token" data-path="github.token" value=""' +
        ' placeholder="' + (TOKEN_SET ? TOKEN_MASK : 'optional: raises the API rate limit') + '">' +
        (TOKEN_SET ? ' <label class="thu-cleartoken"><input type="checkbox" data-tu-cleartoken>Remove the saved token</label>' : '') +
        errSpan('github.token') +
        /* GitHub's answer about the saved token; a save that changes only the
           answer redraws this slot, not the form */
        (TOKEN_SET ? '<div data-tu-tokenstatus-slot>' + tokenStatusHtml(TOKEN_STATUS) + '</div>' : '')) +
      row('GitHub token reminder',
        'Remind me when this much of the token\'s time is left. A share of its lifetime, because a fixed number of days is too late for a year-long token and too early for a week-long one:' +
        ' 10% is about 37 days before a 366-day token ends and 3 days before a 30-day one, never less than 1 day.' +
        ' The reminder is one Unraid notification when notifications are on, and a banner on the 3U page either way.',
        '<span class="thu-days"><input type="number" class="thu-narrow" min="1" max="50" step="1" data-path="github.remindPercent" value="' + esc(get(s, 'github.remindPercent') || 10) + '">' +
        '<span class="thu-days-unit">% of its lifetime left</span>' + errSpan('github.remindPercent') + '</span>') +
      '</div></fieldset>';

    /* Actions: Save at the page foot like the
       tabs' Update selected; the unsaved-changes note travels with the button ---- */
    html += '<div class="threeu-footbar threeu-savebar" id="threeu-savebar">' +
      '<div class="thu-savefloat">' +
      '<button type="button" class="thu-btn thu-btn-primary thu-save-settings" data-tu-save><i class="fa fa-check"></i> Save settings</button>' +
      '<span data-tu-savemsg class="threeu-sub"></span>' +
      '</div>' +
      '</div>';

    root.innerHTML = html;
    wireForm(root);
    syncSaveFloat();
  }

  function effectiveCron(s) {
    var preset = get(s, 'schedule.preset') || 'weekly';
    if (preset === 'custom' || preset === 'off') { return get(s, 'schedule.cron') || ''; }
    return PRESETS[preset] || PRESETS.weekly;
  }

  /* Read the form back into a full settings object */
  function readForm() {
    var root = document.getElementById('threeu-settings');
    var s = $.extend(true, {}, LOADED || {}); /* preserve unknown keys */
    s.version = 1;
    $('[data-path]', root).each(function () {
      var path = $(this).attr('data-path');
      var val;
      if (this.type === 'checkbox') {
        val = ($(this).attr('data-bool') === '1') ? this.checked : (this.checked ? 1 : 0);
      } else if (this.type === 'radio') {
        if (!this.checked) { return; }
        val = this.value;
      } else if (this.type === 'number') {
        val = this.value === '' ? null : parseInt(this.value, 10);
      } else {
        val = this.value;
      }
      setPath(s, path, val);
    });
    var bm = 0;
    $('[data-tu-bit]:checked', root).each(function () { bm |= parseInt($(this).attr('data-tu-bit'), 10); });
    setPath(s, 'notify.bitmask', bm);
    /* schedule: presets own the cron line; off keeps the last line to resume */
    var preset = get(s, 'schedule.preset');
    if (preset !== 'custom' && preset !== 'off') { setPath(s, 'schedule.cron', PRESETS[preset] || PRESETS.weekly); }
    /* a pasted token often carries whitespace; a header cannot */
    setPath(s, 'github.token', String(get(s, 'github.token') || '').trim());
    setPath(s, 'dockerhub.token', String(get(s, 'dockerhub.token') || '').trim());
    setPath(s, 'dockerhub.username', String(get(s, 'dockerhub.username') || '').trim());
    return s;
  }

  /* Client-side validation (the backend decides) */
  function validate(s) {
    var errs = {};
    var presets = ['hourly', 'daily', 'weekly', 'monthly', 'custom', 'off'];
    if (presets.indexOf(get(s, 'schedule.preset')) === -1) { errs['schedule.preset'] = 'invalid preset'; }
    if (get(s, 'schedule.preset') === 'custom') {
      var why = validCron(get(s, 'schedule.cron'));
      if (why) { errs['schedule.cron'] = 'invalid expression: ' + why; }
    }
    var bm = get(s, 'notify.bitmask');
    if (bm === null || isNaN(bm) || bm < 0 || bm > 7) { errs['notify.bitmask'] = 'must be 0-7'; }
    var agePaths = ['releaseAge.pluginMinDays', 'releaseAge.imageMinDays'];
    for (var a = 0; a < agePaths.length; a++) {
      var md = get(s, agePaths[a]);
      if (md === null || isNaN(md) || md < 0 || md > 365) { errs[agePaths[a]] = 'must be 0-365'; }
    }
    var rp = get(s, 'github.remindPercent');
    if (rp === null || isNaN(rp) || rp < 1 || rp > 50) { errs['github.remindPercent'] = 'must be 1-50'; }
    if (s.version !== 1) { errs['version'] = 'unsupported settings version'; }
    return errs;
  }

  function showErrors(errs) {
    var root = document.getElementById('threeu-settings');
    $('[data-err]', root).each(function () { this.innerHTML = ''; });
    $('[data-path]', root).removeClass('thu-bad');
    var count = 0, path;
    for (path in errs) {
      if (!errs.hasOwnProperty(path)) { continue; }
      count++;
      $('[data-err="' + path + '"]', root).each(function () { this.innerHTML = '<i class="fa fa-exclamation-circle"></i> ' + esc(errs[path]); });
      $('[data-path="' + path + '"]', root).addClass('thu-bad');
    }
    return count;
  }

  function saveMsg(html, cls) {
    var el = document.getElementById('threeu-settings');
    var box = el ? el.querySelector('[data-tu-savemsg]') : null;
    if (box) { box.innerHTML = html || ''; box.className = 'threeu-sub ' + (cls || ''); }
  }

  /* The save button and the viewport */
  /* While the form has an unsaved change, Save behaves like the tabs' Update
     selected: fixed at the screen bottom while the bar is off screen, docked in
     it otherwise. Derived on every change and scroll. */
  function syncSaveFloat() {
    var bar = document.getElementById('threeu-savebar');
    if (!bar) { return; }
    var viewH = (typeof window.innerHeight === 'number') ? window.innerHeight : 0;
    var rect = (typeof bar.getBoundingClientRect === 'function')
      ? bar.getBoundingClientRect() : null;
    var top = rect ? rect.top : Number.MAX_VALUE;
    var atBottom = top <= viewH;
    var float = isDirty() && !atBottom;
    /* centred on the bar, not the viewport; the inline left is CLEARED on
       docking (a positioned box would honour it), and re-asserted each call
       because buildForm rebuilds the box */
    var box = bar.getElementsByClassName('thu-savefloat')[0];
    if (box && box.style) {
      if (float && rect && typeof rect.left === 'number' && typeof rect.width === 'number') {
        var cx = String(Math.round(rect.left + rect.width / 2)) + 'px';
        if (box.style.left !== cx) { box.style.left = cx; }
      } else if (!float && box.style.left) {
        box.style.left = '';
      }
    }
    if (float === SAVE_FLOAT) { return; }
    SAVE_FLOAT = float;
    var cls = ' ' + String(bar.className || '') + ' ';
    if (float && cls.indexOf(' thu-footbar-float ') < 0) {
      bar.className = (bar.className ? bar.className + ' ' : '') + 'thu-footbar-float';
    } else if (!float) {
      bar.className = cls.replace(' thu-footbar-float ', ' ').replace(/^\s+|\s+$/g, '');
    }
  }

  /* re-decided on scroll and resize */
  function watchSaveFloat() {
    if (FLOAT_WIRED || typeof window.addEventListener !== 'function') { return; }
    FLOAT_WIRED = true;
    window.addEventListener('scroll', syncSaveFloat, false);
    window.addEventListener('resize', syncSaveFloat, false);
  }

  /* Wiring */
  function setPageDirty(d) {
    if (window.ThreeU && typeof window.ThreeU.setSettingsDirty === 'function') {
      window.ThreeU.setSettingsDirty(!!d);
    }
  }

  /* the note follows the real difference: restoring every control clears it */
  function markDirty() {
    var dirty = isDirty();
    setPageDirty(dirty);
    if (dirty) {
      DIRTY_SHOWN = true;
      saveMsg('<i class="fa fa-pencil"></i> unsaved changes', 'thu-warn');
    } else if (DIRTY_SHOWN) {
      DIRTY_SHOWN = false;
      saveMsg('', '');
    }
    syncSaveFloat();
  }

  /* the Events switch shows or hides the Deliver via row (both cells) */
  function syncNotifySection(root) {
    var scope = root || document.getElementById('threeu-settings');
    if (!scope) { return; }
    /* the live checkbox: the form value helper has no checked state */
    var el = scope.querySelector('[data-path="notify.enabled"]');
    var on = el ? !!el.checked : true;
    var key = $('[data-tu-deliverkey]', scope);
    var cell = $('[data-tu-delivercell]', scope);
    if (on) { key.removeAttr('hidden'); cell.removeAttr('hidden'); }
    else { key.attr('hidden', 'hidden'); cell.attr('hidden', 'hidden'); }
  }

  /* entering Custom from a preset seeds the daily line, not the last preset's */
  var LAST_PRESET = null;

  function syncCronSection(root) {
    var scope = root || document.getElementById('threeu-settings');
    if (!scope) { return; }
    var preset = $('[data-path="schedule.preset"]', scope).val() || 'daily';
    var input = $('[data-path="schedule.cron"]', scope);
    var off = preset === 'off';
    var line = (preset === 'custom' || off) ? String(input.val() || DEFAULT_CUSTOM)
                                           : (PRESETS[preset] || PRESETS.daily);
    if (!off && preset !== 'custom') { input.val(line); }
    var box = scope.querySelector('[data-tu-cronboxes]');
    if (box) { box.innerHTML = cronBoxesHtml(line, preset === 'custom'); }
    /* the schedule row hides while the schedule is off */
    var key = $('[data-tu-cronkey]', scope);
    var cell = $('[data-tu-croncell]', scope);
    if (off) { key.attr('hidden', 'hidden'); cell.attr('hidden', 'hidden'); }
    else { key.removeAttr('hidden'); cell.removeAttr('hidden'); }
    LAST_PRESET = preset;
  }

  /* a box edit reassembles the line and switches the picker to Custom */
  function syncCronFromBoxes(root) {
    var input = $('[data-path="schedule.cron"]', root);
    var parts = cronParts(input.val());
    $('[data-tu-cronfield]', root).each(function () {
      var i = parseInt($(this).attr('data-tu-cronfield'), 10);
      if (isNaN(i) || i < 0 || i > 4) { return; }
      parts[i] = String(this.value || '').trim() || '*';
    });
    var presetEl = $('[data-path="schedule.preset"]', root);
    if (presetEl.val() !== 'custom') { presetEl.val('custom'); }
    input.val(parts.join(' '));
    $('[data-err="schedule.cron"]', root).each(function () { this.innerHTML = ''; });
    markDirty();
    LAST_PRESET = 'custom';
  }

  function wireForm(root) {
    $(root).off('change.threeu keyup.threeu click.threeu');
    $(root).on('change.threeu keyup.threeu', '[data-path],[data-tu-bit],[data-tu-cleartoken]', function () {
      var path = $(this).attr('data-path');
      if (path) {
        $('[data-err="' + path + '"]', root).each(function () { this.innerHTML = ''; });
      }
      markDirty();
    });
    $(root).on('change.threeu input.threeu keyup.threeu', '[data-tu-cronfield]', function () {
      syncCronFromBoxes(root);
    });
    $(root).on('change.threeu click.threeu', '[data-path="notify.enabled"]', function () {
      syncNotifySection(root);
      markDirty();
    });
    /* entering Custom seeds the daily line; leaving it restores the preset's */
    $(root).on('change.threeu', '[data-path="schedule.preset"]', function () {
      var next = String($(this).val() || 'daily');
      if (next === 'custom' && LAST_PRESET !== 'custom') {
        $('[data-path="schedule.cron"]', root).val(DEFAULT_CUSTOM);
      }
      syncCronSection(root);
      markDirty();
    });
    $('[data-tu-save]', root).off('click').on('click', function () { doSave(); return false; });
    $('[data-tu-testnotify]', root).off('click').on('click', function () { doTestNotify(); return false; });
    syncCronSection(root);
    syncNotifySection(root);
  }

  /* Actions */
  function doSave() {
    var root = document.getElementById('threeu-settings');
    var s = readForm();
    var errs = validate(s);
    if (showErrors(errs) > 0) {
      saveMsg('<i class="fa fa-exclamation-circle"></i> fix the highlighted fields', 'thu-warn');
      return;
    }
    saveMsg('<i class="fa fa-hourglass-half"></i> saving\u2026', '');
    var clear = clearTokenChecked();
    var clearDh = clearDockerhubTokenChecked();
    if (window.ThreeU) { window.ThreeU.settings.save(s, { clearToken: clear, clearDockerhubToken: clearDh })
      .done(function (data) {
        var wasSet = TOKEN_SET;
        var wasDhSet = DOCKERHUB_TOKEN_SET;
        TOKEN_SET = (data && typeof data.tokenSet === 'boolean') ? data.tokenSet
          : (!clear && (TOKEN_SET || get(s, 'github.token') !== ''));
        DOCKERHUB_TOKEN_SET = (data && typeof data.dockerhubTokenSet === 'boolean') ? data.dockerhubTokenSet
          : (!clearDh && (DOCKERHUB_TOKEN_SET || get(s, 'dockerhub.token') !== ''));
        var statusChanged = JSON.stringify(TOKEN_STATUS) !== JSON.stringify((data && data.tokenStatus) || null);
        TOKEN_STATUS = (data && data.tokenStatus) || null;
        /* the typed token went to the server, not into page state */
        LOADED = $.extend(true, {}, s);
        setPath(LOADED, 'github.token', '');
        setPath(LOADED, 'dockerhub.token', '');
        CRON_ACTIVE = (data && data.cronActive) ? data.cronActive : effectiveCron(s);
        /* a token that came or went rebuilds the form; otherwise only the field
           empties, and a new answer about the token redraws its slot alone, so an
           edit made while the save was in flight stays on the page */
        if (wasSet !== TOKEN_SET || wasDhSet !== DOCKERHUB_TOKEN_SET) { buildForm(); root = document.getElementById('threeu-settings'); }
        else {
          $('[data-path="github.token"]', root).val('');
          $('[data-path="dockerhub.token"]', root).val('');
          if (statusChanged) { $('[data-tu-tokenstatus-slot]', root).html(tokenStatusHtml(TOKEN_STATUS)); }
        }
        DIRTY_SHOWN = false;
        setPageDirty(false);
        syncSaveFloat();
        /* redraw the boxes from what the server took */
        syncCronSection(root);
        saveMsg(savedHtml(data), 'thu-ok');
        if (window.ThreeU && typeof window.ThreeU.refresh === 'function') { window.ThreeU.refresh(); }
      })
      .fail(function (err) {
        if (err && err.fields) { showErrors(err.fields); }
        saveMsg('<i class="fa fa-exclamation-circle"></i> ' + esc((err && err.message) || 'save rejected'), 'thu-warn');
      });
    }
  }

  /* "saved", and when a new GitHub token was tried, GitHub's answer: works with
     its expiry, or rejected, or not reachable (the settings are saved either way) */
  function savedHtml(data) {
    var html = '<i class="fa fa-check thu-ok"></i> saved';
    var v = data && data.tokenChecked ? data.tokenStatus : null;
    if (v && v.line) {
      var cls = { ok: 'thu-ok', warn: 'thu-warn', error: 'thu-err' }[v.state] || '';
      html += '. <span class="' + cls + '">' + esc(v.line) + '</span>';
      if (v.scopeWarnings && v.scopeWarnings.length) {
        html += ' <span class="thu-warn">Scopes 3U does not need: ' + esc(v.scopeWarnings.length) + ' (listed under the field).</span>';
      }
    }
    return html;
  }

  /* exit 0 means the notification was created; anything else (127: no notify
     script) means it was not, and the page says so */
  function testNotificationFeedback(data) {
    var code = (data && typeof data.exitCode === 'number' && isFinite(data.exitCode)) ? data.exitCode : 0;
    if (data && data.sent === true) {
      return { cls: 'thu-ok',
        html: '<i class="fa fa-bell-o thu-ok"></i> Test notification sent. Check the Unraid notification bell.' };
    }
    var why = code === 0 ? 'the notify script reported no notification' : 'notify script exit ' + code;
    return { cls: 'thu-warn',
      html: '<i class="fa fa-exclamation-circle"></i> the test notification was not sent (' + esc(why) + ')' };
  }

  function doTestNotify() {
    var root = document.getElementById('threeu-settings');
    var btn = $('[data-tu-testnotify]', root);
    btn.attr('disabled', 'disabled');
    if (!window.ThreeU || typeof window.ThreeU.notifyTest !== 'function') {
      saveMsg('<i class="fa fa-exclamation-circle"></i> the notification API is unavailable', 'thu-warn');
      btn.removeAttr('disabled');
      return;
    }
    window.ThreeU.notifyTest()
      .done(function (data) {
        var fb = testNotificationFeedback(data);
        saveMsg(fb.html, fb.cls);
      })
      .fail(function (err) {
        saveMsg('<i class="fa fa-exclamation-circle"></i> test notification failed: ' + esc((err && err.message) || 'unknown error'), 'thu-warn');
      })
      .always(function () { btn.removeAttr('disabled'); });
  }

  function showWarnings(list) {
    var box = document.querySelector('#threeu-settings [data-tu-warnings]');
    if (!box) { return; }
    if (!list || !list.length) { box.style.display = 'none'; box.innerHTML = ''; return; }
    var html = '<div class="threeu-banner"><i class="fa fa-info-circle"></i><div class="thu-banner-text"><b>Settings notes</b><ul style="margin:4px 0 0 16px">';
    for (var i = 0; i < list.length; i++) { html += '<li>' + esc(list[i]) + '</li>'; }
    html += '</ul></div></div>';
    box.innerHTML = html;
    box.style.display = '';
  }

  function settingsError(err) {
    var root = document.getElementById('threeu-settings');
    if (!root) { return; }
    var msg = (err && err.message) ? String(err.message) : 'The 3U backend did not answer.';
    root.innerHTML =
      '<div class="threeu-banner thu-banner-error">' +
      '<i class="fa fa-exclamation-triangle"></i>' +
      '<div class="thu-banner-text"><b>Could not load settings.</b> ' + esc(msg) + '</div>' +
      '<div class="thu-banner-actions">' +
      '<button type="button" class="thu-btn thu-btn-sm" id="threeu-settings-retry">Retry</button>' +
      '</div></div>';
    var btn = document.getElementById('threeu-settings-retry');
    if (btn) {
      $(btn).off('click').on('click', function () {
        root.innerHTML = '<div class="threeu-skeleton">Loading settings…</div>';
        init();
        return false;
      });
    }
  }

  /* Init + status hook */
  function init() {
    if (!window.ThreeU) { setTimeout(init, 50); return; }
    watchSaveFloat();
    window.ThreeU.settings.get().done(function (data) {
      LOADED = (data && data.settings) || {};
      TOKEN_SET = !!(data && data.tokenSet);
      DOCKERHUB_TOKEN_SET = !!(data && data.dockerhubTokenSet);
      TOKEN_STATUS = (data && data.tokenStatus) || null;
      CRON_ACTIVE = (data && data.cronActive) ? data.cronActive : null;
      DIRTY_SHOWN = false;
      if (data && data.defaults) { }
      buildForm();
      showWarnings(data && data.warnings);
    }).fail(function (err) {
      /* never leave the skeleton spinning: Retry re-runs the whole load */
      settingsError(err);
    });
  }

  window.ThreeUSettings = {
    /* pure helpers for the node harness (tests/js/settings-test.js) */
    presets: PRESETS,
    defaultCustom: DEFAULT_CUSTOM,
    describeCron: describeCron,
    cronParts: cronParts,
    cronBoxesHtml: cronBoxesHtml,
    cronRowHtml: cronRowHtml,
    deliverRowHtml: deliverRowHtml,
    syncCronSection: syncCronSection,
    syncNotifySection: syncNotifySection,
    canonical: canonical,
    isDirty: isDirty,
    testNotificationFeedback: testNotificationFeedback,
    tokenStatusHtml: tokenStatusHtml,
    savedHtml: savedHtml,
    _init: init
  };

  if (typeof $ === 'function') {
    $(function () { init(); });
  } else if (document.readyState === 'complete') {
    setTimeout(init, 0);
  } else {
    document.addEventListener('DOMContentLoaded', function () { setTimeout(init, 0); });
  }
})(typeof window.jQuery === 'function' ? window.jQuery : null);
