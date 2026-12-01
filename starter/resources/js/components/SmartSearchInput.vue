<script setup>
import { computed, nextTick, ref } from 'vue';
import { findByCode, highlight, smartFilter } from '../lib/smartSearch';
import { scanFeedback } from '../lib/hidScanner';
import BarcodeScanner from './BarcodeScanner.vue';

const props = defineProps({
  items: { type: Array, default: () => [] },
  fields: { type: Function, required: true },   // item => [name, sku, barcode, ...]
  exact: { type: Function, default: null },     // item => [barcode, sku] for scans
  label: { type: Function, default: (i) => i.name }, // main text
  meta: { type: Function, default: () => '' },  // second line
  aside: { type: Function, default: () => '' }, // right column
  placeholder: { type: String, default: 'Cari…' },
  scan: { type: Boolean, default: false },
  scanTitle: { type: String, default: 'Scan barcode / QR' },
  limit: { type: Number, default: 8 },
  clearOnSelect: { type: Boolean, default: true },
  scanAction: { type: Function, default: null },  // item => { ok, text } | string; replaces 'select' for exact code hits
  notFoundText: { type: Function, default: null }, // code => message shown in the scanner
});
const emit = defineEmits(['select', 'not-found']);
const query = defineModel({ type: String, default: '' });
const open = ref(false);
const active = ref(0);
const input = ref(null);
const scanning = ref(false);
const scanResult = ref(null);

const results = computed(() => (query.value.trim() ? smartFilter(props.items, query.value, props.fields, { exact: props.exact, limit: props.limit }) : []));
const parts = (text) => highlight(text, query.value);

function findExact(code) {
  return props.exact ? findByCode(props.items, code, props.exact) : null;
}
// Runs the page's action for a scanned item; the page may return { ok, text } to show in the scanner.
function act(item) {
  const r = props.scanAction ? props.scanAction(item) : (emit('select', item), null);
  return r && typeof r === 'object' ? r : { ok: true, text: typeof r === 'string' ? r : '' };
}
function choose(item) {
  emit('select', item);
  if (props.clearOnSelect) query.value = '';
  open.value = false; active.value = 0;
}
function onEnter() {
  const exact = props.exact && query.value.trim() ? findExact(query.value) : null;
  if (exact) {
    const r = act(exact); scanFeedback(r.ok);
    if (props.clearOnSelect) query.value = '';
    open.value = false; active.value = 0; return;
  }
  const item = results.value[active.value];
  if (item) return choose(item);
  if (query.value.trim()) { scanFeedback(false); emit('not-found', query.value.trim()); }
}
function move(step) { if (!results.value.length) return; open.value = true; active.value = (active.value + step + results.value.length) % results.value.length; }
function onScan(code) {
  const item = findExact(code);
  if (item) {
    const r = act(item);
    if (!r.ok) scanFeedback(false);
    scanResult.value = { ok: r.ok, title: props.label(item), text: r.text || props.meta(item) || code };
  } else {
    scanFeedback(false);
    const msg = props.notFoundText ? props.notFoundText(code) : 'Kode ini belum terdaftar pada produk mana pun.';
    scanResult.value = { ok: false, title: code, text: msg }; emit('not-found', code);
  }
}
function onFocus() { open.value = true; }
function onBlur() { setTimeout(() => { open.value = false; }, 150); }
defineExpose({ focus: () => nextTick(() => input.value?.focus()), openScanner: () => { scanResult.value = null; scanning.value = true; } });
</script>

