/*
 * 3U — changelog rendering harness (node, zero dependencies).
 *
 * renderChangelogText() is the pure formatter behind the changelog dialog, and
 * linkify() the URL-to-anchor pass applied to its (already escaped) text; the
 * markdown passes (mdBlock/mdInline/headingText/decodeEntities) and the esc()
 * helper they build on are extracted from the same shipped threeu.js source.
 * This harness exercises them on the changelog texts real .plg <CHANGES> and
 * GitHub release bodies produce: a lead-in legend before the first version
 * header, plain version headers, CA-style trailing hashes, bodies with no
 * version header at all, markdown bodies, ornamented dockerMan headers
 * ("&nbsp;&nbsp;&nbsp;🚀"), and links (bare and markdown). The dialog
 * helpers — scroll reset, the outside click that dismisses the dialog and the
 * dialog's own centring rule — are driven against a stub DOM and the
 * shipped stylesheet.
 * Run by tests/JsViewTest.php under node; exits non-zero on any failure.
 */
'use strict';

const fs = require('fs');
const path = require('path');

const SRC = process.argv[2]
  || path.join(__dirname, '..', '..', 'source', 'javascript', 'threeu.js');
const src = require('./threeu-source').source();
const CSS = fs.readFileSync(path.join(path.dirname(SRC), '..', 'sheets', 'threeu.css'), 'utf8');

/** Extract a top-level `function name(args) { ... }` body by brace matching. */
function extractFn(source, name) {
  const start = source.indexOf('function ' + name + '(');
  if (start < 0) throw new Error('function ' + name + ' not found');
  let depth = 0, i = source.indexOf('{', start);
  if (i < 0) throw new Error('no body for ' + name);
  for (; i < source.length; i++) {
    const c = source[i];
    if (c === '{') depth++;
    else if (c === '}') { depth--; if (depth === 0) return source.slice(start, i + 1); }
  }
  throw new Error('unbalanced body for ' + name);
}

/** Extract top-level `var NAME = ...;` declarations (multi-line objects too). */
function extractVars(source, names) {
  return names.map((n) => {
    const m = new RegExp('^\\s*var ' + n + ' = ', 'm').exec(source);
    if (!m) throw new Error('var ' + n + ' not found');
    const start = m.index + m[0].length;
    if (source[start] !== '{') {
      const line = new RegExp('^\\s*var ' + n + ' = .*$', 'm').exec(source);
      return line[0].trim();
    }
    let depth = 0, i = start;
    for (; i < source.length; i++) {
      if (source[i] === '{') depth++;
      else if (source[i] === '}') { depth--; if (depth === 0) break; }
    }
    while (i < source.length && source[i] !== ';') i++;
    return ('var ' + n + ' = ' + source.slice(start, i + 1)).trim();
  }).join('\n');
}

/* the module's own dependencies, in one place: the formatter is only correct
   when every one of these is the shipped implementation */
const FORM_VARS = ['ENTITIES', 'HEADING_ORNAMENT', 'EMOJI', 'EMOJI_TOKEN', 'MD_HEAD', 'MD_BULLET',
  'MD_NUMBER', 'MD_FENCE', 'MD_RULE', 'MD_QUOTE', 'MD_SETEXT', 'MD_ITEM', 'MD_TABLE_SEP', 'MD_IMG_SIZE',
  'MD_AUTOLINK', 'MD_MEDIA', 'MD_ALERT', 'MD_ALERT_MARK', 'MD_PARK', 'MD_DEF', 'MD_REF', 'MU_TAG', 'DIGEST_TOKEN',
  'MD_CENTER_DIV', 'MD_CLOSE_DIV', 'MD_PICTURE_MEDIA', 'MD_PICTURE_SET',
  'MD_MAX_DEPTH'];
const FORM_FNS = ['esc', 'decodeEntities', 'stripComments', 'headingText', 'emojify', 'linkify', 'autolinkHref',
  'mdInline', 'mdMedia', 'mdInlineText', 'mdInlineRaw', 'mdRawImg', 'mdRawAttrs', 'mdRawPicture', 'mdTableStart', 'mdCells', 'mdAlign', 'mdListParse',
  'mdListHtml', 'mdRawHtml', 'mdRawHtmlOne', 'mdReferences', 'mdBlock', 'versionHead', 'renderChangelogText'];

function formBundle(extraFns, extraVars) {
  return FORM_FNS.map((f) => extractFn(src, f)).join('\n') + '\n'
    + extractVars(src, FORM_VARS) + '\n'
    + (extraFns || []).map((f) => extractFn(src, f)).join('\n') + '\n'
    + (extraVars || '');
}

const MOD = new Function('document', 'window', 'return (function(){' +
  formBundle(['modalRoot', 'resetModalScroll', 'closeDialog', 'attachOutsideClose']) +
  '\nreturn { renderChangelogText: renderChangelogText, mdBlock: mdBlock, mdInline: mdInline,' +
  ' headingText: headingText, decodeEntities: decodeEntities, linkify: linkify, modalRoot: modalRoot,' +
  ' resetModalScroll: resetModalScroll, attachOutsideClose: attachOutsideClose, closeDialog: closeDialog };})()');

/* Stub DOM for the dialog helpers (the formatter itself never touches it). */
function stubEl(tag) {
  return {
    tag: tag || 'div', className: '', title: '', type: '', innerHTML: '', scrollTop: 0,
    children: [], clicked: 0,
    querySelector() { return null; },
    querySelectorAll() { return []; },
    appendChild(n) { this.children.push(n); return n; },
    click() { this.clicked++; }
  };
}
const docStub = { querySelector() { return null; }, createElement(t) { return stubEl(t); } };
const windowStub = {};
const api = MOD(docStub, windowStub);
const renderChangelogText = api.renderChangelogText;

let fail = 0, pass = 0;
function ok(cond, msg) {
  if (cond) { pass++; return; }
  fail++;
  process.stderr.write('  FAIL: ' + msg + '\n');
}

// Fixtures
// realistic .plg <CHANGES> lead-in legend + version headers (appdata.backup style)
const PLG_LEGEND = 'New  Fix  Change\n\n###2026.03.13\n- Fix UI alignment for container backup settings.\n- Add restore dry-run.\n\n###2026.01.02\n- Initial release.\n';
// plain version headers, no preamble (3u style)
const PLG_PLAIN = '###2026.10.12\n- Initial release: scheduled update checks.\n\n###2026.09.19\n- Older entry.\n';
// CA-style trailing hashes on the header line
const PLG_HASHED = '###2016.04.10###\n- Enhanced: security improvements\n\n###2016.04.01###\n- Fix: data structures\n';
// GitHub release body: no version headers at all
const GH_BODY = '**Detection explanations and UI**\n- Added a Detection reason column.\n\n**Validation**\n- Expanded coverage.\n';
// dozzle-style dockerMan <Changes>: every version header carries the ornament
const DOZZLE = '###&nbsp;&nbsp;&nbsp;\ud83d\ude80 8.5.0\n- Faster logs.\n- Fixed a crash.\n\n'
  + '###&nbsp;&nbsp;&nbsp;\ud83d\ude80 8.4.9\n- Older.\n';
// a markdown body: heading, lists, fenced code, inline code, bold, a link
const MD_BODY = '## Highlights\n\n'
  + '- Added **dark mode** and `--flag` support.\n'
  + '- Fixed a crash.\n\n'
  + '1. First step\n2. Second step\n\n'
  + '```bash\n3u check --json\n```\n\n'
  + 'See [the notes](https://example.com/notes).\n';

// Preamble
let h = renderChangelogText(PLG_LEGEND);
ok(h.indexOf('thu-cl-block') >= 0, 'legend preamble: version blocks render (not one escaped blob)');
ok((h.match(/thu-cl-block/g) || []).length === 2, 'legend preamble: two blocks for two versions, got ' + (h.match(/thu-cl-block/g) || []).length);
ok(h.indexOf('New  Fix  Change') >= 0, 'legend preamble: preamble text kept as a lead-in');
ok(h.indexOf('thu-cl-lead') >= 0, 'legend preamble: the preamble is its own lead-in element');
ok(h.indexOf('- Fix UI alignment') < 0, 'legend preamble: the body is markdown, not raw list markers');
ok(h.indexOf('<li>Fix UI alignment for container backup settings.</li>') >= 0,
  'legend preamble: a "- " line renders as a list item');
