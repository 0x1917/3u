  /* Run state: what the landing panel says a run is doing */
  /* Driven by the runner's own signals (the click, `DONE <mode>`, `busy`, and
     state.json through get-status), never a timer. While a run is in flight no
     "last checked" time shows; afterwards only a lastCheck from this run counts. */
  var RUN_TEXT = {
    started: 'Checking\u2026 started ',      /* + the run's start clock */
    progress: 'Checking\u2026 in progress',  /* a run this page did not start */
    updateProgress: 'Updating\u2026 in progress', /* an update run this page did not start */
    done: 'Check complete: last checked ',
    failed: 'Check failed: last checked ',
    /* an update run keeps its own wording until it has finished */
    updating: 'Updating\u2026 started '
  };
  var CHECK_LABEL = '<i class="fa fa-refresh"></i> Check now';
  var CHECK_LABEL_BUSY = '<i class="fa fa-refresh thu-spin"></i> Checking\u2026';

  /* `mode` is the runner mode tracked (`check`, `update`, `update-all`); only
     its own `DONE <mode>` line, or the backend's record of the run, ends it */
  var runState = { state: 'idle', mode: '', startedAt: 0, startedClock: '', endedAt: 0, awaiting: false };

  function clockOf(ms) {
    var d = new Date(ms);
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    return pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
  }

  function runMode(cmd) {
    var m = /^\S+\s+([\w-]+)/.exec(String(cmd || ''));
    return m ? m[1] : '';
  }

  /* the run the BACKEND reports: this page's own click, another tab, cron, or
     a reload. '' idle, else the mode (`check`, `update`, `update-all`) */
  function backendRun() {
    var s = state.status;
    if (!s) { return ''; }
    if (s.running) { return s.runningMode || 'check'; }
    return s.checking ? 'check' : '';
  }

  /* this page started a check, or the backend says a check runs */
  function checkRunning() {
    if (runState.state === 'running' && runState.mode === 'check') { return true; }
    return backendRun() === 'check';
  }

  /* any run owns the refresh controls: nothing else starts until it finishes */
  function busyRun() {
    return runState.state === 'running' || backendRun() !== '';
  }

  /* lastCheck counts only when it belongs to THIS run; an update is dated by
     lastUpdate; until either lands, the clock the run ended on */
  function checkedWhen() {
    var s = state.status;
    var t = s && s.lastCheck ? Date.parse(s.lastCheck) : NaN;
    if (!isNaN(t) && runState.startedAt && t >= runState.startedAt) { return fmt.when(s.lastCheck); }
    var u = s && s.lastUpdate && s.lastUpdate.ts ? Date.parse(s.lastUpdate.ts) : NaN;
    if (!isNaN(u) && runState.startedAt && u >= runState.startedAt) { return fmt.when(s.lastUpdate.ts); }
    return fmt.when(new Date(runState.endedAt || Date.now()).toISOString());
  }

  function checkStatusHtml() {
    if (runState.state === 'running' && runState.mode === 'check') {
      return '<i class="fa fa-refresh thu-spin"></i> ' + RUN_TEXT.started + esc(runState.startedClock);
    }
    if (runState.state === 'done' && runState.mode === 'check') {
      return '<i class="fa fa-check thu-ok"></i> ' + RUN_TEXT.done + esc(checkedWhen());
    }
    if (runState.state === 'failed' && runState.mode === 'check') {
      return '<i class="fa fa-exclamation-triangle thu-warn"></i> ' + RUN_TEXT.failed + esc(checkedWhen());
    }
    var remote = backendRun();
    if (remote === 'check') {
      return '<i class="fa fa-refresh thu-spin"></i> ' + RUN_TEXT.progress;
    }
    if (remote !== '') {
      return '<i class="fa fa-refresh thu-spin"></i> ' + RUN_TEXT.updateProgress;
    }
    /* an update run leaves the last CHECK time standing: it is still true */
    return 'Last checked: ' + esc(fmt.when(state.status ? state.status.lastCheck : null));
  }

  /* the list stamp moves only when a check ran; during a run it says what the run is doing */
  function checkStampText() {
    if (runState.state === 'running') {
      return (runState.mode === 'check' ? RUN_TEXT.started : RUN_TEXT.updating) + runState.startedClock;
    }
    var remote = backendRun();
    if (remote === 'check') { return RUN_TEXT.progress; }
    if (remote !== '') { return RUN_TEXT.updateProgress; }
    return 'Last checked: ' + fmt.when(state.status ? state.status.lastCheck : null);
  }

  function beginRun(mode) {
    var now = Date.now();
    runState = { state: 'running', mode: mode, startedAt: now, startedClock: clockOf(now), endedAt: 0, awaiting: false };
    liveReset();
    clearUpdatingNow();
    runProgress = { seen: {}, n: 0, total: 0 };
    renderAll();
  }

  /* `DONE <mode>` ends only the run of that mode. Check::run clears lastError
     when it starts, so a lastError in the next read is THIS run's verdict. */
  function endRun(mode) {
    if (runState.state !== 'running' || runState.mode !== mode) { return; }
    runState.state = 'done';
    runState.endedAt = Date.now();
    runState.awaiting = (mode === 'check');
    clearUpdatingNow();
    renderAll();
  }

  function failCheckRun() {
    if (!runState.endedAt) { runState.endedAt = Date.now(); }
    runState.awaiting = false;
    if (runState.state !== 'failed') {
      runState.state = 'failed';
      renderAll();
    }
  }

  function resetRun() {
    runState = { state: 'idle', mode: '', startedAt: 0, startedClock: '', endedAt: 0, awaiting: false };
    clearUpdatingNow();
    renderAll();
  }

  function checkOutcome(doc) {
    if (!runState.awaiting) { return; }
    runState.awaiting = false;
    if (doc && doc.lastError) { failCheckRun(); }
  }

  /* a missed DONE line (dropped message, background tab) is recovered from
     state.json: no check in flight and a lastCheck, or lastUpdate.ts, at or
     after the run's start */
  function reconcileRun(doc) {
    if (runState.state !== 'running' || !doc) { return; }
    if (runState.mode !== 'check') {
      var u = doc.lastUpdate && doc.lastUpdate.ts ? Date.parse(doc.lastUpdate.ts) : NaN;
      if (!isNaN(u) && u >= runState.startedAt) { endRun(runState.mode); }
      return;
    }
    var t = doc.lastCheck ? Date.parse(doc.lastCheck) : NaN;
    if (doc.checking || isNaN(t) || t < runState.startedAt) { return; }
    endRun('check');
    checkOutcome(doc);
  }

  /* Execution plane: StartCommand + modal + background banner */
  var modalState = { open: false, pid: 0, done: false, start: 0, mode: '' };

  /* `RESULT partial 4/7 failed=3`, published before DONE: a failed run never gets a green "Finished" */
  var RESULT_LINE = /^RESULT (\w+) (\d+)\/(\d+)(?: failed=(\d+))?/;
  var runResult = null;

  function readRunResult(plain) {
    if (!META.test(plain)) { return; }
    var m = RESULT_LINE.exec(metaMsg(plain));
    if (!m) { return; }
    runResult = {
      status: m[1],
      updated: parseInt(m[2], 10),
      attempted: parseInt(m[3], 10),
      failed: parseInt(m[4] || '0', 10)
    };
  }

  function modalTitle() {
    return document.getElementById('threeuModalTitle');
  }

  /* Minimize while in flight, Close once done; sweetalert v1 has no button
     handle, so the label is rewritten on the control (a no-op headless) */
  function setModalConfirmLabel(text) {
    if (typeof document.querySelector !== 'function') { return; }
    var btn = document.querySelector('.sweet-alert button.confirm');
    if (btn) { btn.textContent = text; }
  }

  function markModalFinished() {
    /* the finished sentence goes under the console; literals only, safe for innerHTML */
    var note = document.getElementById('threeuModalNote');
    if (note) {
      if (modalState.mode === 'check') {
        note.innerHTML = '<em>The refresh finished successfully!</em>';
      } else if (runResult && (runResult.status === 'failed' || runResult.status === 'partial')) {
        note.innerHTML = 'The update was unsuccessful, please review the logs above.';
      } else {
        note.innerHTML = 'The update finished successfully!';
      }
    }
    setModalConfirmLabel('Close');
    var t = modalTitle();
    if (!t) { return; }
    if (runResult && (runResult.status === 'failed' || runResult.status === 'partial')) {
      var n = runResult.failed || (runResult.attempted - runResult.updated);
      t.innerHTML = 'Finished with ' + n + ' failed <i class="fa fa-exclamation-triangle"></i>';
      t.className = 'thu-warn';
      return;
    }
    t.innerHTML = 'Finished <i class="fa fa-check"></i>';
    t.className = 'thu-ok';
  }

  function onRunDone(line) {
    liveReset();
    if (modalState.open) { markModalFinished(); }
    modalState.done = true;
    /* a backgrounded run shows its outcome in the banner before it leaves */
    finishRunBanner();
    /* the runner's own DONE mode ends the tracked run */
    var doneMode = /^DONE ([\w-]+)/.exec(metaMsg(line));
    if (doneMode) { endRun(doneMode[1]); }
    for (var i = 0; i < doneHooks.length; i++) { try { doneHooks[i](line); } catch (e) { /* hook isolation */ } }
    /* the run changed the box: repaint even when the document reads the same */
    refresh({ force: true }).done(function (doc) { checkOutcome(doc); });
  }

  /* The run dialog, for a run start and the banner's Re-open. Closing never
     stops the run. Returns false with no swal (headless) so the caller falls
     back to the banner. */
  function openRunDialog(label) {
    if (typeof window.swal !== 'function') { return false; }
    /* a run dialog must not inherit a changelog's outside-click close */
    clearOutsideClose();
    window.swal({
      title: esc(label) + ": <span id=\"threeuModalTitle\">In progress" + runProgressSuffix() + " <i class=\"fa fa-refresh thu-spin\"></i></span>",
      /* the note element stays empty until markModalFinished() writes into it */
      text: "<pre id=\"threeuModalConsole\" class=\"threeu-changelog\"></pre>" +
        "<p id=\"threeuModalNote\" class=\"thu-modal-note\"></p>",
      html: true,
      animation: 'none',
      showConfirmButton: true,
      confirmButtonText: 'Minimize'
    }, function () {
      modalState.open = false;
      if (!modalState.done) { showRunBanner(label, modalState.pid, modalState.mode); }
    });
    modalState.open = true;
    /* re-opened after the run ended: show the real state, not "In progress" */
    if (modalState.done) { markModalFinished(); }
    consoleRender();
    return true;
  }

  /* The background banner (top-right) while the dialog is minimized. There is
     no abort: a run finishes on its own. It names the kind of run and its
     progress ("Update running in background (2/5)"). */
  function showRunBanner(label, pid, mode) {
    dismissRunBanner();
    var b = document.createElement('div');
    b.className = 'threeu threeu-runbanner';
    b.id = 'threeuRunBanner';
    b.setAttribute('role', 'status');

    var icon = document.createElement('i');
    /* the marker class is what finishRunBanner() swaps for the outcome icon */
    icon.className = 'fa fa-refresh thu-spin thu-run-icon';

    var span = document.createElement('span');
    span.className = 'thu-run-text';
    /* one of two literal sentences: nothing here for innerHTML to carry but text */
    span.innerHTML = (mode === 'check' ? 'Check' : 'Update') + ' running in background' + runProgressSuffix();

    var restore = document.createElement('button');
    restore.type = 'button';
    restore.className = 'thu-run-restore';
    restore.title = 'Re-open the run dialog';
    restore.innerHTML = '<i class="fa fa-expand"></i>';
    restore.onclick = function () { reopenRunDialog(label); };

    var close = document.createElement('button');
    close.type = 'button';
    close.className = 'thu-run-close';
    close.title = 'Dismiss';
    close.innerHTML = '<i class="fa fa-times"></i>';
    close.onclick = function () { dismissRunBanner(); };

    b.appendChild(icon);
    b.appendChild(span);
    b.appendChild(restore);
    b.appendChild(close);
    document.body.appendChild(b);
  }

  function reopenRunDialog(label) {
    /* the banner steps aside only when the dialog really came back */
    if (!openRunDialog(label)) { return; }
    dismissRunBanner();
  }

  function dismissRunBanner() {
    if (runBannerTimer) { clearTimeout(runBannerTimer); runBannerTimer = null; }
    var b = document.getElementById('threeuRunBanner');
    if (b && b.parentNode) { b.parentNode.removeChild(b); }
  }

  /* long enough to read the outcome and reach Re-open */
  var RUN_BANNER_DONE_MS = 10000;
  var runBannerTimer = null;

  /* the run's verdict in the banner's words, from the RESULT line's counts */
  function bannerOutcomeText() {
    var kind = (modalState.mode === 'check') ? 'Check' : 'Update';
    if (runResult && (runResult.status === 'failed' || runResult.status === 'partial')) {
      var n = runResult.failed || (runResult.attempted - runResult.updated);
      return kind + ' finished with ' + n + ' failed';
    }
    return kind + ' finished successfully!';
  }

  /* the finished banner: the outcome in place of "running", Re-open kept */
  function finishRunBanner() {
    var b = document.getElementById('threeuRunBanner');
    if (!b) { return; }
    /* the same check/warning pair the dialog title wears */
    var icon = b.getElementsByClassName('thu-run-icon')[0];
    if (icon) {
      var failed = runResult && (runResult.status === 'failed' || runResult.status === 'partial');
      icon.className = failed ? 'fa fa-exclamation-triangle thu-warn thu-run-icon'
                              : 'fa fa-check thu-ok thu-run-icon';
    }
    var span = b.getElementsByClassName('thu-run-text')[0];
    if (span) {
      /* literal shapes from a fixed noun and a count: no request data */
      span.innerHTML = bannerOutcomeText();
    }
    runBannerTimer = setTimeout(function () { runBannerTimer = null; dismissRunBanner(); }, RUN_BANNER_DONE_MS);
  }

  function busyNotice() {
    if (typeof window.swal === 'function') {
      window.swal({
        title: 'Already running',
        text: 'Another 3U operation is in progress. Wait for it to finish (see the console pane).',
        html: true,
        animation: 'none',
        type: 'info',
        confirmButtonText: 'Ok'
      });
    }
  }

  function run(cmd, label) {
    var d = $.Deferred();
    label = label || '3U operation';
    /* a new run starts with no result */
    runResult = null;
    consoleCtl.start();
    /* tracked from the click until its `DONE <mode>`: the refresh controls and the stamp read this */
    var mode = runMode(cmd);
    if (mode) { beginRun(mode); }
    /* the total is known at the start: the command names it, or the tab's flagged set does */
    runProgress.total = runTotalFor(cmd);
    /* the run's own log starts here; the pane keeps the session history */
    runDropped = 0;
    var runStart = runBuf.length;
    /* a press that never reaches the runner still leaves a trace */
    if (mode === 'check') { consoleNote('refresh triggered: checking for updates'); }
    /* POST {cmd: "<cmd> nchan", start: 0} answers the pid as text, 0 if refused;
       csrf_token travels as a plain form field */
    $.post(START_COMMAND, { cmd: cmd + ' nchan', start: 0, csrf_token: window.csrf_token || '' })
      .done(function (resp) {
        var pid = parseInt(resp, 10);
        if (!pid || isNaN(pid)) {
          /* StartCommand refused: nothing will narrate this run, so say why */
          consoleNote('run refused: another operation is already running', 'warn');
          busyNotice();
          if (mode) { resetRun(); }
          d.resolve(0);
          return;
        }
        modalState = { open: true, pid: pid, done: false, start: runStart, mode: mode };
        if (!openRunDialog(label)) {
          /* no swal (headless): straight to the banner */
          modalState.open = false;
          showRunBanner(label, pid, mode);
        }
        consoleRender();
        d.resolve(pid);
      })
      .fail(function () {
        if (mode) { resetRun(); }
        d.reject({ code: 'network', message: 'Failed to start command' });
      });
    return d.promise();
  }

