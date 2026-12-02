  function wireChangelogBlocks(root) {
    $(root).find('.thu-cl-head').each(function () {
      $(this).off('click').on('click', function () {
        var body = $(this).next('.thu-cl-body');
        body.slideToggle(120);
        var icon = $(this).find('i.fa');
        icon.toggleClass('fa-caret-down').toggleClass('fa-caret-right');
      });
    });
  }

  /* the open dialog root, under sweetalert v1, sweetalert2 or neither (headless) */
  function modalRoot() {
    if (typeof document.querySelector !== 'function') { return null; }
    var sels = ['.sweet-alert', '.swal2-popup'];
    for (var i = 0; i < sels.length; i++) {
      var el = document.querySelector(sels[i]);
      if (el) { return el; }
    }
    return null;
  }

  /* every changelog opens at the top: the reused container keeps the last offset */
  function resetModalScroll(root) {
    root = root || modalRoot();
    if (!root) { return; }
    root.scrollTop = 0;
    if (typeof root.querySelectorAll !== 'function') { return; }
    var nodes = root.querySelectorAll('*');
    for (var i = 0; i < nodes.length; i++) { nodes[i].scrollTop = 0; }
  }

  /* close the way the dialog's own button does: only sweetalert2 has Swal.close() */
  function closeDialog(root) {
    if (root && typeof root.querySelector === 'function') {
      var ok = root.querySelector('button.confirm');
      if (ok && typeof ok.click === 'function') { ok.click(); return; }
    }
    if (window.Swal && typeof window.Swal.close === 'function') { window.Swal.close(); return; }
    if (typeof window.swal === 'function' && typeof window.swal.close === 'function') { window.swal.close(); }
  }

  /* a click on the overlay closes the dialog (.sweet-overlay; or .swal2-container,
     which wraps the dialog, so only a click on the container itself) */
  function clearOutsideClose() {
    var sels = ['.sweet-overlay', '.swal2-container'];
    for (var i = 0; i < sels.length; i++) {
      var el = (typeof document.querySelector === 'function') ? document.querySelector(sels[i]) : null;
      if (el) { el.onclick = null; }
    }
  }

  function attachOutsideClose(root) {
    root = root || modalRoot();
    var sels = ['.sweet-overlay', '.swal2-container'];
    for (var i = 0; i < sels.length; i++) {
      var el = (typeof document.querySelector === 'function') ? document.querySelector(sels[i]) : null;
      if (!el) { continue; }
      el.onclick = function (ev) {
        var wrapsDialog = String(el.className || '').indexOf('swal2-container') >= 0;
        if (wrapsDialog && ev && ev.target && ev.target !== el) { return; }
        closeDialog(root);
      };
      return el;
    }
    return null;
  }

  /* PURE: the release the header names: the tag the API returned, else the
     row's upstream version; '' omits the header, never invents one */
  function releaseHeader(doc, row) {
    if (doc && doc.tag) { return String(doc.tag); }
    if (row && row.upstreamVersion) { return String(row.upstreamVersion); }
    return '';
  }

  /* Every "nothing to show" answer, from one builder: the payload's proof and
     a live read pass the same `reason`, so a row reads the same on every click.
     A rate limit names the token setting (60 requests an hour without one);
     'notfound' (a dead repo) is where the template's Project field helps. */
  function emptyChangelog(doc, row) {
    var reason = doc && doc.reason ? String(doc.reason) : '';
    var name = esc(row && row.name ? row.name : '');
    var repo = (row && row.repoUrl) ? safeUrl(row.repoUrl) : null;
    var slug = repo ? repoSlug(repo) : null;
    var link = repo
      ? '<a href="' + esc(repo) + '" target="_blank" rel="noreferrer">'
        + esc(slug || repo) + '</a>'
      : null;
    var forge = doc && doc.forge ? String(doc.forge) : 'GitHub';
    if (reason === 'ratelimited' && forge !== 'GitHub') {
      return '<p class="threeu-empty"><i class="fa fa-hourglass-half"></i> ' + esc(forge)
        + ' is rate limiting 3U. The window resets on its own, then the notes can be fetched again.</p>';
    }
    if (reason === 'ratelimited') {
      return '<p class="threeu-empty"><i class="fa fa-hourglass-half"></i> GitHub is rate limiting 3U'
        + (doc.tokenSet
          ? '. The token\'s hourly budget is used up; the window resets on its own, then the notes can be fetched again.'
          : ', and no GitHub token is set. <b>Without a token GitHub allows 60 requests an hour, and they are used up.</b>'
            + ' A token raises the limit to 5,000 an hour: set one under Settings &gt; User Utilities &gt; 3U.')
        + '</p>';
    }
    if (reason === 'forbidden') {
      return '<p class="threeu-empty"><i class="fa fa-lock"></i> ' + esc(forge) + ' refused the request for <b>'
        + name + '</b> (403, forbidden).'
        + (doc.tokenSet && forge === 'GitHub' ? ' The token may not have permission to read this repository.' : '')
        + ' No release notes can be read from it.</p>';
    }
    if (reason === 'nonotes') {
      return '<p class="threeu-empty"><i class="fa fa-info-circle"></i> No release notes are published for <em>'
        + esc(doc.tag ? String(doc.tag) : name) + '</em>.</p>';
    }
    if (reason === 'noreleases') {
      return '<p class="threeu-empty"><i class="fa fa-info-circle"></i> No release notes found for <b>'
        + name + '</b>.'
        + (link ? ' 3U reads ' + forgeName(repo) + ' releases from ' + link + ', and that repository publishes no releases.'
                : ' 3U found no GitHub or Codeberg repository that publishes releases for this image.')
        + '</p>';
    }
    if (reason === 'notfound') {
      return '<p class="threeu-empty"><i class="fa fa-info-circle"></i> No release notes found for <b>'
        + name + '</b>.'
        + (link ? ' The ' + forgeName(repo) + ' repository 3U reads for this row (' + link + ') does not answer.' : '')
        + ' If the image\'s project is a different GitHub or Codeberg repository, put its URL in the Project field'
        + ' of the Unraid container template.</p>';
    }
    return '<p class="threeu-empty"><i class="fa fa-info-circle"></i> No changelog found for '
      + name + '.</p>';
  }

  /* a rolling word, a digest token or anything not starting with a number names no release */
  var MU_TAG = /^(?:latest|stable|main|master|edge|develop|nightly|rolling|current|lts|beta|alpha|rc|preview|production|prod|release|canary|insider)$/i;

  function wantedIsVersion(want) {
    var s = String(want === null || want === undefined ? '' : want);
    if (s === '') { return false; }
    if (MU_TAG.test(s)) { return false; }
    if (typeof DIGEST_TOKEN !== 'undefined' && DIGEST_TOKEN.test(s)) { return false; }
    return /^v?\d/.test(s);
  }

  function showChangelog(type, row) {
    if (!row || !safeId(row.id)) { return; }
    var head = esc(row.name) + ': changelog';
    /* the payload already proves there is nothing: answer with no request */
    if (row.changelog && row.changelog.empty) {
      if (typeof window.swal === 'function') {
        var cause = String(row.changelog.empty);
        window.swal({ title: head, html: true, animation: 'none', confirmButtonText: 'Close',
          text: emptyChangelog({ reason: cause }, row) + '<hr>' });
        resetModalScroll();
        attachOutsideClose();
      }
      return;
    }
    /* open at once with a loading line; the notes land in the same box */
    if (typeof window.swal === 'function') {
      window.swal({ title: head, html: true, animation: 'none', confirmButtonText: 'Close',
        text: '<div id="threeuClBody"><p class="threeu-sub thu-cl-loading">Loading release notes\u2026</p></div><hr>' });
      resetModalScroll();
      attachOutsideClose();
    }
    /* every interpolation is escaped, and the body goes through renderChangelogText */
    function fill(inner) {
      var box = (typeof document.getElementById === 'function')
        ? document.getElementById('threeuClBody') : null;
      if (box) {
        box.innerHTML = inner;
        resetModalScroll();
        wireChangelogBlocks(document);
        return;
      }
      if (typeof window.swal === 'function') {
        window.swal({ title: head, text: inner + '<hr>', html: true,
          animation: 'none', confirmButtonText: 'Close' });
        resetModalScroll();
        attachOutsideClose();
        wireChangelogBlocks(document);
      }
    }
    var d = changelog(type, row.id);
    d.done(function (doc) {
      /* what the backend narrated goes to the console */
      if (doc && doc.narration && doc.narration.length) {
        for (var n = 0; n < doc.narration.length; n++) {
          consoleAppend(String(doc.narration[n]), 'plugins');
        }
      }
      var release = releaseHeader(doc, row);
      var meta = [];
      if (doc && doc.source) {
        /* the source name is the link; safeUrl first: esc() does not stop a javascript: URL */
        var sourceHref = doc.url ? safeUrl(doc.url) : null;
        meta.push('source: ' + (sourceHref
          ? '<a href="' + esc(sourceHref) + '" target="_blank" rel="noreferrer">' + esc(doc.source) + '</a>'
          : esc(doc.source)));
      }
      if (doc && doc.publishedAt) { meta.push('published ' + esc(fmt.when(doc.publishedAt))); }
      if (doc && doc.fresh) { meta.push('fetched just now'); }
      else if (doc && doc.fetchedAt) { meta.push('fetched ' + esc(fmt.when(doc.fetchedAt))); }
      var body, disclaim = '';
      if (doc && doc.text) {
        /* 3U's notices sit in their own frame, never read as the release's own text */
        var notices = '';
        if (doc.fallback === 'newest-release') {
          /* the row names a release the repo does not publish: the one substitution, always announced */
          /* the missing version in italics; a rolling tag or digest token is not a version and is left out */
          var want = (doc && doc.wanted) ? String(doc.wanted)
            : ((row && row.upstreamVersion) ? String(row.upstreamVersion) : '');
          notices += '<p class="threeu-sub thu-cl-note"><i class="fa fa-exclamation-triangle"></i> '
            + 'Unable to find a changelog associated with this release'
            + (wantedIsVersion(want) ? ' (<em>' + esc(want) + '</em>)' : '')
            + '. Displaying the most recent changelog instead.</p>';
        }
        /* the notice goes above the release header */
        disclaim = notices !== '' ? '<div class="thu-cl-disclaim">' + notices + '</div>' : '';
        body = renderChangelogText(doc.text);
        if (doc.previous && doc.previous.length) {
          body += renderPreviousReleases(doc.previous);
        }
      } else {
        body = emptyChangelog(doc, row);
      }
      /* the content scrolls under a fixed title; the meta line hangs under it */
      var html = '<div class="thu-cl-scroll">' +
        (meta.length ? '<div class="threeu-sub thu-cl-meta">' + meta.join(' &middot; ') + '</div>' : '') +
        disclaim +
        (release ? '<div class="thu-cl-rel"><i class="fa fa-tag"></i> Release ' + esc(release) + '</div>' : '') +
        body + '</div>';
      fill(html);
    });
    d.fail(function (err) {
      var why = err && err.message ? err.message : 'request failed';
      /* the dialog is transient: the console keeps the record */
      consoleNote('changelog unavailable for ' + (row.name || row.id) + ': ' + why, 'error');
      fill('<p class="threeu-empty"><i class="fa fa-exclamation-triangle"></i> Changelog unavailable: '
        + esc(why) + '</p>');
    });
  }

