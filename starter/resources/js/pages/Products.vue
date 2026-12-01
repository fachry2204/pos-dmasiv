<script setup>
import { computed, onMounted, ref } from 'vue';
import api, { deleteWithConfirm, errorMessage, money, unwrapPage } from '../lib/api';
import BarcodeScanner from '../components/BarcodeScanner.vue';
import { smartFilter } from '../lib/smartSearch';
import { combinations, comboKey, likelyNeedsVariants, suggestSku } from '../lib/variants';
const scanning = ref(false);

const products = ref([]); const categories = ref([]); const search = ref(''); const loading = ref(false); const error = ref(''); const notice = ref(''); const modal = ref(false); const saving = ref(false);
const stockByProduct = ref({});
const blankForm = () => ({ name: '', sku: '', barcode: '', category_id: '', unit: 'pcs', cost_price: 0, selling_price: 0, event_price: '', low_stock_threshold: 5, is_active: true });
const form = ref(blankForm()); const editId = ref(null); const categoryModal = ref(false); const categorySaving = ref(false); const categoryForm = ref({ name: '', description: '' });
// 'new' = add product, 'single' = edit a standalone product, 'group' = edit a product that is sold in variants
const editMode = ref('new');
const hasVariants = ref(false);
const optionDraft = ref([]); const variantRows = ref([]); const valueDraft = ref({}); const seedPrice = ref({ cost_price: 0, selling_price: 0, event_price: '' });
const confirmModal = ref(false); const confirmHint = ref({ needed: false, reasons: [] });
const originalSku = ref('');
const OPTION_SUGGESTIONS = ['Warna', 'Ukuran', 'Motif', 'Bahan', 'Model'];

async function loadStock() {
  try {
    const rows = unwrapPage(await api.get('/inventory/summary', { params: { per_page: 500 } })); const map = {};
    for (const r of rows) map[r.product_id] = (map[r.product_id] || 0) + Number(r.quantity || 0);
    stockByProduct.value = map;
  } catch { stockByProduct.value = {}; }
}
async function load() { loading.value = true; error.value = ''; try { const [p,c] = await Promise.all([api.get('/products', { params: { per_page: 500, with_groups: 1 } }), api.get('/categories')]); products.value = unwrapPage(p); categories.value = unwrapPage(c); } catch (e) { error.value = errorMessage(e); } finally { loading.value = false; } loadStock(); }

/* ---------- list: groups with their variants, and standalone products ---------- */
const isGroup = (p) => Array.isArray(p.variant_options) && p.variant_options.length > 0;
const kidsOf = computed(() => { const map = new Map(); for (const p of products.value) if (p.parent_id) { if (!map.has(p.parent_id)) map.set(p.parent_id, []); map.get(p.parent_id).push(p); } for (const list of map.values()) list.sort((a, b) => a.id - b.id); return map; });
const items = computed(() => products.value.filter((p) => !p.parent_id).map((p) => (isGroup(p) ? { kind: 'group', p, kids: kidsOf.value.get(p.id) || [] } : { kind: 'single', p })).sort((a, b) => b.p.id - a.p.id));
const itemFields = (it) => (it.kind === 'group' ? [it.p.name, it.p.sku, it.p.category?.name, ...it.kids.flatMap((k) => [k.sku, k.barcode, k.variant_label])] : [it.p.name, it.p.sku, it.p.barcode, it.p.category?.name]);
const itemCodes = (it) => (it.kind === 'group' ? it.kids.flatMap((k) => [k.barcode, k.sku]) : [it.p.barcode, it.p.sku]);
const shownItems = computed(() => smartFilter(items.value, search.value, itemFields, { exact: itemCodes }));
const shownCount = computed(() => shownItems.value.reduce((n, it) => n + (it.kind === 'group' ? it.kids.length : 1), 0));
const expanded = ref(new Set());
const isOpen = (it) => it.kind === 'group' && (search.value.trim() !== '' || expanded.value.has(it.p.id));
function toggleOpen(it) { const next = new Set(expanded.value); if (next.has(it.p.id)) next.delete(it.p.id); else next.add(it.p.id); expanded.value = next; }
const kidFields = (k) => [k.name, k.sku, k.barcode, k.variant_label];
function visibleKids(it) { const q = search.value.trim(); if (!q || smartFilter([it], q, (x) => [x.p.name, x.p.sku]).length) return it.kids; return smartFilter(it.kids, q, kidFields, { exact: (k) => [k.barcode, k.sku] }); }
function range(list, field) { const nums = list.map((p) => p[field]).filter((v) => v !== null && v !== undefined && v !== '').map(Number); if (!nums.length) return '—'; const lo = Math.min(...nums), hi = Math.max(...nums); return lo === hi ? money(lo) : `${money(lo)} – ${money(hi).replace(/^Rp\s*/, '')}`; }
const stockOf = (p) => stockByProduct.value[p.id] || 0;
const groupStock = (it) => it.kids.reduce((n, k) => n + stockOf(k), 0);
const stockClass = (qty, p) => (qty <= 0 ? 'text-red' : qty <= Number(p.low_stock_threshold || 0) ? 'text-amber' : '');

