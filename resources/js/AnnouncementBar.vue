<script setup>
import { ref, computed } from 'vue'
import { AlertCircle, Megaphone, Tag, X } from 'lucide-vue-next'

// Avisos de la barbería en una línea fija bajo el encabezado: sin animaciones
// ni apariciones automáticas, para que la portada no "salte" en el celular.
const props = defineProps({ announcements: { type: Array, default: () => [] } })
const STORAGE_KEY = 'el-dismissed-announcements'
const keyFor = a => JSON.stringify([a.id, a.type, a.title, a.message])

function readDismissed() {
  try { return new Set(JSON.parse(sessionStorage.getItem(STORAGE_KEY) || '[]')) }
  catch (_) { return new Set() }
}
const dismissed = ref(readDismissed())
const expanded = ref(null)
const visible = computed(() => props.announcements.filter(a => !dismissed.value.has(keyFor(a))))

function toggle(a) { expanded.value = expanded.value === keyFor(a) ? null : keyFor(a) }
function dismiss(a) {
  const next = new Set(dismissed.value)
  next.add(keyFor(a))
  dismissed.value = next
  try { sessionStorage.setItem(STORAGE_KEY, JSON.stringify([...next])) } catch (_) { /* sin almacenamiento: solo se oculta en esta vista */ }
}
const iconFor = a => a.type === 'warning' ? AlertCircle : a.type === 'promotion' ? Tag : Megaphone
</script>

<template>
  <section v-if="visible.length" class="announcement-bar" aria-label="Avisos de la barbería">
    <div v-for="a in visible" :key="keyFor(a)" class="announcement-line" :class="[a.type, { open: expanded === keyFor(a) }]">
      <component :is="iconFor(a)" :size="16" aria-hidden="true" class="announcement-icon" />
      <div class="announcement-text">
        <strong>{{ a.title }}</strong>
        <p v-if="expanded === keyFor(a)">{{ a.message }}</p>
      </div>
      <button v-if="a.message" type="button" class="announcement-more" :aria-expanded="expanded === keyFor(a)" @click="toggle(a)">{{ expanded === keyFor(a) ? 'Ver menos' : 'Ver más' }}</button>
      <button type="button" class="announcement-close" aria-label="Cerrar aviso" @click="dismiss(a)"><X :size="15" /></button>
    </div>
  </section>
</template>

<style scoped>
.announcement-bar { background: #efe6d8; border-bottom: 1px solid #e2d6c3; color: #3d3226; }
.announcement-line { display: flex; align-items: center; gap: 8px; max-width: 1400px; margin-inline: auto; min-height: 44px; padding: 0 6px 0 clamp(16px, 4vw, 64px); font-size: 13px; }
.announcement-line + .announcement-line { border-top: 1px solid #e2d6c3; }
.announcement-line.open { align-items: flex-start; padding-top: 10px; padding-bottom: 6px; }
.announcement-icon { flex: none; color: #7d5a2c; }
.announcement-line.promotion .announcement-icon { color: #356844; }
.announcement-text { flex: 1; min-width: 0; }
.announcement-text strong { display: block; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; font-weight: 700; }
.announcement-line.open .announcement-text strong { white-space: normal; }
.announcement-text p { margin: 4px 0 4px; white-space: pre-wrap; overflow-wrap: anywhere; line-height: 1.5; }
.announcement-more { flex: none; min-height: 44px; padding: 0 6px; border: 0; background: none; color: #7d5a2c; font: inherit; font-weight: 600; cursor: pointer; }
.announcement-close { flex: none; display: grid; place-items: center; width: 40px; height: 44px; border: 0; background: none; color: #5f574c; cursor: pointer; }
.announcement-line.open .announcement-more, .announcement-line.open .announcement-close { margin-top: -10px; }
</style>
