<script setup>
import { ref, computed, onMounted } from 'vue'
import { UserRound, ShieldCheck, CalendarDays, Clock3, ArrowRight, ArrowLeft, LogOut, MessageCircle, Ban, CheckCircle2 } from 'lucide-vue-next'

const props = defineProps({ api: {type: Function, required: true}, contactUrl: {type: String, default: ''} })
const phone = ref('')
const challenge = ref(null)
const selected = ref('')
const profile = ref(null)
const busy = ref(false)
const loading = ref(true)
const error = ref('')
const validPhone = computed(() => /^9\d{8}$/.test(phone.value))
const statusLabel = s => ({ confirmed:'Confirmada', completed:'Atendida', cancelled:'Cancelada', no_show:'No asistió' }[s] || s)
const formatDate = d => new Date(d+'T12:00:00Z').toLocaleDateString('es-PE', {day:'numeric', month:'long', year:'numeric', timeZone:'UTC'})
const helpUrl = computed(() => props.contactUrl ? props.contactUrl.split('?')[0]+'?text='+encodeURIComponent('Hola, necesito ayuda para acceder a mi perfil de Elegant Lion.') : '')

function setChallenge(value) { challenge.value = value; selected.value = '' }
function showError(e) { error.value = e.message || 'No pudimos completar la solicitud. Inténtalo nuevamente.' }

async function loadProfile(page = 1) {
  profile.value = await props.api('/api/profile?page='+page)
  setChallenge(null)
}
async function start() {
  if (!validPhone.value || busy.value) return
  busy.value = true; error.value = ''
  try {
    const result = await props.api('/api/profile/challenge', {method:'POST', body:{phone:phone.value}})
    setChallenge(result.challenge)
  } catch(e) { showError(e) } finally { busy.value = false }
}
async function verify() {
  if (!challenge.value || !selected.value || busy.value) return
  busy.value = true; error.value = ''
  try {
    await props.api('/api/profile/verify', {method:'POST', body:{challenge_id:challenge.value.id, option_id:selected.value}})
    setChallenge(null)
    await loadProfile()
  } catch(e) {
    showError(e)
    if ([403, 422, 429].includes(e.status)) setChallenge(null)
  } finally { busy.value = false }
}
async function changePage(page) {
  if (busy.value) return
  busy.value = true; error.value = ''
  try { await loadProfile(page) } catch(e) {
    if (e.status === 401) profile.value = null
    showError(e)
  } finally { busy.value = false }
}
async function logout() {
  busy.value = true; error.value = ''
  try {
    await props.api('/api/profile/logout', {method:'POST'})
    profile.value = null; phone.value = ''; setChallenge(null)
  } catch(e) { showError(e) } finally { busy.value = false }
}
onMounted(async () => {
  try {
    await loadProfile()
  } catch(e) {
    if (e.status === 401) {
      try { setChallenge((await props.api('/api/profile/challenge')).challenge) } catch(err) { showError(err) }
    } else showError(e)
  } finally { loading.value = false }
})
</script>

