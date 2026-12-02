  /* Chips + cells (labels only: policy came pre-computed on the row) */
  function chip(cls, label, title) {
    return '<span class="thu-chip thu-chip-' + cls + '"' + (title ? ' title="' + esc(title) + '"' : '') + '>' + esc(label) + '</span>';
  }

  /* Every status pill in one table: its colour family, label and hover. No
     colour is shared between families (tests/StatusPillTest.php holds the
     stylesheet to this). The hover says what the pill means for the reader. */
  var PILL = {
    update: {
      cls: 'update', label: 'update available',
      help: 'A newer version is ready to install.'
    },
    tooNew: {
      cls: 'pending', label: 'pending',
      help: 'Auto-update for this application is paused until the release meets your minimum age threshold.'
    },
    major: {
      cls: 'major', label: 'major',
      help: 'A new major version is available. Major versions can change how the application works; read the release notes before updating.'
    },
    majorHeld: {
      cls: 'major', label: 'major',
      help: 'A new major version. Auto-update skips major versions (Settings > Skip major versions); update it manually when you are ready.'
    },
    notOffered: {
      cls: 'held', label: 'not offered',
      help: 'An update is available upstream, but 3U is not offering it.'
    },
    upToDate: {
      cls: 'ok', label: 'up to date',
      help: 'This entry is already up to date.'
    },
    ignored: {
      cls: 'ignored', label: 'ignored',
      help: 'You ignored this entry. It is excluded from being auto-updated and displayed in the update list until you un-ignore it.'
    },
    pinned: {
      cls: 'pinned', label: 'pinned',
      help: 'This container tracks a fixed tag instead of a rolling one such as "latest".'
    },
    ineligible: {
      cls: 'unknown', label: 'ineligible',
      help: 'Docker Compose runs this container; update it from the compose stack.'
    },
    noSource: {
      cls: 'unknown', label: 'no update source',
      help: 'This plugin has no download address, so 3U cannot check it for updates.'
    },
    /* a registry 429: the version shown may be old; a warning, never a hold or a failure */
    rateLimited: {
      cls: 'warning', label: 'warning',
      help: 'The image registry rate-limited 3U while checking this entry so the version shown may be stale.'
    },
    /* a dockerman container whose template file is gone: nothing can be checked
       until it is restored; a warning, never the error pill */
    noTemplate: {
      cls: 'warning', label: 'warning',
      help: 'Unraid manages this container, but its template file is missing, so 3U cannot check or update it. Restore the template from the Docker tab.'
    },
    /* every error state wears this one pill; the hover says which (ERROR_REASON) */
    error: {
      cls: 'error', label: 'error',
      help: 'The last check failed for this entry. Run a check again.'
    }
  };

  function pill(id) {
    var p = PILL[id];
    return chip(p.cls, p.label, p.help);
  }

  /* the only way an error pill is built: one label, one colour, the reason on the hover */
  function errorPill(why) {
    return chip(PILL.error.cls, PILL.error.label, why);
  }

  function filterReason(row) {
    /* display only: the age-held pill reads the same on both tabs */
    if (row.heldReason === 'age') { return pill('tooNew'); }
    if (row.heldReason === 'major') { return pill('majorHeld'); }
    return pill('notOffered');
  }

  /* error code -> the hover sentence and what to do; the pill always reads "error" */
  var ERROR_REASON = {
    'no-upstream': 'The plugin download address did not answer. It may have moved or the network was down.',
    'plg-parse': 'The installed plugin file is damaged. Reinstall the plugin.',
    'docker': 'Docker did not answer, so this container was not checked. Start Docker, then check again.',
    'digest-unknown': '3U could not read this image\'s update data, so it could not check the image.',
    'no-plane-entry': 'Neither Unraid nor 3U could read this image\'s current version from its registry. The registry may be down or limiting requests; the next check tries again.',
    'digest-missing': 'Neither Unraid nor 3U could read this image\'s current version from its registry. The registry may be down or limiting requests, or the image may not come from a registry at all (for example, one built on this server).',
    'unmanaged': 'This container has no Unraid template and is not part of a Docker Compose stack, so 3U cannot check or update it. Recreate it from a template or a Compose stack.'
  };

  function errorExplain(row) {
    var code = String(row && row.error ? row.error : 'unknown');
    return ERROR_REASON[code] || PILL.error.help;
  }

  /* A container 3U cannot check because something else updates it (a Compose
     stack): the yellow `ineligible` pill. Containers only: plugins have no
     templates or update plane. */
  function unverifiable(row, type) {
    if (!row || type !== 'containers') { return null; }
    if (row.manager !== 'composeman') { return null; }
    return { cls: PILL.ineligible.cls, label: PILL.ineligible.label, help: PILL.ineligible.help };
  }

  /* the run-level codes (docs/api.md) as the reason they stand for */
  var LAST_ERROR_REASON = {
    network: 'the connectivity check failed, so nothing was checked',
    docker: 'the Docker service did not answer, so containers were not checked',
    partial: 'one phase of the check could not complete (see the Errors view)'
  };

  function lastErrorText(code) {
    var c = String(code);
    return LAST_ERROR_REASON[c] ? c + ': ' + LAST_ERROR_REASON[c] : c;
  }

  /* the pin pill rides every pinned row, once, beside the other chips */
  function statusChips(row, type) {
    var out = '';
    var unknownPill = false;
    var pinnedRow = type === 'containers' && row.scheme === 'pinned';
    var un = unverifiable(row, type);
    var errWhy = row.error ? errorExplain(row) : null;
    /* no template: nothing was checked, so no status, and the pill says why */
    var noTpl = type === 'containers' && row.warning === 'template-missing';
    /* a new major version always wears the major pill; only pending depends on age */
    var major = row.available && !errWhy && !noTpl && (row.majorBump || row.heldReason === 'major');
    var majorShown = false;
    if (errWhy) {
      out += errorPill(errWhy);
    } else if (noTpl) {
      out += pill('noTemplate');
    } else if (row.available && !row.ignored && row.heldReason === 'age') {
      /* an offered update the automatic phase waits on: a wait, never a refusal */
      out += pill('tooNew');
    } else if (major) {
      /* the major pill stands in for "update available" */
      out += pill(!row.ignored && row.heldReason === 'major' ? 'majorHeld' : 'major');
      majorShown = true;
    } else if (row.available && (row.flagged || row.ignored)) {
      /* ignoring takes an item out of the update list, not out of "upstream is newer" */
      out += pill('update');
    } else if (row.available) {
      out += filterReason(row);
    } else if (type === 'plugins' && row.upstreamVersion === null) {
      out += pill('noSource');
    } else if (un) {
      out += chip(un.cls, un.label, un.help);
      unknownPill = true;
    } else {
      out += pill('upToDate');
    }
    /* beside pending, a young major release still says it is a major version */
    if (major && !majorShown) {
      out += ' ' + pill('major');
    }
    /* the ignore pill is additive; an ignored row loses the age pill */
    if (row.ignored) {
      out += ' ' + pill('ignored');
    }
    if (pinnedRow) {
      out += ' ' + pill('pinned');
    }
    if (un && !unknownPill) { out += ' ' + chip(un.cls, un.label, un.help); }
    if (row.rateLimited) {
      out += ' ' + pill('rateLimited');
    }
    /* a container's run state is the dot on its title */
    return out;
  }

  /* the cell's note, plus the untruncated value when the screen shows less;
     no title when it would only repeat the text */
  function fullTitle(full, note) {
    var parts = [];
    if (note) { parts.push(String(note)); }
    var f = (full === null || full === undefined) ? '' : String(full);
    if (f !== '') { parts.push(f); }
    return parts.join(', ');
  }

  /* version cells wrap, never cut; VALUE_FIT_AT only decides whether the hover names the value */
  /* Docker's whale mark as Docker Hub draws it (its site logo), scaled into 24x24 */
  var DOCKER_WHALE = 'M20.664 4.765C19.211 4.765 18.032 5.944 18.032 7.397C18.032 5.944 16.854 4.765 15.4 4.765L12.064 4.765L12.064 6.884C12.064 8.509 13.382 9.827 15.007 9.827L16.675 9.827L16.675 11.404L15.057 11.404C12.534 11.404 10.489 9.359 10.489 6.836L10.489 4.765L4.284 4.765C1.918 4.765 0 6.683 0 9.049L0 14.951C0 17.317 1.918 19.235 4.284 19.235L15.057 19.235C17.424 19.235 19.342 17.317 19.342 14.951L19.342 9.827L21.057 9.827C22.682 9.827 24 8.509 24 6.884L24 4.765L20.664 4.765Z';
  /* Codeberg's mountain mark (Simple Icons, CC0), in the same 24x24 box */
  var CODEBERG_MARK = 'M11.955.49A12 12 0 0 0 0 12.49a12 12 0 0 0 1.832 6.373L11.838 5.928a.187.14 0 0 1 .324 0l10.006 12.935A12 12 0 0 0 24 12.49a12 12 0 0 0-12-12 12 12 0 0 0-.045 0zm.375 6.467l4.416 16.553a12 12 0 0 0 5.137-4.213z';

  var VALUE_FIT_AT = 19;

  function longValue(v) {
    if (v === null || v === undefined) { return null; }
    var s = String(v);
    return s.length > VALUE_FIT_AT ? s : null;
  }

  function versionCells(row, type) {
    var cur, up;
    /* with an update on offer the installed value turns red and the upstream value green */
    var newCls = row.available ? ' thu-new' : '';
    var oldCls = row.available ? ' thu-old' : '';
    if (type === 'containers') {
      var remoteD = fmt.digest(row.remoteDigest);
      /* the registry's version for the row's own tag, else the digest: never blank */
      var upv = row.upstreamVersion;
      /* the payload's word for Current, else the tag: never blank */
      var curv = !missing(row.installedVersion) ? row.installedVersion : row.tag;
      /* the whole value is the hover; a digest token shows six digits in italics */
      var curTok = DIGEST_TOKEN.exec(String(curv));
      cur = !missing(curv)
        ? cellDigest(curv, 'thu-version thu-cur' + oldCls,
            curTok !== null && !missing(row.localDigestFull)
              ? String(row.localDigestFull) : curv)
        : nilSpan();
      if (!missing(upv)) {
        /* a digest token's hover names the whole hash, not the six digits again */
        var tok = DIGEST_TOKEN.exec(String(upv));
        up = cellDigest(upv, 'thu-version' + newCls,
          tok !== null && !missing(row.remoteDigestFull)
            ? String(row.remoteDigestFull) : upv);
      } else if (!missing(row.remoteDigest)) {
        /* no upstream version: the six digits of the remote digest, in italics, never blank */
        var tagd = !missing(row.tag) ? String(row.tag) + ':' : '';
        up = cellDigest(tagd + remoteD, 'thu-mono' + newCls, row.remoteDigestFull);
      } else {
        up = nilSpan();
      }
    } else {
      cur = cell(row.installedVersion, 'thu-version thu-cur' + oldCls, null,
        row.installedVersion);
      up = cell(row.upstreamVersion, 'thu-version' + newCls, null,
        row.upstreamVersion);
    }
    return { current: cur, upstream: up };
  }

