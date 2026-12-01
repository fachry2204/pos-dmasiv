// Smart search shared by every search box in the app.
// - case, accent and punctuation insensitive ("D'Masiv" == "dmasiv")
// - every typed word must match some field, in any order ("hitam kaos")
// - partial words match ("kao" -> "kaos")
// - small typos are tolerated ("hitm" -> "hitam", "kaso" -> "kaos")
// - exact barcode / SKU hits always rank first

export function normalize(value) {
  return String(value ?? '')
    .normalize('NFD').replace(/[̀-ͯ]/g, '')
    .toLowerCase()
    .replace(/['’`]/g, '')
    .replace(/[^a-z0-9]+/g, ' ')
    .trim();
}

function words(value) {
  const text = normalize(value);
  return text ? text.split(' ') : [];
}

// Damerau-Levenshtein distance limited to `max`; returns max + 1 when exceeded.
function distance(a, b, max) {
  if (Math.abs(a.length - b.length) > max) return max + 1;
  const prev2 = new Array(b.length + 1).fill(0);
  let prev = Array.from({ length: b.length + 1 }, (_, i) => i);
  for (let i = 1; i <= a.length; i++) {
    const cur = [i];
    let rowMin = i;
    for (let j = 1; j <= b.length; j++) {
      const cost = a[i - 1] === b[j - 1] ? 0 : 1;
      let v = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + cost);
      if (i > 1 && j > 1 && a[i - 1] === b[j - 2] && a[i - 2] === b[j - 1]) v = Math.min(v, prev2[j - 2] + 1);
      cur[j] = v;
      rowMin = Math.min(rowMin, v);
    }
    if (rowMin > max) return max + 1;
    prev2.splice(0, prev2.length, ...prev);
    prev = cur;
  }
  return prev[b.length];
}

function tokenScore(token, candidates) {
  let best = 0;
  for (const word of candidates) {
    if (word === token) return 10;
    if (word.startsWith(token)) best = Math.max(best, 8);
    else if (token.length >= 2 && word.includes(token)) best = Math.max(best, 5);
    else if (token.length >= 4) {
      const max = token.length >= 7 ? 2 : 1;
      const d = distance(token, word.slice(0, token.length + max), max);
      if (d <= max) best = Math.max(best, 3 - d);
    }
  }
  return best;
}

/**
 * Rank `items` for `query`.
 * @param {Array} items
 * @param {string} query
 * @param {(item) => Array<string|number|null>} fields  values to search in, most important first
 * @param {{ exact?: (item) => Array<string|number|null>, limit?: number }} options
 *        exact: codes (barcode, SKU) that win outright on an exact match
 */
export function smartFilter(items, query, fields, options = {}) {
  const tokens = words(query);
  if (!tokens.length) return options.limit ? items.slice(0, options.limit) : items.slice();
  const q = normalize(query).replace(/ /g, '');
  const scored = [];
  for (const item of items) {
    const exact = (options.exact?.(item) || []).some((code) => code !== null && code !== undefined && normalize(code).replace(/ /g, '') === q);
    if (exact) { scored.push({ item, score: 1000 }); continue; }
    const values = fields(item);
    const candidates = values.flatMap((v) => words(v));
    const joined = values.map((v) => normalize(v).replace(/ /g, '')).join(' ');
    let total = 0;
    let ok = true;
    for (const token of tokens) {
      let s = tokenScore(token, candidates);
      if (!s && token.length >= 3 && joined.includes(token)) s = 4; // "dmasiv" inside "d masiv"
      if (!s) { ok = false; break; }
      total += s;
    }
    if (!ok) continue;
    // Matches in the first field (usually the name) rank higher.
    const primary = words(values[0]);
    total += tokens.filter((t) => primary.some((w) => w.startsWith(t))).length * 2;
    scored.push({ item, score: total });
  }
  scored.sort((a, b) => b.score - a.score);
  const result = scored.map((s) => s.item);
  return options.limit ? result.slice(0, options.limit) : result;
}

const compact = (v) => normalize(v).replace(/ /g, '');

/**
 * Every code a scan may stand for. Handles QR codes holding a URL
 * (".../p/KAOS-01", "?sku=KAOS-01"), JSON ({"barcode": "..."}) or plain text,
 * and UPC-A / EAN-13 read with or without the leading zero.
 */
export function codeCandidates(raw) {
  const text = String(raw ?? '').trim();
  if (!text) return [];
  const out = new Set([text]);
  try {
    const json = JSON.parse(text);
    if (json && typeof json === 'object') ['barcode', 'sku', 'code', 'id'].forEach((k) => json[k] && out.add(String(json[k])));
  } catch { /* not JSON */ }
  if (/^https?:\/\//i.test(text)) {
    try {
      const url = new URL(text);
      ['barcode', 'sku', 'code', 'q'].forEach((k) => url.searchParams.get(k) && out.add(url.searchParams.get(k)));
      const last = url.pathname.split('/').filter(Boolean).pop();
      if (last) out.add(decodeURIComponent(last));
    } catch { /* bad URL */ }
  }
  for (const c of [...out]) {
    const digits = c.replace(/\s/g, '');
    if (/^\d{12}$/.test(digits)) out.add(`0${digits}`);       // UPC-A -> EAN-13
    if (/^0\d{12}$/.test(digits)) out.add(digits.slice(1));    // EAN-13 -> UPC-A
  }
  return [...out].map(compact).filter(Boolean);
}

/** First item whose codes (barcode, SKU…) equal the scanned value. */
export function findByCode(items, raw, codes) {
  const wanted = codeCandidates(raw);
  if (!wanted.length) return null;
  return items.find((item) => (codes(item) || []).some((v) => v !== null && v !== undefined && v !== '' && wanted.includes(compact(v)))) || null;
}

/** Split `text` into [{ text, hit }] parts for highlighting the words of `query`. */
export function highlight(text, query) {
  const source = String(text ?? '');
  const tokens = words(query).filter((t) => t.length >= 2);
  if (!tokens.length || !source) return [{ text: source, hit: false }];
  const parts = [];
  const re = /[\p{L}\p{N}'’]+|[^\p{L}\p{N}'’]+/gu;
  for (const m of source.matchAll(re)) {
    const word = normalize(m[0]).replace(/ /g, '');
    const hit = !!word && tokens.some((t) => word.startsWith(t) || (t.length >= 4 && distance(t, word.slice(0, t.length + 1), 1) <= 1));
    parts.push({ text: m[0], hit });
  }
  return parts;
}