/* ---------- product form ---------- */
const categoryName = computed(() => categories.value.find((c) => c.id === form.value.category_id)?.name || '');
const defaultOptions = () => [{ name: 'Warna', values: [], locked: false }, { name: 'Ukuran', values: [], locked: false }];
function resetVariantState() { hasVariants.value = false; optionDraft.value = defaultOptions(); variantRows.value = []; valueDraft.value = {}; seedPrice.value = { cost_price: 0, selling_price: 0, event_price: '' }; }
function openCreate() { editId.value = null; editMode.value = 'new'; form.value = blankForm(); resetVariantState(); error.value = ''; modal.value = true; }
function openEdit(product) {
  error.value = '';
  const target = product.parent_id ? (products.value.find((p) => p.id === product.parent_id) || product) : product;
  if (isGroup(target)) return openGroupEdit(target);
  editId.value = target.id; editMode.value = 'single'; resetVariantState(); originalSku.value = target.sku;
  form.value = { name: target.name, sku: target.sku, barcode: target.barcode || '', category_id: target.category_id || '', unit: target.unit || 'pcs', cost_price: Number(target.cost_price || 0), selling_price: Number(target.selling_price || 0), event_price: target.event_price ?? '', low_stock_threshold: Number(target.low_stock_threshold || 0), is_active: Boolean(target.is_active) };
  modal.value = true;
}
function openGroupEdit(group) {
  editId.value = group.id; editMode.value = 'group'; hasVariants.value = true; valueDraft.value = {};
  form.value = { ...blankForm(), name: group.name, sku: group.sku, category_id: group.category_id || '', unit: group.unit || 'pcs', low_stock_threshold: Number(group.low_stock_threshold || 0), is_active: Boolean(group.is_active) };
  optionDraft.value = group.variant_options.map((o) => ({ name: o.name, values: [...o.values], locked: true }));
  variantRows.value = (kidsOf.value.get(group.id) || []).map((k) => ({ id: k.id, values: { ...k.variant_values }, sku: k.sku, barcode: k.barcode || '', cost_price: Number(k.cost_price || 0), selling_price: Number(k.selling_price || 0), event_price: k.event_price ?? '', is_active: Boolean(k.is_active), existing: true }));
  const last = variantRows.value[variantRows.value.length - 1];
  seedPrice.value = { cost_price: last?.cost_price || 0, selling_price: last?.selling_price || 0, event_price: last?.event_price ?? '' };
  modal.value = true;
}
/** Switch "Produk ini punya varian" on or off. Editing a standalone product turns it into the first variant of a new group. */
function onToggleVariants() {
  if (hasVariants.value) {
    if (!optionDraft.value.length) optionDraft.value = defaultOptions();
    seedPrice.value = { cost_price: form.value.cost_price, selling_price: form.value.selling_price, event_price: form.value.event_price };
    if (editMode.value === 'single') {
      form.value.sku = `${originalSku.value}-GRUP`;
      variantRows.value = [{ id: editId.value, values: {}, sku: originalSku.value, barcode: form.value.barcode, cost_price: Number(form.value.cost_price || 0), selling_price: Number(form.value.selling_price || 0), event_price: form.value.event_price, is_active: form.value.is_active, existing: true, isCurrent: true }];
    }
  } else if (editMode.value === 'single') { form.value.sku = originalSku.value; variantRows.value = []; }
}
const optionNames = computed(() => optionDraft.value.map((o) => o.name.trim()).filter(Boolean));
const usableOptions = computed(() => optionDraft.value.filter((o) => o.name.trim() && o.values.length).map((o) => ({ name: o.name.trim(), values: o.values })));
function addOption() { if (optionDraft.value.length < 3) optionDraft.value = [...optionDraft.value, { name: '', values: [], locked: false }]; }
function removeOption(i) {
  if (variantRows.value.some((r) => r.existing && !r.isCurrent)) return;
  const name = optionDraft.value[i].name;
  optionDraft.value = optionDraft.value.filter((_, k) => k !== i);
  // New rows are dropped; the product being converted keeps its row without the removed attribute.
  variantRows.value = variantRows.value.filter((r) => r.isCurrent).map((r) => { const values = { ...r.values }; delete values[name]; return { ...r, values }; });
}
function addValues(i) {
  const draft = (valueDraft.value[i] || '').split(',').map((v) => v.trim()).filter(Boolean); if (!draft.length) return;
  const option = optionDraft.value[i]; const have = new Set(option.values.map((v) => v.toLowerCase()));
  for (const v of draft) if (!have.has(v.toLowerCase())) { option.values.push(v); have.add(v.toLowerCase()); }
  valueDraft.value = { ...valueDraft.value, [i]: '' };
}
function onValueKey(event, i) { if (event.key === 'Enter' || event.key === ',') { event.preventDefault(); addValues(i); } }
const valueInUse = (name, value) => variantRows.value.some((r) => r.existing && r.values?.[name] === value);
function removeValue(i, value) { const option = optionDraft.value[i]; if (valueInUse(option.name, value)) return; option.values = option.values.filter((v) => v !== value); variantRows.value = variantRows.value.filter((r) => r.existing || r.values?.[option.name] !== value); }
const rowChosen = (row) => optionNames.value.length > 0 && optionNames.value.every((n) => row.values?.[n]);
const rowEditable = (row) => row.isCurrent || row.manual;
const newCombos = computed(() => { const taken = new Set(variantRows.value.filter(rowChosen).map((r) => comboKey(r.values, optionNames.value))); return combinations(usableOptions.value).filter((c) => !taken.has(comboKey(c, optionNames.value))); });
function generateRows() {
  const options = usableOptions.value;
  const rows = newCombos.value.map((values) => ({ values, sku: suggestSku(form.value.sku, options, values), barcode: '', cost_price: Number(seedPrice.value.cost_price || 0), selling_price: Number(seedPrice.value.selling_price || 0), event_price: seedPrice.value.event_price, is_active: true, existing: false }));
  variantRows.value = [...variantRows.value, ...rows];
}
function addManualRow() { const values = Object.fromEntries(usableOptions.value.map((o) => [o.name, o.values[0]])); variantRows.value = [...variantRows.value, { values, sku: suggestSku(form.value.sku, usableOptions.value, values), barcode: '', cost_price: Number(seedPrice.value.cost_price || 0), selling_price: Number(seedPrice.value.selling_price || 0), event_price: seedPrice.value.event_price, is_active: true, existing: false, manual: true }]; }
const duplicateKeys = computed(() => { const seen = new Map(); for (const r of variantRows.value.filter(rowChosen)) { const k = comboKey(r.values, optionNames.value); seen.set(k, (seen.get(k) || 0) + 1); } return new Set([...seen].filter(([, n]) => n > 1).map(([k]) => k)); });
const rowIsDuplicate = (row) => rowChosen(row) && duplicateKeys.value.has(comboKey(row.values, optionNames.value));
function dropNewRow(row) { variantRows.value = variantRows.value.filter((r) => r !== row); }
async function deleteVariantRow(row) {
  const r = await deleteWithConfirm(`Hapus varian ${Object.values(row.values).join(' / ')} (${row.sku})?`, `/products/${row.id}`);
  if (r.cancelled) return;
  if (!r.ok) { error.value = r.message; return; }
  notice.value = r.message; error.value = ''; await load();
  if (!products.value.some((p) => p.id === editId.value)) { modal.value = false; return; }
  variantRows.value = variantRows.value.filter((x) => x.id !== row.id);
}

