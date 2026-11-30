/*
 * 3U (Unraid Update Utility) — shared frontend controller, built from the
 * fragments in source/javascript/threeu/ into threeu.js. All four .page shells
 * load it into ONE DOM, so the guard below makes every load after the first a
 * no-op.
 *
 * Public surface:
 *   ThreeU.getStatus()            -> thenable<StatusDoc>   (api.php get-status)
 *   ThreeU.run(cmd, label)        -> thenable<pid>         (StartCommand + modal console + background banner)
 *   ThreeU.refresh()              re-fetch + re-render present panels
 *   ThreeU.console                console pane controller (nchan 'plugins' + 'docker')
 *   ThreeU.changelog(type, id)    -> thenable<ChangelogDoc>
 *   ThreeU.settings.get()/save()  settings API wrappers
 *   ThreeU.fmt                    { digest, age, when }
 *   ThreeU.rowsForView(rows, view) Updates (default) / Errors / Ignored / Ineligible / All row filter
 *   ThreeU.VIEWS                  the view keys
 *   ThreeU.setIgnored(type,id,v)  ignore / un-ignore one item (persisted)
 *
 * Both bulk buttons act on the checked rows 3U can update (bulkTargets);
 * nothing checked greys them out, never falling back to the filter's list.
 *
 * Dev fixture: ?threeu-api=<url> points the data plane at a fixture, accepted
 * only on this page's own origin (10-core.js).
 *
 * Framework facts this relies on:
 *  - StartCommand.php resolves the first word of cmd against
 *    plugins/<any>/scripts/, so commands send the bare script name ("3u check");
 *    a trailing " nchan" routes stdout to the nchan channel 'plugins'.
 *  - NchanSubscriber (dynamix.js) with the framework's own options.
 *  - CSRF: local_prepend.php ends any POST with neither a csrf_token field nor
 *    an X-CSRF-Token header, and the page's ajaxPrefilter appends csrf_token to
 *    every jQuery POST body, which breaks a JSON body. So JSON goes through a
 *    raw XMLHttpRequest with the header, and StartCommand posts carry the field.
 * Policy is never recomputed here: the rows arrive with it.
 */
(function ($) {
  if (window.ThreeU) { return; }

  var API = '/plugins/3u/api.php';
  var START_COMMAND = '/webGui/include/StartCommand.php';
  var RUNNER = '3u'; // plugins/3u/scripts/3u (StartCommand resolves it)
  /* v2: a v1 cache may hold a document fetched through the old unguarded
     ?threeu-api= override, and the cache is painted before the live fetch */
  var CACHE_KEY = 'threeu.status.v2';
  var POLL_MS = 10000;
  var CONSOLE_TAIL = 500;

  /* The one placeholder for a missing value, always the whole cell (inside a
     value cell's font it would read as a different dash). Render via nilSpan(). */
  var NIL = '-';

  function nilSpan() { return '<span class="thu-nil">' + NIL + '</span>'; }

  /* absent, blank, or only dashes: an upstream's own `-` placeholder is missing too */
  function missing(v) {
    if (v === null || v === undefined) { return true; }
    var s = String(v).trim();
    return s === '' || /^[-\u2010-\u2015\u2212]+$/.test(s);
  }

  /* A version cell: the value, or the placeholder. `full` names the whole value
     on hover when the cell shows a shortened form. */
  function cell(v, cls, title, full) {
    if (missing(v)) { return nilSpan(); }
    var tt = fullTitle(full, title);
    return '<span class="' + cls + '"' + (tt ? ' title="' + esc(tt) + '"' : '') + '>' + esc(v) + '</span>';
  }

  /* `latest:423752` is a digest token, not a version: the tag prefix marks it,
     and the cell prints only the six digits, in italics */
  var DIGEST_TOKEN = /^([^:\s]+):([0-9a-f]{6})$/i;

  function cellDigest(v, cls, full) {
    if (missing(v)) { return nilSpan(); }
    var m = DIGEST_TOKEN.exec(String(v));
    if (!m) { return cell(v, cls, null, full); }
    var tt = fullTitle(full, null);
    return '<span class="' + cls + '"' + (tt ? ' title="' + esc(tt) + '"' : '') + '>'
      + '<em>' + esc(m[2]) + '</em></span>';
  }

