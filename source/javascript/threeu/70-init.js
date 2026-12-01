  /* Wiring */
  function findRow(type, id) {
    var rows = rowsFor(type), i;
    for (i = 0; i < rows.length; i++) { if (rows[i].id === id) { return rows[i]; } }
    return null;
  }

  function wirePanel(root) {
    $(root).off('click.threeu change.threeu').on('click.threeu', '[data-tu-up]', function () {
      var type = $(this).attr('data-tu-up');
      var row = findRow(type, $(this).attr('data-tu-id'));
      updateOne(type, row);
      return false;
    });
    $(root).on('click.threeu', '[data-tu-cl]', function () {
      var type = $(this).attr('data-tu-cl');
      var row = findRow(type, $(this).attr('data-tu-id'));
      showChangelog(type, row);
      return false;
    });
    /* the no-source chip shows its hover text on click */
    $(root).on('click.threeu', '[data-tu-clerr]', function () {
      var type = $(this).attr('data-tu-clerr');
      if (typeof window.swal !== 'function') { return false; }
      window.swal({ title: 'No changelog source', html: true, animation: 'none',
        confirmButtonText: 'Close',
        text: noChangelogHtml(type) });
      return false;
    });
    $(root).on('click.threeu', '[data-tu-ig]', function () {
      var type = $(this).attr('data-tu-ig');
      var row = findRow(type, $(this).attr('data-tu-id'));
      setIgnored(type, row, $(this).attr('data-tu-ignored') !== '1');
      return false;
    });
    /* the row's outward buttons open data-tu-open in a new tab */
    $(root).on('click.threeu', '[data-tu-open]', function () {
      var url = safeUrl($(this).attr('data-tu-open'));
      if (url && typeof window.open === 'function') {
        window.open(url, '_blank', 'noopener,noreferrer');
      }
      return false;
    });
    /* the checked set lives in state, so label, count and run read one list;
       refused during a run */
    $(root).on('change.threeu', '[data-tu-sel]', function () {
      if (busyRun()) { return false; }
      setChecked($(this).attr('data-tu-sel'), $(this).attr('data-tu-id'), !!this.checked);
      return false;
    });
    $(root).on('change.threeu', '[data-tu-selall]', function () {
      if (busyRun()) { return false; }
      setAllChecked($(this).attr('data-tu-selall'), !!this.checked);
      return false;
    });
  }

  /* the list repaints from the checked set, and the footer control recounts */
  function setChecked(type, id, on) {
    if (!safeId(id) || !state.selection[type]) { return; }
    if (on) {
      /* the same gate as the box's disabled attribute, whatever the event */
      if (!selectableRow(findRow(type, id))) { return; }
      state.selection[type][id] = true;
    }
    else { delete state.selection[type][id]; }
    renderTable(type);
    updateFootbarFloat(type);
  }

  /* The footer control and the viewport */
  /* Once an entry is checked, "Update selected" stays fixed at the bottom of
     the screen while the page foot is off screen, and docks in its place when
     the reader gets there. Derived on every selection change and scroll. */
  var footbarFloat = { plugins: false, containers: false };

  function updateFootbarFloat(type) {
    var bar = document.getElementById(type === 'plugins' ? 'threeu-foot-plugins' : 'threeu-foot-containers');
    if (!bar) { return; }
    /* dock when the bar's top edge is on screen: the bar stays in the flow and
       does not move when the button floats, so the two states cannot flip each
       other (document-height arithmetic put the threshold past the scroll end) */
    var viewH = (typeof window.innerHeight === 'number') ? window.innerHeight : 0;
    var rect = (typeof bar.getBoundingClientRect === 'function')
      ? bar.getBoundingClientRect() : null;
    var top = rect ? rect.top : Number.MAX_VALUE;
    var atBottom = top <= viewH;
    /* a checked row that left the document is no longer a selection */
    var float = checkedRows(type).length > 0 && !atBottom;
    /* Floating, the button is centred on the bar, not the viewport (they differ
       by the scrollbar). The inline left is CLEARED on docking: the button is
       position:relative (the ::after overlay needs it), so a leftover left would
       shift it in the flow. Re-asserted each call: renderBulkControl rebuilds it. */
    var fbtn = bar.getElementsByClassName('thu-updateall-big')[0];
    if (fbtn && fbtn.style) {
      if (float && rect && typeof rect.left === 'number' && typeof rect.width === 'number') {
        var cx = String(Math.round(rect.left + rect.width / 2)) + 'px';
        if (fbtn.style.left !== cx) { fbtn.style.left = cx; }
      } else if (!float && fbtn.style.left) {
        fbtn.style.left = '';
      }
    }
    if (float === footbarFloat[type]) { return; }
    footbarFloat[type] = float;
    var cls = ' ' + String(bar.className || '') + ' ';
    if (float && cls.indexOf(' thu-footbar-float ') < 0) {
      bar.className = (bar.className ? bar.className + ' ' : '') + 'thu-footbar-float';
    } else if (!float) {
      bar.className = cls.replace(' thu-footbar-float ', ' ').replace(/^\s+|\s+$/g, '');
    }
  }

  function wireChrome() {
    var landing = document.getElementById('threeu-landing');
    if (landing) {
      wirePanel(landing);
      var chk = landing.getElementsByClassName('thu-check-now')[0];
      if (chk) {
        $(chk).off('click').on('click', function () {
          /* a run owns the control: a second press is not a second check */
          if (busyRun()) { return false; }
          run(RUNNER + ' check', 'Check for updates').fail(function (err) {
            setApiError(err || { message: 'the check could not be started' });
          });
          return false;
        });
      }
    }
    $.each(['plugins', 'containers'], function (n, type) {
      var bar = barFor(type);
      if (!bar) { return; }
      var wrap = document.getElementById(type === 'plugins' ? 'threeu-table-plugins' : 'threeu-table-containers');
      if (wrap) { wirePanel(wrap); }
      /* the toolbar and footer bulk controls are one action */
      var bulk = bulkButtons(type);
      for (var bi = 0; bi < bulk.length; bi++) {
        $(bulk[bi]).off('click').on('click', function () { updateAll(type); return false; });
      }
      var picker = bar.getElementsByClassName('thu-view')[0];
      if (picker) {
        $(picker).off('change').on('change', function () {
          var v = this.value;
          state.view[type] = VIEWS.indexOf(v) >= 0 ? v : 'updates';
          /* a selection outside the new filter stays selected */
          renderTable(type);
        });
      }
      var rfr = bar.getElementsByClassName('thu-refresh')[0];
      if (rfr) {
        $(rfr).off('click').on('click', function () { refreshFromControl(rfr); return false; });
      }
    });
    wireHistory();
  }

  /* tab panels can appear after init() (one DOM, opened on demand): wire and
     paint them when they do; the seen-map stops re-render loops */
  var seenPanels = {};
  function watchPanels() {
    var ids = ['threeu-landing', 'threeu-bar-plugins', 'threeu-bar-containers', 'threeu-bar-history', 'threeu-settings'];
    function scan() {
      var fresh = false;
      for (var i = 0; i < ids.length; i++) {
        var el = document.getElementById(ids[i]);
        if (el && !seenPanels[ids[i]]) { seenPanels[ids[i]] = true; fresh = true; }
      }
      if (!fresh) { return; }
      wireChrome();
      if (state.status || apiError) { renderAll(); if (apiError) { setApiError(apiError); } }
      else { refresh(); }
    }
    scan();
    if (typeof window.MutationObserver === 'function' && document.body) {
      new window.MutationObserver(scan).observe(document.body, { childList: true, subtree: true });
    }
  }

  /* Init */
  function init() {
    if (state.started) { return; }
    state.started = true;
    /* paint from the cache first, then the live fill */
    try {
      var cached = window.localStorage.getItem(CACHE_KEY);
      if (cached) {
        state.status = JSON.parse(cached);
        state.settingsDigest = state.status ? state.status.settingsDigest : null;
        renderAll();
      }
    } catch (e) { /* corrupt cache: ignore */ }
    wireChrome();
    consoleCtl.start();
    loadSettings(true);
    refresh();
    watchPanels();
    setInterval(poll, POLL_MS);
    if (typeof document.addEventListener === 'function') {
      document.addEventListener('visibilitychange', function () {
        if (!document.hidden) { poll(); }
      });
    }
    /* the footer control re-decides on every scroll, not just every poll */
    if (typeof window.addEventListener === 'function') {
      var footTick = null;
      var footRecheck = function () {
        if (footTick) { return; }
        footTick = setTimeout(function () {
          footTick = null;
          updateFootbarFloat('plugins');
          updateFootbarFloat('containers');
        }, 120);
      };
      window.addEventListener('scroll', footRecheck);
      /* a resize moves the bar's centre like a scroll does */
      window.addEventListener('resize', footRecheck);
    }
  }

  /* Public surface */
  window.ThreeU = {
    getStatus: function () { return getStatus().promise(); },
    run: run,
    /* re-read and re-render; the toolbar control runs a full check instead */
    refresh: function () { return refresh({ force: true }); },
    console: consoleCtl,
    changelog: changelog,
    settings: settings,
    notifyTest: function () { return api('notify-test', {}); },
    fmt: fmt,
    rowsForView: rowsForView,
    historyHtml: historyHtml,
    othersBannerHtml: othersBannerHtml,
    VIEWS: VIEWS,
    /* type accepts plugin(s)/container(s); the row comes from the current status */
    setIgnored: function (type, id, ignored) {
      var scope = (type === 'container' || type === 'containers') ? 'containers' : 'plugins';
      return setIgnored(scope, findRow(scope, id), ignored);
    },
    state: state,
    runnerCmd: function () {
      /* fixed command shapes for StartCommand */
      return {
        check: RUNNER + ' check',
        updatePlugin: function (id) { return safeId(id) ? RUNNER + ' update plugin ' + id : null; },
        updateContainer: function (id) { return safeId(id) ? RUNNER + ' update container ' + id : null; },
        updateAllPlugins: RUNNER + ' update-all plugins',
        updateAllContainers: RUNNER + ' update-all containers'
      };
    },
    onDone: function (fn) { if (typeof fn === 'function') { doneHooks.push(fn); } },
    setSettingsDirty: function (d) { state.settingsDirty = !!d; },
    _init: init
  };

  if (typeof $ === 'function') {
    $(function () { init(); });
  } else {
    /* no jQuery (headless harness): init once the DOM is ready */
    if (document.readyState === 'complete') { setTimeout(init, 0); }
    else { document.addEventListener('DOMContentLoaded', function () { setTimeout(init, 0); }); }
  }
})(typeof window.jQuery === 'function' ? window.jQuery : null);