<template>
  <div class="ss">
    <div class="ss-row">
      <div class="ss-box" :class="{ focus: open }">
        <span class="ss-icon">⌕</span>
        <input ref="input" v-model="query" data-scan-input :placeholder="placeholder" autocomplete="off" @focus="onFocus" @blur="onBlur" @input="open = true; active = 0" @keydown.down.prevent="move(1)" @keydown.up.prevent="move(-1)" @keydown.enter.prevent="onEnter" @keydown.esc="open = false">
        <button v-if="query" type="button" class="ss-clear" aria-label="Hapus pencarian" @mousedown.prevent="query = ''">×</button>
      </div>
      <button v-if="scan" type="button" class="btn btn-primary ss-scan" @click="scanResult = null; scanning = true">⌁ Scan</button>
    </div>
    <div v-if="open && query.trim()" class="ss-drop">
      <div class="ss-head">SMART SEARCH · {{ results.length }} HASIL</div>
      <button v-for="(item, i) in results" :key="i" type="button" class="ss-item" :class="{ on: i === active }" @mousedown.prevent="choose(item)" @mouseenter="active = i">
        <span class="ss-thumb">{{ String(label(item) || '?').slice(0, 1).toUpperCase() }}</span>
        <span class="ss-main"><b><template v-for="(p, j) in parts(label(item))" :key="j"><mark v-if="p.hit">{{ p.text }}</mark><template v-else>{{ p.text }}</template></template></b><small>{{ meta(item) }}</small></span>
        <span class="ss-aside">{{ aside(item) }}<small v-if="i === active">Enter ↵</small></span>
      </button>
      <p v-if="!results.length" class="ss-empty">Tidak ada yang cocok dengan "{{ query }}".</p>
      <p class="ss-hint">↑ ↓ pilih · Enter pilih<span v-if="scan"> · scanner USB/Bluetooth langsung terbaca</span></p>
    </div>
    <BarcodeScanner v-if="scanning" :title="scanTitle" :result="scanResult" @detected="onScan" @close="scanning = false" />
  </div>
</template>

<style scoped>
.ss { position: relative; flex: 1; min-width: 220px; }
.ss-row { display: flex; gap: 10px; }
.ss-box { flex: 1; display: flex; align-items: center; gap: 8px; height: 46px; border: 1px solid #efe6e7; border-radius: 12px; background: #faf6f6; padding: 0 12px; transition: border-color .15s, box-shadow .15s; }
.ss-box.focus { border-color: #c2415a; box-shadow: 0 0 0 3px #9b123020; background: #fff; }
.ss-box input { flex: 1; min-width: 0; border: 0 !important; box-shadow: none !important; background: transparent; padding: 0; font-size: 14px; height: 100%; }
.ss-icon { color: #8a7d80; }
.ss-clear { border: 0; background: #efe6e7; color: #6f6366; width: 22px; height: 22px; border-radius: 50%; cursor: pointer; line-height: 1; }
.ss-scan { height: 46px; white-space: nowrap; }
.ss-drop { position: absolute; top: 52px; left: 0; right: 0; background: #fff; border: 1px solid #efe6e7; border-radius: 16px; box-shadow: 0 22px 50px #2a060c26; padding: 8px; z-index: 60; max-height: 420px; overflow: auto; }
.ss-head { font-size: 11px; letter-spacing: 1.2px; color: #8a7d80; font-weight: 800; padding: 6px 10px; }
.ss-item { width: 100%; display: grid; grid-template-columns: 38px 1fr auto; gap: 12px; align-items: center; padding: 9px 10px; border: 0; background: transparent; border-radius: 12px; text-align: left; cursor: pointer; font: inherit; }
.ss-item.on { background: #fbeef1; }
.ss-thumb { width: 38px; height: 38px; border-radius: 11px; background: #fbeef1; color: #9b1230; display: grid; place-items: center; font-weight: 800; }
.ss-main b { display: block; color: #24181a; font-size: 14px; } .ss-main small { display: block; color: #8a7d80; font-size: 12px; margin-top: 2px; }
.ss-main mark { background: #ffd9e0; color: #24181a; border-radius: 3px; padding: 0 1px; }
.ss-aside { text-align: right; font-weight: 800; color: #9b1230; font-size: 13px; } .ss-aside small { display: block; color: #8a7d80; font-weight: 700; font-size: 11px; }
.ss-empty { margin: 6px 10px; color: #8a7d80; font-size: 13px; }
.ss-hint { margin: 6px 0 0; padding: 8px 10px 2px; border-top: 1px solid #efe6e7; font-size: 12px; color: #8a7d80; }
</style>
