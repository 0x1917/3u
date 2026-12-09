  /* Actions */
  function updateOne(type, row) {
    if (!row || !safeId(row.id)) { return; }
    if (!row.available || !row.actionable) { return; }
    /* the runner's update shapes are singular: "3u update plugin <id>" */
    var noun = (type === 'plugins') ? 'plugin' : 'container';
    run(RUNNER + ' update ' + noun + ' ' + row.id, 'Update ' + row.name)
      .fail(function (err) { setApiError(err || { message: 'the update could not be started' }); });
  }

  /* An ignore is applied at once and re-applied to every status read until
     the backend echoes it (the poll is 10 s). Only the ignore flag is touched:
     policy stays as the backend sent it. */
  var ignoredIntent = { plugins: {}, containers: {} };

  function applyIgnoredIntent(scope, doc) {
    var rows = doc ? doc[scope] : null;
    if (!$.isArray(rows)) { return; }
    for (var i = 0; i < rows.length; i++) {
      var want = ignoredIntent[scope][rows[i].id];
      if (want === undefined) { continue; }
      if (!!rows[i].ignored === want) { delete ignoredIntent[scope][rows[i].id]; }
      else { rows[i].ignored = want; }
    }
  }

  /* A row leaves the list on the runner's `updated <id>` line; a status read
     taken now still carries the old `available:true` row and must not bring it
     back. Same guard as the ignore intent, on the update fields only. */
  var updatedIntent = { plugins: {}, containers: {} };

  function markUpdatedRow(row) {
    row.available = false;
    row.flagged = false;
    row.autoEligible = false;
    row.heldReason = null;
    row.ageDays = null;
  }

  function applyUpdatedIntent(scope, doc) {
    var rows = doc ? doc[scope] : null;
    if (!$.isArray(rows)) { return; }
    for (var i = 0; i < rows.length; i++) {
      var row = rows[i];
      if (updatedIntent[scope][row.id] === undefined) { continue; }
      /* the backend caught up: its own row (new version, up to date) wins */
      if (!row.available) { delete updatedIntent[scope][row.id]; continue; }
      markUpdatedRow(row);
      delete state.selection[scope][row.id];
    }
  }

  /* mark one id updated in whichever tab owns it, now; its checkbox goes with
     the row, so no stale selection keeps the bulk controls alive */
  function noteUpdated(id) {
    var hit = false;
    /* the `updated` line has no noun: use the scope of the last `updating` line,
       so a plugin id that matches a container name never marks both (auto-updates
       name none: both scopes) */
    var scopes = updatingScope ? [updatingScope] : ['plugins', 'containers'];
    for (var i = 0; i < scopes.length; i++) {
      var scope = scopes[i];
      var row = findRow(scope, id);
      if (!row) { continue; }
      updatedIntent[scope][id] = true;
      markUpdatedRow(row);
      delete state.selection[scope][id];
      hit = true;
    }
    return hit;
  }

  /* the line that proves which updates returned 0; `updated none` names nobody */
  var UPDATED_LINE = /^updated (.+)$/;

  /* During a run every row control is grey, but only the row the runner is on
     spins: its `updating … <id>` line replaces the last (the runner is
     sequential). Page-scoped: a reload mid-run shows grey only until the next line. */
  var updatingNow = {};
  var updatingScope = null;
  var UPDATING_LINE = /^(?:updating (plugin|container)|auto-updating) (.+?)(?: \u2026)?$/;

  /* progress: the distinct ids the run has named over the total its command
     implies; a run with no known total shows the bare count */
  var runProgress = { seen: {}, n: 0, total: 0 };

  function runProgressSuffix() {
    if (runProgress.total === 0 && runProgress.n === 0) { return ''; }
    var n = runProgress.total > 0 ? Math.min(runProgress.n, runProgress.total) : runProgress.n;
    return ' (' + n + (runProgress.total > 0 ? '/' + runProgress.total : '') + ')';
  }

  function runTotalFor(cmd) {
    var c = String(cmd || '');
    if (/\supdate\s+(plugin|container)\s+\S+/.test(c)) { return 1; }
    var m = /\supdate-all\s+(plugins|containers)\b/.exec(c);
    if (!m) { return 0; }
    var only = /--only\s+(\S+)/.exec(c);
    if (only) {
      return only[1].split(',').filter(function (id) { return id !== ''; }).length;
    }
    /* no --only: the runner's own rule, the tab's flagged and actionable rows */
    var rows = rowsFor(m[1]);
    var n = 0;
    for (var i = 0; i < rows.length; i++) {
      if (rows[i].available && rows[i].actionable && rows[i].flagged) { n++; }
    }
    return n;
  }

  function updateRunProgress() {
    if (runState.state !== 'running') { return; }
    var suffix = runProgressSuffix();
    var t = modalTitle();
    if (t && modalState.open && !modalState.done) {
      t.innerHTML = 'In progress' + suffix + ' <i class="fa fa-refresh thu-spin"></i>';
    }
    var b = document.getElementById('threeuRunBanner');
    if (b) {
      var span = b.getElementsByClassName('thu-run-text')[0];
      if (span) {
        /* a fixed noun and integer counts: nothing for innerHTML to carry */
        span.innerHTML = (runState.mode === 'check' ? 'Check' : 'Update') + ' running in background' + suffix;
      }
    }
  }

  function applyUpdatingLine(line) {
    var raw = String(line == null ? '' : line).replace(/\r$/, '');
    if (!META.test(raw)) { return false; }
    var m = UPDATING_LINE.exec(metaMsg(raw));
    if (!m) { return false; }
    updatingScope = m[1] === 'plugin' ? 'plugins' : (m[1] === 'container' ? 'containers' : null);
    var id = m[2].replace(/^\s+|\s+$/g, '');
    if (!id || !safeId(id)) { return false; }
    if (updatingNow[id] && Object.keys(updatingNow).length === 1) { return false; }
    updatingNow = {};
    updatingNow[id] = true;
    if (!runProgress.seen[id]) {
      runProgress.seen[id] = true;
      runProgress.n = Object.keys(runProgress.seen).length;
    }
    updateRunProgress();
    return true;
  }

  function clearUpdatingNow() {
    updatingNow = {};
    updatingScope = null;
  }

  function applyUpdatedLine(line) {
    var raw = String(line == null ? '' : line).replace(/\r$/, '');
    if (!META.test(raw)) { return false; }
    var m = UPDATED_LINE.exec(metaMsg(raw));
    if (!m || m[1] === 'none') { return false; }
    var ids = m[1].split(',');
    var hit = false;
    for (var i = 0; i < ids.length; i++) {
      var id = ids[i].replace(/^\s+|\s+$/g, '');
      if (!id || !safeId(id)) { continue; }
      if (noteUpdated(id)) { hit = true; }
    }
    return hit;
  }

  function setIgnored(type, row, ignored) {
    if (!row || !safeId(row.id)) { return; }
    var d = api('set-ignore', {
      type: (type === 'plugins') ? 'plugin' : 'container',
      id: row.id,
      ignored: !!ignored
    });
    d.done(function () {
      ignoredIntent[type][row.id] = !!ignored;
      applyIgnoredIntent(type, state.status);
      renderAll();
      refresh();
    });
    d.fail(function (err) { setApiError(err); });
    return d.promise();
  }

  /* Bulk update: exactly the checked entries */
  /* a tab's toolbar: the filter picker, the bulk control, Refresh */
  function barFor(type) {
    return document.getElementById(type === 'plugins' ? 'threeu-bar-plugins' : 'threeu-bar-containers');
  }

  /* Both bulk controls (toolbar and footer), written together from one
     checked set; found under the tab's page root, which owns them. */
  function bulkButtons(type) {
    var root = document.getElementById(type === 'plugins' ? 'threeu-tab-plugins' : 'threeu-tab-containers');
    var out = [], i, list;
    if (!root || typeof root.getElementsByClassName !== 'function') { return out; }
    list = root.getElementsByClassName('thu-updateall');
    for (i = 0; i < list.length; i++) { out.push(list[i]); }
    return out;
  }

  /* the checked entries still in the document, in its order */
  function checkedRows(type) {
    var sel = state.selection[type] || {};
    var rows = rowsFor(type), out = [], i;
    for (i = 0; i < rows.length; i++) {
      if (!sel[rows[i].id]) { continue; }
      /* a check lasts only while the row can be a target */
      if (!selectableRow(rows[i])) { delete sel[rows[i].id]; continue; }
      out.push(rows[i]);
    }
    return out;
  }

  /* What a bulk run attempts: the checked entries 3U can update with a release
     waiting. A check outranks policy, so a checked held or ignored entry is
     attempted. Nothing checked is an empty set, never the filter's list. */
  /* the one test for a bulk target; any other row's checkbox is disabled with
     the same sentence its update button carries */
  function selectableRow(row) {
    return !!(row && row.available && !row.error && row.actionable);
  }

  function unselectableReason(row, type) {
    if (!row) { return 'Nothing to select'; }
    if (row.error) {
      var why = errorExplain(row);
      if (why) { return why; }
    }
    if (!row.actionable) { return 'Not updatable by 3U (no Unraid template)'; }
    if (!row.available) {
      return type === 'plugins' && row.upstreamVersion === null
        ? 'No upstream manifest for this plugin, so there is nothing to update'
        : 'No update available';
    }
    return 'Nothing to select';
  }

  function bulkTargets(type) {
    var checked = checkedRows(type), i, r, out = [];
    for (i = 0; i < checked.length; i++) {
      r = checked[i];
      if (selectableRow(r)) { out.push(r); }
    }
    return out;
  }

  function idsOf(rows) {
    var out = [], i;
    for (i = 0; i < rows.length; i++) { out.push(rows[i].id); }
    return out;
  }

  /* both buttons share the .thu-updateall-label node, so the copy is identical */
  function setBulkButton(btn, text, enabled, title) {
    var label = btn.getElementsByClassName('thu-updateall-label')[0];
    if (label) { label.textContent = text; }
    else {
      for (var ci = 0; ci < btn.childNodes.length; ci++) {
        if (btn.childNodes[ci].nodeType === 3) { btn.childNodes[ci].nodeValue = text; break; }
      }
    }
    /* .thu-btn fades its fill and border (for hover); flipping disabled under
       that fade painted the button half disabled for 150ms as it appeared, so
       the flip lands with transitions off and a reflow commits it first */
    var was = btn.getAttribute('disabled') === null;
    if (was !== enabled) {
      btn.style.transition = 'none';
      if (enabled) { btn.removeAttribute('disabled'); }
      else { btn.setAttribute('disabled', 'disabled'); }
      void btn.offsetWidth;
      btn.style.transition = '';
    }
    btn.setAttribute('title', title);
  }

  /* the count is always bulkTargets(); zero disables both */
  function renderBulkControl(type) {
    var buttons = bulkButtons(type);
    if (!buttons.length) { return; }
    var n = bulkTargets(type).length;
    /* a run in flight greys them like every other control */
    var busy = busyRun();
    var text = ' Update selected (' + n + ')';
    var title = n > 0 ? bulkTitle(type, n) : bulkEmptyTitle(type);
    for (var i = 0; i < buttons.length; i++) {
      setBulkButton(buttons[i], text, n > 0 && !busy, title);
      if (busy) { buttons[i].setAttribute('aria-busy', 'true'); }
      else { buttons[i].removeAttribute('aria-busy'); }
    }
  }

  function bulkTitle(type, n) {
    return 'Update the ' + n + ' selected ' + nounOf(type) + ': only the entries you checked';
  }

  function bulkEmptyTitle(type) {
    return 'Select the ' + nounOf(type) + ' to update first';
  }

  /* `update-all <tab> --only <ids>` after a confirmation naming the count.
     closeOnConfirm:false: sweetalert v1 runs this callback before it closes
     the confirmation, and its close() would hide the run's dialog and leave a
     dead modal; run() repaints the same dialog instead. */
  function updateAll(type) {
    var targets = bulkTargets(type);
    var n = targets.length;
    if (!n) { return; }
    var noun = nounOf(type);
    var cmd = RUNNER + ' update-all ' + type + ' --only ' + idsOf(targets).join(',');
    var doRun = function () { run(cmd, 'Update selected ' + noun); };
    if (typeof window.swal !== 'function') {
      doRun();
      return;
    }
    window.swal({
      title: 'Update ' + n + ' selected ' + noun + '?',
      text: 'Install the latest upstream release for the <b>' + n + '</b> ' + esc(noun) +
        ' you checked.<br>Everything else in this list is left alone.',
      html: true,
      animation: 'none',
      type: 'warning',
      showCancelButton: true,
      closeOnConfirm: false,
      confirmButtonText: 'Update ' + n,
      cancelButtonText: 'Cancel'
    }, function (yes) {
      if (yes) { doRun(); }
    });
  }

