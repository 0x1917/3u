  /* Console: nchan channels 'plugins' + 'docker' */
  /* The pane is 3U's own log. 'plugins' carries 3U's runner and also the OS
     plugin manager's output; 'docker' carries update_container's install log.
     The pane keeps 3U's lines (consoleBuf); runBuf keeps everything for the
     update dialog. */
  /* threeu_log_line's shape (helpers.php): a foreign line never carries it */
  var META = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}:(info|warn|error):3u: /;
  /* the message half of a 3U log line (the line unchanged when foreign) */
  function metaMsg(line) { return String(line == null ? '' : line).replace(META, ''); }
  /* this page's own lines carry the same block, stamped with the browser clock */
  function two(n) { return (n < 10 ? '0' : '') + n; }
  function logLine(level, text) {
    var d = new Date();
    return d.getFullYear() + '-' + two(d.getMonth() + 1) + '-' + two(d.getDate())
      + ' ' + two(d.getHours()) + ':' + two(d.getMinutes()) + ':' + two(d.getSeconds())
      + ':' + level + ':3u: ' + text;
  }
  var consoleBuf = [];
  /* lines loaded from the server's stored console: a later nchan echo of the
     same event is not shown twice */
  var historySeen = {};
  var consoleHistoryAsked = false;
  var consoleClearCount = 0;
  /* the update dialog's run log, trimmed to RUN_TAIL; the dialog states its own cut */
  var runBuf = [];
  /* A pull's live byte counters are painted as a block at the end of the run
     log, one row per layer in flight, never as log lines; a row shows only its
     own layer's numbers. */
  var liveLayers = {};   /* layer id -> {status, text, pct, total, done} */
  var liveOrder = [];    /* first-seen order: a layer's row never moves */
  var livePaintedAt = 0; /* when the block was last painted (throttle) */
  var liveTimer = null;
  /* a person reads a number a few times a second at most */
  var LIVE_PAINT_MS = 250;
  var LIVE_ROWS = 5;
  var runDropped = 0;
  var RUN_TAIL = 2000;
  /* what the tail limit cut, which the pane admits; a Clear says nothing */
  var consoleTrimmed = 0;
  var consoleSubs = { plugins: null, docker: null };
  var consoleRunning = false;
  var doneHooks = [];

  /* update_container publishes Unraid's \0-delimited protocol on 'docker'. An
     addLog payload is HTML for the docker manager's dialog: reduce it to the
     lines a person reads. */
  function dockerLogText(payload) {
    var s = String(payload == null ? '' : payload), prev;
    /* each strip repeats until nothing changes, so a removal cannot splice a
       new tag together out of the text around it */
    do {
      prev = s;
      s = s.replace(/<(style|script)\b[^>]*>[\s\S]*?<\/\1\s*>/gi, '');
    } while (s !== prev);
    /* a block boundary is where the dialog would break the line */
    s = s.replace(/<br\s*\/?>/gi, '\n');
    s = s.replace(/<\/(p|div|fieldset|legend|li|tr|h[1-6]|pre)\s*>/gi, '\n');
    do {
      prev = s;
      s = s.replace(/<[^>]*>/g, '');
    } while (s !== prev);
    s = decodeEntities(s);
    var lines = s.split('\n'), out = [];
    for (var i = 0; i < lines.length; i++) {
      if (lines[i].replace(/\s+$/, '').trim() === '') { continue; }
      out.push(lines[i].replace(/\s+$/, ''));
    }
    return out.join('\n');
  }

  function formatDockerMessage(data) {
    var parts = String(data).split('\0');
    if (parts.length > 1) {
      /* only addLog is a line: progress, addToID and the wait commands are widget
         traffic for the docker manager's own pane */
      if (parts[0] === 'addLog') { return dockerLogText(parts[1]); }
      return '';
    }
    return dockerLogText(data);
  }

  /* a line nchan replays on subscribe, stamped before this page opened, is another tab's history */
  function isReplayedLine(line) {
    var m = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2}):/.exec(String(line || ''));
    if (!m) { return false; }
    var ts = new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +m[6]).getTime();
    return ts < PAGE_OPENED_AT - 2000;
  }

  /* "1.2 GB" (Unraid's formatBytes shape) -> bytes */
  function bytesOf(text) {
    var m = /^([\d.]+)\s*(B|KB|MB|GB|TB|PB)$/i.exec(String(text == null ? '' : text).trim());
    if (!m) { return 0; }
    var powers = { B: 0, KB: 1, MB: 2, GB: 3, TB: 4, PB: 5 };
    return Math.round(parseFloat(m[1]) * Math.pow(1024, powers[m[2].toUpperCase()])) || 0;
  }

  /* bytes -> the same shape, so a total reads like the rows */
  function bytesText(n) {
    var units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'], i, v;
    if (!(n > 0)) { return '0 B'; }
    i = Math.floor(Math.log(n) / Math.log(1024));
    if (i > units.length - 1) { i = units.length - 1; }
    if (i < 0) { i = 0; }
    v = Math.pow(1024, Math.log(n) / Math.log(1024) - i);
    return (Math.abs(v - Math.round(v)) < 0.05 ? String(Math.round(v)) : v.toFixed(1))
      + ' ' + units[i];
  }

  /* progress (" 45% of 12.3 GB") and addToID (a status word) feed the live block;
     returns true when it changed */
  function noteActivity(payload) {
    var parts = String(payload == null ? '' : payload).split('\0');
    if (parts.length < 3) { return false; }
    var kind = parts[0], id = String(parts[1] || '').trim();
    var text = String(parts[2] || '').replace(/\s+/g, ' ').trim();
    if (id === '' || (kind !== 'progress' && kind !== 'addToID')) { return false; }
    var layer = liveLayers[id];
    if (!layer) {
      layer = liveLayers[id] = { status: '', text: '', pct: -1, total: 0, done: false };
      liveOrder.push(id);
    }
    if (kind === 'addToID') {
      if (text === '' || text === layer.status) { return false; }
      layer.status = text;
      if (text === 'Pull complete' || text === 'Already exists') { layer.done = true; }
      return true;
    }
    if (text === '' || text === layer.text) { return false; }
    var m = /^(\d{1,3})% of (.+)$/.exec(text);
    if (m) {
      var pct = parseInt(m[1], 10), total = bytesOf(m[2]);
      /* a layer's counter never moves backwards */
      if (layer.pct >= 0 && pct < layer.pct) { return false; }
      layer.pct = pct;
      if (total > 0) { layer.total = total; }
    }
    layer.text = text;
    return true;
  }

  /* one header line for the pull, one row per layer in first-seen order, a count
     for the rest; the header percent is bytes done over bytes known */
  function liveText() {
    if (!liveOrder.length) { return ''; }
    var active = [], done = 0, total = 0, have = 0, i, l, cols, lines, head = [];
    for (i = 0; i < liveOrder.length; i++) {
      l = liveLayers[liveOrder[i]];
      if (l.done) { done++; continue; }
      active.push(liveOrder[i]);
      if (l.total > 0 && l.pct >= 0) {
        total += l.total;
        have += Math.round(l.pct * l.total / 100);
      }
    }
    if (total > 0) {
      head.push(Math.min(100, Math.round(have * 100 / total)) + '%');
      head.push(bytesText(have) + ' of ' + bytesText(total));
    }
    if (done > 0) { head.push(done + (done === 1 ? ' layer complete' : ' layers complete')); }
    lines = ['  \u2026' + (head.length ? ' ' + head.join(' \u00b7 ') : '')];
    for (i = 0; i < active.length && i < LIVE_ROWS; i++) {
      l = liveLayers[active[i]];
      cols = [active[i]];
      if (l.status !== '') { cols.push(l.status); }
      if (l.text !== '') { cols.push(l.text); }
      lines.push('      ' + cols.join('  '));
    }
    if (active.length > LIVE_ROWS) {
      lines.push('      \u2026 and ' + (active.length - LIVE_ROWS) + ' more layer'
        + (active.length - LIVE_ROWS === 1 ? '' : 's'));
    }
    return lines.join('\n');
  }

  function liveReset() {
    liveLayers = {};
    liveOrder = [];
  }

  /* throttled, but the first event of a burst paints at once */
  function livePaint() {
    var now = Date.now(), wait = LIVE_PAINT_MS - (now - livePaintedAt);
    if (liveTimer !== null) { return; }
    if (typeof setTimeout !== 'function') {
      livePaintedAt = now;
      consoleRender();
      return;
    }
    if (wait <= 0) {
      livePaintedAt = now;
      consoleRender();
      return;
    }
    liveTimer = setTimeout(function () {
      liveTimer = null;
      livePaintedAt = Date.now();
      consoleRender();
    }, wait);
  }

  function consoleAppend(line, channel) {
    if (line === undefined || line === null) { return; }
    if (channel === 'plugins' && isReplayedLine(line)) { return; }
    if (channel === 'plugins' && historySeen[String(line)]) { return; }
    /* widget traffic repaints the live block */
    if (channel === 'docker' && noteActivity(line)) { livePaint(); }
    var text = (channel === 'docker') ? formatDockerMessage(line) : String(line);
    /* a markup-only payload has no line */
    if (text === '') { return; }
    var plain = text.replace(/\r$/, '');
    var lines = plain.split('\n');
    var updatedHit = false;
    var updatingHit = false;
    for (var i = 0; i < lines.length; i++) {
      if (lines[i] === '' && lines.length > 1) { continue; }
      /* one stream: a 3U line starts an item with a blank line before it, the
         docker install log is indented beneath it */
      var isHeading = channel !== 'docker' && META.test(lines[i])
        && UPDATING_LINE.test(metaMsg(lines[i]));
      if (isHeading && runBuf.length && runBuf[runBuf.length - 1] !== '') { runBuf.push(''); }
      runBuf.push(channel === 'docker' ? '  ' + lines[i] : lines[i]);
      while (runBuf.length > RUN_TAIL) { runBuf.shift(); runDropped++; }
      if (META.test(lines[i])) { consoleBuf.push(lines[i]); }
      /* the row leaves the list on the run's own success line */
      if (applyUpdatedLine(lines[i])) { updatedHit = true; }
      if (applyUpdatingLine(lines[i])) { updatingHit = true; }
    }
    while (consoleBuf.length > CONSOLE_TAIL) { consoleBuf.shift(); consoleTrimmed++; }
    consoleRender();
    /* a row that left repaints the table; a starting row repaints only its cell,
       so the controls under the pointer keep their identity */
    if (updatedHit) { renderAll(); }
    else if (updatingHit) { repaintBusyRows(); }
    readRunResult(plain);
    var meta = META.exec(plain);
    /* only 3U's own DONE ends a run: the OS plugin manager emits `_DONE_` on the same channel */
    if (meta && /^DONE\b/.test(plain.slice(meta[0].length))) { onRunDone(plain); }
    /* `busy` is the lock refusal: that run never started */
    if (meta && /^busy\b/.test(plain.slice(meta[0].length)) && runState.state === 'running') {
      resetRun();
      busyNotice();
    }
  }

  /* the trim note is rendered, never buffered, so it is never mistaken for narration */
  function trimNote() {
    return '[' + consoleTrimmed + ' earlier line' + (consoleTrimmed === 1 ? '' : 's')
      + ' not shown; console keeps the last ' + CONSOLE_TAIL + ']';
  }

  /* warn and error lines get their own classes so the pane can colour them;
     every line is escaped, so the log stays text */
  function consoleLineHtml(line) {
    var s = String(line == null ? '' : line);
    var m = META.exec(s);
    if (!m || m[1] === 'info') { return esc(s); }
    return '<span class="thu-console-' + m[1] + '">' + esc(s) + '</span>';
  }

  function consoleHtml() {
    var out = [];
    if (consoleTrimmed > 0) { out.push(esc(trimNote())); }
    for (var i = 0; i < consoleBuf.length; i++) { out.push(consoleLineHtml(consoleBuf[i])); }
    return out.join('\n');
  }

  /* follow the newest line; the frame callback covers a write during a layout change */
  function scrollToNewest(el) {
    el.scrollTop = el.scrollHeight;
    if (typeof window.requestAnimationFrame === 'function') {
      window.requestAnimationFrame(function () { el.scrollTop = el.scrollHeight; });
    }
  }

  /* the reader is at the bottom when no more than a few pixels are below */
  function atBottom(el) {
    var ch = (typeof el.clientHeight === 'number') ? el.clientHeight : 0;
    var sh = (typeof el.scrollHeight === 'number') ? el.scrollHeight : 0;
    var st = (typeof el.scrollTop === 'number') ? el.scrollTop : 0;
    return sh - st - ch <= 8;
  }

  /* follow the newest line only while the reader is at the bottom: a pane
     scrolled up to read stays where it is when new lines arrive */
  /* html must already be escaped markup: the console builds it from esc()
     only, so innerHTML adds the level spans and never raw log text */
  function paintPre(el, html) {
    var follow = atBottom(el);
    var keep = el.scrollTop;
    el.innerHTML = html;
    if (follow) { scrollToNewest(el); }
    else if (el.scrollTop !== keep) { el.scrollTop = keep; }
  }

  /* the tail of THIS run only, from the line it began on */
  function runText() {
    var start = modalState.start || 0;
    var from = Math.max(0, start - runDropped);
    var lost = Math.max(0, runDropped - start);
    var note = lost > 0
      ? '[' + lost + ' earlier line' + (lost === 1 ? '' : 's') + ' of this run not shown]\n'
      : '';
    var body = note + runBuf.slice(from).join('\n');
    if (runState.state === 'running') {
      var live = liveText();
      if (live !== '') { body += (body === '' ? '' : '\n') + live; }
    }
    return body;
  }

  /* the last text painted: rewriting the same text made the dialog flicker */
  var paintedModal = null;
  var paintedRun = null;

  function consoleRender() {
    var html = consoleHtml() + '\n';
    $('pre.threeu-console-body').each(function () {
      paintPre(this, html);
    });
    var modal = document.getElementById('threeuModalConsole');
    if (!modal) { return; }
    /* the dialog shows the run's whole log, container install steps included */
    var run = runText();
    if (modal === paintedModal && run === paintedRun) { return; }
    paintedModal = modal;
    paintedRun = run;
    /* plain text, never markup: the log comes from the runner and the docker channel */
    paintPre(modal, esc(run) + '\n');
  }

  /* Page memory only for nchan replay: the server's stored console fills a
     fresh tab on open (loadConsoleHistory below). */
  var PAGE_OPENED_AT = Date.now();

  /* Merge the server's stored log into what this tab already shows. Lines
     already present (a live nchan echo received while loading) are not shown
     twice; the combined pane stays chronological and keeps its tail limit. */
  function mergeConsoleLines(lines, total) {
    var i, line, have = {}, added = [];
    for (i = 0; i < consoleBuf.length; i++) {
      have[consoleBuf[i]] = (have[consoleBuf[i]] || 0) + 1;
    }
    for (i = 0; i < lines.length; i++) {
      line = String(lines[i] == null ? '' : lines[i]).replace(/\r$/, '');
      if (!META.test(line)) { continue; }
      historySeen[line] = true;
      if (have[line]) { have[line]--; continue; }
      added.push(line);
    }
    if (total > lines.length) {
      consoleTrimmed = Math.max(consoleTrimmed, total - lines.length);
    }
    if (!added.length) {
      if (consoleTrimmed > 0) { consoleRender(); }
      return;
    }
    consoleBuf = consoleBuf.concat(added);
    consoleBuf.sort(function (a, b) {
      var x = String(a).slice(0, 19), y = String(b).slice(0, 19);
      return x < y ? -1 : (x > y ? 1 : 0);
    });
    while (consoleBuf.length > CONSOLE_TAIL) { consoleBuf.shift(); consoleTrimmed++; }
    consoleRender();
  }

  /* A new tab opens on the server's console log, so history survives a reload
     or a tab switch; scheduled checks wrote there too. */
  function loadConsoleHistory() {
    if (consoleHistoryAsked) { return; }
    consoleHistoryAsked = true;
    var mark = consoleClearCount;
    try {
      api('get-console', {}).done(function (doc) {
        if (mark !== consoleClearCount || !doc || !Array.isArray(doc.lines)) { return; }
        mergeConsoleLines(doc.lines, Number(doc.total) || 0);
      });
    } catch (e) { /* history is optional; live nchan lines still arrive */ }
  }

  function makeSub(channel) {
    if (typeof window.NchanSubscriber !== 'function') { return null; }
    try {
      var sub = new window.NchanSubscriber('/sub/' + channel, { subscriber: 'websocket', reconnectTimeout: 5000 });
      sub.on('message', function (data) { consoleAppend(data, channel); });
      return sub;
    } catch (e) { return null; }
  }

  var consoleCtl = {
    start: function () {
      if (consoleRunning) { return; }
      consoleRunning = true;
      loadConsoleHistory();
      if (!consoleSubs.plugins) { consoleSubs.plugins = makeSub('plugins'); }
      if (!consoleSubs.docker) { consoleSubs.docker = makeSub('docker'); }
      var ch;
      for (ch in consoleSubs) {
        if (consoleSubs[ch]) {
          try { if (!consoleSubs[ch].running) { consoleSubs[ch].start(); } } catch (e) { /* guard, framework pattern */ }
        }
      }
    },
    stop: function () {
      var ch;
      for (ch in consoleSubs) {
        if (consoleSubs[ch]) {
          try { if (consoleSubs[ch].running) { consoleSubs[ch].stop(); } } catch (e) { /* guard */ }
        }
      }
      consoleRunning = false;
    },
    clear: function () {
      consoleClearCount++;
      consoleBuf = [];
      consoleTrimmed = 0;
      historySeen = {};
      /* cleared with the pane, so an open dialog does not replay what was dropped */
      runBuf = [];
      runDropped = 0;
      liveReset();
      if (modalState) { modalState.start = 0; }
      consoleRender();
      /* the stored history goes with it: a new tab opens empty after a Clear */
      try { api('clear-console', {}); } catch (e) { /* the pane is already clear */ }
    },
    lines: function () { return consoleBuf.slice(0); },
    live: function () { return liveText(); }
  };

  /* the click half of an operation, before the runner can narrate it: it takes
     the same path as a channel message */
  function consoleNote(text, level) {
    consoleAppend(logLine(level || 'info', text), 'plugins');
  }

