<script setup>
import { shallowRef, watch, onBeforeUnmount } from 'vue'
import { AlertCircle, CheckCircle2, Megaphone, Tag, X } from 'lucide-vue-next'
import { activeToast, dismissToast, TOAST_DURATION } from './toastFeedback.js'

const props = defineProps({ announcements: { type: Array, default: () => [] } })
const announcement = shallowRef(null)
const seen = new Set()
let queue = []
let announcementTimer
const keyFor = a => JSON.stringify([a.id, a.type, a.title, a.message])

function nextAnnouncement() {
  clearTimeout(announcementTimer)
  announcementTimer = undefined
  announcement.value = queue.shift() || null
  if (announcement.value) {
    seen.add(keyFor(announcement.value))
    announcementTimer = setTimeout(nextAnnouncement, TOAST_DURATION)
  }
}

watch(() => props.announcements, items => {
  const keys = new Set(items.map(keyFor))
  queue = items.filter(a => !seen.has(keyFor(a)))
  if (announcement.value && !keys.has(keyFor(announcement.value))) nextAnnouncement()
  else if (!announcement.value && queue.length) nextAnnouncement()
}, { immediate: true })

onBeforeUnmount(() => clearTimeout(announcementTimer))
</script>

<template>
  <Teleport to="body">
    <div class="toast-host">
      <Transition name="toast">
        <div v-if="announcement" :key="keyFor(announcement)" class="operation-toast announcement-toast" :class="announcement.type">
          <component :is="announcement.type === 'warning' ? AlertCircle : announcement.type === 'promotion' ? Tag : Megaphone" :size="20" aria-hidden="true" />
          <div class="announcement-copy" :role="announcement.type === 'warning' ? 'alert' : 'status'">
            <strong>{{ announcement.title }}</strong>
            <p>{{ announcement.message }}</p>
          </div>
          <button type="button" aria-label="Cerrar aviso de la barbería" @click="nextAnnouncement"><X :size="17" /></button>
        </div>
      </Transition>
      <Transition name="toast">
        <div v-if="activeToast" class="operation-toast" :class="activeToast.type">
          <component :is="activeToast.type === 'error' ? AlertCircle : CheckCircle2" :size="20" aria-hidden="true" />
          <span :key="activeToast.id" :role="activeToast.type === 'error' ? 'alert' : 'status'">{{ activeToast.message }}</span>
          <button type="button" aria-label="Cerrar aviso" @click="dismissToast"><X :size="17" /></button>
        </div>
      </Transition>
    </div>
  </Teleport>
</template>

<style scoped>
.toast-host {
  position: fixed;
  right: max(16px, env(safe-area-inset-right, 0px));
  bottom: max(16px, env(safe-area-inset-bottom, 0px));
  width: min(360px, calc(100% - 32px));
  z-index: 120;
  display: flex;
  flex-direction: column;
  gap: 8px;
  pointer-events: none;
}
.operation-toast {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 14px 14px 14px 16px;
  border: 1px solid #3f6a4c;
  border-radius: 12px;
  background: #1f3326;
  color: #d9efe0;
  box-shadow: 0 12px 32px #0005;
  font-size: 14px;
  line-height: 1.45;
  pointer-events: auto;
}
.operation-toast.error { background: #3a211f; border-color: #8f5148; color: #ffe3de; }
.announcement-toast { background: #f8f5ef; color: #59452e; border-color: #d8c7ad; border-left: 3px solid #a88659; }
.announcement-toast.warning { background: #fcf1e6; border-left-color: #b97830; }
.announcement-toast.promotion { background: #e8f2e9; color: #356844; border-color: #bed4c3; border-left-color: #548463; }
.announcement-copy { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.announcement-copy strong { display: block; font-size: 14px; }
.announcement-copy p { margin: 4px 0 0; font-size: 13px; white-space: pre-wrap; max-height: 45vh; overflow-y: auto; }
.operation-toast > svg { flex: none; margin-top: 2px; }
.operation-toast span { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.operation-toast button {
  flex: none; display: grid; place-items: center; padding: 4px;
  border: 0; background: transparent; color: inherit; cursor: pointer;
}
.toast-enter-active, .toast-leave-active { transition: opacity .18s ease, transform .18s ease; }
.toast-enter-from, .toast-leave-to { opacity: 0; transform: translateY(8px); }
@media (prefers-reduced-motion: reduce) {
  .toast-enter-active, .toast-leave-active { transition: none; }
}
</style>
