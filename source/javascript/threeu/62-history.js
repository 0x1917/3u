
  /* History tab: every update 3U ran, newest first (api.php get-history).
     Loaded when the tab appears and again after each run ends. */
  var historyState = { entries: null, view: 'all', error: null };
  var HISTORY_VIEWS = ['all', 'updated', 'failed'];

  function historyRows(entries, view) {
    var out = [], i;
    for (i = 0; i < (entries || []).length; i++) {
      var e = entries[i];
      if (!e) { continue; }
      if (view === 'all' || e.result === view) { out.push(e); }
    }
    return out;
  }

  function historyResult(e) {
    if (e.result === 'failed') { return errorPill(e.reason || 'The update failed.'); }
    return chip('update', 'updated', 'The update was installed.');
  }

  function historyHtml(entries, view) {
    if (entries === null) { return '<div class="threeu-skeleton">Loading update history…</div>'; }
    var rows = historyRows(entries, view);
    if (!rows.length) {
      return '<div class="threeu-empty"><i class="fa fa-history"></i> ' +
        (entries.length ? 'No entries match this filter.' : 'No updates yet. Every update 3U runs is listed here.') + '</div>';
    }
    var html = '<table class="threeu-table thu-history"><thead><tr>' +
      '<th>When</th><th>Item</th><th>From</th><th>To</th><th>Result</th><th>Trigger</th>' +
      '</tr></thead><tbody>';
    for (var i = 0; i < rows.length; i++) {
      var e = rows[i];
      html += '<tr>' +
        '<td data-col="When">' + esc(fmt.when(e.ts)) + '</td>' +
        '<td data-col="Item"><span class="thu-hist-name">' + esc(e.name || e.id) + '</span>' +
          '<span class="threeu-sub"> ' + (e.type === 'container' ? 'container' : 'plugin') + '</span></td>' +
        '<td data-col="From">' + esc(e.from || NIL) + '</td>' +
        '<td data-col="To">' + esc(e.to || NIL) + '</td>' +
        '<td data-col="Result">' + historyResult(e) + '</td>' +
        '<td data-col="Trigger">' + (e.trigger === 'auto' ? 'Automatic' : 'Manual') + '</td>' +
        '</tr>';
    }
    return html + '</tbody></table>';
  }

  function renderHistory() {
    var wrap = document.getElementById('threeu-table-history');
    if (!wrap) { return; }
    if (historyState.error) {
      wrap.innerHTML = '<div class="threeu-empty"><i class="fa fa-exclamation-triangle"></i> The history could not be loaded: ' +
        esc(historyState.error) + '</div>';
      return;
    }
    var html = historyHtml(historyState.entries, historyState.view);
    if (wrap.innerHTML !== html) { wrap.innerHTML = html; }
  }

  function loadHistory() {
    if (!document.getElementById('threeu-table-history')) { return; }
    api('get-history', {}).done(function (data) {
      historyState.entries = (data && data.entries) || [];
      historyState.error = null;
      renderHistory();
    }).fail(function (err) {
      historyState.error = (err && err.message) || 'unknown error';
      renderHistory();
    });
  }

  function wireHistory() {
    var bar = document.getElementById('threeu-bar-history');
    if (!bar) { return; }
    var picker = bar.getElementsByClassName('thu-history-view')[0];
    if (picker) {
      $(picker).off('change').on('change', function () {
        historyState.view = HISTORY_VIEWS.indexOf(this.value) >= 0 ? this.value : 'all';
        renderHistory();
      });
    }
    loadHistory();
  }

  /* a finished run adds entries */
  doneHooks.push(function () { loadHistory(); });
