// Helpers for products sold in variants (colour, size, ...).

/** "Hitam" -> "HTM", "Putih" -> "PTH", "XL" -> "XL": a short code for building variant SKUs. */
export function abbreviate(value) {
  const letters = String(value ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^A-Za-z0-9]/g, '');
  if (letters.length <= 3) return letters.toUpperCase();
  const consonants = letters.slice(1).replace(/[aeiou]/gi, '');
  const code = (letters[0] + consonants).slice(0, 3);
  return (code.length === 3 ? code : letters.slice(0, 3)).toUpperCase();
}

/** Every combination of the option values, in option order: [{Warna:'Hitam', Ukuran:'S'}, ...]. Options without values are ignored. */
export function combinations(options) {
  const usable = options.filter((o) => o.name?.trim() && o.values?.length);
  return usable.reduce((acc, option) => acc.flatMap((combo) => option.values.map((value) => ({ ...combo, [option.name.trim()]: value }))), [{}])
    .filter((combo) => Object.keys(combo).length);
}

export const comboKey = (values, names) => names.map((name) => String(values?.[name] ?? '').toLowerCase()).join('|');
export const variantLabel = (options, values) => options.map((o) => values?.[o.name]).filter(Boolean).join(' / ');

/** Suggested SKU for a variant, e.g. KAOS-TOUR + {Hitam, S} -> KAOS-TOUR-HTM-S. */
export function suggestSku(baseSku, options, values) {
  const parts = options.map((o) => abbreviate(values?.[o.name])).filter(Boolean);
  return [String(baseSku || '').trim(), ...parts].filter(Boolean).join('-');
}

// Words that usually mean a product comes in sizes or colours. The product is only asked about when its
// name contains one of them as a whole word, or when it sits in the Apparel category.
const KEYWORDS = ['kaos', 'baju', 'kemeja', 'jaket', 'hoodie', 'celana', 'topi', 'sepatu', 'tas', 'gantungan', 'gelang', 'kalung', 'case'];
const KEYWORD_CATEGORIES = ['apparel'];

/** Does this product probably need variants? Returns the reasons so the question can explain itself. */
export function likelyNeedsVariants(name, categoryName) {
  const words = String(name ?? '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').split(/[^a-z0-9]+/).filter(Boolean);
  const keyword = KEYWORDS.find((k) => words.includes(k));
  const inCategory = KEYWORD_CATEGORIES.includes(String(categoryName ?? '').trim().toLowerCase());
  const reasons = [];
  if (keyword) reasons.push({ kind: 'name', word: keyword });
  if (inCategory) reasons.push({ kind: 'category', name: categoryName });
  return { needed: reasons.length > 0, reasons };
}
