  /* Changelog dialog: rendering */
  /* Text is escaped first, then URLs become links in one order (angle-bracket
     autolink, markdown link, bare URL), so no pass re-matches another's anchor.
     Only http(s) and mailto are linked: <javascript:...> stays text. A bracketed
     bare domain stays text, as on GitHub. */
  var MD_AUTOLINK = /&lt;((?:https?:\/\/|mailto:)[^\s]+?|www\.[^\s]+?|[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}|(?:[A-Za-z0-9-]+\.)+[A-Za-z]{2,})&gt;/g;

  function autolinkHref(url) {
    if (/^[a-z][a-z0-9+.-]*:/i.test(url)) { return url; }
    return url.indexOf('@') > 0 ? 'mailto:' + url : 'http://' + url;
  }

  function linkify(escaped) {
    var s = String(escaped == null ? '' : escaped);
    s = s.replace(MD_AUTOLINK, function (m, url) {
      return '<a href="' + autolinkHref(url) + '" target="_blank" rel="noreferrer">' + url + '</a>';
    });
    /* the label may be an already built image (a badge), so it is bounded by its
       own "]", with one level of brackets inside (`@grafana-writer[bot]`) */
    s = s.replace(/\[((?:[^\[\]]|\[[^\[\]]*\])+)\]\((https?:\/\/(?:[^\s()]|\([^\s()]*\))+)\)/g,
      '<a href="$2" target="_blank" rel="noreferrer">$1</a>');
    s = s.replace(/(^|[\s(])(https?:\/\/[^\s<>"']+)/g, function (m, lead, url) {
      var tail = (url.match(/[.,;:!?)\]]+$/) || [''])[0];
      var href = tail ? url.slice(0, -tail.length) : url;
      if (href === '') { return m; }
      return lead + '<a href="' + href + '" target="_blank" rel="noreferrer">' + href + '</a>' + tail;
    });
    return s;
  }

  /* entities are decoded BEFORE escaping (a <Changes> body writes "&nbsp;");
     unknown ones stay as written */
  var ENTITIES = { nbsp: ' ', amp: '&', lt: '<', gt: '>', quot: '"', apos: '\'' };

  function decodeEntities(s) {
    var t = String(s == null ? '' : s);
    if (t.indexOf('&') < 0) { return t; }
    return t.replace(/&(#x[0-9A-Fa-f]{1,6}|#[0-9]{1,7}|[A-Za-z][A-Za-z0-9]{1,31});/g,
      function (m, body) {
        if (body.charAt(0) !== '#') {
          var named = ENTITIES[body.toLowerCase()];
          return named === undefined ? m : named;
        }
        var code = (body.charAt(1) === 'x' || body.charAt(1) === 'X')
          ? parseInt(body.slice(2), 16) : parseInt(body.slice(1), 10);
        if (!isFinite(code) || code <= 0 || code > 0x10FFFF) { return m; }
        try { return String.fromCodePoint(code); } catch (e) { return m; }
      });
  }

  /* a terminated HTML comment is not content; an unterminated "<!--" is left,
     so one stray opener cannot hide the notes. The strip repeats until nothing
     changes, so removing one comment cannot join two halves into another. */
  function stripComments(s) {
    var out = String(s == null ? '' : s), prev;
    do {
      prev = out;
      out = out.replace(/<!--[\s\S]*?-->/g, '');
    } while (out !== prev);
    return out;
  }

  /* the emoji some <Changes> bodies put around a version header; a heading of
     only ornament comes back empty */
  var HEADING_ORNAMENT = /[\u{1F000}-\u{1FAFF}\u{2300}-\u{27BF}\u{2B00}-\u{2BFF}\u{FE0F}\u{200D}]/gu;

  function headingText(s) {
    return decodeEntities(s).replace(HEADING_ORNAMENT, ' ')
      .replace(/^#+/, '').replace(/#+$/, '').replace(/\s+/g, ' ').trim();
  }

  /* GitHub shortcodes a release body uses; an unknown :name: stays as written,
     and a shortcode never matches inside a word or URL */
  var EMOJI = {
    rocket: '\u{1F680}', tada: '\u{1F389}', sparkles: '\u2728', bug: '\u{1F41B}',
    fire: '\u{1F525}', zap: '\u26A1', wrench: '\u{1F527}', hammer: '\u{1F528}',
    package: '\u{1F4E6}', memo: '\u{1F4DD}', lock: '\u{1F512}', unlock: '\u{1F513}',
    arrow_up: '\u2B06\uFE0F', arrow_down: '\u2B07\uFE0F', warning: '\u26A0\uFE0F',
    white_check_mark: '\u2705', heavy_check_mark: '\u2714\uFE0F', x: '\u274C',
    star: '\u2B50', star2: '\u{1F31F}', heart: '\u2764\uFE0F', gift: '\u{1F381}',
    boom: '\u{1F4A5}', bulb: '\u{1F4A1}', construction: '\u{1F6A7}',
    green_heart: '\u{1F49A}', blue_heart: '\u{1F499}', purple_heart: '\u{1F49C}',
    globe_with_meridians: '\u{1F310}', computer: '\u{1F4BB}', whale: '\u{1F433}',
    ship: '\u{1F6A2}', airplane: '\u2708\uFE0F', recycle: '\u267B\uFE0F',
    wastebasket: '\u{1F5D1}\uFE0F', thinking: '\u{1F914}', point_right: '\u{1F449}',
    bookmark_tabs: '\u{1F4D1}', loud_sound: '\u{1F4E2}', megaphone: '\u{1F4E3}',
    chart_with_upwards_trend: '\u{1F4C8}', eyes: '\u{1F440}', speech_balloon: '\u{1F4AC}'
  };
  var EMOJI_TOKEN = /(^|[\s(>]):([a-z0-9_+-]{2,}):(?=$|[\s.,;:!?)<])/gm;

  function emojify(s) {
    return String(s == null ? '' : s).replace(EMOJI_TOKEN, function (m, lead, name) {
      return Object.prototype.hasOwnProperty.call(EMOJI, name) ? lead + EMOJI[name] : m;
    });
  }

  /* Inline markdown, the subset a changelog uses. The input is ALREADY
     escaped, so the only markup reaching the browser is the tags built here.
     Not a general markdown engine. */
  /* Images are lifted out before the text passes, so an image URL never meets
     the linkifier. One construct, five shapes:
       ![alt](src) or ![alt](src "title")   a plain image (" =WxH" is a size)
       [![alt](src)](href)                  a badge
       [<img …>](href)                      a badge mdRawHtmlOne() converted
       [<picture>…</picture>](href)         a themed badge (dark/light sources)
       <picture>…</picture>                 a themed image
     Only an http(s) source is an image or a link. Groups: 1 whole, 2 alt /
     3 src / 4 href (badge), 5 tag / 6 href (html badge), 7 alt / 8 src /
     9 title / 10 single-quoted title, 11 tag / 12 href (picture badge),
     13 tag (bare picture). */
  var MD_MEDIA = /(\[!\[([^\]]*)\]\((https?:\/\/[^\s)]+)\)\]\((https?:\/\/[^\s)]+)\)|\[(&lt;img\b[\s\S]*?&gt;)\]\((https?:\/\/[^\s)]+)\)|!\[([^\]]*)\]\((https?:\/\/[^\s)]+)(?:\s+(?:&quot;([^\n]*?)&quot;|&#39;([^\n]*?)&#39;))?\)|\[(&lt;picture\b[\s\S]*?&lt;\/picture&gt;)\]\((https?:\/\/[^\s)]+)\)|(&lt;picture\b[\s\S]*?&lt;\/picture&gt;))/g;

  /* one MD_MEDIA match -> its element, or null when the src is not http(s) */
  function mdMedia(m) {
    var img, title, href;
    if (m[4] !== undefined || m[6] !== undefined) {
      href = m[4] !== undefined ? m[4] : m[6];
      img = m[4] !== undefined
        ? '<img class="thu-md-img" src="' + m[3] + '" alt="' + m[2] + '" loading="lazy" referrerpolicy="no-referrer">'
        : mdRawImg(m[5]);
      if (img === null) { return null; }
      return '<a href="' + href + '" target="_blank" rel="noreferrer">' + img + '</a>';
    }
    if (m[11] !== undefined || m[13] !== undefined) {
      img = mdRawPicture(m[11] !== undefined ? m[11] : m[13]);
      if (img === null) { return null; }
      return m[12] === undefined ? img
        : '<a href="' + m[12] + '" target="_blank" rel="noreferrer">' + img + '</a>';
    }
    title = m[9] !== undefined ? m[9] : m[10];
    /* GitHub's sized-image pseudo-title (" =1120x186") is a size, never a tooltip */
    var dim = /^\s*=\s*(\d+)(?:x(\d+))?\s*$/.exec(title === undefined ? '' : title);
    if (dim) {
      return '<img class="thu-md-img" src="' + m[8] + '" alt="' + m[7] + '"'
        + ' width="' + dim[1] + '"'
        + (dim[2] === undefined ? '' : ' height="' + dim[2] + '"') + ' loading="lazy" referrerpolicy="no-referrer">';
    }
    return '<img class="thu-md-img" src="' + m[8] + '" alt="' + m[7] + '"'
      + (title === undefined ? '' : ' title="' + title + '"') + ' loading="lazy" referrerpolicy="no-referrer">';
  }

  function mdInline(s) {
    var text = String(s == null ? '' : s), out = '', last = 0, m, html;
    MD_MEDIA.lastIndex = 0;
    while ((m = MD_MEDIA.exec(text))) {
      out += mdInlineRaw(text.slice(last, m.index));
      html = mdMedia(m);
      out += html === null ? mdInlineRaw(m[0]) : html;
      last = MD_MEDIA.lastIndex;
    }
    return out + mdInlineRaw(text.slice(last));
  }

  /* the text pass, with raw <img> tags lifted out first like markdown images;
     every other raw tag keeps its escaped text */
  function mdInlineRaw(s) {
    var parts = String(s == null ? '' : s).split(/(&lt;img\b[\s\S]*?&gt;)/i), i, tag, html;
    for (i = 0; i < parts.length; i++) {
      tag = /^&lt;img\b([\s\S]*?)&gt;$/i.exec(parts[i]);
      html = tag ? mdRawImg(tag[1]) : null;
      parts[i] = html === null ? mdInlineText(parts[i]) : html;
    }
    return parts.join('');
  }

  /* One escaped raw <img> as an element, or null. Only src, alt, width and
     height are read and only an http(s) src counts; every other attribute,
     an on* handler above all, is dropped. */
  var MD_IMG_SIZE = /^\d+(?:\.\d+)?(?:px|%|em|rem|pt|vw|vh)?$/i;

  /* the named attributes of one escaped raw tag, values still escaped; the
     first occurrence of a name wins and every other name is dropped */
  function mdRawAttrs(tag, keep) {
    var re = /([a-zA-Z][a-zA-Z0-9-]*)\s*=\s*(?:&quot;([\s\S]*?)&quot;|&#39;([\s\S]*?)&#39;|([^\s&]+))/g;
    var attrs = {}, m, name;
    while ((m = re.exec(tag))) {
      name = m[1].toLowerCase();
      if (keep.indexOf(name) < 0) { continue; }
      if (Object.prototype.hasOwnProperty.call(attrs, name)) { continue; }
      attrs[name] = m[2] !== undefined ? m[2] : (m[3] !== undefined ? m[3] : m[4]);
    }
    return attrs;
  }

  function mdRawImg(tag) {
    var attrs = mdRawAttrs(tag, ['src', 'alt', 'width', 'height']);
    var size = ['width', 'height'], style = '', v, k;
    if (!attrs.src || !/^https?:\/\/[^\s]+$/i.test(attrs.src)) { return null; }
    for (k = 0; k < size.length; k++) {
      v = String(attrs[size[k]] == null ? '' : attrs[size[k]]).trim();
      if (!MD_IMG_SIZE.test(v)) { continue; }
      style += (style ? ';' : '') + size[k] + ':' + (/^[\d.]+$/.test(v) ? v + 'px' : v);
    }
    return '<img class="thu-md-img" src="' + attrs.src + '" alt="'
      + (attrs.alt == null ? '' : attrs.alt) + '"'
      + (style ? ' style="' + style + '"' : '') + ' loading="lazy" referrerpolicy="no-referrer">';
  }

  /* One escaped raw <picture>…</picture> as an element, or null. Only an
     http(s) srcset is a source, and its media query and image type stay in
     fixed shapes; the <img> fallback uses mdRawImg(), so the same attribute
     rules hold inside a themed image as everywhere else. */
  var MD_PICTURE_MEDIA = /^[A-Za-z0-9\s():.,\/_-]+$/;
  var MD_PICTURE_SET = /^https?:\/\/[^\s,]+(?:\s+\d+(?:\.\d+)?[wx])?$/i;

  function mdRawPicture(tag) {
    var inner = String(tag).replace(/^&lt;picture\b[\s\S]*?&gt;/i, '')
      .replace(/&lt;\/picture\s*&gt;$/i, '');
    var re = /&lt;(source|img)\b([\s\S]*?)&gt;/gi, m, attrs, sources = '', img = '', srcset, media, type;
    while ((m = re.exec(inner))) {
      if (m[1].toLowerCase() === 'img') {
        if (img === '') {
          attrs = mdRawImg(m[2]);
          if (attrs !== null) { img = attrs; }
        }
        continue;
      }
      attrs = mdRawAttrs(m[2], ['media', 'type', 'srcset']);
      srcset = String(attrs.srcset == null ? '' : attrs.srcset).trim();
      if (!MD_PICTURE_SET.test(srcset)) { continue; }
      media = attrs.media;
      if (media !== undefined && !MD_PICTURE_MEDIA.test(media)) { continue; }
      type = attrs.type;
      if (type !== undefined && !/^image\/[A-Za-z0-9.+-]+$/i.test(type)) { continue; }
      sources += '<source'
        + (media === undefined ? '' : ' media="' + media + '"')
        + (type === undefined ? '' : ' type="' + type + '"')
        + ' srcset="' + srcset + '">';
    }
    if (sources === '' && img === '') { return null; }
    return '<picture>' + sources + img + '</picture>';
  }

  /* the text passes, on a run with no image in it */
  /* a backslash escape is parked before the emphasis passes, so `\*` stays `*` */
  var MD_PARK = /\u0001(\d+)\u0001/g;

  function mdInlineText(s) {
    var parked = [];
    var t = String(s == null ? '' : s).replace(/\\([\\`*_{}\[\]()#+\-.!~>])/g,
      function (m, ch) { parked.push(ch); return '\u0001' + (parked.length - 1) + '\u0001'; });
    t = emojify(linkify(t));
    /* before emphasis, so a strikethrough can hold bold; a lone "~" stays */
    t = t.replace(/~~([^~]+)~~/g, '<del>$1</del>');
    /* GitHub's delimiter rule: a run opens before a non-space and closes after
       one, so `2 * 3 * 4` stays text and a bold body may hold italics */
    t = t.replace(/\*\*\*(?=[^\s*])([\s\S]*?[^\s*])\*\*\*/g, '<em><strong>$1</strong></em>');
    t = t.replace(/\*\*(?=[^\s*])([\s\S]*?[^\s*])\*\*/g, '<strong>$1</strong>');
    t = t.replace(/(^|[\s(])\*(?=[^\s*])([^*\n]*?[^\s*])\*(?![\w*])/g, '$1<em>$2</em>');
    t = t.replace(/__(?=[^\s_])([\s\S]*?[^\s_])__/g, '<strong>$1</strong>');
    t = t.replace(/(^|[\s(])_(?=[^\s_])([^_\n]*?[^\s_])_(?!\w)/g, '$1<em>$2</em>');
    t = t.replace(/`([^`\n]+)`/g, function (m, inner) {
      /* a span already holding an anchor keeps its link */
      return inner.indexOf('<a ') < 0 ? '<code>' + inner + '</code>' : inner;
    });
    return t.replace(MD_PARK, function (m, n) { return parked[Number(n)]; });
  }

  /* Block markdown: fences, headings (ATX, setext), tables, quotes, nested
     lists, rules, and paragraphs keeping their line breaks. Escaped in, HTML out. */
  var MD_HEAD = /^\s*(#{1,6})\s+(.*?)\s*$/;
  var MD_BULLET = /^\s*[-*+]\s+/;
  var MD_NUMBER = /^\s*\d+[.)]\s+/;
  var MD_FENCE = /^\s*```/;
  var MD_RULE = /^\s*(?:-{3,}|\*{3,}|_{3,})\s*$/;
  /* the quote marker as the escaped text has it */
  var MD_QUOTE = /^\s*(?:&gt;|>)\s?/;
  /* GitHub alerts: a quote whose first line is "[!WARNING]" (NOTE, TIP,
     IMPORTANT, CAUTION) is a callout; an unknown marker keeps its text. The
     colour is in the stylesheet: the --tu-* tokens are undefined at <body>. */
  var MD_ALERT = {
    note: { kind: 'note', icon: 'fa fa-info-circle', label: 'Note' },
    tip: { kind: 'tip', icon: 'fa fa-lightbulb-o', label: 'Tip' },
    important: { kind: 'important', icon: 'fa fa-exclamation-circle', label: 'Important' },
    warning: { kind: 'warning', icon: 'fa fa-exclamation-triangle', label: 'Warning' },
    caution: { kind: 'caution', icon: 'fa fa-ban', label: 'Caution' }
  };
  var MD_ALERT_MARK = /^\s*\[!([A-Za-z]+)\]\s*$/;

  var MD_SETEXT = /^\s*(=+|-+)\s*$/;

  /* a centred div, as GitHub keeps it: the open tag of an escaped
     <div align="center">, rewritten by mdBlock as a centred block */
  var MD_CENTER_DIV = /^\s*&lt;div\b[^\n]*?\balign\s*=\s*(?:&quot;|&#39;)?center(?:&quot;|&#39;)?(?:\s[^\n]*?)?&gt;\s*$/i;
  var MD_CLOSE_DIV = /^\s*&lt;\/div&gt;\s*$/i;

  /* a pipe row over GitHub's delimiter row (one hyphen is enough): a real
     <table>, the alignment as a cell class */
  var MD_TABLE_SEP = /^\s*\|?\s*:?-{1,}:?\s*(?:\|\s*:?-{1,}:?\s*)*\|?\s*$/;

  function mdTableStart(lines, k) {
    return String(lines[k]).indexOf('|') >= 0 && k + 1 < lines.length
      && MD_TABLE_SEP.test(lines[k + 1]);
  }

  /* outer pipes optional */
  function mdCells(line) {
    var s = String(line).trim();
    if (s.charAt(0) === '|') { s = s.slice(1); }
    if (s.charAt(s.length - 1) === '|') { s = s.slice(0, -1); }
    return s.split('|').map(function (c) { return c.trim(); });
  }

  function mdAlign(sep) {
    return sep.map(function (c) {
      var l = c.charAt(0) === ':', r = c.charAt(c.length - 1) === ':';
      return l && r ? 'c' : (r ? 'r' : (l ? 'l' : ''));
    });
  }

  var MD_ITEM = /^(\s*)([-*+]|\d+[.)])\s+(.*)$/;

  /* a non-marker line indented under an item is its wrapped text; a blank line ends the list */
  function mdListParse(lines, start) {
    var entries = [], i = start, last = null, m;
    for (; i < lines.length; i++) {
      if (/^\s*$/.test(lines[i])) { break; }
      m = MD_ITEM.exec(lines[i]);
      if (m) {
        last = { indent: m[1].length, tag: /\d/.test(m[2]) ? 'ol' : 'ul', text: m[3] };
        entries.push(last);
      } else if (last && /^\s+\S/.test(lines[i])) {
        last.text += ' ' + lines[i].replace(/^\s+/, '');
      } else { break; }
    }
    return { entries: entries, next: i };
  }

  /* a deeper entry is the child list of the one above; a marker change at the same indent starts a new list */
  function mdListHtml(entries, from, indent) {
    var tag = entries[from].tag, html = '<' + tag + '>', i = from, sub;
    var box, task;
    while (i < entries.length && entries[i].indent >= indent && entries[i].tag === tag) {
      sub = (i + 1 < entries.length && entries[i + 1].indent > entries[i].indent)
        ? mdListHtml(entries, i + 1, entries[i + 1].indent) : null;
      /* task list items are checkboxes */
      task = /^\[([ xX])\]\s+([\s\S]*)$/.exec(entries[i].text);
      box = task === null ? ''
        : '<input type="checkbox" class="thu-md-task" disabled'
          + (/[xX]/.test(task[1]) ? ' checked' : '') + '> ';
      html += '<li' + (task === null ? '' : ' class="thu-md-taskitem"') + '>' + box
        + mdInline(task === null ? entries[i].text : task[2]) + (sub ? sub.html : '') + '</li>';
      i = sub ? sub.next : i + 1;
    }
    return { html: html + '</' + tag + '>', next: i };
  }

  /* Raw HTML pasted into a release body, converted to the markdown the block
     parser renders. Whitelist only: the input is ALREADY escaped and every
     replacement is markdown, so no markup enters here; any other tag keeps its
     text. Fenced code is skipped. */
  function mdRawHtml(text) {
    /* the split keeps its delimiter: odd entries are fence lines */
    var segs = String(text == null ? '' : text).split(/(^[ \t]*```[^\n]*$)/m), i, fenced = false;
    for (i = 0; i < segs.length; i++) {
      if (i % 2) { fenced = !fenced; continue; }
      /* an unclosed fence makes the rest code */
      if (!fenced) { segs[i] = mdRawHtmlOne(segs[i]); }
    }
    return segs.join('');
  }

  function mdRawHtmlOne(s) {
    /* a centred paragraph is a centred block (GitHub keeps align="center"):
       the open and close tags become a centred div's, so mdBlock rebuilds it
       with the same class a centred div gets; its body keeps the <p> rule's
       whitespace folding */
    s = s.replace(/&lt;p\b([^\n]*?)&gt;([\s\S]*?)&lt;\/p&gt;/gi, function (m, attrs, inner) {
      if (!/\balign\s*=\s*(?:&quot;|&#39;)?center(?:&quot;|&#39;)?(?:\s|$)/i.test(attrs)) { return m; }
      return '\n\n&lt;div align=&quot;center&quot;&gt;\n\n'
        + inner.replace(/[ \t]*\n[ \t]*/g, ' ').replace(/\s+$/, '')
        + '\n\n&lt;/div&gt;\n\n';
    });
    /* a <p>'s line breaks are only whitespace: a row of badges stays a row */
    s = s.replace(/&lt;p(?:\s[^\n]*?)?&gt;([\s\S]*?)&lt;\/p&gt;/gi, function (m, inner) {
      return '\n\n' + inner.replace(/[ \t]*\n[ \t]*/g, ' ').replace(/\s+$/, '') + '\n\n';
    });
    /* <details> is left for mdBlock, which rebuilds the disclosure */
    /* only an http(s) href becomes a link; a relative or javascript: one stays text */
    s = s.replace(/&lt;a\s[^\n]*?href=(?:&quot;|&#39;)(https?:[^\n]*?)(?:&quot;|&#39;)[^\n]*?&gt;([\s\S]*?)&lt;\/a&gt;/gi,
      '[$2]($1)');
    s = s.replace(/&lt;\/?(?:p|center|section|article|figure|figcaption)\b[^\n]*?&gt;/gi, '\n\n');
    /* a div is a block boundary; one that asks for centring keeps its tags so
       mdBlock can rebuild the block (as it does for <details>), and a closing
       tag is kept for the same pass to pair or drop */
    s = s.replace(/&lt;(\/?)div\b([^\n]*?)&gt;/gi, function (m, close, attrs) {
      if (close === '/') { return '\n\n' + m + '\n\n'; }
      if (/\balign\s*=\s*(?:&quot;|&#39;)?center(?:&quot;|&#39;)?(?:\s|$)/i.test(attrs)) {
        return '\n\n' + m + '\n\n';
      }
      return '\n\n';
    });
    s = s.replace(/&lt;br\s*\/?&gt;/gi, '\n');
    s = s.replace(/&lt;hr\b[^\n]*?&gt;/gi, '\n\n---\n\n');
    /* a centred heading keeps its centring: the heading becomes markdown
       inside a centred block, the same shape the centred div produces */
    s = s.replace(/&lt;h([1-6])\b([^\n]*?)&gt;([\s\S]*?)&lt;\/h\1&gt;/gi, function (m, n, attrs, inner) {
      if (!/\balign\s*=\s*(?:&quot;|&#39;)?center(?:&quot;|&#39;)?(?:\s|$)/i.test(attrs)) { return m; }
      return '\n\n&lt;div align=&quot;center&quot;&gt;\n\n'
        + new Array(Number(n) + 1).join('#') + ' '
        + inner.replace(/[ \t]*\n[ \t]*/g, ' ').replace(/\s+$/, '')
        + '\n\n&lt;/div&gt;\n\n';
    });
    s = s.replace(/&lt;h([1-6])(?:\s[^\n]*?)?&gt;/gi, function (m, n) {
      return '\n\n' + new Array(Number(n) + 1).join('#') + ' ';
    });
    s = s.replace(/&lt;\/h[1-6]&gt;/gi, '\n\n');
    s = s.replace(/&lt;\/?(?:ul|ol)\b[^\n]*?&gt;/gi, '\n\n');
    s = s.replace(/&lt;li\b[^\n]*?&gt;/gi, '\n- ');
    s = s.replace(/&lt;\/li&gt;/gi, '');
    /* samp, kbd, tt and var are code too (GitHub wraps commit hashes in <samp>);
       mapped before the link pass so a hash in a link label still gets code styling */
    s = s.replace(/&lt;\/?(?:b|strong)&gt;/gi, '**');
    s = s.replace(/&lt;\/?(?:i|em)&gt;/gi, '*');
    s = s.replace(/&lt;\/?(?:code|samp|kbd|tt|var)&gt;/gi, '`');
    /* attribute-free tags are echoed as elements: no attribute surface, content escaped */
    s = s.replace(/&lt;(\/?)(sub|sup|u|s|mark|small|ins|del|big)&gt;/gi,
      function (m, close, tag) { return '<' + close + tag.toLowerCase() + '>'; });
    return s;
  }

  /* Reference-style links: definitions (`[id]: https://…`) leave the text, as
     on GitHub, and each `[text][id]` becomes the inline form. Before the block
     splitter, so lists and paragraphs both benefit. */
  var MD_DEF = /^[ \t]{0,3}\[([^\]\n]+)\]:[ \t]*<?((?:https?:\/\/|mailto:)[^\s>]+)>?(?:[ \t]+(?:&quot;[^&\n]*&quot;|&#39;[^&\n]*&#39;|\([^)\n]*\)))?[ \t]*$/;
  var MD_REF = /(!?)\[((?:[^\[\]]|\[[^\[\]]*\])*)\]\[([^\]\n]*)\]/g;

  function mdReferences(text) {
    var src = String(text == null ? '' : text).split('\n');
    var defs = {}, out = [], fenced = false, i, m, label;
    for (i = 0; i < src.length; i++) {
      if (/^[ \t]*```/.test(src[i])) { fenced = !fenced; out.push(src[i]); continue; }
      if (fenced) { out.push(src[i]); continue; }
      m = MD_DEF.exec(src[i]);
      if (m === null) { out.push(src[i]); continue; }
      label = m[1].trim().toLowerCase().replace(/\s+/g, ' ');
      if (!Object.prototype.hasOwnProperty.call(defs, label)) { defs[label] = m[2]; }
    }
    var body = out.join('\n');
    if (Object.keys(defs).length === 0) { return body; }
    var linkFor = function (labelText, shown) {
      var key = String(labelText).trim().toLowerCase().replace(/\s+/g, ' ');
      if (!Object.prototype.hasOwnProperty.call(defs, key)) { return null; }
      return '[' + shown + '](' + defs[key] + ')';
    };
    body = body.replace(MD_REF, function (all, bang, shown, labelRaw) {
      var made = linkFor(labelRaw === '' ? shown : labelRaw, shown);
      return made === null ? all : bang + made;
    });
    /* `[label]` alone where the label is a definition; never an inline link or image bracket */
    body = body.replace(/(!?)\[([^\[\]\n]+)\](?![\[(]:)/g, function (all, bang, shown) {
      var made = linkFor(shown, shown);
      return made === null ? all : bang + made;
    });
    return body;
  }

  /* the nesting bound: changelog text is remote input, and each ">" cost one
     recursive call; past it the rest is plain text */
  var MD_MAX_DEPTH = 8;

  function mdBlock(text, depth) {
    var d = depth || 0;
    if (d >= MD_MAX_DEPTH) {
      /* the input is escaped, so the remainder can only be text */
      var flat = String(text == null ? '' : text).replace(/\r\n?/g, '\n')
        .replace(/\s+$/, '');
      return flat === '' ? '' : '<p>' + mdInline(flat) + '</p>';
    }
    /* GitHub serves CRLF: a "\r" defeats every ".$" anchor */
    var lines = mdReferences(mdRawHtml(String(text == null ? '' : text).replace(/\r\n?/g, '\n')))
      .replace(/\s+$/, '').split('\n');
    var out = '', i = 0, j, line, items, head, align, rows, table, r, c;
    /* every iteration must advance i, or the tab freezes (see the list branch's guard) */
    while (i < lines.length) {
      line = lines[i];
      if (MD_FENCE.test(line)) {
        var code = [];
        for (i++; i < lines.length && !MD_FENCE.test(lines[i]); i++) { code.push(lines[i]); }
        i++;
        out += '<pre class="thu-md-code">' + code.join('\n') + '</pre>';
        continue;
      }
      var h = MD_HEAD.exec(line);
      if (h) {
        /* headingText() decodes entities, so its output is unescaped: escape it again
           before mdInline(), or "## <img src=x onerror=…>" would be live markup */
        out += '<div class="thu-md-h thu-md-h' + h[1].length + '">' + mdInline(esc(headingText(h[2]))) + '</div>';
        i++;
        continue;
      }
      if (mdTableStart(lines, i)) {
        head = mdCells(line);
        align = mdAlign(mdCells(lines[i + 1]));
        rows = [];
        for (j = i + 2; j < lines.length && lines[j].indexOf('|') >= 0
             && !/^\s*$/.test(lines[j]) && !mdTableStart(lines, j); j++) {
          rows.push(mdCells(lines[j]));
        }
        table = '<div class="thu-md-tablewrap"><table class="thu-md-table"><thead><tr>';
        for (c = 0; c < head.length; c++) {
          table += '<th' + (align[c] ? ' class="thu-md-' + align[c] + '"' : '') + '>'
            + mdInline(head[c]) + '</th>';
        }
        table += '</tr></thead><tbody>';
        for (r = 0; r < rows.length; r++) {
          table += '<tr>';
          for (c = 0; c < head.length; c++) {
            table += '<td' + (align[c] ? ' class="thu-md-' + align[c] + '"' : '') + '>'
              + mdInline(rows[r][c] === undefined ? '' : rows[r][c]) + '</td>';
          }
          table += '</tr>';
        }
        out += table + '</tbody></table></div>';
        i = j;
        continue;
      }
      if (MD_QUOTE.test(line)) {
        var quoted = [], alert = null, mark;
        for (; i < lines.length && MD_QUOTE.test(lines[i]); i++) {
          quoted.push(lines[i].replace(MD_QUOTE, ''));
        }
        /* a quote that opens with an alert marker is that callout */
        mark = MD_ALERT_MARK.exec(quoted[0] || '');
        if (mark && Object.prototype.hasOwnProperty.call(MD_ALERT, mark[1].toLowerCase())) {
          alert = MD_ALERT[mark[1].toLowerCase()];
          quoted.shift();
        }
        out += '<blockquote' + (alert
          ? ' class="thu-cl-alert thu-cl-alert-' + alert.kind + '">'
            + '<div class="thu-cl-alert-head"><i class="' + alert.icon + '"></i>' + alert.label + '</div>'
          : '>') + mdBlock(quoted.join('\n'), d + 1) + '</blockquote>';
        continue;
      }
      if (MD_BULLET.test(line) || MD_NUMBER.test(line)) {
        var parsed = mdListParse(lines, i), k = 0, part;
        if (!parsed.entries.length) {
          /* the loose marker test can pass a line MD_ITEM rejects (a control
             character): render it as a paragraph, or i never advances and the loop hangs */
          out += '<p>' + mdInline(line) + '</p>';
          i++;
          continue;
        }
        i = parsed.next;
        while (k < parsed.entries.length) {
          part = mdListHtml(parsed.entries, k, parsed.entries[k].indent);
          out += part.html;
          k = part.next;
        }
        continue;
      }
      /* a centred div keeps its alignment: GitHub renders <div align="center">
         as a centred block, so the body is rendered as markdown inside one */
      if (MD_CENTER_DIV.test(line)) {
        var centered = [], k2 = i + 1, nested = 0;
        for (; k2 < lines.length; k2++) {
          if (MD_CENTER_DIV.test(lines[k2])) { nested++; }
          else if (MD_CLOSE_DIV.test(lines[k2])) {
            if (nested === 0) { break; }
            nested--;
          }
          centered.push(lines[k2]);
        }
        out += '<div class="thu-md-center">' + mdBlock(centered.join('\n'), d + 1) + '</div>';
        i = k2 + 1;
        continue;
      }
      if (MD_CLOSE_DIV.test(line)) { i++; continue; }
      /* <details> keeps its disclosure: the body as markdown, the summary as its line, `open` carried */
      if (/^\s*&lt;details\b/i.test(line)) {
        var body = [], sum = null, k = i + 1, sm;
        for (; k < lines.length; k++) {
          if (/^\s*&lt;\/details&gt;\s*$/i.test(lines[k])) { break; }
          sm = /^\s*&lt;summary\b[^&]*&gt;([\s\S]*?)&lt;\/summary&gt;\s*$/i.exec(lines[k]);
          if (sm !== null && sum === null) { sum = sm[1]; continue; }
          body.push(lines[k]);
        }
        out += '<details class="thu-md-details"'
          + (/\bopen\b/i.test(line.slice(0, line.indexOf('&gt;'))) ? ' open' : '') + '>'
          + '<summary class="thu-md-summary">'
          + mdInline(sum === null ? 'Details' : sum) + '</summary>'
          + mdBlock(body.join('\n'), d + 1) + '</details>';
        i = k + 1;
        continue;
      }
      if (MD_RULE.test(line)) { out += '<hr>'; i++; continue; }
      if (/^\s*$/.test(line)) { i++; continue; }
      /* the line above "===" or "---" is the title */
      var setext = MD_SETEXT.exec(lines[i + 1] || '');
      if (setext) {
        out += '<div class="thu-md-h thu-md-h' + (setext[1].charAt(0) === '=' ? 1 : 2) + '">'
          + mdInline(line.trim()) + '</div>';
        i += 2;
        continue;
      }
      items = [];
      for (j = i; j < lines.length; j++) {
        if (/^\s*$/.test(lines[j]) || MD_HEAD.test(lines[j]) || MD_FENCE.test(lines[j])
            || MD_RULE.test(lines[j]) || MD_BULLET.test(lines[j]) || MD_NUMBER.test(lines[j])
            || MD_QUOTE.test(lines[j]) || MD_SETEXT.test(lines[j + 1] || '')
            || MD_CENTER_DIV.test(lines[j]) || MD_CLOSE_DIV.test(lines[j])
            || mdTableStart(lines, j)) { break; }
        items.push(mdInline(lines[j]));
      }
      i = j;
      out += '<p>' + items.join('<br>') + '</p>';
    }
    return out;
  }

  /* A version header (a collapsible block boundary) names a version in its
     first word ("2026.10.14", "v1.2.3", "Version 1.2.3"), or is ornament only.
     "### Added" is a section heading; "####" is never a version header. */
  function versionHead(line) {
    if (!/^###(?!#)/.test(line)) { return false; }
    var t = headingText(line).replace(/\[([^\]]*)\]\([^)]*\)/g, '$1');
    return t === '' || /^(?:version\s*)?v?\d/i.test(t);
  }

  function renderChangelogText(text) {
    /* the newest "###version" block open, older ones collapsed, a lead-in before
       the first one rendered too; text with no version header is one block */
    var raw = decodeEntities(stripComments(text));
    var lines = raw.split('\n');
    var blocks = [], sawHead = false, i, b;
    for (i = 0; i < lines.length; i++) {
      if (versionHead(lines[i])) {
        sawHead = true;
        blocks.push(lines[i]);
      } else if (blocks.length) {
        blocks[blocks.length - 1] += '\n' + lines[i];
      } else {
        blocks.push(lines[i]);
      }
    }
    var keep = [];
    for (i = 0; i < blocks.length; i++) {
      if (blocks[i].replace(/\s/g, '') !== '') { keep.push(blocks[i]); }
    }
    blocks = keep;
    if (!sawHead || !blocks.length) {
      return '<div class="threeu-changelog">' + mdBlock(esc(raw)) + '</div>';
    }
    var lead = '';
    if (!versionHead(blocks[0].split('\n')[0])) {
      lead = '<div class="threeu-sub thu-cl-lead">' + mdBlock(esc(blocks.shift().replace(/\s+$/, ''))) + '</div>';
    }
    var html = '';
    for (i = 0; i < blocks.length; i++) {
      b = blocks[i];
      var blines = b.split('\n');
      var open = (i === 0);
      var head = headingText(blines[0]) || 'release';
      var body = blines.slice(1).join('\n').replace(/^\s*\n/, '').replace(/\s+$/, '');
      html += '<div class="thu-cl-block">' +
        /* the head is markdown too: `[v1.0](url)` becomes a link */
        '<div class="thu-cl-head"><i class="fa fa-caret-' + (open ? 'down' : 'right') + '"></i> ' + mdInline(esc(head)) + '</div>' +
        '<div class="thu-cl-body"' + (open ? '' : ' style="display:none"') + '>' + mdBlock(esc(body)) + '</div>' +
        '</div>';
    }
    return '<div class="threeu-changelog">' + lead + html + '</div>';
  }

  /* the previous releases, in the same block markup, all collapsed; a release with no notes is skipped */
  function renderPreviousReleases(list) {
    var html = '<div class="threeu-changelog thu-cl-prev">' +
      '<div class="threeu-sub thu-cl-prev-label">Previous releases</div>';
    for (var i = 0; i < list.length; i++) {
      var r = list[i] || {};
      /* notes that are only a comment count as none */
      var text = stripComments(r.text == null ? '' : String(r.text));
      if (text.replace(/\s/g, '') === '') { continue; }
      var head = r.tag ? String(r.tag) : 'release';
      html += '<div class="thu-cl-block">' +
        '<div class="thu-cl-head"><i class="fa fa-caret-right"></i> ' + esc(head) + '</div>' +
        '<div class="thu-cl-body" style="display:none">' + mdBlock(esc(text)) + '</div>' +
        '</div>';
    }
    return html + '</div>';
  }