/* ---------- saving ---------- */
function requestSave() {
  error.value = '';
  if (!hasVariants.value && editMode.value !== 'group') {
    const hint = likelyNeedsVariants(form.value.name, categoryName.value);
    if (hint.needed) { confirmHint.value = hint; confirmModal.value = true; return; }
  }
  save();
}
function chooseAddVariants() { confirmModal.value = false; hasVariants.value = true; onToggleVariants(); }
function chooseKeepSingle() { confirmModal.value = false; save(); }
function variantProblem() {
  if (optionDraft.value.some((o) => !o.name.trim() || !o.values.length)) return 'Setiap atribut harus punya nama dan minimal satu pilihan. Hapus atribut yang tidak dipakai.';
  if (new Set(optionNames.value.map((n) => n.toLowerCase())).size !== optionNames.value.length) return 'Nama atribut tidak boleh sama.';
  if (!variantRows.value.length) return 'Buat kombinasi varian dulu (tombol "Buat kombinasi") atau tambahkan varian manual.';
  if (variantRows.value.some((r) => !rowChosen(r))) return editMode.value === 'single' ? 'Pilih ukuran/warna untuk produk yang sedang diedit (baris pertama), supaya stok dan riwayatnya ikut ke varian itu.' : 'Ada varian yang pilihannya belum lengkap.';
  if (duplicateKeys.value.size) return 'Ada kombinasi varian yang muncul lebih dari sekali.';
  if (variantRows.value.some((r) => !String(r.sku).trim())) return 'Setiap varian harus punya SKU.';
  return '';
}
async function save() {
  error.value = '';
  if (hasVariants.value) { const problem = variantProblem(); if (problem) { error.value = problem; return; } }
  saving.value = true;
  try {
    let payload;
    if (hasVariants.value) {
      payload = {
        has_variants: true, name: form.value.name, sku: form.value.sku, category_id: form.value.category_id || null, unit: form.value.unit, low_stock_threshold: form.value.low_stock_threshold, is_active: form.value.is_active,
        options: optionDraft.value.map((o) => ({ name: o.name.trim(), values: o.values })),
        variants: variantRows.value.map((r) => ({ ...(r.id ? { id: r.id } : {}), values: r.values, sku: String(r.sku).trim(), barcode: r.barcode || null, cost_price: Number(r.cost_price || 0), selling_price: Number(r.selling_price || 0), event_price: r.event_price === '' || r.event_price === null ? null : Number(r.event_price), is_active: r.is_active !== false })),
      };
    } else payload = { ...form.value, category_id: form.value.category_id || null, event_price: form.value.event_price === '' ? null : Number(form.value.event_price) };
    if (editMode.value === 'new') await api.post('/products', payload); else await api.patch(`/products/${editId.value}`, payload);
    modal.value = false;
    notice.value = editMode.value === 'new' ? (hasVariants.value ? `Produk dengan ${variantRows.value.length} varian berhasil ditambahkan.` : 'Produk berhasil ditambahkan.') : (hasVariants.value && editMode.value === 'single' ? 'Produk diubah menjadi produk dengan varian. Stok dan riwayat lama ikut ke varian yang dipilih.' : 'Produk berhasil diperbarui.');
    await load();
  } catch (e) { error.value = errorMessage(e); } finally { saving.value = false; }
}