<template>
  <main class="profile-portal">
    <div class="profile-container">
      <div class="profile-heading">
        <div><p class="profile-overline">ELEGANT LION · CLIENTES</p><h1>Mi perfil</h1><p>Consulta tus reservas y el historial de tus visitas.</p></div>
        <a href="/" class="profile-secondary"><ArrowLeft :size="16"/> Volver a reservas</a>
      </div>
      <p v-if="error" class="profile-error" role="alert">{{error}}</p>
      <div v-if="loading" class="profile-card profile-access" role="status">Cargando tu perfil…</div>
      <section v-else-if="!profile" class="profile-card profile-access">
        <div class="profile-icon"><component :is="challenge ? ShieldCheck : UserRound" :size="27"/></div>
        <template v-if="!challenge">
          <h2>Accede con tu celular</h2>
          <p>Responde una pregunta sobre tus visitas para consultar tus citas. No necesitas contraseña.</p>
          <form @submit.prevent="start" class="profile-form">
            <label for="profile-phone">Número de celular</label>
            <div class="profile-phone"><span>+51</span><input id="profile-phone" :value="phone" @input="phone=$event.target.value.replace(/\D/g,'').slice(0,9)" type="tel" inputmode="numeric" autocomplete="tel-national" maxlength="9" placeholder="987654321" required/></div>
            <button type="submit" class="profile-primary" :disabled="busy || !validPhone">{{busy?'Verificando…':'Continuar'}} <ArrowRight :size="17"/></button>
          </form>
        </template>
        <template v-else>
          <p class="profile-overline">VERIFICACIÓN DE IDENTIDAD</p>
          <h2>{{challenge.question}}</h2>
          <p>Selecciona una alternativa. La pregunta admite una sola respuesta y vence en cinco minutos.</p>
          <form @submit.prevent="verify" class="profile-form">
            <fieldset class="profile-options" :disabled="busy">
              <legend class="profile-overline">Elige tu respuesta</legend>
              <label v-for="option in challenge.options" :key="option.id" :class="{selected:selected===option.id}">
                <input type="radio" name="profile-answer" :value="option.id" v-model="selected" required/>
                <span>{{option.label}}</span>
              </label>
            </fieldset>
            <button type="submit" class="profile-primary" :disabled="busy || !selected">{{busy?'Verificando…':'Verificar identidad'}} <ShieldCheck :size="17"/></button>
            <button type="button" class="profile-secondary" @click="setChallenge(null)" :disabled="busy">Cambiar número</button>
          </form>
        </template>
        <a v-if="helpUrl" :href="helpUrl" target="_blank" rel="noopener noreferrer" class="profile-help"><MessageCircle :size="16"/> ¿Necesitas ayuda? Contacta a la barbería</a>
      </section>
      <template v-else>
        <div class="profile-card profile-summary">
          <div><p class="profile-overline">ACCESO VERIFICADO</p><h2>Tu historial de reservas</h2><p class="profile-status" :class="{restricted:profile.booking_restricted}"><component :is="profile.booking_restricted ? Ban : CheckCircle2" :size="16"/>{{profile.booking_restricted?'Reservas mediante coordinación':'Reservas online habilitadas'}}</p></div>
          <button class="profile-secondary" @click="logout" :disabled="busy"><LogOut :size="16"/> Cerrar sesión</button>
          <p v-if="profile.booking_restricted" class="profile-restriction">Coordina tus próximas citas directamente con la barbería. <a v-if="contactUrl" :href="contactUrl" target="_blank" rel="noopener noreferrer">Contactar por WhatsApp</a></p>
        </div>
        <section class="profile-card profile-list">
          <h2><CalendarDays :size="22"/> Próximas citas</h2>
          <p v-if="!profile.upcoming.length" class="profile-empty">No tienes citas próximas.</p>
          <article v-for="a in profile.upcoming" :key="a.id" class="profile-appointment">
            <div><strong>{{a.service}}</strong><p>{{a.barber}} · {{formatDate(a.date)}} · {{a.time}}</p></div>
            <span class="profile-pill" :class="a.status">{{statusLabel(a.status)}}</span>
          </article>
        </section>
        <section class="profile-card profile-list">
          <h2><Clock3 :size="22"/> Historial de reservas</h2>
          <p v-if="!profile.history.length" class="profile-empty">Todavía no hay citas en tu historial.</p>
          <article v-for="a in profile.history" :key="a.id" class="profile-appointment">
            <div><strong>{{a.service}}</strong><p>{{a.barber}} · {{formatDate(a.date)}} · {{a.time}}</p></div>
            <span class="profile-pill" :class="a.status">{{statusLabel(a.status)}}</span>
          </article>
          <div v-if="profile.last_page>1" class="profile-pagination">
            <button class="profile-secondary" :disabled="busy || profile.page<=1" @click="changePage(profile.page-1)">Anterior</button>
            <span>Página {{profile.page}} de {{profile.last_page}}</span>
            <button class="profile-secondary" :disabled="busy || profile.page>=profile.last_page" @click="changePage(profile.page+1)">Siguiente</button>
          </div>
        </section>
      </template>
    </div>
  </main>
</template>
