  /* API error state */
  /* A failed call never leaves a skeleton spinning: a banner on each panel and
     a placeholder in any table with no data, cleared by the next success. */
  var apiError = null;

  function tableError(type) {
    var wrap = document.getElementById(type === 'plugins' ? 'threeu-table-plugins' : 'threeu-table-containers');
    if (wrap) {
      wrap.innerHTML = '<div class="threeu-empty"><i class="fa fa-exclamation-triangle"></i> ' +
        'Could not load ' + type + ' update status.</div>';
    }
  }

  function setApiError(err) {
    apiError = err || null;
    /* one banner per panel root present: one DOM can hold several */
    var roots = [];
    var ids = ['threeu-landing', 'threeu-tab-plugins', 'threeu-tab-containers'];
    for (var i = 0; i < ids.length; i++) {
      var rootEl = document.getElementById(ids[i]);
      if (rootEl) { roots.push(rootEl); }
    }
    for (var j = 0; j < roots.length; j++) {
      var host = roots[j];
      var b = host.querySelector('.threeu-api-error');
      if (apiError) {
        if (!b) {
          b = document.createElement('div');
          b.className = 'threeu-banner thu-banner-error threeu-api-error';
          host.insertBefore(b, host.firstChild);
        }
        b.innerHTML = '<i class="fa fa-exclamation-triangle"></i>' +
          '<div class="thu-banner-text"><b>Cannot reach the 3U backend.</b> ' +
          esc(apiError.message || '') +
          (state.status ? ' Showing the last known state;' : ' No data loaded yet;') +
          ' retrying automatically, or use Refresh.</div>';
        b.style.display = '';
      } else if (b) {
        b.style.display = 'none';
      }
    }
    if (apiError) {
      if (!state.status) {
        tableError('plugins');
        tableError('containers');
      }
    }
  }

  /* Refresh / poll */
  var lastStatusJson = null;

  function renderAll() {
    renderLanding();
    renderTable('plugins');
    renderTable('containers');
    /* the floating footer control re-decides on every repaint: an update can
       remove a checked row with no user event */
    updateFootbarFloat('plugins');
    updateFootbarFloat('containers');
  }

  var refreshPending = false;
  function refresh(opts) {
    /* an explicit Refresh always re-renders; the poll skips an unchanged document */
    var explicit = !!(opts && opts.force);
    if (!explicit && refreshPending) { return; }
    refreshPending = true;
    return getStatus().done(function (doc) {
      refreshPending = false;
      setApiError(null);
      /* the poll also recovers a run whose DONE line this page missed */
      reconcileRun(doc);
      var json = JSON.stringify(doc);
      if (explicit || json !== lastStatusJson) {
        lastStatusJson = json;
        renderAll();
      }
    }).fail(function (err) {
      refreshPending = false;
      setApiError(err);
    });
  }

  /* The toolbar Refresh runs a CHECK: state.json only changes when one runs,
     so a re-read alone could never show a new update. It wears the whole run
     (busyRun) and its outcome reaches the pane as 3U's narration. */
  function applyRefreshBusy(btn) {
    if (busyRun()) {
      btn.setAttribute('aria-busy', 'true');
      btn.setAttribute('disabled', 'disabled');
    } else {
      btn.removeAttribute('aria-busy');
      btn.removeAttribute('disabled');
    }
  }

  function refreshFromControl(btn) {
    if (!btn || busyRun()) { return; }
    run(RUNNER + ' check', 'Check for updates').fail(function (err) {
      setApiError(err || { message: 'the check could not be started' });
    });
  }

  function poll() {
    /* a hidden tab does not poll; the visibilitychange hook catches it up */
    if (typeof document !== 'undefined' && document.hidden) { return; }
    /* an unsaved settings edit must not stop the tabs refreshing: renderAll()
       never touches the form */
    refresh();
  }