/* ---------- categories, status, prices ---------- */
const tab = ref('products'); const editCategoryId = ref(null);
function openCategoryCreate() { editCategoryId.value = null; categoryForm.value = { name: '', description: '' }; categoryModal.value = true; }
function openCategoryEdit(c) { editCategoryId.value = c.id; categoryForm.value = { name: c.name, description: c.description || '' }; categoryModal.value = true; }
async function saveCategory() { categorySaving.value = true; error.value = ''; try { if (editCategoryId.value) await api.patch(`/categories/${editCategoryId.value}`, categoryForm.value); else await api.post('/categories', categoryForm.value); categoryModal.value = false; notice.value = editCategoryId.value ? 'Kategori diperbarui.' : 'Kategori ditambahkan.'; await load(); } catch (e) { error.value = errorMessage(e); } finally { categorySaving.value = false; } }
async function toggleCategory(c) { try { await api.patch(`/categories/${c.id}`, { is_active: !c.is_active }); await load(); } catch (e) { error.value = errorMessage(e); } }
async function toggle(product) { try { await api.patch(`/products/${product.id}`, { is_active: !product.is_active }); await load(); } catch (e) { error.value = errorMessage(e); } }
const priceHistory = ref(null); const priceProduct = ref(null);
async function openPrices(product) { priceProduct.value = product; priceHistory.value = null; try { priceHistory.value = (await api.get(`/products/${product.id}/purchase-prices`)).data; } catch (e) { error.value = errorMessage(e); priceProduct.value = null; } }
const shortDate = (v) => v ? new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium' }).format(new Date(v)) : '—';
function onScanProduct(code) { search.value = code; scanning.value = false; }
onMounted(load);
async function removeProduct(product) {
  const group = isGroup(product); const n = (kidsOf.value.get(product.id) || []).length;
  const question = group ? `Hapus produk "${product.name}" beserta ${n} variannya? Tindakan ini tidak dapat dibatalkan.` : `Hapus ${product.parent_id ? 'varian' : 'produk'} "${product.name}" (${product.sku})? Tindakan ini tidak dapat dibatalkan.`;
  const r = await deleteWithConfirm(question, `/products/${product.id}`); if (r.cancelled) return;
  if (r.ok) { notice.value = r.message; error.value = ''; await load(); } else { error.value = r.message; notice.value = ''; }
}
async function removeCategory(c) { const r = await deleteWithConfirm(`Hapus kategori "${c.name}"?`, `/categories/${c.id}`); if (r.cancelled) return; if (r.ok) { notice.value = r.message; error.value = ''; await load(); } else { error.value = r.message; notice.value = ''; } }
</script>

