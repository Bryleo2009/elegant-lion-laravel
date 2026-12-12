<script setup>
import { AlertCircle, CheckCircle2, X } from 'lucide-vue-next'
import { activeToast, dismissToast } from './toastFeedback.js'
</script>

<template>
  <Teleport to="body">
    <div class="toast-host">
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
