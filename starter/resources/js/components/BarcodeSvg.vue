<script setup>
import { onMounted, ref, watch } from 'vue';
import JsBarcode from 'jsbarcode';

const props = defineProps({ value: { type: String, required: true }, height: { type: Number, default: 40 }, width: { type: Number, default: 1.6 }, showText: { type: Boolean, default: true }, fontSize: { type: Number, default: 11 } });
const svg = ref(null);
const isEan13 = (v) => /^\d{13}$/.test(v) && (() => { const s = v.slice(0, 12).split('').reduce((a, d, i) => a + Number(d) * (i % 2 ? 3 : 1), 0); return (10 - (s % 10)) % 10 === Number(v[12]); })();
function draw() {
  if (!svg.value || !props.value) return;
  try {
    JsBarcode(svg.value, props.value, { format: isEan13(props.value) ? 'EAN13' : 'CODE128', height: props.height, width: props.width, displayValue: props.showText, fontSize: props.fontSize, margin: 0, textMargin: 1, background: 'transparent' });
  } catch { svg.value.innerHTML = ''; }
}
onMounted(draw);
watch(() => [props.value, props.height, props.width, props.showText], draw);
</script>
<template><svg ref="svg" class="barcode-svg" role="img" :aria-label="`Barcode ${value}`"></svg></template>
<style scoped>.barcode-svg { max-width: 100%; height: auto; display: block; margin: 0 auto; }</style>