<template>
  <div class="page-head"><div><span class="eyebrow">INVENTORY MANAGEMENT</span><h1>Produk</h1><p>Kelola katalog, SKU, barcode, harga, dan status produk.</p></div><div class="head-actions"><button class="btn btn-secondary" @click="$router.push('/labels')">▮ Cetak Label</button><button class="btn btn-secondary" @click="openCategoryCreate">＋ Kategori</button><button class="btn btn-primary" @click="openCreate">＋ Tambah Produk</button></div></div>
  <div v-if="error" class="alert alert-error">{{ error }} <button @click="load">Tutup</button></div><div v-if="notice" class="alert alert-success">{{ notice }} <button @click="notice = ''">×</button></div>
  <div class="quick-range" style="margin-bottom:14px"><button :class="{ active: tab === 'products' }" @click="tab = 'products'">Produk</button><button :class="{ active: tab === 'categories' }" @click="tab = 'categories'">Kategori</button></div>
  <section v-if="tab === 'products'" class="panel"><div class="toolbar"><div class="search-box"><span>⌕</span><input v-model="search" placeholder="Smart search: nama, SKU, barcode, kategori, varian…"><button v-if="search" class="icon-action" @click="search = ''">×</button></div><button class="btn btn-secondary" @click="scanning = true">⌁ Scan</button><div class="toolbar-spacer"></div><span class="muted-count">{{ shownCount }} produk tampil</span></div><div class="table-wrap"><table class="products-table"><thead><tr><th>Produk / Varian</th><th>SKU / Barcode</th><th>Kategori</th><th>Harga Jual</th><th>Harga Event</th><th class="align-right">Stok</th><th>Status</th><th></th></tr></thead><tbody>
    <tr v-if="loading"><td colspan="8" class="table-empty">Memuat katalog…</td></tr>
    <tr v-else-if="!products.length"><td colspan="8" class="table-empty">Belum ada produk. Tambahkan produk pertama.</td></tr>
    <template v-for="it in shownItems" :key="it.p.id">
      <tr v-if="it.kind === 'single'"><td><div class="product-cell"><div class="product-thumb">{{ it.p.name?.slice(0,1)?.toUpperCase() }}</div><div><b>{{ it.p.name }}</b><small>{{ money(it.p.cost_price) }} modal</small></div></div></td><td><b>{{ it.p.sku }}</b><small class="sub-cell">{{ it.p.barcode || 'Tanpa barcode' }}</small></td><td>{{ it.p.category?.name || 'Tanpa kategori' }}</td><td class="strong-cell">{{ money(it.p.selling_price) }}</td><td>{{ it.p.event_price ? money(it.p.event_price) : '—' }}</td><td class="align-right" :class="stockClass(stockOf(it.p), it.p)"><b>{{ stockOf(it.p) }}</b> {{ it.p.unit }}<small class="sub-cell">min {{ it.p.low_stock_threshold }}</small></td><td><span class="soft-pill" :class="it.p.is_active ? 'pill-green' : 'pill-gray'">{{ it.p.is_active ? 'Aktif' : 'Nonaktif' }}</span></td><td><div class="row-actions"><button class="icon-action" title="Edit produk" @click="openEdit(it.p)">✎</button><button class="icon-action" title="Riwayat harga beli per supplier" @click="openPrices(it.p)">₨</button><button class="icon-action" :title="it.p.is_active ? 'Nonaktifkan produk' : 'Aktifkan produk'" @click="toggle(it.p)">⋯</button><button class="icon-action danger-action" title="Hapus produk" @click="removeProduct(it.p)">✕</button></div></td></tr>
      <template v-else>
        <tr class="group-row"><td><div class="product-cell"><button class="icon-action group-toggle" :title="isOpen(it) ? 'Sembunyikan varian' : 'Lihat varian'" @click="toggleOpen(it)">{{ isOpen(it) ? '▾' : '▸' }}</button><div class="product-thumb">{{ it.p.name?.slice(0,1)?.toUpperCase() }}</div><div><b>{{ it.p.name }}</b><small><span class="variant-chip">{{ it.kids.length }} varian</span></small></div></div></td><td><b>{{ it.p.sku }}</b><small class="sub-cell">Produk induk</small></td><td>{{ it.p.category?.name || 'Tanpa kategori' }}</td><td class="strong-cell">{{ range(it.kids, 'selling_price') }}</td><td>{{ range(it.kids, 'event_price') }}</td><td class="align-right"><b>{{ groupStock(it) }}</b> {{ it.p.unit }}<small class="sub-cell">min {{ it.p.low_stock_threshold }} / varian</small></td><td><span class="soft-pill" :class="it.p.is_active ? 'pill-green' : 'pill-gray'">{{ it.p.is_active ? 'Aktif' : 'Nonaktif' }}</span></td><td><div class="row-actions"><button class="icon-action" title="Edit produk dan variannya" @click="openEdit(it.p)">✎</button><button class="icon-action" :title="it.p.is_active ? 'Nonaktifkan produk dan semua variannya' : 'Aktifkan produk dan semua variannya'" @click="toggle(it.p)">⋯</button><button class="icon-action danger-action" title="Hapus produk beserta variannya" @click="removeProduct(it.p)">✕</button></div></td></tr>
        <template v-if="isOpen(it)"><tr v-for="k in visibleKids(it)" :key="k.id" class="child-row"><td><div class="child-cell"><span class="child-branch">└</span><b>{{ k.variant_label }}</b><small>{{ money(k.cost_price) }} modal</small></div></td><td><b>{{ k.sku }}</b><small class="sub-cell">{{ k.barcode || 'Tanpa barcode' }}</small></td><td></td><td class="strong-cell">{{ money(k.selling_price) }}</td><td>{{ k.event_price ? money(k.event_price) : '—' }}</td><td class="align-right" :class="stockClass(stockOf(k), k)"><b>{{ stockOf(k) }}</b> {{ k.unit }}<small v-if="stockOf(k) <= 0" class="sub-cell">habis</small><small v-else-if="stockOf(k) <= Number(k.low_stock_threshold || 0)" class="sub-cell">menipis</small></td><td><span class="soft-pill" :class="k.is_active ? 'pill-green' : 'pill-gray'">{{ k.is_active ? 'Aktif' : 'Nonaktif' }}</span></td><td><div class="row-actions"><button class="icon-action" title="Edit varian" @click="openEdit(k)">✎</button><button class="icon-action" title="Riwayat harga beli per supplier" @click="openPrices(k)">₨</button><button class="icon-action" :title="k.is_active ? 'Nonaktifkan varian' : 'Aktifkan varian'" @click="toggle(k)">⋯</button><button class="icon-action danger-action" title="Hapus varian" @click="removeProduct(k)">✕</button></div></td></tr></template>
      </template>
    </template>
  </tbody></table></div></section>
  <section v-if="tab === 'categories'" class="panel">
    <div class="panel-head panel-pad"><div><h2>Kategori Produk</h2><p>Kelompokkan produk agar mudah dicari di kasir dan laporan.</p></div><button class="btn btn-primary" @click="openCategoryCreate">＋ Tambah Kategori</button></div>
    <div class="table-wrap"><table><thead><tr><th>Nama</th><th>Deskripsi</th><th class="align-right">Jumlah produk</th><th>Status</th><th></th></tr></thead><tbody>
      <tr v-if="loading"><td colspan="5" class="table-empty">Memuat kategori…</td></tr>
      <tr v-else-if="!categories.length"><td colspan="5" class="table-empty">Belum ada kategori. Tambahkan kategori pertama.</td></tr>
      <tr v-for="c in categories" v-else :key="c.id"><td><b>{{ c.name }}</b></td><td>{{ c.description || '—' }}</td><td class="align-right">{{ c.products_count ?? 0 }}</td><td><span class="soft-pill" :class="c.is_active ? 'pill-green' : 'pill-gray'">{{ c.is_active ? 'Aktif' : 'Nonaktif' }}</span></td><td><div class="row-actions"><button class="btn btn-secondary btn-small" @click="openCategoryEdit(c)">Edit</button><button class="btn btn-secondary btn-small" @click="toggleCategory(c)">{{ c.is_active ? 'Nonaktifkan' : 'Aktifkan' }}</button><button class="btn btn-secondary btn-small danger-btn" @click="removeCategory(c)">Hapus</button></div></td></tr>
    </tbody></table></div>
  </section>
  <div v-if="categoryModal" class="modal-backdrop" @click.self="categoryModal = false"><section class="modal-card modal-small"><div class="modal-head"><div><span class="eyebrow">KATEGORI PRODUK</span><h2>{{ editCategoryId ? 'Edit Kategori' : 'Tambah Kategori' }}</h2></div><button class="icon-action" @click="categoryModal = false">×</button></div><div v-if="error" class="alert alert-error">{{ error }}</div><form class="form-grid" @submit.prevent="saveCategory"><label class="field-span-2">Nama kategori<input v-model="categoryForm.name" required placeholder="Apparel"></label><label class="field-span-2">Deskripsi<textarea v-model="categoryForm.description" rows="2"></textarea></label><div class="modal-actions field-span-2"><button type="button" class="btn btn-secondary" @click="categoryModal = false">Batal</button><button class="btn btn-primary" :disabled="categorySaving">{{ categorySaving ? 'Menyimpan…' : 'Simpan Kategori' }}</button></div></form></section></div>
  <div v-if="modal" class="modal-backdrop" @click.self="modal = false"><section class="modal-card" :class="{ 'modal-wide': hasVariants }"><div class="modal-head"><div><span class="eyebrow">KATALOG PRODUK</span><h2>{{ editMode === 'new' ? 'Tambah Produk' : 'Edit Produk' }}</h2></div><button class="icon-action" @click="modal = false">×</button></div><div v-if="error" class="alert alert-error">{{ error }}</div>
    <form class="form-grid" @submit.prevent="requestSave">
      <label class="field-span-2">Nama produk<input v-model="form.name" required maxlength="180" placeholder="Contoh: Kaos D'Masiv"></label>
      <label>{{ hasVariants ? 'SKU produk induk' : 'SKU' }}<input v-model="form.sku" required :placeholder="hasVariants ? 'KAOS-TOUR' : 'DM-KAOS-001'"></label>
      <label v-if="!hasVariants">Barcode<input v-model="form.barcode" placeholder="Opsional"></label>
      <label v-else>Satuan<input v-model="form.unit" required placeholder="pcs"></label>
      <label>Kategori<select v-model="form.category_id"><option value="">Tanpa kategori</option><option v-for="category in categories" :key="category.id" :value="category.id">{{ category.name }}</option></select></label>
      <label v-if="!hasVariants">Satuan<input v-model="form.unit" required placeholder="pcs"></label>
      <label v-else>Batas stok minimum<input v-model.number="form.low_stock_threshold" type="number" min="0"></label>
      <template v-if="!hasVariants"><label>Harga Modal<input v-model.number="form.cost_price" type="number" min="0" required></label><label>Harga Jual<input v-model.number="form.selling_price" type="number" min="0" required></label><label>Harga Event<input v-model="form.event_price" type="number" min="0" placeholder="Opsional"></label><label>Batas stok minimum<input v-model.number="form.low_stock_threshold" type="number" min="0"></label></template>
      <div class="field-span-2 variant-switch"><label class="switch-label"><input v-model="hasVariants" type="checkbox" :disabled="editMode === 'group'" @change="onToggleVariants"><span class="switch"></span><b>Produk ini punya varian</b><small>warna, ukuran, dll. — tiap varian punya SKU, barcode, harga, dan stok sendiri</small></label></div>
      <div v-if="hasVariants" class="field-span-2 variant-box">
        <p v-if="editMode === 'single'" class="variant-note">Produk ini sudah punya stok dan riwayat. Pilih ukuran/warna-nya di <b>baris pertama</b> tabel di bawah; stok dan riwayatnya ikut ke varian itu. Varian lain akan dibuat baru.</p>
        <div v-for="(option, i) in optionDraft" :key="i" class="option-row">
          <div class="option-name"><input v-model="option.name" list="option-suggestions" :readonly="option.locked" placeholder="Nama atribut" maxlength="40"><button v-if="!variantRows.some(r => r.existing && !r.isCurrent)" type="button" class="icon-action" title="Hapus atribut" @click="removeOption(i)">×</button></div>
          <div class="chips"><span v-for="v in option.values" :key="v" class="chip" :class="{ locked: valueInUse(option.name, v) }">{{ v }}<button v-if="!valueInUse(option.name, v)" type="button" :aria-label="`Hapus ${v}`" @click="removeValue(i, v)">×</button></span><input v-model="valueDraft[i]" class="chip-input" placeholder="Ketik pilihan, Enter atau koma" @keydown="onValueKey($event, i)" @blur="addValues(i)"></div>
        </div>
        <datalist id="option-suggestions"><option v-for="s in OPTION_SUGGESTIONS" :key="s" :value="s"></option></datalist>
        <div class="variant-tools"><button v-if="optionDraft.length < 3" type="button" class="btn btn-secondary btn-small" @click="addOption">＋ Tambah atribut</button><span class="muted-text">Harga awal varian baru:</span><input v-model.number="seedPrice.cost_price" type="number" min="0" placeholder="Modal" class="mini"><input v-model.number="seedPrice.selling_price" type="number" min="0" placeholder="Jual" class="mini"><input v-model="seedPrice.event_price" type="number" min="0" placeholder="Event" class="mini"><button type="button" class="btn btn-secondary btn-small" :disabled="!newCombos.length" @click="generateRows">Buat kombinasi ({{ newCombos.length }} varian baru)</button></div>
        <div class="table-wrap variant-table"><table><thead><tr><th>Varian</th><th>SKU</th><th>Barcode</th><th>Modal</th><th>Harga jual</th><th>Harga event</th><th>Aktif</th><th></th></tr></thead><tbody>
          <tr v-if="!variantRows.length"><td colspan="8" class="table-empty">Isi pilihan atribut di atas, lalu klik "Buat kombinasi".</td></tr>
          <tr v-for="(row, ri) in variantRows" :key="row.id || ri" :class="{ 'row-dup': rowIsDuplicate(row), 'row-current': row.isCurrent }">
            <td><div v-if="rowEditable(row)" class="value-selects"><select v-for="o in usableOptions" :key="o.name" v-model="row.values[o.name]" :aria-label="o.name"><option v-if="row.isCurrent" value="">{{ o.name }}…</option><option v-for="v in o.values" :key="v" :value="v">{{ v }}</option></select></div><b v-else>{{ optionNames.map(n => row.values[n]).join(' / ') }}</b><small v-if="row.isCurrent" class="sub-cell">produk saat ini</small></td>
            <td><input v-model="row.sku" class="cell mono" placeholder="SKU"></td>
            <td><span v-if="row.barcode" class="mono">{{ row.barcode }}</span><span v-else class="muted-text">otomatis</span></td>
            <td><input v-model.number="row.cost_price" class="cell" type="number" min="0"></td><td><input v-model.number="row.selling_price" class="cell" type="number" min="0"></td><td><input v-model="row.event_price" class="cell" type="number" min="0" placeholder="—"></td>
            <td><input v-model="row.is_active" type="checkbox"></td>
            <td><button v-if="!row.existing" type="button" class="icon-action danger-action" title="Buang baris" @click="dropNewRow(row)">×</button><button v-else-if="!row.isCurrent" type="button" class="icon-action danger-action" title="Hapus varian" @click="deleteVariantRow(row)">✕</button></td></tr>
        </tbody></table></div>
        <div class="variant-foot"><span class="muted-text">{{ variantRows.length }} varian · SKU harus unik · barcode dibuat otomatis kalau kosong</span><button type="button" class="btn btn-secondary btn-small" :disabled="!usableOptions.length" @click="addManualRow">＋ Tambah varian manual</button></div>
      </div>
      <div class="modal-actions field-span-2"><button type="button" class="btn btn-secondary" @click="modal = false">Batal</button><button class="btn btn-primary" :disabled="saving">{{ saving ? 'Menyimpan…' : (editMode === 'new' ? 'Simpan Produk' : 'Simpan Perubahan') }}</button></div>
    </form></section></div>
  <div v-if="confirmModal" class="modal-backdrop confirm-backdrop"><section class="modal-card modal-small confirm-card"><div class="confirm-icon">i</div><h2>Produk ini sepertinya punya pilihan ukuran atau warna</h2>
    <div class="confirm-why"><b>Kenapa kami menanyakan ini?</b><br><template v-for="(r, i) in confirmHint.reasons" :key="i"><span v-if="r.kind === 'name'">Nama produk mengandung “<b>{{ r.word.charAt(0).toUpperCase() + r.word.slice(1) }}</b>”. </span><span v-else>Produk ini berada di kategori <b>{{ r.name }}</b>. </span></template>Produk seperti ini biasanya dijual dalam beberapa ukuran dan warna.</div>
    <p><b>Jika disimpan tanpa varian:</b></p><ul><li>Semua ukuran dan warna dihitung sebagai <b>satu stok dan satu SKU</b>.</li><li>Stok per ukuran/warna <b>tidak bisa dilacak</b> (mis. L habis tapi M masih ada).</li><li>Semua label barcode memakai <b>kode yang sama</b>.</li></ul>
    <p class="muted-text">Anda tetap bisa menambahkan varian nanti lewat tombol Edit produk.</p>
    <div class="modal-actions"><button type="button" class="btn btn-secondary" :disabled="saving" @click="chooseKeepSingle">Tetap simpan tanpa varian</button><button type="button" class="btn btn-primary" @click="chooseAddVariants">Tambah varian dulu</button></div></section></div>
  <div v-if="priceProduct" class="modal-backdrop" @click.self="priceProduct = null"><section class="modal-card"><div class="modal-head"><div><span class="eyebrow">HARGA BELI PER SUPPLIER</span><h2>{{ priceProduct.name }}</h2><small class="sub-cell">Harga modal yang dipakai laporan saat ini: <b>{{ money(priceProduct.cost_price) }}</b> (rata-rata tertimbang)</small></div><button class="icon-action" @click="priceProduct = null">×</button></div>
    <div v-if="!priceHistory" class="empty-state">Memuat riwayat…</div>
    <template v-else><div v-if="!priceHistory.by_supplier.length" class="empty-state">Belum ada pembelian yang diterima untuk produk ini.</div>
      <div v-else class="table-wrap"><table><thead><tr><th>Supplier</th><th class="align-right">Total dibeli</th><th class="align-right">Rata-rata harga</th><th class="align-right">Harga terakhir</th><th>Terakhir beli</th></tr></thead><tbody><tr v-for="row in priceHistory.by_supplier" :key="row.supplier_id"><td><b>{{ row.supplier_name || 'Tanpa supplier' }}</b></td><td class="align-right">{{ row.total_quantity }} {{ priceProduct.unit }}</td><td class="align-right">{{ money(row.average_unit_cost) }}</td><td class="align-right strong-cell">{{ money(row.last_unit_cost) }}</td><td>{{ shortDate(row.last_purchase_date) }}</td></tr></tbody></table></div>
      <p class="helper-text" style="margin-top:12px">Barang yang sama dari beberapa supplier digabung dalam satu stok. Setiap barang masuk diterima, harga modal dihitung ulang: (stok lama × modal lama + qty masuk × harga beli) ÷ total stok. Harga modal saat transaksi dicatat permanen di setiap penjualan, sehingga laporan laba tidak berubah walau harga beli berikutnya naik/turun.</p></template>
  </section></div>
  <BarcodeScanner v-if="scanning" title="Cari produk dengan scan" @detected="onScanProduct" @close="scanning = false" />
