<script setup>
import { useToastFeedback } from './toastFeedback.js'
import { ref } from 'vue'
import { ShieldCheck, X, Save } from 'lucide-vue-next'
const props = defineProps({ barber:Object, api:Function })
const emit = defineEmits(['close','saved'])
const email = ref(props.barber.account?.email || '')
const password = ref('')
const enabled = ref(props.barber.account ? !!props.barber.account.barber_access_enabled && !!props.barber.active : !!props.barber.active)
const busy = ref(false)
const error = ref('')
useToastFeedback(error)
async function save() {
  if (busy.value) return
  busy.value=true;error.value=''
  try {
    await props.api('/api/admin/barbers/'+props.barber.id+'/account',{method:'PUT',body:{email:email.value.trim(),password:password.value||null,enabled:enabled.value}})
    password.value='';emit('saved')
  } catch(e) {error.value=e.message} finally {busy.value=false}
}
</script>
<template>
  <div class="modal-backdrop" @click.self="!busy && emit('close')" @keydown.esc="!busy && emit('close')">
    <section class="modal barber-account-modal" role="dialog" aria-modal="true" aria-labelledby="barber-account-title">
      <div class="modal-head"><h2 id="barber-account-title"><ShieldCheck :size="21"/> Acceso del barbero</h2><button type="button" class="icon-button" :disabled="busy" @click="emit('close')" aria-label="Cerrar"><X :size="19"/></button></div>
      <p>{{barber.name}}</p>
      <form class="barber-account-form" @submit.prevent="save">
        <label class="form-label">Correo de acceso<input v-model="email" type="email" required maxlength="191" autocomplete="off"/></label>
        <label class="form-label">{{barber.account?'Nueva contraseña (opcional)':'Contraseña inicial'}}<input v-model="password" type="password" :required="!barber.account" minlength="12" maxlength="72" autocomplete="new-password"/><small>Mínimo 12 caracteres. Si ya tiene cuenta, déjala vacía para conservarla.</small></label>
        <label class="settings-check"><input v-model="enabled" type="checkbox" :disabled="!barber.active"/> Permitir inicio de sesión</label>
        <p class="field-hint">El barbero inicia sesión en /login. Guardar el acceso revoca sus sesiones anteriores. No tiene permisos administrativos.</p>
        <button type="submit" class="gold-button" :disabled="busy"><Save :size="16"/> {{busy?'Guardando…':'Guardar acceso'}}</button>
      </form>
    </section>
  </div>
</template>
