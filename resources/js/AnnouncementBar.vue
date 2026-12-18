<script setup>
import { AlertCircle, Megaphone, Tag } from 'lucide-vue-next'

// Avisos de la barbería siempre completos y fijos (sin animaciones ni cierre),
// para que ningún cliente los pase por alto.
// variant "hero": tarjeta destacada en la portada · "bar": franja en la reserva.
defineProps({
  announcements: { type: Array, default: () => [] },
  variant: { type: String, default: 'bar' },
})
const keyFor = a => JSON.stringify([a.id, a.type, a.title, a.message])
const iconFor = a => a.type === 'warning' ? AlertCircle : a.type === 'promotion' ? Tag : Megaphone
</script>

<template>
  <section v-if="announcements.length" class="announcements" :class="`announcements-${variant}`" aria-label="Avisos de la barbería">
    <article v-for="a in announcements" :key="keyFor(a)" class="announcement" :class="a.type" :role="a.type === 'warning' ? 'alert' : 'status'">
      <span class="announcement-icon"><component :is="iconFor(a)" :size="variant === 'hero' ? 20 : 16" aria-hidden="true" /></span>
      <div class="announcement-text">
        <p v-if="variant === 'hero'" class="announcement-label">Aviso importante</p>
        <strong>{{ a.title }}</strong>
        <p v-if="a.message" class="announcement-message">{{ a.message }}</p>
      </div>
    </article>
  </section>
</template>

<style scoped>
.announcements { display: flex; flex-direction: column; }
.announcement { display: flex; align-items: flex-start; gap: 12px; }
.announcement-icon { flex: none; display: grid; place-items: center; color: #d8bf98; }
.announcement-text { flex: 1; min-width: 0; }
.announcement-text strong { display: block; color: #fff; font-weight: 700; }
.announcement-message { margin: 4px 0 0; color: #e8e2d8; white-space: pre-wrap; overflow-wrap: anywhere; line-height: 1.55; }

.announcements-hero { gap: 10px; width: 100%; }
.announcements-hero .announcement { padding: 16px 16px 16px 14px; border: 1.5px solid #c9a46b; border-radius: 16px; background: linear-gradient(135deg, rgba(201, 164, 107, .2), rgba(201, 164, 107, .08)); box-shadow: 0 0 15px rgba(216, 191, 152, .15); text-align: left; }
.announcements-hero .announcement-icon { width: 40px; height: 40px; border-radius: 50%; background: #c9a46b; color: #15110b; }
.announcement-label { margin: 0 0 2px; color: #d8bf98; font-size: 11px; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; }
.announcements-hero strong { font-size: 16px; }
.announcements-hero .announcement-message { font-size: 14px; }

.announcements-bar { background: #17140f; border-bottom: 1px solid #c9a46b; }
.announcements-bar .announcement { max-width: 1400px; margin-inline: auto; padding: 12px clamp(16px, 4vw, 64px); font-size: 13px; }
.announcements-bar .announcement + .announcement { border-top: 1px solid #2e2820; }
.announcements-bar .announcement-icon { margin-top: 2px; }
.announcements-bar .announcement-message { font-size: 13px; }
</style>