</template>

<style scoped>
/* Long names and SKUs wrap; prices, stock and status stay on one line so the table fits laptop screens. */
.products-table th, .products-table td { padding-left: 10px; padding-right: 10px; }
.products-table td:nth-child(1), .products-table td:nth-child(2), .products-table td:nth-child(3) { white-space: normal; overflow-wrap: anywhere; }
.products-table td:nth-child(1) { min-width: 190px; max-width: 300px; }
.products-table td:nth-child(2) { min-width: 130px; max-width: 200px; }
.products-table td:nth-child(3) { max-width: 110px; }
.products-table .child-cell { padding-left: 18px; flex-wrap: wrap; }
.modal-wide { width: min(100%, 980px); }
.variant-switch { margin-top: 4px; }
.switch-label { display: flex !important; flex-direction: row !important; align-items: center; gap: 10px; cursor: pointer; font-size: 13.5px; color: #24181a; }
.switch-label input { position: absolute; opacity: 0; width: 0; height: 0; }
.switch { width: 40px; height: 22px; border-radius: 12px; background: #cfc4c6; position: relative; flex: none; transition: background .15s; }
.switch::after { content: ""; position: absolute; left: 3px; top: 3px; width: 16px; height: 16px; border-radius: 50%; background: #fff; transition: left .15s; }
.switch-label input:checked + .switch { background: #9b1230; }
.switch-label input:checked + .switch::after { left: 21px; }
.switch-label input:disabled + .switch { opacity: .6; }
.switch-label small { color: #8a7d80; font-weight: 500; font-size: 12px; }
.variant-box { border: 1px solid #efe6e7; background: #fdf9f9; border-radius: 14px; padding: 14px; display: grid; gap: 10px; }
.variant-note { margin: 0; background: #fff7e9; border: 1px solid #f7e6c2; color: #7a5410; border-radius: 10px; padding: 9px 12px; font-size: 12.5px; line-height: 1.5; }
.option-row { display: grid; grid-template-columns: 170px 1fr; gap: 12px; align-items: start; }
.option-name { display: flex; gap: 4px; align-items: center; }
.option-name input { flex: 1; min-width: 0; font-weight: 700; }
.chips { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
.chip { display: inline-flex; align-items: center; gap: 4px; background: #fbeef1; color: #9b1230; border-radius: 20px; padding: 5px 6px 5px 12px; font-size: 12.5px; font-weight: 700; }
.chip.locked { padding-right: 12px; background: #f1ecec; color: #6f6366; }
.chip button { border: 0; background: transparent; color: inherit; cursor: pointer; font-size: 14px; line-height: 1; padding: 0 4px; opacity: .7; }
.chip-input { border: 1px dashed #d9b5bd !important; background: #fff; min-width: 190px; padding: 5px 10px !important; border-radius: 20px !important; font-size: 12px; }
.variant-tools { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.mini { width: 92px; padding: 6px 8px !important; }
.variant-table { max-height: 320px; overflow: auto; border: 1px solid #efe6e7; border-radius: 10px; background: #fff; }
.variant-table table { white-space: nowrap; }
.cell { width: 100%; min-width: 86px; padding: 5px 7px !important; font-size: 12px; }
.mono { font-family: ui-monospace, Menlo, monospace; font-size: 11.5px; }
.value-selects { display: flex; gap: 4px; }
.value-selects select { padding: 5px 6px; font-size: 12px; min-width: 84px; }
.row-dup td { background: #fff0f1; }
.row-current td { background: #fff9ee; }
.variant-foot { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; }
.group-row td { background: #fff; }
.child-row td { background: #fdf9f9; }
.child-cell { display: flex; align-items: baseline; gap: 8px; padding-left: 34px; }
.child-cell small { color: #a0a6b6; font-size: 10px; }
.child-branch { color: #cfa9b1; }
.group-toggle { width: 26px; height: 26px; font-size: 14px; }
.variant-chip { display: inline-block; background: #fbeef1; color: #9b1230; border-radius: 20px; padding: 2px 9px; font-weight: 800; font-size: 10.5px; }
.confirm-backdrop { z-index: 600; }
.confirm-card { text-align: left; }
.confirm-icon { width: 46px; height: 46px; border-radius: 14px; background: #fff1d6; color: #b26a00; display: grid; place-items: center; font-size: 24px; font-weight: 800; margin-bottom: 10px; }
.confirm-card h2 { font-size: 19px; margin: 0 0 10px; }
.confirm-why { background: #fbf5f6; border-radius: 10px; padding: 10px 13px; font-size: 13px; line-height: 1.55; margin-bottom: 10px; }
.confirm-card p { font-size: 13px; line-height: 1.55; margin: 0 0 8px; }
.confirm-card ul { margin: 0 0 12px; padding-left: 18px; font-size: 12.5px; line-height: 1.7; color: #5a4a4d; }
@media (max-width: 720px) { .option-row { grid-template-columns: 1fr; } .modal-wide { width: 100%; } }
</style>
