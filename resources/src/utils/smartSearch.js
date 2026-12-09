// Shared smart product search — order-independent, multi-word, typo-tolerant.
//
// Pass 1 (token-AND, any order): every typed word must appear (as a substring) somewhere in the
//   product text (name + code + barcode) — so "engine oil", "oil engine", "honda oil", partials
//   and swapped words all match. Ranked (word-at-start + whole-phrase bonus).
// Pass 2 (fuzzy, only if pass 1 found nothing): each typed word matches a product word within a
//   small edit distance, so misspellings ("oyl", "engien", "corola") still find the product.
//
// Used by Quick Sale, Create Sale, Create Purchase, Create Quotation (same behaviour everywhere).

export function qnorm(s) {
  return String(s || "").toLowerCase().replace(/[^a-z0-9]+/g, " ").replace(/\s+/g, " ").trim();
}

// Normalized searchable text / word list per product, cached on the object for speed.
// Includes `salt` (generic / formula) so pharmacy staff can search a medicine by its active
// ingredient — e.g. typing "paracetamol" finds every brand whose salt is Paracetamol.
function productText(p) {
  if (p.__qtext == null) p.__qtext = qnorm((p.name || "") + " " + (p.code || "") + " " + (p.barcode || "") + " " + (p.salt || ""));
  return p.__qtext;
}
function productTokens(p) {
  if (p.__qtoks == null) p.__qtoks = qnorm((p.name || "") + " " + (p.code || "") + " " + (p.salt || "")).split(" ").filter(Boolean);
  return p.__qtoks;
}

// Bounded Levenshtein edit distance (early-exits once it exceeds `max`).
export function lev(a, b, max) {
  const al = a.length, bl = b.length;
  if (Math.abs(al - bl) > max) return max + 1;
  let prev = new Array(bl + 1);
  for (let j = 0; j <= bl; j++) prev[j] = j;
  for (let i = 1; i <= al; i++) {
    const cur = [i]; let rowMin = i;
    for (let j = 1; j <= bl; j++) {
      const cost = a[i - 1] === b[j - 1] ? 0 : 1;
      cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + cost);
      if (cur[j] < rowMin) rowMin = cur[j];
    }
    if (rowMin > max) return max + 1;
    prev = cur;
  }
  return prev[bl];
}

export function smartSearch(products, term, limit) {
  limit = limit || 60;
  const q = qnorm(term);
  const qtoks = q.split(" ").filter(Boolean);
  if (!qtoks.length || !Array.isArray(products)) return [];

  const subHits = [];
  for (const p of products) {
    const text = productText(p);
    let ok = true, score = 0;
    for (const qt of qtoks) {
      const idx = text.indexOf(qt);
      if (idx < 0) { ok = false; break; }
      score += (idx === 0 ? 5 : 2) + qt.length / 4;   // word at the start + longer word = better
    }
    if (ok) { if (text.indexOf(q) >= 0) score += 20; subHits.push({ p, score }); }
  }
  if (subHits.length) { subHits.sort((a, b) => b.score - a.score); return subHits.slice(0, limit).map(x => x.p); }

  // Fuzzy fallback (typos) — only runs when nothing matched above, so it's cheap.
  const fuzHits = [];
  for (const p of products) {
    const ptoks = productTokens(p);
    let ok = true, dist = 0;
    for (const qt of qtoks) {
      let best = 99;
      for (const pt of ptoks) {
        if (pt.indexOf(qt) >= 0 || qt.indexOf(pt) >= 0) { best = 0; break; }
        const d = lev(qt, pt, 2);
        if (d < best) best = d;
      }
      const allow = qt.length <= 4 ? 1 : 2;   // short words: 1 typo, longer: 2
      if (best > allow) { ok = false; break; }
      dist += best;
    }
    if (ok) fuzHits.push({ p, dist });
  }
  fuzHits.sort((a, b) => a.dist - b.dist);
  return fuzHits.slice(0, limit).map(x => x.p);
}

// True when the term is a real scanned BARCODE (pure digits, 3+) — used to decide auto-add.
export function isBarcodeTerm(term) {
  return /^\d{3,}$/.test(String(term || "").trim());
}
