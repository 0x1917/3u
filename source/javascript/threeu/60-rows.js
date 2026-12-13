  /* Rows + renderers */
  function rowsFor(type) {
    if (!state.status) { return []; }
    var key = (type === 'plugins') ? 'plugins' : 'containers';
    var rows = state.status[key];
    return $.isArray(rows) ? rows : [];
  }

  function nounOf(type) { return (type === 'plugins') ? 'plugins' : 'containers'; }

  /* The default view lists rows with a valid update; the picker switches to
     errors, ignored or every row. Ignoring is ADDITIVE: an ignored failing row
     is still an error. Only Updates drops ignored rows. */
  /* one filter per pill status; `updates` and `all` always shown, the rest only
     while a row of that kind exists (offersView) */
  var VIEWS = ['updates', 'notoffered', 'nosource', 'errors', 'ignored', 'ineligible',
               'all'];
  function rowsForView(rows, view) {
    if (view === 'all' || VIEWS.indexOf(view) < 0) { return rows.slice(0); }
    var out = [], i;
    for (i = 0; i < rows.length; i++) {
      if (view === 'updates') {
        /* every row with an update, Compose rows included, unless it is ignored */
        if (rows[i].available && !rows[i].ignored) { out.push(rows[i]); }
      } else if (view === 'errors') {
        /* every error, ignored or not */
        if (rows[i].error) { out.push(rows[i]); }
      } else if (view === 'notoffered') {
        /* an update nothing flags and nothing holds */
        if (rows[i].available && !rows[i].error && !rows[i].flagged
            && !rows[i].heldReason) { out.push(rows[i]); }
      } else if (view === 'nosource') {
        if (!rows[i].available && !rows[i].error && rows[i].upstreamVersion === null) {
          out.push(rows[i]);
        }
      } else if (view === 'ineligible') {
        if (rows[i].manager === 'composeman') { out.push(rows[i]); }
      } else if (rows[i].ignored) {
        out.push(rows[i]);
      }
    }
    return out;
  }

  function visibleRows(type) {
    return rowsForView(rowsFor(type), state.view[type]);
  }

  /* Updates and All always; any other filter only while it has rows */
  var VIEW_SPINE = ['updates', 'all'];
  function offersView(view, counts) {
    return VIEWS.indexOf(view) >= 0 && (VIEW_SPINE.indexOf(view) >= 0 || counts[view] > 0);
  }

  /* the count beside each option, from rowsForView, so it matches the list it opens */
  function viewCounts(type) {
    var rows = rowsFor(type);
    var out = {};
    for (var i = 0; i < VIEWS.length; i++) {
      out[VIEWS[i]] = rowsForView(rows, VIEWS[i]).length;
    }
    return out;
  }

  /* Write each option as "<label> (n)", keeping the .page's own label in
     data-thu-view-label. An empty filter is REMOVED from the <select>, not
     hidden (a hidden option stays in the accessibility tree), and put back in
     markup order when its rows return. */
  function paintViewOptions(picker, counts) {
    if (!picker || !picker.options) { return; }
    var all = picker.__threeuViewOptions;
    if (!all) {
      all = picker.__threeuViewOptions = [];
      for (var n = 0; n < picker.options.length; n++) { all.push(picker.options[n]); }
    }
    var shown = [], i, opt, view;
    for (i = 0; i < all.length; i++) {
      opt = all[i];
      view = opt.value;
      if (VIEWS.indexOf(view) < 0 || counts[view] === undefined) { continue; }
      var base = opt.getAttribute('data-thu-view-label');
      if (!base) {
        base = String(opt.textContent || opt.text || '').replace(/\s*\(\d+\)\s*$/, '');
        opt.setAttribute('data-thu-view-label', base);
      }
      var text = base + ' (' + counts[view] + ')';
      opt.textContent = text;
      opt.text = text;
      if (offersView(view, counts)) { shown.push(opt); }
    }
    syncViewOptions(picker, shown);
  }

  /* untouched when already right, so a poll never rebuilds an open menu */
  function syncViewOptions(picker, shown) {
    var cur = picker.options, i;
    if (cur.length === shown.length) {
      var same = true;
      for (i = 0; i < shown.length; i++) { if (cur[i] !== shown[i]) { same = false; break; } }
      if (same) { return; }
    }
    while (cur.length) { picker.removeChild(cur[0]); }
    for (i = 0; i < shown.length; i++) { picker.appendChild(shown[i]); }
  }

  /* the row's link: a container's WebUI, a plugin's `launch` page, or null */
  /* only http(s) or a site-root path reaches href: esc() does not stop javascript: or data: */
  function safeUrl(u) {
    u = String(u == null ? '' : u).trim();
    if (u === '') return null;
    if (u.charAt(0) === '/') return u;
    if (/^https?:\/\//i.test(u)) return u;
    return null;
  }

  function rowLink(row, type) {
    if (type === 'containers') { return safeUrl(row.webui); }
    return safeUrl(row.launchUrl);
  }

  /* `owner/repo` for a GitHub or Codeberg URL, else null */
  function repoSlug(url) {
    var m = /^https?:\/\/(?:www\.)?(?:github\.com|codeberg\.org)\/([^\/?#]+)\/([^\/?#]+)/i.exec(String(url || ''));
    if (!m) { return null; }
    return m[1] + '/' + m[2].replace(/\.git$/i, '');
  }

  /* the forge a repository URL is on, for the words around it */
  function forgeName(url) {
    return /^https?:\/\/(?:www\.)?codeberg\.org\//i.test(String(url || '')) ? 'Codeberg' : 'GitHub';
  }

  /* a plugin's subtext is its repository path, never the full URL or the author first */
  function pluginSubtext(row) {
    var slug = repoSlug(row.repoUrl);
    if (slug) { return esc(slug); }
    return row.id ? esc(row.id) : nilSpan();
  }

  function iconCell(row, type) {
    var icon = iconMarkup(row.icon, type === 'plugins' ? 'puzzle-piece' : 'cube');
    /* a container's image, a plugin's repo path, else the placeholder */
    var sub;
    if (type === 'containers') {
      sub = cell(row.image, 'thu-mono');
    } else {
      sub = pluginSubtext(row);
    }
    /* the icon is the link, and names its destination for screen readers and the hover */
    var href = rowLink(row, type);
    if (href) {
      var what = (type === 'containers' ? 'Open the WebUI for ' : 'Open the plugin page for ') +
        String(row.name || row.id);
      icon = '<a class="thu-iconlink" href="' + esc(href) + '" target="_blank" rel="noreferrer"' +
        ' title="' + esc(what) + '" aria-label="' + esc(what) + '">' + icon + '</a>';
    }
    /* an entry with an update on offer reads its name in red */
    var label = esc(row.name || row.id);
    var labelCls = 'thu-label' + (row.available ? ' thu-update-name' : '');
    return '<div class="thu-name">' + icon + '<div style="min-width:0">' +
      '<span class="' + labelCls + '">' + label + '</span>' +
      '<span class="thu-sub">' + sub + '</span></div></div>';
  }

  /* one icon vocabulary for both tabs: an image path, an `icon-<x>` Unraid
     glyph, or a Font Awesome name; else the caller's generic glyph */
  function iconMarkup(icon, defaultFa) {
    var v = String(icon == null ? '' : icon).trim();
    if (!v) { return '<i class="fa fa-' + defaultFa + '"></i>'; }
    if (v.charAt(0) === '/' || /^(?:https?:)?\/\//i.test(v)) {
      return '<img src="' + esc(v) + '" alt="" onerror="this.remove()">';
    }
    if (v.slice(0, 5) === 'icon-') { return '<i class="' + esc(v) + '"></i>'; }
    return '<i class="fa fa-' + esc(v.replace(/^fa-/, '')) + '"></i>';
  }

  /* `docker` and `codeberg` are the marks above; an unknown id falls back to the cube, never reaching markup */
  var REGISTRY_GLYPHS = ['github', 'cubes', 'cube'];
  var REGISTRY_MARKS = { docker: DOCKER_WHALE, codeberg: CODEBERG_MARK };

  function registryGlyph(glyph) {
    if (Object.prototype.hasOwnProperty.call(REGISTRY_MARKS, glyph)) {
      return '<svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor" aria-hidden="true" focusable="false"><path d="' + REGISTRY_MARKS[glyph] + '"/></svg>';
    }
    return '<i class="fa fa-' + (REGISTRY_GLYPHS.indexOf(glyph) >= 0 ? glyph : 'cube') + '"></i>';
  }

  function actionCell(row, type) {
    /* fixed-width slots keep every row's controls in the same columns */
    var links = '';
    /* the repository button leads the row */
    var repo = row.repoUrl || null;
    if (repo) {
      /* Font Awesome has no Codeberg mark: a Codeberg repo gets the git glyph */
      var repoGlyph = forgeName(repo) === 'Codeberg' ? 'git' : 'github';
      links += '<button type="button" class="thu-iconbtn" data-tu-open="' + esc(repo) + '" title="Repository: open the project page"><i class="fa fa-' + repoGlyph + '"></i></button>';
    }
    /* the registry the image is pulled from (resolved in api.php); no fallback link */
    var reg = row.registryLink || null;
    if (reg && reg.url) {
      links += '<button type="button" class="thu-iconbtn" data-tu-open="' + esc(reg.url) + '" title="' + esc(reg.title || 'Registry: open the image page') + '">' + registryGlyph(reg.glyph) + '</button>';
    }
    /* always present, so every row stays aligned */
    links += row.ignored
      ? '<button type="button" class="thu-iconbtn thu-ignore-on" data-tu-ig="' + esc(type) + '" data-tu-id="' + esc(row.id) + '" data-tu-ignored="1" title="Un-ignore: include this item in the update list again"><i class="fa fa-undo"></i></button>'
      : '<button type="button" class="thu-iconbtn" data-tu-ig="' + esc(type) + '" data-tu-id="' + esc(row.id) + '" data-tu-ignored="0" title="Ignore: exclude this item from the update list and from auto-update"><i class="fa fa-ban"></i></button>';
    /* the cloud-download glyph: "install the newer release", not "fetch a copy" */
    var main;
    var errWhy = row.error ? errorExplain(row) : null;
    if (errWhy) {
      main = '<button type="button" class="thu-btn thu-btn-sm thu-updbtn" disabled title="' + esc(errWhy) + '"><i class="fa fa-cloud-download"></i></button>';
    } else if (row.ignored) {
      main = '<button type="button" class="thu-btn thu-btn-sm thu-updbtn" disabled title="Ignored: un-ignore this item to update it"><i class="fa fa-cloud-download"></i></button>';
    } else if (unverifiable(row, type)) {
      /* cannot check: the same sentence the pill carries */
      main = '<button type="button" class="thu-btn thu-btn-sm thu-updbtn" disabled title="' + esc(unverifiable(row, type).help) + '"><i class="fa fa-cloud-download"></i></button>';
    } else if (row.scheme === 'pinned' && !row.available) {
      /* a pinned tag cannot be retagged: the control is disabled, the reason in the tooltip */
      main = '<button type="button" class="thu-btn thu-btn-sm thu-updbtn" disabled title="Pinned tag: change the tag where the container is defined to update it"><i class="fa fa-cloud-download"></i></button>';
    } else if (row.available && row.actionable && busyRun()) {
      /* a run owns every update control; only the row the runner is on spins */
      if (updatingNow[row.id]) {
        main = '<button type="button" class="thu-btn thu-btn-sm thu-updbtn thu-updating" disabled title="Update in progress"><i class="fa fa-refresh thu-spin"></i></button>';
      } else {
        main = '<button type="button" class="thu-btn thu-btn-sm thu-updbtn thu-blocked" disabled title="A 3U operation is in progress"><i class="fa fa-cloud-download"></i></button>';
      }
    } else if (row.available && row.actionable) {
      main = '<button type="button" class="thu-btn thu-btn-sm thu-updbtn" data-tu-up="' + esc(type) + '" data-tu-id="' + esc(row.id) + '" title="Update ' + esc(row.name || row.id) + '"><i class="fa fa-cloud-download"></i></button>';
    } else if (!row.actionable) {
      main = '<button type="button" class="thu-btn thu-btn-sm thu-updbtn" disabled title="Not updatable by 3U (no Unraid template)"><i class="fa fa-cloud-download"></i></button>';
    } else {
      main = '<button type="button" class="thu-btn thu-btn-sm thu-updbtn" disabled title="No update available"><i class="fa fa-cloud-download"></i></button>';
    }
    return '<span class="thu-act-links">' + links + '</span>' +
      '<span class="thu-act-main">' + main + '</span>';
  }

  function ageCell(row) {
    var age = fmt.age(row.ageDays, row.ageHours);
    if (missing(age)) {
      /* never empty: no date says so */
      return '<span class="thu-age" title="3U has no release date for this version">?</span>';
    }
    /* the hover says what "3d" measures for this row */
    return '<span class="thu-age" title="' + esc(ageTitle(row)) + '">' + esc(age) + '</span>';
  }

  function ageTitle(row) {
    /* the release's age, or how long 3U has advertised an undated update */
    var seen = row.ageSource === 'seen';
    var days = Math.max(0, Math.floor(Number(row.ageDays)));
    var n, unit;
    if (days > 0) { n = days; unit = 'day'; }
    else {
      var hours = Number(row.ageHours);
      if (isNaN(hours) || hours < 1) {
        return seen ? 'This update became available less than an hour ago'
                    : 'This version was released less than an hour ago';
      }
      n = Math.floor(hours); unit = 'hour';
    }
    var span = n + ' ' + unit + (n === 1 ? '' : 's');
    return seen ? 'This update has been available for ' + span
                : 'This version was released ' + span + ' ago';
  }

  /* the state lives in state.selection, never the DOM: every repaint rebuilds the rows */
  function selectCell(row, type) {
    var can = selectableRow(row);
    var on = can && !!(state.selection[type] || {})[row.id];
    /* no update to apply: a disabled box with the reason, never checked */
    var title = can ? 'Select ' + (row.name || row.id) + ' for a bulk update'
                    : unselectableReason(row, type);
    /* frozen during a run: the set must not change under it */
    return '<input type="checkbox" class="thu-sel-box' + (can ? '' : ' thu-sel-off') +
      '" data-tu-sel="' + esc(type) + '" data-tu-id="' + esc(row.id) + '"' +
      (on ? ' checked="checked"' : '') +
      ((busyRun() || !can) ? ' disabled="disabled"' : '') +
      ' title="' + esc(title) + '">';
  }

  /* a column of its own; a row with no source shows the reason, never a blank */
  function changelogCell(row, type) {
    if (!row.changelog) {
      /* a click only shows the span's own title */
      return '<span class="thu-cl-err" data-tu-clerr="' + esc(type) +
        '" data-tu-id="' + esc(row.id) + '" title="' + esc(noChangelogHint(type)) +
        '">No source</span>';
    }
    return '<button type="button" class="thu-cl-btn" data-tu-cl="' + esc(type) +
      '" data-tu-id="' + esc(row.id) + '" title="Changelog for ' + esc(row.name || row.id) +
      '">Changelog</button>';
  }

  /* where the URL goes: the image's OCI source label or the template's Project, or the plugin URL */
  function noChangelogHint(type) {
    if (type === 'plugins') {
      return 'No changelog source: this plugin declares no CHANGES section and no project URL, '
        + 'so 3U has nothing to fetch release notes from.';
    }
    return 'To fix this, add the GitHub or Codeberg URL to the Project Page field in the container\'s Docker '
      + 'template (Docker tab > Edit container > Advanced View > Project Page).';
  }

  /* a fixed constant with no `<`, so not escaped (an escaped apostrophe would show as an entity) */
  function noChangelogHtml(type) {
    return '<p>' + noChangelogHint(type) + '</p>';
  }

  /* the select-all box, derived from the same set the bulk buttons read */
  function selectionSummary(type) {
    var rows = visibleRows(type), sel = state.selection[type] || {};
    var total = 0, any = false, all = true, i;
    for (i = 0; i < rows.length; i++) {
      /* only rows with a box count */
      if (!selectableRow(rows[i])) { continue; }
      total++;
      if (sel[rows[i].id]) { any = true; } else { all = false; }
    }
    return { all: total > 0 && all, any: any, total: total };
  }

  function selectAllCell(type) {
    var summary = selectionSummary(type);
    var any = summary.total > 0;
    return '<input type="checkbox" class="thu-sel-box thu-sel-all" data-tu-selall="' +
      esc(type) + '"' + (summary.all ? ' checked="checked"' : '') +
      ((busyRun() || !any) ? ' disabled="disabled"' : '') +
      ' title="' + (summary.all ? 'Clear the selection'
        : (any ? 'Select all ' + summary.total + ' ' + nounOf(type) + ' in this list'
               : 'Nothing in this list has an update to apply')) + '">';
  }

  function setAllChecked(type, on) {
    if (!state.selection[type]) { return; }
    var rows = visibleRows(type), i;
    for (i = 0; i < rows.length; i++) {
      if (on && !selectableRow(rows[i])) { continue; }
      if (on) { state.selection[type][rows[i].id] = true; }
      else { delete state.selection[type][rows[i].id]; }
    }
    renderTable(type);
    updateFootbarFloat(type);
  }

  function renderTable(type) {
    var wrap = document.getElementById(type === 'plugins' ? 'threeu-table-plugins' : 'threeu-table-containers');
    if (!wrap) { return; }
    var counts = viewCounts(type);
    /* the active filter lost its last row: fall back to Updates */
    if (!offersView(state.view[type], counts)) { state.view[type] = 'updates'; }
    var rows = visibleRows(type);
    var view = state.view[type];
    /* each option carries its own count; no separate count line */
    var bar = barFor(type);
    if (bar) {
      var picker = bar.getElementsByClassName('thu-view')[0];
      if (picker) {
        /* paint first, then select: rebuilding the options clears the selection */
        paintViewOptions(picker, counts);
        picker.value = view;
      }
      /* the landing page's stamp; during a check it reports the run */
      var stamp = bar.getElementsByClassName('thu-updated')[0];
      if (stamp) { stamp.textContent = checkStampText(); }
      /* the Refresh control wears any run: spinning, greyed, a click does nothing */
      var refreshBtn = bar.getElementsByClassName('thu-refresh')[0];
      if (refreshBtn) { applyRefreshBusy(refreshBtn); }
    }
    renderBulkControl(type);
    /* an empty Errors or Ignored list cannot get here: it is not offered */
    if (!rows.length) {
      var msg;
      if (!state.status || !state.status.lastCheck) {
        msg = '<i class="fa fa-info-circle"></i> Not checked yet. Run a check manually or wait for the next scheduled run.';
      } else if (view === 'all') {
        msg = '<i class="fa fa-check-circle thu-ok"></i> Nothing detected yet.';
      } else {
        msg = '<i class="fa fa-check-circle thu-ok"></i> All ' +
          (type === 'plugins' ? 'plugins are up to date' : 'containers are up to date') + '.';
      }
      wrap.innerHTML = '<div class="threeu-empty">' + msg + '</div>';
      return;
    }
    var html = '<table class="threeu-table"><thead><tr>' +
      '<th class="thu-sel-col">' + selectAllCell(type) + '</th>' +
      '<th>' + (type === 'plugins' ? 'Plugin' : 'Container') + '</th>' +
      '<th class="thu-cl-col">Changelog</th>' +
      '<th title="Installed version or image ID">Current</th>' +
      '<th>Upstream</th>' +
      '<th title="Age of the upstream release; when the release date is unknown, how long 3U has seen the update">Age</th>' +
      '<th>Status</th><th style="text-align:right">Actions</th>' +
      '</tr></thead><tbody>';
    var i, row, vc;
    for (i = 0; i < rows.length; i++) {
      row = rows[i];
      vc = versionCells(row, type);
      html += '<tr>' +
        '<td class="thu-sel-col" data-col="Select">' + selectCell(row, type) + '</td>' +
        '<td data-col="' + (type === 'plugins' ? 'Plugin' : 'Container') + '">' + iconCell(row, type) + '</td>' +
        '<td class="thu-cl-col" data-col="Changelog">' + changelogCell(row, type) + '</td>' +
        '<td data-col="Current">' + vc.current + '</td>' +
        '<td data-col="Upstream">' + vc.upstream + '</td>' +
        '<td data-col="Age">' + ageCell(row) + '</td>' +
        '<td data-col="Status">' + statusChips(row, type) + '</td>' +
        '<td data-col="Actions" class="thu-actions">' + actionCell(row, type) + '</td>' +
        '</tr>';
    }
    html += '</tbody></table>';
    wrap.innerHTML = html;
    /* a partial selection is the box's indeterminate state */
    var allBox = typeof wrap.getElementsByClassName === 'function' ? wrap.getElementsByClassName('thu-sel-all')[0] : null;
    var summary = selectionSummary(type);
    if (allBox) { allBox.indeterminate = summary.any && !summary.all; }
  }

  /* an `updating <id>` line changes one row: repaint its action cell alone, so
     the controls under the pointer keep hover and cursor */
  function repaintBusyRows() {
    var types = ['plugins', 'containers'], t, i, j, row, root, btns, host, el, html, painted;
    for (t = 0; t < types.length; t++) {
      painted = 0;
      root = document.getElementById(types[t] === 'plugins' ? 'threeu-table-plugins' : 'threeu-table-containers');
      if (!root || typeof root.getElementsByTagName !== 'function') { continue; }
      var rows = (state.status && state.status[types[t]]) || [];
      btns = root.getElementsByTagName('button');
      for (i = 0; i < rows.length; i++) {
        row = rows[i];
        if (!row || !updatingNow[row.id]) { continue; }
        for (j = 0; j < btns.length; j++) {
          if (typeof btns[j].getAttribute !== 'function') { continue; }
          if (btns[j].getAttribute('data-tu-id') !== row.id) { continue; }
          /* the changelog control is not in the action cell */
          if (String(btns[j].className || '').indexOf('thu-cl-btn') >= 0) { continue; }
          /* found by walking up from a control: no markup marker */
          host = null;
          el = btns[j].parentNode;
          while (el && el !== root) {
            if (String(el.className || '').indexOf('thu-actions') >= 0) { host = el; break; }
            el = el.parentNode;
          }
          if (host === null) { break; }
          html = actionCell(row, types[t]);
          if (host.innerHTML !== html) { host.innerHTML = html; }
          painted++;
          break;
        }
      }
      /* a DOM without parsed children (the test harness) falls back to the whole table */
      if (!painted && root) { renderTable(types[t]); }
    }
  }

  /* the landing counts use rowsForView, so they always match the tab */
  function countsFor(type) {
    var rows = rowsFor(type);
    return { total: rows.length, updates: rowsForView(rows, 'updates').length };
  }

  /* Landing panel */
  function renderLanding() {
    var root = document.getElementById('threeu-landing');
    if (!root) { return; }
    var s = state.status;
    var cp = countsFor('plugins'), cc = countsFor('containers');
    var whenEl = root.getElementsByClassName('thu-lastcheck')[0];
    if (whenEl) {
      /* during a run this says so, never the previous check's time */
      whenEl.innerHTML = checkStatusHtml();
    }
    /* the installed version, stamped by the build from 3u.plg */
    var verEl = root.getElementsByClassName('thu-app-version')[0];
    if (verEl && s && s.version) { verEl.textContent = 'v' + s.version; }
    var set = function (cls, val) {
      var el = root.getElementsByClassName(cls)[0];
      if (el) { el.innerHTML = String(val); }
    };
    set('thu-stat-cont-total', cc.total);
    set('thu-stat-cont-flag', cc.updates);
    set('thu-stat-plug-total', cp.total);
    set('thu-stat-plug-flag', cp.updates);
    set('thu-stat-pinned', s && s.counts ? num(s.counts.pinned) : 0);
    var err = root.getElementsByClassName('thu-lasterror')[0];
    if (err) {
      if (s && s.lastError) {
        err.style.display = '';
        err.innerHTML = '<i class="fa fa-exclamation-triangle"></i> <span class="thu-banner-text">Last check reported: ' + esc(lastErrorText(s.lastError)) + '</span>';
      } else { err.style.display = 'none'; }
    }
    var chk = root.getElementsByClassName('thu-check-now')[0];
    if (chk) {
      /* the control wears any run until its DONE line; its label speaks of a check only during one */
      var busy = busyRun();
      var labelBusy = checkRunning();
      if (busy) {
        chk.setAttribute('aria-busy', 'true');
        chk.setAttribute('disabled', 'disabled');
      } else {
        chk.removeAttribute('aria-busy');
        chk.removeAttribute('disabled');
      }
      /* rewritten only on a change: every poll would restart the spin */
      if (chk.__threeuBusy !== labelBusy) {
        chk.__threeuBusy = labelBusy;
        chk.innerHTML = labelBusy ? CHECK_LABEL_BUSY : CHECK_LABEL;
      }
    }
    renderOthersBanner(s);
    renderTokenBanner(s);
  }

  /* The saved GitHub token needs action (rejected, expired, or inside the
     reminder window): shown whether or not notifications are on, because a
     notification can be missed or turned off. */
  function tokenBannerHtml(s) {
    var a = s && s.tokenAlert;
    if (!a || !a.line) { return ''; }
    return esc(a.line) + ' Save a new one in <a href="/ThreeUSettings">3U Settings</a> under API Tokens.';
  }

  function renderTokenBanner(s) {
    var banner = document.getElementById('threeu-token-banner');
    if (!banner || typeof banner.getElementsByClassName !== 'function') { return; }
    var html = tokenBannerHtml(s);
    var text = banner.getElementsByClassName('thu-banner-text')[0];
    if (text && text.innerHTML !== html) { text.innerHTML = html; }
    banner.style.display = html === '' ? 'none' : '';
  }

  /* Every other tool that checks or updates what 3U handles, while it is on: each
     line names the tool and how to turn it off. */
  function othersBannerHtml(s) {
    var list = (s && s.otherUpdaters) || [], items = '', i;
    for (i = 0; i < list.length; i++) {
      if (!list[i] || !list[i].name) { continue; }
      items += '<li><b>' + esc(list[i].name) + '</b>: ' + esc(list[i].action || '') + '</li>';
    }
    if (items === '') { return ''; }
    return '<b>3U detected other update tools on your machine. It is recommended to use a single tool for '
      + 'keeping your system up to date. To avoid any conflicts, disable the following:</b><ul class="thu-banner-list">'
      + items + '</ul>';
  }

  function renderOthersBanner(s) {
    var banner = document.getElementById('threeu-others-banner');
    if (!banner || typeof banner.getElementsByClassName !== 'function') { return; }
    var html = othersBannerHtml(s);
    var text = banner.getElementsByClassName('thu-banner-text')[0];
    if (text && text.innerHTML !== html) { text.innerHTML = html; }
    banner.style.display = html === '' ? 'none' : '';
  }

  function settingsPanelPresent() { return document.getElementById('threeu-settings') !== null; }

