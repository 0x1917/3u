/*
 * The frontend controller's source, for the node harnesses.
 *
 * The controller is authored as fragments under source/javascript/threeu/ and
 * served as ONE script (javascript/threeu.js) that build/build.sh assembles.
 * The harnesses test the assembled text, so they read the fragments in filename
 * order when the directory exists and fall back to the single file otherwise.
 *
 * Every harness keeps its own `SRC` constant for the paths it derives (the
 * stylesheet sits at ../sheets from there), and takes only the TEXT from here.
 */
'use strict';
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');
const DIR = path.join(ROOT, 'source', 'javascript', 'threeu');
const SERVED = path.join(ROOT, 'source', 'javascript', 'threeu.js');

/** The controller's source text as the browser receives it. */
function source() {
  let parts = [];
  try {
    parts = fs.readdirSync(DIR).filter(function (f) { return f.slice(-3) === '.js'; }).sort();
  } catch (e) {
    parts = [];
  }
  if (parts.length) {
    return parts.map(function (f) { return fs.readFileSync(path.join(DIR, f), 'utf8'); }).join('');
  }
  return fs.readFileSync(SERVED, 'utf8');
}

module.exports = { source: source, SERVED: SERVED, ROOT: ROOT };