ok(!/thu-cl-body" style="display:none"[\s\S]*2026\.03\.13/.test(h), 'legend preamble: newest block expanded');

// Collapsed older
ok(/2026\.01\.02[\s\S]*?thu-cl-body" style="display:none"/.test(h), 'legend preamble: older block collapsed');
ok((h.match(/fa-caret-down/g) || []).length === 1, 'exactly one expanded block');
ok((h.match(/fa-caret-right/g) || []).length >= 1, 'collapsed blocks carry the right caret');

// Plain
h = renderChangelogText(PLG_PLAIN);
ok((h.match(/thu-cl-block/g) || []).length === 2, 'plain headers: two blocks');
ok(h.indexOf('2026.10.12') >= 0, 'plain headers: head is the version');
ok(h.indexOf('###2026') < 0, 'plain headers: markdown "###" not printed literally');
ok(h.indexOf('thu-cl-lead') < 0, 'plain headers: no empty lead-in element');

// Trailing hashes
h = renderChangelogText(PLG_HASHED);
ok(h.indexOf('2016.04.10') >= 0 && !/2016\.04\.10#/.test(h), 'hashed headers: trailing ### stripped from the head');
ok((h.match(/thu-cl-block/g) || []).length === 2, 'hashed headers: two blocks');

// No headers
h = renderChangelogText(GH_BODY);
ok(h.indexOf('thu-cl-block') < 0, 'no headers: no block markup');
ok(h.indexOf('<div class="threeu-changelog">') === 0, 'no headers: one markdown block, not a preformatted blob');
ok(h.indexOf('<strong>Detection explanations and UI</strong>') >= 0,
  'no headers: a **bold** line renders as bold');
ok(h.indexOf('<li>Added a Detection reason column.</li>') >= 0,
  'no headers: the bullet lines render as a list');
ok(h.indexOf('**') < 0, 'no headers: no bold marker is printed literally');

// Markdown
/* A GitHub-style body that opens with its own markdown before the first
   version header: the preamble is markdown too (it used to
   be linkified and escaped only, so "##" and "_x_" were printed literally). */
const MD_PREAMBLE = '## What\'s Changed\n\n_Thanks to the contributors_\n\n'
  + '### 1.4.0\n- Added a thing.\n';
h = renderChangelogText(MD_PREAMBLE);
ok(h.indexOf('##') < 0, 'preamble: no raw "#" reaches the dialog');
/* Heading text is escaped on its way into mdInline(), so an apostrophe
   travels as &#39; and the dialog displays it as an apostrophe. The assertion
   stays exact — it names the escaped form. */
ok(h.indexOf('<div class="thu-md-h thu-md-h2">What&#39;s Changed</div>') >= 0,
  'preamble: a "## " line renders as a heading');
ok(h.indexOf('<em>Thanks to the contributors</em>') >= 0,
  'preamble: "_" emphasis renders as emphasis, not literal underscores');
ok(h.indexOf('_Thanks') < 0, 'preamble: the emphasis markers are gone');
ok(h.indexOf('thu-cl-block') >= 0 && h.indexOf('Added a thing.') >= 0,
  'preamble: the version blocks below it still render');

/* The same in a body with no version headers at all. */
h = renderChangelogText('## News\n\n_Fixed_ the __big__ bug.\n');
ok(h.indexOf('<div class="thu-md-h thu-md-h2">News</div>') >= 0,
  'a header-less body renders its "## " line as a heading');
ok(h.indexOf('<em>Fixed</em>') >= 0 && h.indexOf('<strong>big</strong>') >= 0,
  'underscore emphasis and strong emphasis render');
ok(h.indexOf('_Fixed') < 0 && h.indexOf('__big__') < 0 && h.indexOf('##') < 0,
  'no markdown marker is printed literally');

/* A snake_case identifier in a changelog is a value, never emphasis. */
h = renderChangelogText('###1.0.0\nSet docker_update_all=1 and my_var_name here.\n');
ok(h.indexOf('<em>') < 0 && h.indexOf('docker_update_all=1') >= 0
  && h.indexOf('my_var_name') >= 0, 'underscores inside an identifier stay text');

h = renderChangelogText(MD_BODY);
ok(h.indexOf('<div class="thu-md-h thu-md-h2">Highlights</div>') >= 0,
  'markdown: a "## " line renders as a heading, not a literal ## ');
ok(h.indexOf('<ul><li>Added <strong>dark mode</strong> and <code>--flag</code> support.</li>') >= 0,
  'markdown: bullets render as a list with bold and inline code inside');
ok(h.indexOf('<ol><li>First step</li><li>Second step</li></ol>') >= 0,
  'markdown: numbered lines render as an ordered list');
ok(h.indexOf('<pre class="thu-md-code">3u check --json</pre>') >= 0,
  'markdown: a fenced block renders as preformatted code, fence and language tag dropped');
ok(h.indexOf('```') < 0, 'markdown: no fence marker is printed literally');
ok(h.indexOf('<em>') < 0 && h.indexOf('*') < 0, 'markdown: no emphasis marker is printed literally');
ok(h.indexOf('<a href="https://example.com/notes" target="_blank" rel="noreferrer">the notes</a>') >= 0,
  'markdown: a [label](url) link still becomes an anchor');
ok(h.indexOf('<p>') >= 0 && h.indexOf('<li>') >= 0 && h.indexOf('<div') >= 0,
  'markdown: paragraphs, lists and headings coexist in one body');
// a heading-level line inside a body keeps its own level (a "###" line starts a
// new collapsible block, as it always has — that is the version-header rule)
h = renderChangelogText('###1.0.0\n## Fixes\n- one thing\n');
ok(h.indexOf('<div class="thu-md-h thu-md-h2">Fixes</div>') >= 0,
  'markdown: a "## " heading inside a version block renders at its own level');

// Markdown comments
/* GitHub opens a generated release body with an HTML comment
   ("<!-- Release notes generated using configuration ... -->"). A comment is
   not content: the dialog used to print it, so it is dropped before the block
   parser runs — whole-line, inline, single-line and multi-line. */
const GH_COMMENTED = '<!-- Release notes generated using configuration in .github/release.yml at 2026.09.9 -->\n\n'
  + '## What changed\n\n- one thing\n';
h = renderChangelogText(GH_COMMENTED);
ok(h.indexOf('<!--') < 0 && h.indexOf('Release notes generated') < 0,
  'a markdown comment is never displayed in the dialog');
ok(h.indexOf('<div class="thu-md-h thu-md-h2">What changed</div>') >= 0
  && h.indexOf('<li>one thing</li>') >= 0,
  'the real notes beside the comment still render');

h = renderChangelogText('###1.0.0\n<!--\nhidden\nacross lines\n-->\n- visible\n');
ok(h.indexOf('hidden') < 0 && h.indexOf('across lines') < 0, 'a multi-line comment is dropped whole');
ok(h.indexOf('<li>visible</li>') >= 0, 'the content after a multi-line comment still renders');

h = renderChangelogText('###1.0.0\nbefore <!-- hidden --> after\n');
ok(h.indexOf('hidden') < 0, 'an inline comment is dropped from a prose line');
ok(h.indexOf('before') >= 0 && h.indexOf('after') >= 0, 'and the prose around it survives');

h = renderChangelogText('<!-- nothing to see -->');
ok(h === '<div class="threeu-changelog"></div>', 'a body that is only a comment renders nothing');

/* An UNTERMINATED "<!--" is left as written: swallowing the rest of a
   changelog because of one stray opener would hide real notes. */
h = renderChangelogText('###1.0.0\nunterminated <!-- opener\n- still here\n');
ok(h.indexOf('&lt;!-- opener') >= 0, 'an unterminated comment opener stays text');
ok(h.indexOf('<li>still here</li>') >= 0, 'and the notes below it are never swallowed');

// Tables
/* GitHub release bodies carry markdown tables. Before this, every pipe and
   every delimiter dash reached the dialog as paragraph text: the table
   arrived as one unreadable run-on line. */
const MD_TABLE = '###1.2.0\n\n| Package | Old | New |\n| --- | ---: | :---: |\n'
  + '| webgui | 7.1.0 | 7.2.0 |\n| kernel | 6.6 | 6.12 |\n\n- after the table\n';
h = renderChangelogText(MD_TABLE);
ok(h.indexOf('<table class="thu-md-table">') >= 0, 'a markdown table renders as a real table');
ok(h.indexOf('<thead><tr><th>Package</th>') >= 0, 'the header row becomes <th> cells');
ok((h.match(/<tr>/g) || []).length === 3, 'one header row and two body rows, got '
  + (h.match(/<tr>/g) || []).length);
ok(h.indexOf('<td>webgui</td><td class="thu-md-r">7.1.0</td>') >= 0,
  'a body row becomes <td> cells');
ok(h.indexOf('|') < 0, 'no pipe survives into the rendered table');
ok(h.indexOf('<th>Package</th>') >= 0 && h.indexOf('<th class="thu-md-r">Old</th>') >= 0
  && h.indexOf('<th class="thu-md-c">New</th>') >= 0,
  'the delimiter row sets each column’s alignment (left, right, centre)');
ok(h.indexOf('<td class="thu-md-r">7.1.0</td>') >= 0 && h.indexOf('<td class="thu-md-c">7.2.0</td>') >= 0,
  'body cells carry the same alignment as their column');
ok(h.indexOf('---') < 0, 'no delimiter dashes reach the dialog');
ok(h.indexOf('<li>after the table</li>') >= 0, 'the list after the table still renders');

/* A table that follows a text line directly (no blank line) must not be
   swallowed into that paragraph. */
h = renderChangelogText('###1.0.0\nIntro line\n| A | B |\n| --- | --- |\n| 1 | 2 |\n');
ok(h.indexOf('<p>Intro line</p>') >= 0, 'the line before a table stays its own paragraph');
ok((h.match(/<table/g) || []).length === 1, 'and the table still renders after it, got '
  + (h.match(/<table/g) || []).length);

/* Cells are markdown too, and a cell can never become an injection route. */
h = renderChangelogText('| **Name** | `cmd` |\n| --- | --- |\n| **bold** | <img src=x> |\n');
ok(h.indexOf('<th><strong>Name</strong></th>') >= 0, 'bold inside a header cell renders');
ok(h.indexOf('<th><code>cmd</code></th>') >= 0, 'inline code inside a header cell renders');
ok(h.indexOf('<td><strong>bold</strong></td>') >= 0, 'bold inside a body cell renders');
ok(h.indexOf('<img') < 0 && h.indexOf('&lt;img src=x&gt;') >= 0,
  'a raw tag in a table cell stays text');

/* A row with fewer cells than the header keeps the grid rectangular. */
h = renderChangelogText('| A | B | C |\n| --- | --- | --- |\n| 1 | 2 |\n');
ok((h.match(/<td/g) || []).length === 3, 'a short row is padded to the header width, got '
  + (h.match(/<td/g) || []).length);

/* A horizontal rule is still a rule, never a one-column table. */
h = renderChangelogText('###1.0.0\nabove\n\n---\n\nbelow\n');
ok(h.indexOf('<hr>') >= 0 && h.indexOf('<table') < 0, 'a bare "---" line is a rule, not a table');

/* A one-column table is still a table. */
h = renderChangelogText('| Change |\n| --- |\n| one |\n');
ok(h.indexOf('<table class="thu-md-table">') >= 0 && h.indexOf('<td>one</td>') >= 0,
  'a one-column table renders too');

// The full construct set
/* The dialog must render every construct a release body actually uses. These
   eight were driven through the shipped renderer and came back as raw source or
   as hidden content. */
h = renderChangelogText('###1.0.0\n### Added\n- one thing\n\n### Fixed\n- a crash\n');
ok(h.indexOf('<div class="thu-md-h thu-md-h3">Added</div>') >= 0
  && h.indexOf('<div class="thu-md-h thu-md-h3">Fixed</div>') >= 0
  && h.indexOf('style="display:none"') < 0,
  'an h3 section heading renders as a visible heading, never as a collapsed version block');
h = renderChangelogText('#### Deep\n##### Deeper\n###### Deepest\n');
ok(h.indexOf('thu-md-h4">Deep</div>') >= 0 && h.indexOf('thu-md-h5">Deeper</div>') >= 0
  && h.indexOf('thu-md-h6">Deepest</div>') >= 0,
  'h4 to h6 render at their own level');
h = renderChangelogText('### Version 1.2.3\n- notes\n');
ok(h.indexOf('thu-cl-block') >= 0 && h.indexOf('</i> Version 1.2.3</div>') >= 0,
  'a "### Version 1.2.3" header is still a collapsible version block');

h = renderChangelogText('###1.0.0\n> quoted line\n> second line\n');
ok(h.indexOf('<blockquote><p>quoted line<br>second line</p></blockquote>') >= 0
  && h.indexOf('&gt;') < 0,
  'a "> quoted" line renders as a blockquote, not a literal ">"');

/* Ordinary nesting still nests: one marker per level, two levels → two quotes. */
h = renderChangelogText('###1.0.0\n> outer\n>> inner\n');
ok((h.match(/<blockquote>/g) || []).length === 2 && h.indexOf('inner') >= 0,
  'a two-level quote still renders as two nested blockquotes');

/* Deep nesting is bounded. Changelog text is remote input, and every marker
   used to cost one recursive mdBlock call, so a stack of 1000 markers could
   drive the parser as deep as the body is long. Past MD_MAX_DEPTH the
   remainder is plain text, and the render completes. */
h = renderChangelogText('###1.0.0\n' + new Array(1001).join('>') + ' deep\n');
ok((h.match(/<blockquote>/g) || []).length <= 8,
  'a 1000-marker quote stack stops at the depth cap instead of recursing');
ok(h.indexOf('deep') >= 0, 'and the capped remainder is still shown to the reader');

h = renderChangelogText('###1.0.0\n~~old~~ new\n');
ok(h.indexOf('<del>old</del> new') >= 0 && h.indexOf('~~') < 0,
  'a ~~struck~~ run renders as deleted text');

h = renderChangelogText('Title\n=====\n\n- body\n');
ok(h.indexOf('<div class="thu-md-h thu-md-h1">Title</div>') >= 0 && h.indexOf('=====') < 0,
  'a "===" underline renders the line above it as an h1');

h = renderChangelogText('Title\n-----\n\n- body\n');
ok(h.indexOf('<div class="thu-md-h thu-md-h2">Title</div>') >= 0 && h.indexOf('<hr>') < 0,
  'a "---" underline renders the line above it as an h2, not a rule');

h = renderChangelogText('###1.0.0\n![the screenshot](https://example.com/shot.png)\n');
ok(h.indexOf('<img class="thu-md-img" src="https://example.com/shot.png" alt="the screenshot"') >= 0
  && h.indexOf('![') < 0,
  'an ![alt](url) image renders as an <img>, not a "!" beside an anchor');

/* Image titles
   A markdown image may carry a title after its URL. GitHub's editor writes a
   size hint there when the author resizes an image (![alt](url " =1120x186")),
   and the space inside that title defeated the image pattern: the whole
   construct printed as text with the URL linkified beside it, so the
   screenshot never appeared in the dialog. The title becomes the image's own
   title attribute — the text GitHub's renderer emits for the same input, which
   gives the hint no other meaning. */
const GH_TITLED_IMG = '![Camera make & model values before and after the change.]'
  + '(https://github.com/user-attachments/assets/e7b17987-953e-433b-b679-fdc4d4484edd " =1120x186")';
h = renderChangelogText('###1.0.0\n' + GH_TITLED_IMG + '\n');
ok(h.indexOf('<img class="thu-md-img" src="https://github.com/user-attachments/assets/e7b17987-953e-433b-b679-fdc4d4484edd"') >= 0,
  'an image whose URL is followed by a size-hint title renders as an <img>');
ok(h.indexOf('width="1120" height="186"') >= 0,
  'the size hint becomes real width and height, not a tooltip');
ok(h.indexOf('![') < 0 && h.indexOf('<a href="https://github.com/user-attachments/assets/') < 0,
  'no markdown image source survives, and the image URL is never linkified beside it');
h = renderChangelogText('###1.0.0\n![shot](https://example.com/a.png "the tooltip")\n');
ok(h.indexOf('alt="shot" title="the tooltip"') >= 0, 'a plain title renders as the title attribute');
h = renderChangelogText("###1.0.0\n![shot](https://example.com/a.png 'single quoted')\n");
ok(h.indexOf('title="single quoted"') >= 0, 'a single-quoted title renders too');
h = renderChangelogText('###1.0.0\n![shot](https://example.com/a.png)\n');
ok(h.indexOf(' title=') < 0, 'an image with no title gets no title attribute');
h = renderChangelogText('###1.0.0\n![shot](https://example.com/a.png "x") and ![b](https://example.com/b.png)\n');
ok((h.match(/<img /g) || []).length === 2, 'two images, one titled, both render');

/* A badge is an image inside a link. GitHub writes it as <a><img></a>, or as
   [![alt](src)](href) in hand-written notes, and the dialog used to print
   "[image](url)": the image split kept the label and the "](href)" in separate
   pieces, so neither half was built. The sample is actualbudget's own badge
   line, in the source spelling. */
h = renderChangelogText('###1.0.0\n<a href="https://apps.microsoft.com/detail/x">'
  + '<img src="https://get.microsoft.com/images/x.svg" width="200"></a>\n');
ok(h.indexOf('<a href="https://apps.microsoft.com/detail/x" target="_blank" rel="noreferrer">'
  + '<img class="thu-md-img" src="https://get.microsoft.com/images/x.svg"') >= 0,
  'an anchor around an image renders as a clickable image, got ' + h);
ok(h.indexOf('](<a') < 0 && h.indexOf('&lt;img') < 0,
  'no markdown link source and no tag text survive the badge');
h = renderChangelogText('###1.0.0\n[![Get it on Flathub](https://flathub.org/api/badge)](https://flathub.org/apps/x)\n');
ok(h.indexOf('<a href="https://flathub.org/apps/x" target="_blank" rel="noreferrer">'
  + '<img class="thu-md-img" src="https://flathub.org/api/badge" alt="Get it on Flathub"') >= 0,
  'the markdown spelling of a badge renders the same way, got ' + h);

/* A link label may hold one level of brackets: that is how a bot account is
   written on GitHub, and the label used to break the link into raw text. */
h = renderChangelogText('###1.0.0\n[@grafana-writer[bot]](https://github.com/grafana-writer[bot])\n');
ok(h.indexOf('<a href="https://github.com/grafana-writer[bot]" target="_blank" rel="noreferrer">'
  + '@grafana-writer[bot]</a>') >= 0,
  'a nested-bracket label still renders as its link, got ' + h);

/* Autolinks
   A release body writes <https://example.com> or <user@example.com>, and GFM
   renders each as a link; the dialog printed the brackets and the address as
   text, because the escaped form "&lt;url&gt;" never reaches the bare-URL pass.
   A bracketed bare domain stays text — GitHub's renderer returns that input
   unchanged. */
h = renderChangelogText('###1.0.0\nSee <https://example.com/a> for the notes.\n');
ok(h.indexOf('<a href="https://example.com/a" target="_blank" rel="noreferrer">https://example.com/a</a>') >= 0
  && h.indexOf('&lt;') < 0,
  'a bracketed URL renders as an anchor, without its brackets');
h = renderChangelogText('###1.0.0\nWrite to <dev@example.com> today.\n');
ok(h.indexOf('<a href="mailto:dev@example.com"') >= 0 && h.indexOf('&lt;dev@') < 0,
  'a bracketed address renders as a mailto anchor');
h = renderChangelogText('###1.0.0\nVisit <www.example.com/help> now.\n');
ok(h.indexOf('<a href="http://www.example.com/help"') >= 0,
  'a bracketed www address links with the http scheme');
h = renderChangelogText('###1.0.0\n<example.com> is a link.\n');
ok(h.indexOf('<a href="http://example.com"') >= 0 && h.indexOf('>example.com</a>') >= 0,
  'a bracketed bare domain is a link, scheme filled in');
h = renderChangelogText('###1.0.0\n<javascript:alert(1)> stays text.\n');
ok(h.indexOf('<a ') < 0, 'a non-http scheme inside brackets never becomes an anchor');
h = renderChangelogText('###1.0.0\nA <https://example.com/a?x=1&y=2> link with a query.\n');
ok(h.indexOf('href="https://example.com/a?x=1&amp;y=2"') >= 0,
  'an ampersand in a bracketed URL reaches the anchor and stays escaped');

h = renderChangelogText('###1.0.0\n- top\n  - sub one\n  - sub two\n- next\n');
ok(h.indexOf('<ul><li>top<ul><li>sub one</li><li>sub two</li></ul></li><li>next</li></ul>') >= 0,
  'a nested list keeps its nesting instead of flattening');

h = renderChangelogText('###1.0.0\n| a | b |\n|:--|--:|\n| 1 | 2 |\n');
ok(h.indexOf('<table class="thu-md-table">') >= 0
  && h.indexOf('<th class="thu-md-l">a</th>') >= 0
  && h.indexOf('<td class="thu-md-r">2</td>') >= 0 && h.indexOf('|') < 0,
  'a table whose delimiter cells carry one or two hyphens renders as a table');

// Emoji shortcodes
/* Release bodies are authored with GitHub shortcodes; the dialog printed the
   colon text (`:rocket:`) instead of the glyph the release page shows. */
h = renderChangelogText('###1.0.0\n:rocket: Launch day\n');
ok(h.indexOf('\u{1F680} Launch day') >= 0, ':rocket: renders as the rocket emoji');
ok(h.indexOf(':rocket:') < 0, 'the shortcode itself is gone');

h = renderChangelogText('###1.0.0\n- :bug: fixed a crash\n- :sparkles: new thing\n');
ok(h.indexOf('\u{1F41B} fixed a crash') >= 0, 'a shortcode in a list item renders');
ok(h.indexOf('\u2728 new thing') >= 0, 'a second shortcode in the same list renders');

h = renderChangelogText('# :rocket: Release 1.2\n\n- body\n');
ok(h.indexOf('\u{1F680} Release 1.2') >= 0, 'a shortcode in a heading renders as the emoji');

h = renderChangelogText('###1.0.0\nunmapped :nonsense: stays text\n');
ok(h.indexOf(':nonsense:') >= 0, 'an unknown shortcode is left exactly as written');
h = renderChangelogText('###1.0.0\nratio 3:2:1 and not:rocket:here stay text\n');
ok(h.indexOf('3:2:1') >= 0 && h.indexOf('\u{1F680}') < 0,
  'a colon token inside a word or a ratio is never a shortcode');
h = renderChangelogText('###1.0.0\n```\n:rocket:\n```\n');
ok(h.indexOf('<pre class="thu-md-code">:rocket:</pre>') >= 0,
  'a shortcode inside a fenced block stays code');
h = renderChangelogText('###1.0.0\nSee [:rocket: the release](https://example.com/r) now.\n');
ok(h.indexOf('>\u{1F680} the release</a>') >= 0,
  'a shortcode in a markdown link label renders inside the anchor');

// Ornamented headers
h = renderChangelogText(DOZZLE);
ok(h.indexOf('&nbsp;') < 0, 'dozzle headers: no "&nbsp;" entity survives into the dialog');
ok(h.indexOf('\ud83d\ude80') < 0, 'dozzle headers: the decorative emoji is gone from the headings');
ok((h.match(/thu-cl-block/g) || []).length === 2, 'dozzle headers: both ornamented headers are still blocks');
ok(h.indexOf('</i> 8.5.0</div>') >= 0, 'dozzle headers: the newest heading is just the version');
ok(h.indexOf('</i> 8.4.9</div>') >= 0, 'dozzle headers: so is the collapsed one');
ok(h.indexOf('8.5.0.0') < 0 && h.indexOf('nbsp') < 0, 'dozzle headers: no entity name is left in the head');
// a heading that was nothing but ornament falls back to the generic label
h = renderChangelogText('###\ud83d\ude80&nbsp;\n- body\n');
ok(h.indexOf('</i> release</div>') >= 0, 'an ornament-only heading falls back to the generic label');

// Entities
ok(api.decodeEntities('a&nbsp;b') === 'a b', 'a named entity the table knows is decoded');
ok(api.decodeEntities('a&amp;b') === 'a&b', '&amp; decodes to an ampersand (and is escaped again on render)');
ok(api.decodeEntities('&#128640;') === '\ud83d\ude80', 'a decimal entity decodes through String.fromCodePoint');
ok(api.decodeEntities('&#x1F680;') === '\ud83d\ude80', 'a hex entity decodes too');
ok(api.decodeEntities('&notanentity; &amp') === '&notanentity; &amp',
  'an unknown or unterminated entity is left exactly as written');
ok(api.decodeEntities(null) === '', 'a null changelog decodes to the empty string');
h = renderChangelogText('###1.0.0\nA&nbsp;B &amp; C\n');
ok(h.indexOf('A B &amp; C') >= 0, 'entities in the body are normalized, and the text is still escaped');
// the heading helper alone
ok(api.headingText('###  v1.2.3 ###') === 'v1.2.3', 'headingText trims hashes and whitespace');
ok(api.headingText('###&nbsp;&nbsp;&nbsp;\ud83d\ude80 8.5.0') === '8.5.0',
  'headingText drops the ornament and collapses the rest to one line');

// Escaping
h = renderChangelogText('###2026.01.01\n<script>alert(1)</script>\n');
ok(h.indexOf('&lt;script&gt;') >= 0 && h.indexOf('<script>') < 0, 'markup in the changelog is escaped');
// markdown never becomes an injection route: the syntax is escaped input, the
// output is only the tags the renderer builds itself
h = renderChangelogText('###2026.01.01\n- <img src=x onerror=alert(1)> **bold**\n');
ok(h.indexOf('<img') < 0 && h.indexOf('&lt;img src=x onerror=alert(1)&gt;') >= 0,
  'a raw HTML tag in a markdown line stays text');
ok(h.indexOf('<strong>bold</strong>') >= 0, 'while the markdown around it still renders');

// Raw HTML images
/* Some release bodies embed screenshots as HTML rather than markdown. The
   archivebox v0.9.73 body is three <img> tags in a row, each with a
   percentage width so the dialog lays them side by side; the escaped tags
   used to reach the dialog as text. */
const ARCHIVEBOX_IMGS = '<img width="32%" src="https://archivebox.io/screenshots/snapshot-view-googledocs-desktop.png"/>'
  + '<img width="32%" src="https://archivebox.io/screenshots/snapshot-view-googledrive-desktop.png"/>'
  + '<img width="32%" src="https://archivebox.io/screenshots/snapshot-view-dropbox-desktop.png"/>';
h = renderChangelogText('### 0.9.73\n\n' + ARCHIVEBOX_IMGS + '\n');
const rawImgs = h.match(/<img[^>]*>/g) || [];
ok(rawImgs.length === 3, 'the archivebox snippet renders three images, got ' + rawImgs.length);
ok(rawImgs.every((t) => t.indexOf(' class="thu-md-img"') >= 0 && / src="https:\/\//.test(t)),
  'each rendered image carries the markdown-image class and an http(s) src');
ok(rawImgs.every((t) => t.indexOf(' style="width:32%"') >= 0),
  'each rendered image keeps its width:32% — that is what lays them side by side');
ok(rawImgs.every((t) => t.indexOf(' loading="lazy"') >= 0),
  'each rendered image is lazy-loaded like the markdown image path');
ok(h.indexOf('&lt;img') < 0, 'no literal "<img" text survives the render');
ok(/<p><img [^>]*><img [^>]*><img [^>]*><\/p>/.test(h),
  'adjacent tags stay adjacent: no invented spacing between them');

/* The same safety model the markdown image path applies: only an http(s) src
   is an image, and only the renderer's own tag shape reaches the browser. */
h = renderChangelogText('###1.0.0\n<img src="javascript:alert(1)">\n');
ok(h.indexOf('<img') < 0 && h.indexOf('&lt;img src=&quot;javascript:alert(1)&quot;&gt;') >= 0,
  'an <img> with a javascript: src stays literal text');

h = renderChangelogText('###1.0.0\n<img src="relative.png">\n');
ok(h.indexOf('<img') < 0 && h.indexOf('&lt;img src=&quot;relative.png&quot;&gt;') >= 0,
  'an <img> with a relative src stays literal text');

h = renderChangelogText('###1.0.0\n<img src="https://x/y.png" onerror="alert(1)">\n');
ok(h.indexOf('onerror') < 0 && h.indexOf('alert(1)') < 0,
  'an event handler on a raw <img> is dropped, never emitted');
ok(h.indexOf('src="https://x/y.png"') >= 0, 'while its http(s) src still renders as an image');

h = renderChangelogText('###1.0.0\n<span>hi</span>\n');
ok(h.indexOf('&lt;span&gt;hi&lt;/span&gt;') >= 0 && h.indexOf('<span>') < 0,
  'a non-img raw tag still prints as text');

/* A dark/light logo arrives as <picture> with a <source> and an <img>
   fallback; GitHub renders the element, so the dialog must not print the tags
   as text, and the dark source has to survive for the browser to pick it. */
const THEMED_LOGO = '<p align="center">\n  <picture>\n'
  + '    <source media="(prefers-color-scheme: dark)" srcset="https://example.com/brand/logo-dark.svg">\n'
  + '    <img src="https://example.com/brand/logo-light.svg" alt="Example" width="340">\n'
  + '  </picture>\n</p>\n';
h = renderChangelogText('###1.0.0\n' + THEMED_LOGO);
ok(h.indexOf('&lt;picture') < 0 && h.indexOf('&lt;source') < 0,
  'a <picture> element never prints its tags as text, got ' + h);
ok(/<picture><source media="\(prefers-color-scheme: dark\)" srcset="https:\/\/example\.com\/brand\/logo-dark\.svg"><img class="thu-md-img" src="https:\/\/example\.com\/brand\/logo-light\.svg" alt="Example" style="width:340px"/.test(h),
  'the dark source and the fallback image both render, got ' + h);
ok(/<div class="thu-md-center">[\s\S]*<picture>[\s\S]*<\/picture>[\s\S]*<\/div>/.test(h),
  'a centred paragraph around it stays centred, got ' + h);

/* A themed badge is an image inside a link: one construct, lifted whole, or
   the shredded label prints "[…](<a href=…>)" around the picture. */
const THEMED_BADGE = '<p align="center">\n'
  + '  <a href="https://example.com/sponsor"><picture>'
  + '<source media="(prefers-color-scheme: dark)" srcset="https://example.com/brand/sponsor-dark.svg">'
  + '<img src="https://example.com/brand/sponsor-color.svg" alt="Sponsor" title="Sponsor" width="130" align="middle">'
  + '</picture></a>\n  &nbsp;\n'
  + '  <a href="https://example.com/second"><picture>'
  + '<span></span><img src="https://example.com/brand/second-color.png" alt="Second" height="48">'
  + '</picture></a>\n</p>\n';
h = renderChangelogText('###1.0.0\n' + THEMED_BADGE);
ok(h.indexOf('](<a') < 0 && h.indexOf('&lt;picture') < 0 && h.indexOf('&lt;source') < 0,
  'a themed badge in a link lifts whole, with no escaped tags left, got ' + h);
ok(/<a href="https:\/\/example\.com\/sponsor" target="_blank" rel="noreferrer"><picture><source media="\(prefers-color-scheme: dark\)" srcset="https:\/\/example\.com\/brand\/sponsor-dark\.svg"><img class="thu-md-img" src="https:\/\/example\.com\/brand\/sponsor-color\.svg" alt="Sponsor" style="width:130px"/.test(h),
  'the linked picture keeps its href, its source and its sized image, got ' + h);
ok((h.match(/<a href=/g) || []).length === 2, 'both linked pictures become anchors, got ' + h);
ok(h.indexOf('</picture></a>') >= 0, 'and each anchor closes after its picture');

/* The picture path obeys the raw-image safety model: only an http(s) srcset
   or src counts, and an attribute value cannot break out of its quotes. */
h = renderChangelogText('###1.0.0\n<picture><source srcset="javascript:alert(1)"><img src="javascript:alert(2)"></picture>\n');
ok(h.indexOf('<picture') < 0 && h.indexOf('<source') < 0 && h.indexOf('<img') < 0
  && h.indexOf('&lt;picture') >= 0,
  'a picture with only javascript: sources stays literal text, got ' + h);

h = renderChangelogText('###1.0.0\n<picture><source media="x&quot; onerror=&quot;alert(1)" srcset="https://example.com/a.svg">'
  + '<img src="https://example.com/a.png" alt="A"></picture>\n');
ok(h.indexOf('onerror') < 0 && h.indexOf('alert(1)') < 0,
  'a malformed media value is dropped, never emitted, got ' + h);
ok(h.indexOf('<picture>') >= 0 && h.indexOf('<img class="thu-md-img" src="https://example.com/a.png"') >= 0,
  'while the picture and its fallback image still render, got ' + h);

/* Centred raw HTML keeps its alignment: <p align="center"> and
   <h3 align="center"> are GitHub-centred blocks, not plain left text. */
h = renderChangelogText('###1.0.0\n<p align="center">Chat, code and work locally.</p>\n');
ok(h.indexOf('<div class="thu-md-center"><p>Chat, code and work locally.</p></div>') >= 0,
  'a centred paragraph renders as a centred block, got ' + h);

h = renderChangelogText('###1.0.0\n<h3 align="center">Run powerful AI.</h3>\n');
ok(/<div class="thu-md-center"><div class="thu-md-h thu-md-h3">Run powerful AI\.<\/div><\/div>/.test(h),
  'a centred heading renders as a centred heading block, got ' + h);

h = renderChangelogText('###1.0.0\n<p>left text</p>\n');
ok(h.indexOf('thu-md-center') < 0 && h.indexOf('<p>left text</p>') >= 0,
  'an unaligned paragraph stays uncentred, got ' + h);

/* a div is a block boundary, never text: release notes wrap a promo block
   in <div align="center">, which GitHub centres, and every div tag used to
   print raw around its markdown */
h = renderChangelogText('###1.0.0\n<div>hi</div>\n');
ok(h.indexOf('&lt;div') < 0 && h.indexOf('<div>hi</div>') < 0 && h.indexOf('<p>hi</p>') >= 0,
  'an attribute-free div is a block boundary, its text kept, got ' + h);

const CENTERED_BODY = '## Highlights\n\n<div align="center">\n\n'
  + '<h1>Example App is here!</h1>\n\n'
  + '<p><strong>Now available.</strong></p>\n\n'
  + '<img width="280" alt="Get it" src="https://example.com/badge.png" />\n\n'
  + '</div>\n\n<hr>\n';
h = renderChangelogText(CENTERED_BODY);
ok(h.indexOf('&lt;div') < 0 && h.indexOf('&lt;/div') < 0,
  'a centred div never prints as escaped text, got ' + h);
ok(h.indexOf('<div class="thu-md-center">') >= 0, 'a centred div renders as a centred block');
ok(/<div class="thu-md-center">[\s\S]*<div class="thu-md-h thu-md-h1">Example App is here!<\/div>/.test(h),
  'its heading renders inside the centred block, got ' + h);
ok(/<div class="thu-md-center">[\s\S]*<strong>Now available\.<\/strong>/.test(h),
  'its markdown body renders inside the centred block, got ' + h);
ok(/<div class="thu-md-center">[\s\S]*alt="Get it"[\s\S]*<\/div><hr>/.test(h),
  'the block closes before the rule that follows it, got ' + h);
ok(/\.threeu-changelog \.thu-md-center\s*\{[^}]*text-align:\s*center/.test(CSS),
  'the centred block is centred by the shipped stylesheet');

/* Raw HTML blocks
   A release body is markdown PLUS whatever HTML its author pasted, and every
   tag used to reach the dialog as its escaped text: Nginx Proxy Manager's
   v2.16.0 notes printed "<p>" and "</p>" around their badge row. Only the
   whitelisted tags convert, each into the markdown the block parser already
   renders; anything else keeps its escaped text. */
const NPM_2160 = '<p>\r\n'
  + '  <img src="https://img.shields.io/badge/openresty-1.31.1.1-00DED7.svg?style=for-the-badge">\r\n'
  + '  <img src="https://img.shields.io/badge/certbot-5.8.0-00C6DE.svg?style=for-the-badge">\r\n'
  + '</p>\r\n\r\n'
  + '> [!WARNING]\r\n> Certbot has been updated.\r\n\r\n'
  + '## New Features\r\n\r\n- Add a Logs viewer.\r\n';
h = renderChangelogText(NPM_2160);
ok(h.indexOf('&lt;p') < 0, 'the <p> wrapper no longer prints as text, got ' + h);
ok(h.indexOf('&lt;/p') < 0, 'nor its closing tag');
ok((h.match(/<img /g) || []).length === 2, 'both badge images render, got ' + h);
ok(/<p>\s*(?:<img [^>]*>\s*){2}<\/p>/.test(h),
  'the badges stay in ONE paragraph, laid out side by side, got ' + h);
ok(h.indexOf('<blockquote class="thu-cl-alert thu-cl-alert-warning">') >= 0,
  'a quoted [!WARNING] renders as a labelled callout, got ' + h);
ok(h.indexOf('<div class="thu-cl-alert-head"><i class="fa fa-exclamation-triangle"></i>Warning</div>') >= 0,
  'its title carries the warning glyph and the word, got ' + h);
ok(h.indexOf('[!WARNING]') < 0, 'and the marker itself never reaches the reader');
ok(h.indexOf('Certbot has been updated.') >= 0, 'the quoted text under it still renders');
ok(h.indexOf('<div class="thu-md-h thu-md-h2">New Features</div>') >= 0,
  'and the notes below it are unaffected');

/* GitHub alerts
   A release body writes a callout as a quote whose FIRST line is a marker.
   Printing the marker reads as leftover syntax, so each of GitHub's five kinds
   becomes a titled callout; the marker itself is syntax and never survives. */
const ALERT_KINDS = [
  ['NOTE', 'note', 'fa fa-info-circle', 'Note'],
  ['TIP', 'tip', 'fa fa-lightbulb-o', 'Tip'],
  ['IMPORTANT', 'important', 'fa fa-exclamation-circle', 'Important'],
  ['WARNING', 'warning', 'fa fa-exclamation-triangle', 'Warning'],
  ['CAUTION', 'caution', 'fa fa-ban', 'Caution']
];
for (const kind of ALERT_KINDS) {
  const word = kind[0], cls = kind[1], icon = kind[2], label = kind[3];
  const a = renderChangelogText('> [!' + word + ']\n> body line\n');
  ok(a.indexOf('<blockquote class="thu-cl-alert thu-cl-alert-' + cls + '">') >= 0,
    word + ': renders as its own callout, got ' + a);
  ok(a.indexOf('<i class="' + icon + '"></i>' + label) >= 0,
    word + ': carries the ' + label + ' glyph and word, got ' + a);
  ok(a.indexOf('[!' + word + ']') < 0, word + ': the marker does not survive into the dialog');
  ok(a.indexOf('<p>body line</p>') >= 0, word + ': the quoted body still renders');
}

/* a marker the table does not name is not an alert: no class, plain quote */
h = renderChangelogText('> [!SOMETHING]\n> body\n');
ok(h.indexOf('[!SOMETHING]') >= 0, 'an unknown marker keeps its literal text, got ' + h);
ok(h.indexOf('thu-cl-alert') < 0, 'and gets no callout class');

/* the marker must OPEN the quote: a quote that merely mentions it stays a quote */
h = renderChangelogText('> a line first\n> [!WARNING]\n');
ok(h.indexOf('thu-cl-alert') < 0, 'a marker on a later line is not a callout');

/* a plain quote is still a quote */
h = renderChangelogText('> just a quote\n');
ok(h.indexOf('<blockquote><p>just a quote</p></blockquote>') >= 0,
  'a quote without a marker renders exactly as before');

/* a marker inside a fence is code, not a callout */
h = renderChangelogText('```\n> [!WARNING]\n```\n');
ok(h.indexOf('thu-cl-alert') < 0 && h.indexOf('[!WARNING]') >= 0,
  'a marker inside a fenced block stays code text');

/* <details>/<summary> is the release-note "see more" idiom: the summary is the
   block's title, and the code inside the block is still code. */
const DETAILS_BODY = 'Intro.\n\n<details>\n'
  + '<summary>RC Instructions: use the <code>:dev</code> image</summary>\n<br/>\n\n'
  + '```bash\nmake dev\n```\n\n</details>\n';
h = renderChangelogText(DETAILS_BODY);
ok(h.indexOf('&lt;details') < 0 && h.indexOf('&lt;summary') < 0 && h.indexOf('&lt;br') < 0,
  'the escaped details/summary tags never reach the text, got ' + h);
ok(h.indexOf('<details class="thu-md-details">') >= 0,
  'a details block keeps the disclosure the author wrote, got ' + h);
ok(h.indexOf('<summary class="thu-md-summary">RC Instructions: use the <code>:dev</code> image</summary>') >= 0,
  'its summary is the summary, inline code and all');
ok(h.indexOf('<pre class="thu-md-code">make dev</pre>') >= 0, 'and the fenced body stays code');

/* A fence that SHOWS html is code: the converter must not touch it. */
h = renderChangelogText('Notes\n\n```html\n<p>sample</p>\n```\n');
ok(h.indexOf('&lt;p&gt;sample&lt;/p&gt;') >= 0,
  'html inside a fenced block stays code text, got ' + h);

/* the inline half of the whitelist */
h = renderChangelogText('Notes\n\n<b>bold</b> and <em>italic</em> and '
  + '<a href="https://example.com/x">a link</a>\n');
ok(h.indexOf('<strong>bold</strong>') >= 0 && h.indexOf('<em>italic</em>') >= 0,
  'a raw <b>/<em> pair renders as emphasis, got ' + h);
ok(h.indexOf('<a href="https://example.com/x" target="_blank" rel="noreferrer">a link</a>') >= 0,
  'a raw anchor renders as its link, got ' + h);

/* and the boundary: a href that is not http(s) is not a link, and a tag the
   list does not name is not markup at all */
h = renderChangelogText('Notes\n\n<a href="/relative">a relative link</a> and <video src="x">\n');
ok(h.indexOf('&lt;a href=&quot;/relative&quot;&gt;') >= 0,
  'a non-http(s) anchor keeps its escaped text, got ' + h);
ok(h.indexOf('&lt;video') >= 0, 'and a tag outside the whitelist still prints as text');

/* GitHub's generated release notes wrap every short commit hash in <samp>,
   inside a link label: "[<samp>(4b498)</samp>](…/commit/4b4989e7)". samp, kbd,
   tt and var are the monospace shape of code, so each pair becomes a code span
   before the link pass runs: the label is still a label, and the hash arrives
   with code styling instead of its tags. The sample is dozzle v11.4.2's own
   line, verbatim. */
const DOZZLE_SAMP = '- Support private registries through a Docker config.json &nbsp;-&nbsp;'
  + ' by @amir20 and **Jane Doe** in https://github.com/amir20/dozzle/issues/5589'
  + ' [<samp>(4b498)</samp>](https://github.com/amir20/dozzle/commit/4b4989e7)';
h = renderChangelogText(DOZZLE_SAMP);
ok(h.indexOf('&lt;samp') < 0, 'the <samp> tags never reach the reader, got ' + h);
ok(h.indexOf('<a href="https://github.com/amir20/dozzle/commit/4b4989e7" target="_blank" rel="noreferrer">'
  + '<code>(4b498)</code></a>') >= 0,
  'the hash renders as a code-styled link to the commit, got ' + h);
ok(h.indexOf('<strong>Jane Doe</strong>') >= 0 && h.indexOf('**') < 0,
  'the bold run beside it still renders');
h = renderChangelogText('Notes\n\nrun <samp>make dev</samp>, press <kbd>Ctrl</kbd>+<kbd>C</kbd>\n');
ok(h.indexOf('<code>make dev</code>') >= 0 && h.indexOf('<code>Ctrl</code>') >= 0
  && h.indexOf('<code>C</code>') >= 0, 'samp and kbd render as code, got ' + h);
h = renderChangelogText('Notes\n\n<tt>plain</tt> and <var>x</var> here\n');
ok(h.indexOf('<code>plain</code>') >= 0 && h.indexOf('<code>x</code>') >= 0,
  'tt and var render as code too, got ' + h);
h = renderChangelogText('Notes\n\n```html\n<samp>x</samp>\n```\n');
ok(h.indexOf('&lt;samp&gt;x&lt;/samp&gt;') >= 0,
  'a samp sample inside a fenced block stays code text, got ' + h);

// the block parser runs first: a fenced block is code, never an image
h = renderChangelogText('###1.0.0\n```\n<img width="32%" src="https://example.com/a.png"/>\n```\n');
ok(h.indexOf('<pre class="thu-md-code">&lt;img width=&quot;32%&quot; '
  + 'src=&quot;https://example.com/a.png&quot;/&gt;</pre>') >= 0,
  'an <img> inside a fenced block stays code text');
ok((h.match(/<img /g) || []).length === 0, 'and no image element is built for it');

/* A heading is the one mdInline() caller whose text passed through
   headingText(), and headingText() decodes entities first — so an escaped tag
   in a "#" line came back as live markup and the dialog (html: true) inserted
   it. The heading branch hands mdInline() escaped text again, the same shape
   the version-header head already used. */
h = renderChangelogText('### 1.0\n\n## <img src=x onerror=alert(1)>');
const headTag = /<div class="thu-md-h thu-md-h2">([\s\S]*?)<\/div>/.exec(h);
ok(headTag && headTag[1].indexOf('&lt;img') >= 0,
  'a raw <img> in a heading reaches the dialog as its escaped text, got '
  + JSON.stringify(headTag && headTag[1]));
ok(h.indexOf('<img') < 0, 'no live <img> element is built from a heading tag');
ok(!/<img[^>]*\sonerror/i.test(h),
  'no element in the dialog carries an onerror attribute from a heading');
ok(h.indexOf('&lt;img src=x onerror=alert(1)&gt;') >= 0,
  'the whole tag survives verbatim as text, onerror= included (it is inert there)');

h = renderChangelogText('### 1.0\n\n## <script>alert(2)</script>');
ok(h.indexOf('&lt;script&gt;') >= 0 && h.indexOf('<script>') < 0,
  'a raw <script> in a heading stays escaped text');
ok(h.indexOf('&lt;/script&gt;') >= 0, 'its closing tag is escaped too');

/* decodeEntities() stays in headingText(): it is what turns the ornament
   entity into the character, and what versionHead() sees. The decoded text is
   escaped again on the way into mdInline(). */
h = renderChangelogText('### 1.0\n\n## &amp; entity heading');
ok(h.indexOf('<div class="thu-md-h thu-md-h2">&amp; entity heading</div>') >= 0,
  'an entity in a heading still decodes, and the decoded text is escaped again, got ' + JSON.stringify(h));

h = renderChangelogText('### 1.0\n\n## **bold** heading');
ok(h.indexOf('<div class="thu-md-h thu-md-h2"><strong>bold</strong> heading</div>') >= 0,
  'markdown emphasis in a heading still renders (the fix does not escape it twice)');
ok(h.indexOf('&lt;strong') < 0, 'the renderer\'s own tag is never escaped');
ok((h.match(/thu-cl-block/g) || []).length === 1,
  'a "## **bold**" line is body content, not a second version block');

/* headingText() is also what the block splitter and versionHead() read, so a
   heading the renderer escapes must still split and be recognised as before. */
h = renderChangelogText('### 1.0\n\n## <img src=x onerror=alert(1)>\n\n### 0.9\n- older\n');
ok((h.match(/thu-cl-block/g) || []).length === 2,
  'a heading with a raw tag after a version header does not disturb block splitting');
ok(h.indexOf('</i> 0.9</div>') >= 0, 'the older version header still names its version');

// Empty
h = renderChangelogText('');
ok(typeof h === 'string' && h.indexOf('threeu-changelog') >= 0, 'empty text: still returns the changelog block');
ok(h.indexOf('<p>') < 0, 'empty text: no empty paragraph');

// Single version
h = renderChangelogText('###2026.01.01\n- Only release.\n');
ok((h.match(/thu-cl-block/g) || []).length === 1, 'single version: one block');
ok(h.indexOf('display:none') < 0, 'single version: the only block is expanded');

// Links
const ANCHOR = (url, label) => '<a href="' + url + '" target="_blank" rel="noreferrer">' + (label || url) + '</a>';
h = renderChangelogText('###2026.01.01\nSee https://example.com/notes for details.\n');
ok(h.indexOf(ANCHOR('https://example.com/notes')) >= 0, 'a bare URL in a block body is hyperlinked');
ok(h.indexOf('for details.') >= 0, 'the text around the URL is untouched');
ok((h.match(/<a /g) || []).length === 1, 'one URL yields exactly one anchor');

h = renderChangelogText('**Notes**\nRelease page: https://github.com/acme/thing/releases\n');
ok(h.indexOf('<div class="threeu-changelog">') === 0, 'header-less text is still one block');
ok(h.indexOf(ANCHOR('https://github.com/acme/thing/releases')) >= 0, 'a URL in a header-less body is hyperlinked too');

// trailing sentence punctuation stays outside the anchor
h = renderChangelogText('###2026.01.01\nSee (https://example.com/a).\n');
ok(h.indexOf('(<a href="https://example.com/a"') >= 0 && h.indexOf('</a>).') >= 0,
  'trailing punctuation is left outside the link');
ok(h.indexOf('example.com/a).</a>') < 0, 'the full stop is not swallowed by the anchor');

// markdown-style links render as their label, once
h = renderChangelogText('###2026.01.01\nSee [the release notes](https://example.com/notes) now.\n');
ok(h.indexOf('<a href="https://example.com/notes" target="_blank" rel="noreferrer">the release notes</a>') >= 0,
  'a markdown link renders as its label');
ok(h.indexOf('](') < 0, 'no markdown link syntax is left behind');
ok((h.match(/<a /g) || []).length === 1, 'a markdown link yields exactly one anchor');

// a link in a HEADER renders as a link in both header kinds: the
// collapsible block heads used to print the raw markdown
h = renderChangelogText('### [v1.0](https://github.com/acme/thing/releases/tag/v1.0)\n- body\n');
ok(h.indexOf('<div class="thu-cl-head"><i class="fa fa-caret-down"></i> <a href="https://github.com/acme/thing/releases/tag/v1.0"') >= 0,
  'a markdown link in a version header renders as an anchor in the block head');
ok(h.indexOf('](https://') < 0, 'and no markdown link syntax is printed in the head');
h = renderChangelogText('###2026.01.01\n## [notes](https://example.com/n)\n- body\n');
ok(h.indexOf('<div class="thu-md-h thu-md-h2"><a href="https://example.com/n"') >= 0,
  'a markdown link in a body heading renders as an anchor');

// a non-http scheme is never linkified, and escaping still holds next to a link
h = renderChangelogText('###2026.01.01\n<script>alert(1)</script> ftp://example.com/x\n');
ok(h.indexOf('<script>') < 0 && h.indexOf('&lt;script&gt;') >= 0, 'markup is still escaped');
ok(h.indexOf('ftp://example.com/x') >= 0 && h.indexOf('ftp://') >= 0, 'a non-http scheme is left as text');
ok((h.match(/<a /g) || []).length === 0, 'a non-http scheme produces no anchor');

// The dialog is centred
/* The webGUI's sweetalert centres itself; the payload overriding the dialog's
   positioning dropped it into the page flow, where a changelog opened under
   the table at the bottom of the screen. The dialog must stay in the fixed
   viewport layer AND be centred by its own size. */
function cssRuleIn(cssText, sel) {
  const m = new RegExp(sel.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*\\{([^}]*)\\}').exec(cssText);
  return m ? m[1] : null;
}
const alertRule = cssRuleIn(CSS, '.sweet-alert');
ok(alertRule !== null, 'the stylesheet styles the dialog container');
ok(/position:\s*fixed/.test(alertRule || ''),
  'the changelog dialog is fixed to the viewport');
ok(!/position:\s*relative/.test(alertRule || ''),
  'the dialog is never taken out of the fixed layer into the page flow');
ok(/top:\s*50%/.test(alertRule || '') && /left:\s*50%/.test(alertRule || ''),
  'it is anchored at the viewport centre');
ok(/transform:\s*translate\(-50%,\s*-50%\)/.test(alertRule || ''),
  'and shifted by half its OWN size, so it is centred whatever its height');
ok(/margin:\s*0/.test(alertRule || ''),
  'the framework\'s fixed centring margin is cleared');
ok(/max-height:\s*90vh/.test(alertRule || ''),
  'a tall changelog stays inside the viewport and scrolls instead');
const relRule = cssRuleIn(CSS, '.thu-cl-rel');
ok(/text-align:\s*center/.test(relRule || ''),
  'the release header is centred in the dialog');
ok(/font-size:\s*18px/.test(relRule || ''),
  'and larger still than the 16px it carried');
const prevLabel = cssRuleIn(CSS, '.thu-cl-prev-label');
ok(/text-align:\s*center/.test(prevLabel || '') && /font-size:\s*18px/.test(prevLabel || '')
  && /font-weight:\s*700/.test(prevLabel || ''),
  'the Previous releases header matches the release header: centred, same size, bold');
ok(/color:\s*var\(--tu-fg, #c5c6c7\)/.test(prevLabel || ''),
  '...and the release header\'s colour as well');

/* The meta line (source, published, fetched) is a caption under the dialog
   title: centred and italic, with a little more room between it and the
   Release header below it than the 8px it carried. */
const metaRule = cssRuleIn(CSS, '.thu-cl-meta');
ok(metaRule !== null, 'the source/published/fetched line has a rule of its own');
ok(/text-align:\s*center/.test(metaRule || ''),
  'the source, published and fetched line is centred');
ok(/font-style:\s*italic/.test(metaRule || ''),
  'and italicized');
ok(/margin:\s*0 0 14px/.test(metaRule || ''),
  'its bottom margin opens the gap to the Release header');

/* Wrapping: prose breaks between words. `word-break: break-all` used to chop
   every word at the line end; only a token wider than the dialog may break. */
const scrollRule = cssRuleIn(CSS, '.thu-cl-scroll');
ok(scrollRule !== null, 'the changelog scroll region has a rule');
ok(/word-break:\s*normal/.test(scrollRule || ''),
  'changelog text never breaks mid-word');
ok(/overflow-wrap:\s*break-word/.test(scrollRule || ''),
  'but an unbreakable token still wraps inside the dialog');
/* The scrollbar used to sit against the last word of every line.
   The scroll region keeps a gutter of its own: padding on both edges —
   symmetric, so the centred release header stays centred — holds the text a
   comfortable step away from the scrollbar whatever the content. */
ok(/padding:\s*0\s+14px/.test(scrollRule || ''),
  'the changelog text keeps a step away from the scrollbar');
const noGutterCss = CSS.replace(/(\.thu-cl-scroll \{[^}]*?)\n\s*padding:\s*0 14px;/, '$1');
ok(noGutterCss !== CSS,
  'sensitivity: the scrollbar-gap probe finds its target in the stylesheet');
ok(!/padding:\s*0\s+14px/.test(cssRuleIn(noGutterCss, '.thu-cl-scroll') || ''),
  'sensitivity: the region without its gutter fails the scrollbar-gap check');
const consoleRule = cssRuleIn(CSS, 'pre.threeu-changelog');
ok(consoleRule !== null, 'the run log keeps its rule');
ok(/word-break:\s*normal/.test(consoleRule || '') && !/break-all/.test(consoleRule || ''),
  'the run log wraps at word boundaries, not mid-word');
ok(/overflow-wrap:\s*break-word/.test(consoleRule || ''),
  'and still wraps a long token instead of widening the dialog');
ok(/text-align:\s*left/.test(cssRuleIn(CSS, '.threeu-changelog') || ''),
  'the changelog resets the dialog container\'s centred text alignment');
// sensitivity: the rule this replaces must fail the same check
const revertedCss = CSS.replace(/(\.sweet-alert \{\s*)position:\s*fixed;/, '$1position: relative;');
ok(revertedCss !== CSS, 'sensitivity: the centring probe finds its target in the stylesheet');
ok(!/position:\s*fixed/.test(cssRuleIn(revertedCss, '.sweet-alert') || ''),
  'sensitivity: the old "position: relative" fails the dialog-centring check');

// Dialog scroll
const dialog = stubEl('div');
dialog.className = 'sweet-alert';
const innerPre = stubEl('pre'), innerP = stubEl('p');
dialog.querySelectorAll = () => [innerPre, innerP];
const apiWithDialog = MOD({
  querySelector(sel) { return sel === '.sweet-alert' ? dialog : null; },
  createElement(t) { return stubEl(t); }
}, {});
ok(apiWithDialog.modalRoot() === dialog, 'the open sweetalert dialog is found');
dialog.scrollTop = 640;
innerPre.scrollTop = 480;
innerP.scrollTop = 300;
apiWithDialog.resetModalScroll();
ok(dialog.scrollTop === 0, 'a new changelog resets the dialog scroll');
ok(innerPre.scrollTop === 0 && innerP.scrollTop === 0, 'and every scrollable node inside it');
// no dialog open: nothing to reset, never a throw
apiWithDialog.resetModalScroll();

/* The header and exit stay put
   A long changelog used to scroll the WHOLE dialog: the title and the corner X
   travelled up with the text. The body now scrolls inside a region of its own,
   so the two controls above it never leave the viewport. The title is the
   dialog's own <h2> (outside that region) and is pinned as a fallback for a
   viewport so short that the dialog itself still has to scroll. */
const clScroll = cssRuleIn(CSS, '.thu-cl-scroll');
ok(clScroll !== null, 'the changelog body has a scrolling region of its own');
ok(/overflow-y:\s*auto/.test(clScroll || ''), 'that region scrolls vertically');
ok(/max-height:\s*calc\(90vh/.test(clScroll || ''),
  'and is capped inside the dialog\'s own 90vh ceiling, so the dialog does not scroll instead');
const pinHead = cssRuleIn(CSS, '.sweet-alert > h2');
ok(/position:\s*sticky/.test(pinHead || '') && /top:\s*0/.test(pinHead || ''),
  'the dialog title is pinned at the top of the dialog');
ok(/position:\s*fixed/.test(cssRuleIn(CSS, '.sweet-alert') || '') &&
  /max-height:\s*90vh/.test(cssRuleIn(CSS, '.sweet-alert') || ''),
  'the dialog keeps its fixed, height-capped box');


/* Tables in the dialog */
ok(/\.thu-md-tablewrap\s*\{[^}]*overflow-x:\s*auto/.test(CSS),
  'a wide table scrolls sideways inside the dialog');
ok(/\.threeu-changelog table\.thu-md-table\s*\{[^}]*border-collapse:\s*collapse/.test(CSS),
  'the table is a bordered grid, not loose text');
ok(/\.threeu-changelog table\.thu-md-table th,\s*\.threeu-changelog table\.thu-md-table td\s*\{[^}]*border:\s*1px solid/.test(CSS),
  'its cells are bordered');
ok(/\.threeu-changelog table\.thu-md-table th,\s*\.threeu-changelog table\.thu-md-table td\s*\{[^}]*text-align:\s*left/.test(CSS),
  'cell text is left aligned inside the centred dialog');
ok(/\.threeu-changelog table\.thu-md-table th,\s*\.threeu-changelog table\.thu-md-table td\s*\{[^}]*white-space:\s*normal/.test(CSS),
  'cells do not inherit the dialog wrapper’s pre-wrap, so they wrap to the dialog width');
ok(/\.threeu-changelog table\.thu-md-table th,\s*\.threeu-changelog table\.thu-md-table td\s*\{[^}]*overflow-wrap:\s*anywhere/.test(CSS),
  'a long identifier in a cell breaks instead of widening the table');
ok(/\.threeu-changelog table\.thu-md-table \.thu-md-c\s*\{[^}]*text-align:\s*center/.test(CSS)
  && /\.threeu-changelog table\.thu-md-table \.thu-md-r\s*\{[^}]*text-align:\s*right/.test(CSS),
  'the delimiter row’s centre and right alignment reach the cells');

// Clicking outside dismisses it
const confirmBtn = stubEl('button');
confirmBtn.className = 'confirm';
const closed = { n: 0 };
confirmBtn.click = () => { closed.n++; };
dialog.querySelector = (sel) => (sel === 'button.confirm' ? confirmBtn : null);
const overlay = stubEl('div');
overlay.className = 'sweet-overlay';
const apiWithOverlay = MOD({
  querySelector(sel) { return sel === '.sweet-overlay' ? overlay : null; },
  createElement(t) { return stubEl(t); }
}, {});
const bound = apiWithOverlay.attachOutsideClose(dialog);
ok(bound === overlay, 'the overlay behind the dialog is the outside-click target');
bound.onclick({ target: overlay });
ok(closed.n === 1, 'a click outside the dialog closes it through its own confirm path');
// no dialog open: nothing to bind, never a throw
ok(MOD({ querySelector() { return null; }, createElement(t) { return stubEl(t); } }, {})
  .attachOutsideClose(dialog) === null, 'no overlay means no binding');
// sweetalert2 wraps the dialog in the overlay: only a click on the container itself counts
const container = stubEl('div');
container.className = 'swal2-container';
let swal2Closed = 0;
const swal2Api = MOD({
  querySelector(sel) { return sel === '.swal2-container' ? container : null; },
  createElement(t) { return stubEl(t); }
}, { Swal: { close() { swal2Closed++; } } });
swal2Api.attachOutsideClose(null);
container.onclick({ target: stubEl('div') });
ok(swal2Closed === 0, 'a click inside the dialog does not dismiss it');
container.onclick({ target: container });
ok(swal2Closed === 1, 'a click on the overlay outside the dialog does dismiss it');

// sweetalert2 (no confirm button): its own close API is used
let swalClosed = 0;
const api2 = MOD({ querySelector() { return null; }, createElement(t) { return stubEl(t); } },
  { Swal: { close() { swalClosed++; } } });
api2.closeDialog(stubEl('div'));
ok(swalClosed === 1, 'sweetalert2 is closed through Swal.close() when there is no confirm button');

// The diff fallback in the dialog
/* showChangelog() is driven with a resolved get-changelog document and a
   capturing swal, against stubs for the surrounding controller (esc, fmt,
   safeId, the request itself). */
function deferred() {
  const h = { done: [], fail: [] };
  const d = {
    done(f) { h.done.push(f); return d; },
    fail(f) { h.fail.push(f); return d; }
  };
  d.resolve = (v) => { h.done.forEach((f) => f(v)); };
  return d;
}
/* The new Function() bundles above concatenate the repo's OWN threeu.js,
   read from disk by this test — fixed, reviewed source, never request or
   user data. That is the harness's extraction technique, not an injection
   surface: nothing an attacker can reach reaches the string. */
const SHOW = new Function('document', 'window', 'return (function(){' +
  formBundle(['modalRoot', 'closeDialog', 'resetModalScroll', 'attachOutsideClose', 'releaseHeader', 'renderPreviousReleases', 'emptyChangelog', 'wantedIsVersion', 'showChangelog', 'safeUrl']) +
  'function safeId(id) { return typeof id === "string" && id !== ""; }\n' +
  'function changelog(type, id) { return window.__deferred(); }\n' +
  'function wireChangelogBlocks() {}\n' +
  /* the real fmt.when() renders a clock and a relative suffix, and a
     just-fetched timestamp carries no "just now" */
  'var fmt = { when: function () { return "Oct 15, 2026 02:54"; } };\n' +
  'return { showChangelog: showChangelog };})()');
const swalCalls = [];
const dlgWindow = { swal(opts) { swalCalls.push(opts); }, __deferred: null };
const dlgOverlay = stubEl('div');
dlgOverlay.className = 'sweet-overlay';
const dlgApi = SHOW({
  querySelector(sel) { return sel === '.sweet-overlay' ? dlgOverlay : null; },
  createElement(t) { return stubEl(t); }
}, dlgWindow);

const pending = deferred();
dlgWindow.__deferred = () => pending;
dlgApi.showChangelog('container', { id: 'c1', name: 'Plex' });
pending.resolve({
  source: 'github-compare', from: '1.0.0', to: '1.1.0', fetchedAt: '2026-10-14T00:00:00Z',
  url: 'https://github.com/acme/thing/compare/1.0.0...1.1.0',
  text: '###1.0.0 -> 1.1.0 (1 commit)\n- abc1234 Fix it https://github.com/acme/thing/commit/abc1234' +
    '\nFull diff: https://github.com/acme/thing/compare/1.0.0...1.1.0'
});
ok(swalCalls.length >= 1 && /Loading release notes/.test(swalCalls[0].text || ''),
  'the dialog opens at once with a loading line');
ok(swalCalls.length === 2, 'and the notes land in the same dialog when the request answers');
ok(typeof dlgOverlay.onclick === 'function',
  'the opened changelog dialog listens for a click outside it');
let dlg = swalCalls[swalCalls.length - 1].text || '';
ok(dlg.indexOf('thu-cl-note') < 0,
  'a compare payload is no longer a changelog source, so no fallback note rides it');
ok(dlg.indexOf('1.0.0') >= 0 && dlg.indexOf('1.1.0') >= 0, 'the note names the installed and upstream versions');
ok(dlg.indexOf('<li>abc1234 Fix it ') >= 0, 'the commit lines render as a list');
ok(dlg.indexOf('<a href="https://github.com/acme/thing/commit/abc1234"') >= 0, 'the commit links are clickable');
ok(dlg.indexOf('thu-cl-block') >= 0, 'the diff renders through the same block renderer');
ok(dlg.indexOf('<hr>') >= 0, 'the dialog close rule is still appended');
ok(/<div class="thu-cl-scroll">[\s\S]*threeu-changelog[\s\S]*<\/div><hr>/.test(dlg),
  'the changelog body sits inside the scrolling region, the close rule outside it');
ok(dlg.indexOf('fetched Oct 15, 2026 02:54') >= 0, 'the dialog names when the changelog was fetched');
ok(dlg.indexOf('just now') < 0,
  'a CACHED document still dates itself with a clock time, never "just now"');
/* A document fetched during this request says so in words */
const freshPending = deferred();
dlgWindow.__deferred = () => freshPending;
dlgApi.showChangelog('container', { id: 'c2', name: 'Plex' });
freshPending.resolve({ source: 'github-releases', url: 'https://example.test/rel',
  fetchedAt: '2026-11-02T21:00:00-05:00', fresh: true, text: '### Notes\n- one' });
const freshDlg = swalCalls[swalCalls.length - 1].text || '';
ok(freshDlg.indexOf('fetched just now') >= 0, 'a fresh fetch reads "fetched just now"');
ok(freshDlg.indexOf('fetched Oct 15, 2026 02:54') < 0,
  'and carries no clock time, because the clock of a fetch that just happened says nothing');
ok(dlg.indexOf('<a href="https://github.com/acme/thing/compare/1.0.0...1.1.0" target="_blank" rel="noreferrer">github-compare</a>') >= 0,
  'the source name itself links the changelog');

/* A document field must not become a javascript: href. esc() escapes HTML, not
   a URL scheme, so the href is built from safeUrl's answer: a non-http(s),
   non-root value renders as the source NAME, unlinked. */
swalCalls.length = 0;
const pendingScheme = deferred();
dlgWindow.__deferred = () => pendingScheme;
dlgApi.showChangelog('container', { id: 'c1', name: 'Scheme' });
pendingScheme.resolve({ source: 'github-releases', url: 'javascript:alert(1)',
  fetchedAt: '2026-10-14T00:00:00Z', text: '###1.0.0\n- notes' });
const schemeDlg = (swalCalls[swalCalls.length - 1] || {}).text || '';
ok(schemeDlg.indexOf('javascript:') < 0, 'a javascript: source URL never reaches the dialog');
ok(schemeDlg.indexOf('source: github-releases') >= 0, 'the source name still renders as text');

swalCalls.length = 0;
const pending2 = deferred();
dlgWindow.__deferred = () => pending2;
dlgApi.showChangelog('container', { id: 'c2', name: 'Sonarr' });
pending2.resolve({ source: 'github-releases', fetchedAt: '2026-10-14T00:00:00Z', text: '###2026.01.01\n- a real changelog' });
dlg = (swalCalls[swalCalls.length - 1] || {}).text || '';
ok(dlg.indexOf('thu-cl-note') < 0, 'a published changelog carries no fallback note');
ok(dlg.indexOf('a real changelog') >= 0, 'and renders its own text');

// The one substitution
/* The dialog substitutes the newest release ONLY when the row's own release
   could not be found, and it always says so in one fixed sentence. A release
   that exists but publishes no notes is NOT a substitution: that empty release
   is the answer, and the dialog names it. */
swalCalls.length = 0;
const pendingMiss = deferred();
dlgWindow.__deferred = () => pendingMiss;
dlgApi.showChangelog('container', { id: 'c7', name: 'Firecrawl', tag: 'latest',
  upstreamVersion: 'latest:dbb3\u202609e7' });
pendingMiss.resolve({
  source: 'github-releases', tag: 'v2.11.0', publishedAt: '2026-06-19T15:09:30Z',
  fallback: 'newest-release', wanted: 'latest', fetchedAt: '2026-11-10T21:00:00Z',
  url: 'https://github.com/firecrawl/firecrawl/releases/tag/v2.11.0',
  text: '###v2.11.0\n- notes'
});
dlg = (swalCalls[swalCalls.length - 1] || {}).text || '';
ok(dlg.indexOf('Unable to find a changelog associated with this release.') >= 0,
  'a rolling tag names no release, so the notice carries no parenthetical, got ' + dlg);
ok(dlg.indexOf('<em>latest</em>') < 0, 'and not the tag itself');
ok(dlg.indexOf('Displaying the most recent changelog instead.') >= 0,
  'and says what it displays instead');
ok(dlg.indexOf('thu-cl-note') >= 0 && dlg.indexOf('fa-exclamation-triangle') >= 0,
  'with the warning glyph, in the notice block');
ok(dlg.indexOf('No release is recorded') < 0 && dlg.indexOf('may not describe') < 0,
  'and no second wording rides along');

/* a matched release with no notes: that release IS the changelog */
swalCalls.length = 0;
const pendingNoNotes = deferred();
dlgWindow.__deferred = () => pendingNoNotes;
dlgApi.showChangelog('container', { id: 'c8', name: 'Quiet', upstreamVersion: '8.38' });
pendingNoNotes.resolve({ source: 'github-releases', tag: 'v8.38.0',
  fetchedAt: '2026-11-02T00:00:00Z', text: '', reason: 'nonotes' });
dlg = (swalCalls[swalCalls.length - 1] || {}).text || '';
ok(dlg.indexOf('No release notes are published for <em>v8.38.0</em>') >= 0,
  'an empty matched release names itself and stops there, got ' + dlg);
ok(dlg.indexOf('Unable to find a changelog') < 0,
  'and is never announced as a substitution');
ok(dlg.indexOf('Release v8.38.0') >= 0, 'the release header still names it');

/* no fallback flag: the notes are the row's own, with no notice at all */
swalCalls.length = 0;
const pendingOwn = deferred();
dlgWindow.__deferred = () => pendingOwn;
dlgApi.showChangelog('container', { id: 'c9', name: 'Bar', upstreamVersion: '8.39' });
pendingOwn.resolve({ source: 'github-releases', tag: 'v8.39.0',
  fetchedAt: '2026-11-02T00:00:00Z', text: '###8.39.0\n- notes' });
dlg = (swalCalls[swalCalls.length - 1] || {}).text || '';
ok(dlg.indexOf('thu-cl-note') < 0, 'a matched release carries no notice at all');

// Previous releases
/* The GitHub release list rides the changelog document as `previous`: shown
   under the current release as collapsed blocks, the same block
   markup the multi-release <CHANGES> history uses. */
swalCalls.length = 0;
const pendingPrev = deferred();
dlgWindow.__deferred = () => pendingPrev;
dlgApi.showChangelog('container', { id: 'c6', name: 'Dozzle', upstreamVersion: '8.5.0' });
pendingPrev.resolve({
  source: 'github-releases', tag: 'v8.5.0', publishedAt: '2026-10-01T00:00:00Z',
  fetchedAt: '2026-10-14T00:00:00Z', url: 'https://github.com/acme/dozzle/releases/tag/v8.5.0',
  text: '###8.5.0\n- current notes',
  previous: [
    { tag: 'v8.4.9', publishedAt: '2026-09-01T00:00:00Z',
      text: '<!-- Release notes generated using configuration in .github/release.yml -->\n###8.4.9\n- older notes' },
    { tag: 'v8.4.8', publishedAt: '2026-08-01T00:00:00Z', text: '' }
  ]
});
dlg = (swalCalls[swalCalls.length - 1] || {}).text || '';
ok(dlg.indexOf('Previous releases') >= 0, 'the dialog offers the earlier releases too');
ok(dlg.indexOf('fa-caret-right"></i> v8.4.9') >= 0,
  'each previous release is a collapsed block naming its tag');
ok(dlg.indexOf('older notes') >= 0, 'and its notes render under its own block');
ok(dlg.indexOf('Release notes generated') < 0,
  'a markdown comment inside a previous release\'s notes is dropped too');
ok(dlg.indexOf('v8.4.8') < 0, 'a release with no notes is skipped, never an empty head');

// The release header
/* The dialog names the release its notes describe: the tag the release API
   returned with the body, else the row's upstream version, else nothing. */
swalCalls.length = 0;
const pending3 = deferred();
dlgWindow.__deferred = () => pending3;
dlgApi.showChangelog('container', { id: 'c3', name: 'Dozzle', upstreamVersion: '8.4.0' });
pending3.resolve({
  source: 'github-releases', tag: 'v8.5.0', publishedAt: '2026-10-01T00:00:00Z',
  fetchedAt: '2026-10-14T00:00:00Z', text: '###8.5.0\n- notes'
});
dlg = (swalCalls[swalCalls.length - 1] || {}).text || '';
ok(dlg.indexOf('thu-cl-rel') >= 0, 'the changelog dialog opens with a release header');
ok(dlg.indexOf('Release v8.5.0') >= 0,
  'the header names the release tag the API returned with the notes');
ok(dlg.indexOf('published Oct 15, 2026 02:54') >= 0,
  'the meta line says when that release was published');
ok(/<div class="threeu-sub thu-cl-meta">[\s\S]*<\/div><div class="thu-cl-rel"/.test(dlg),
  'the meta line hangs directly under the dialog title, the release header below it');
ok(dlg.indexOf('class="threeu-sub thu-cl-meta"') >= 0,
  'the source/published/fetched line carries its own class for the caption styling');

// no tag on the document: the row's own upstream version labels the dialog
swalCalls.length = 0;
const pending4 = deferred();
dlgWindow.__deferred = () => pending4;
dlgApi.showChangelog('container', { id: 'c4', name: 'Uptime Kuma', upstreamVersion: '1.9.9' });
pending4.resolve({
  source: 'github-releases', fetchedAt: '2026-10-14T00:00:00Z', text: '###1.9.9\n- notes'
});
dlg = (swalCalls[swalCalls.length - 1] || {}).text || '';
ok(dlg.indexOf('Release 1.9.9') >= 0,
  'without an API tag the header names the row upstream version');

// neither tag nor upstream version (a digest-only row): no header at all
swalCalls.length = 0;
const pending5 = deferred();
dlgWindow.__deferred = () => pending5;
dlgApi.showChangelog('container', { id: 'c5', name: 'Digest Row' });
pending5.resolve({ source: 'github-releases', fetchedAt: '2026-10-14T00:00:00Z', text: 'plain notes' });
dlg = (swalCalls[swalCalls.length - 1] || {}).text || '';
ok(dlg.indexOf('thu-cl-rel') < 0,
  'a row with no known version opens with no release header (the dialog never invents one)');
ok(dlg.indexOf('plain notes') >= 0, 'and still renders its notes');

// CRLF bodies
/* GitHub's release API serves bodies with `\r\n` line endings. JavaScript's
   "." does not match "\r", so a list-item line ending in "\r" failed the strict
   MD_ITEM parse while the cheap MD_BULLET test accepted it; mdListParse
   returned no entries and mdBlock's list branch left `i` where it was, so the
   render loop spun forever and froze the tab. These fixtures pin the whole
   "\r" class: a bare list, a mixed body, and the GitHub-release shape that
   hung on the server. */
const CRLF_MIN = '* item one\r\n* a';
let tCrlf = Date.now();
const crlfMinHtml = api.mdBlock(CRLF_MIN);
const crlfMinMs = Date.now() - tCrlf;
ok(crlfMinHtml === '<ul><li>item one</li><li>a</li></ul>',
  'crlf: the minimal two-item repro renders as one list, got ' + crlfMinHtml);
ok(crlfMinMs < 1000, 'crlf: the minimal repro renders instantly, took ' + crlfMinMs + ' ms');

const CRLF_LIST = 'Intro line\r\n\r\n* alpha\r\n* beta\r\n\r\n1. first\r\n2. second\r\n';
h = renderChangelogText(CRLF_LIST);
ok(h === '<div class="threeu-changelog"><p>Intro line</p><ul><li>alpha</li><li>beta</li></ul>'
  + '<ol><li>first</li><li>second</li></ol></div>',
  'crlf: a CRLF body with bullet and numbered lists renders every line, got ' + h);

const CRLF_MIXED = '# Notes\r\n\r\n* one\r\n* two\r\n\r\n> quoted line\r\n\r\n'
  + '| a | b |\r\n| --- | --- |\r\n| 1 | 2 |\r\n';
h = renderChangelogText(CRLF_MIXED);
ok(h.indexOf('<div class="thu-md-h thu-md-h1">Notes</div>') >= 0,
  'crlf mixed: the heading renders as a heading');
ok(h.indexOf('<ul><li>one</li><li>two</li></ul>') >= 0,
  'crlf mixed: the list renders as a list');
ok(h.indexOf('<blockquote><p>quoted line</p></blockquote>') >= 0,
  'crlf mixed: the quote renders as a blockquote');
ok(h.indexOf('<thead><tr><th>a</th><th>b</th></tr></thead><tbody><tr><td>1</td><td>2</td></tr></tbody>') >= 0,
  'crlf mixed: the table renders as a table');
ok(h.indexOf('\r') < 0, 'crlf mixed: no carriage return survives into the markup');

const GH_CRLF = '## What\'s Changed\r\n\r\n'
  + '* Bump `actions/checkout` from 4.1.1 to 4.1.7 by @dependabot in https://example.com/pull/12\r\n'
  + '* Fix a crash when the body is empty by @someone in https://example.com/pull/13\r\n\r\n'
  + '**Full Changelog**: https://example.com/compare/v1.0.0...v1.0.1\r\n';
h = renderChangelogText(GH_CRLF);
ok(h.indexOf('<div class="thu-md-h thu-md-h2">What&#39;s Changed</div>') >= 0,
  'crlf release body: the "## What\'s Changed" heading renders');
ok((h.match(/<li>/g) || []).length === 2,
  'crlf release body: both release-note bullets render (the 10-hang shape), got '
  + (h.match(/<li>/g) || []).length);
ok(h.indexOf('<li>Bump <code>actions/checkout</code> from 4.1.1 to 4.1.7') >= 0,
  'crlf release body: a bullet keeps its inline code');
ok(h.indexOf('<strong>Full Changelog</strong>') >= 0,
  'crlf release body: the trailing "**Full Changelog**" line renders as bold');
ok(h.indexOf('\r') < 0 && h.indexOf('* Bump') < 0,
  'crlf release body: no carriage return and no literal bullet marker reaches the dialog');

/* Half two of the fix: the advance guard. MD_BULLET accepted this line but the
   strict MD_ITEM parse cannot (a Unicode line separator is not a "." match), so
   mdListParse comes back empty. The list branch must still advance: the line
   renders as text instead of spinning the loop. */
tCrlf = Date.now();
const degenerate = api.mdBlock('- a\u2028b');
ok(Date.now() - tCrlf < 1000 && degenerate.indexOf('a') >= 0 && degenerate.indexOf('b') >= 0,
  'crlf: a marker line the strict list parse rejects still advances the loop, got '
  + JSON.stringify(degenerate));


/* Notes that are NOT the recorded release say so */
const pendingFb = deferred();
dlgWindow.__deferred = () => pendingFb;
dlgApi.showChangelog('container', { id: 'c2', name: 'Drawio' });
pendingFb.resolve({
  source: 'github-releases', tag: 'v8.40.1', fetchedAt: '2026-11-02T00:00:00Z',
  url: 'https://github.com/acme/drawio/releases/tag/v8.40.1',
  text: '## Fixes', fallback: 'newest-release', wanted: '8.40'
});
const dlgFb = swalCalls[swalCalls.length - 1].text || '';
ok(dlgFb.indexOf('Unable to find a changelog associated with this release (<em>8.40</em>).') >= 0,
  'a miss names the version it looked for, in italics');
ok(dlgFb.indexOf('Displaying the most recent changelog instead.') >= 0,
  'and says the newest one stands in');
ok(dlgFb.indexOf('thu-cl-note') >= 0, 'the notice rides the same note style as the diff fallback');
ok(dlgFb.indexOf('<div class="thu-cl-disclaim">') >= 0,
  'and sits in its own framed block, divided from the notes');
ok(dlgFb.indexOf('thu-cl-disclaim') < dlgFb.indexOf('threeu-changelog'),
  'the notice sits above the release text');
const fbAt = dlgFb.indexOf('thu-cl-disclaim');
const relAt = dlgFb.indexOf('class="thu-cl-rel"');
ok(relAt >= 0 ? (fbAt >= 0 && fbAt < relAt) : true,
  'and above the release header, so the rule divides the notice from the header');
ok(dlgFb.indexOf('thu-cl-meta') < fbAt,
  'with the source/fetched line still above it');

/* Markdown fidelity
   The gaps the reader hit most: emphasis that holds the other emphasis kind, a
   lone asterisk that must not become italics, a backslash escape, a task list,
   a destination with its own parentheses, and HTML a release body pastes. Each
   one is pinned here so a later pass cannot quietly regress it. */
h = renderChangelogText('**Fixed *x* bug** and **plain**');
ok(h.indexOf('<strong>Fixed <em>x</em> bug</strong>') >= 0,
  'bold holds italic inside it, got ' + h);
h = renderChangelogText('2 * 3 * 4 = 24');
ok(h.indexOf('<em>') < 0, 'a spaced asterisk is not emphasis, got ' + h);
h = renderChangelogText('***both*** and __strong__ and _em_');
ok(h.indexOf('<em><strong>both</strong></em>') >= 0 && h.indexOf('<strong>strong</strong>') >= 0
  && h.indexOf('<em>em</em>') >= 0, 'the delimiter runs still all render, got ' + h);
h = renderChangelogText('literal \\*stars\\* and \\_under\\_');
ok(h.indexOf('literal *stars* and _under_') >= 0 && h.indexOf('<em>') < 0,
  'a backslash escape reaches the reader as the character, got ' + h);
h = renderChangelogText('snake_case_name stays whole');
ok(h.indexOf('<em>') < 0, 'an underscore inside a word is not emphasis, got ' + h);
h = renderChangelogText('- [x] done\n- [ ] open');
ok(h.indexOf('<input type="checkbox" class="thu-md-task" disabled checked>') >= 0
  && h.indexOf('<input type="checkbox" class="thu-md-task" disabled>') >= 0,
  'a GFM task list renders checkboxes, got ' + h);
h = renderChangelogText('[wiki](https://en.wikipedia.org/wiki/Foo_(bar)) end');
ok(h.indexOf('href="https://en.wikipedia.org/wiki/Foo_(bar)"') >= 0,
  'a destination with balanced parentheses keeps its own parens, got ' + h);
ok(h.indexOf('>wiki</a> end') >= 0,
  'and the text after the link is not swallowed by it, got ' + h);
h = renderChangelogText('H<sub>2</sub>O and x<sup>2</sup> and <u>under</u>');
ok(h.indexOf('H<sub>2</sub>O') >= 0 && h.indexOf('x<sup>2</sup>') >= 0,
  'attribute-free structural HTML is echoed as its element, got ' + h);
h = renderChangelogText('![shot](https://example.com/a.png " =640x360")');
ok(h.indexOf('width="640" height="360"') >= 0 && h.indexOf('title=" =640x360"') < 0,
  'a size hint is a size, never a tooltip, got ' + h);
h = renderChangelogText('<details open><summary>More</summary>\n\n- one\n\n</details>');
ok(h.indexOf('<details class="thu-md-details" open>') >= 0 && h.indexOf('<li>one</li>') >= 0,
  'details keeps its open flag and renders its body as markdown, got ' + h);

/* Only a version identifies a release. A digest token, a rolling word or a bare
   tag names an image, and the notice must not pretend otherwise: driven through
   the dialog so the assertion is what a reader sees. */
function noticeFor(wanted) {
  swalCalls.length = 0;
  const pend = deferred();
  dlgWindow.__deferred = () => pend;
  dlgApi.showChangelog('container', { id: 'c-note', name: 'Row' });
  pend.resolve({ source: 'github-releases', tag: 'v9.0.0', fetchedAt: '2026-11-11T00:00:00Z',
    fallback: 'newest-release', wanted: wanted, text: 'notes' });
  return (swalCalls[swalCalls.length - 1] || {}).text || '';
}
ok(noticeFor('8.40').indexOf('(<em>8.40</em>)') >= 0,
  'a version-shaped identity is named, got ' + noticeFor('8.40'));
ok(noticeFor('v2.11.0').indexOf('(<em>v2.11.0</em>)') >= 0, 'so is a v-prefixed one');
for (const rolling of ['latest', 'stable', 'main']) {
  ok(noticeFor(rolling).indexOf('<em>') < 0 && noticeFor(rolling).indexOf('(') < 0,
    'a rolling word names no release, got ' + noticeFor(rolling));
}
ok(noticeFor('latest:dbb3\u202609e7').indexOf('<em>') < 0, 'a digest token names none either');
ok(noticeFor('sha256:abcd\u2026ef01').indexOf('<em>') < 0, 'with or without a tag prefix');
ok(noticeFor('').indexOf('Unable to find a changelog associated with this release.') >= 0,
  'an empty identity still says the release was not found');

/* Reference-style links (AdGuard Home's notes): a definition line plus a
   [text][label] reference, and the shortcut [label] form. */
h = renderChangelogText('See the [milestone][ms-1] for details.\n\n[ms-1]: https://github.com/a/b/milestone/115');
ok(h.indexOf('<a href="https://github.com/a/b/milestone/115"') >= 0 && h.indexOf('>milestone</a>') >= 0,
  'a reference-style link becomes an anchor, got ' + h);
ok(h.indexOf('[ms-1]') < 0, 'its definition line leaves the text, got ' + h);
ok(h.indexOf('][') < 0, 'no raw reference brackets survive, got ' + h);
h = renderChangelogText('A [collapsed][] and a [shortcut] reference.\n\n[collapsed]: https://example.com/c\n[shortcut]: https://example.com/s');
ok(h.indexOf('href="https://example.com/c"') >= 0 && h.indexOf('href="https://example.com/s"') >= 0,
  'collapsed and shortcut references resolve too, got ' + h);
h = renderChangelogText('![shot][img-1]\n\n[img-1]: https://example.com/i.png');
ok(h.indexOf('<img class="thu-md-img" src="https://example.com/i.png"') >= 0,
  'an image written by reference renders as an image, got ' + h);
h = renderChangelogText('```\n[a]: https://example.com/x\n```');
ok(h.indexOf('[a]: https://example.com/x') >= 0,
  'a definition inside a fence stays code, got ' + h);

/* SweetAlert v1 sets `.sweet-alert p { font-weight: 300 }`, and the renderer
   wraps every paragraph in a <p>: the browser's `strong { font-weight: bolder }`
   then resolves to 400, which is the weight the prose is already at, so bold
   painted as plain text. The payload must state the weight on the element. */
ok(/\.threeu-changelog strong[^{]*\{[^}]*font-weight:\s*700/.test(CSS),
  'the stylesheet states a real weight for bold inside the changelog');
ok(/\.threeu-changelog b\b[^{]*\{?[^}]*font-weight:\s*700|\{[^}]*font-weight:\s*700[^}]*\}/.test(CSS),
  'and covers the <b> spelling too');

process.stdout.write('changelog rendering: ' + pass + ' passed, ' + fail + ' failed\n');
process.exit(fail === 0 ? 0 : 1);
