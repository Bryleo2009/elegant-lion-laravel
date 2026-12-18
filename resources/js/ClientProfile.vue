<script setup>
import { useToastFeedback } from './toastFeedback.js'
import { ref, computed, onMounted } from 'vue'
import { UserRound, ShieldCheck, CalendarDays, Clock3, ArrowRight, ArrowLeft, LogOut, MessageCircle, Ban, CheckCircle2, Pencil, Save, X } from 'lucide-vue-next'

const props = defineProps({ api: {type: Function, required: true}, contactUrl: {type: String, default: ''} })
const phone = ref('')
const challenge = ref(null)
const selected = ref('')
const profile = ref(null)
const busy = ref(false)
const loading = ref(true)
const error = ref('')
const editingName = ref(false)
const nameDraft = ref('')
const nameNotice = ref('')
useToastFeedback(error, nameNotice)
const normalizedName = computed(() => nameDraft.value.trim().replace(/\s+/g, ' '))
const validName = computed(() => normalizedName.value.length >= 3 && normalizedName.value.length <= 120 && normalizedName.value !== profile.value?.name)
const validPhone = computed(() => /^9\d{8}$/.test(phone.value))
const statusLabel = s => ({ confirmed:'Confirmada', completed:'Atendida', cancelled:'Cancelada', no_show:'No asistió' }[s] || s)
const formatDate = d => new Date(d+'T12:00:00Z').toLocaleDateString('es-PE', {day:'numeric', month:'long', year:'numeric', timeZone:'UTC'})
function dateParts(d) {
  const dt = new Date(d+'T12:00:00Z'), o = { timeZone:'UTC' }
  return { day: dt.getUTCDate(), weekday: dt.toLocaleDateString('es-PE', {...o, weekday:'short'}).replace('.', ''), month: dt.toLocaleDateString('es-PE', {...o, month:'short'}).replace('.', '') + (dt.getUTCFullYear() !== new Date().getFullYear() ? ' ' + String(dt.getUTCFullYear()).slice(2) : '') }
}
const helpUrl = computed(() => props.contactUrl ? props.contactUrl.split('?')[0]+'?text='+encodeURIComponent('Hola, necesito ayuda para acceder a mi perfil de Elegant Lion.') : '')

function beginEditName() {
  nameDraft.value = profile.value?.name || ''
  editingName.value = true
  nameNotice.value = ''
  error.value = ''
}
function cancelEditName() {
  editingName.value = false
  nameDraft.value = ''
}
async function saveName() {
  if (!validName.value || busy.value) return
  busy.value = true; error.value = ''; nameNotice.value = ''
  try {
    const result = await props.api('/api/profile/name', {method:'PATCH', body:{name:normalizedName.value}})
    profile.value.name = result.name
    cancelEditName()
    nameNotice.value = 'Nombre actualizado correctamente.'
  } catch(e) {
    if (e.status === 401) { profile.value = null; cancelEditName() }
    showError(e)
  } finally { busy.value = false }
}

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
    profile.value = null; phone.value = ''; setChallenge(null); cancelEditName(); nameNotice.value = ''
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
        <div><h1>Mis Cortes</h1><p>Consulta tus citas e historial ingresando tu número de celular.</p></div>
      </div>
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
          <div class="profile-identity">
            <div class="profile-avatar" aria-hidden="true">{{profile.name?.trim().charAt(0).toUpperCase() || 'E'}}</div>
            <div class="profile-identity-copy">
              <p class="profile-overline">ACCESO VERIFICADO</p>
              <h2>{{profile.name}}</h2>
              <p class="profile-status" :class="{restricted:profile.booking_restricted}"><component :is="profile.booking_restricted ? Ban : CheckCircle2" :size="16"/>{{profile.booking_restricted?'Reservas mediante coordinación':'Reservas online habilitadas'}}</p>
            </div>
          </div>
          <div class="profile-account-actions">
            <button v-if="!editingName" type="button" class="profile-secondary" @click="beginEditName" :disabled="busy"><Pencil :size="15"/> Editar nombre</button>
            <button type="button" class="profile-secondary" @click="logout" :disabled="busy"><LogOut :size="16"/> Cerrar sesión</button>
          </div>
          <form v-if="editingName" class="profile-name-form" @submit.prevent="saveName">
            <label for="profile-name">Nombre registrado</label>
            <input id="profile-name" v-model="nameDraft" type="text" autocomplete="name" minlength="3" maxlength="120" required :disabled="busy"/>
            <p>Actualiza tu nombre y apellido. Tu número de celular no cambia.</p>
            <div class="profile-account-actions">
              <button type="submit" class="profile-primary" :disabled="busy || !validName"><Save :size="16"/> {{busy?'Guardando…':'Guardar cambios'}}</button>
              <button type="button" class="profile-secondary" @click="cancelEditName" :disabled="busy"><X :size="16"/> Cancelar</button>
            </div>
          </form>
          <p v-if="profile.booking_restricted" class="profile-restriction">Coordina tus próximas citas directamente con la barbería. <a v-if="contactUrl" :href="contactUrl" target="_blank" rel="noopener noreferrer">Contactar por WhatsApp</a></p>
        </div>
        <section class="profile-card profile-list">
          <h2><CalendarDays :size="22"/> Próximas citas</h2>
          <p v-if="!profile.upcoming.length" class="profile-empty">No tienes citas próximas.</p>
          <article v-for="a in profile.upcoming" :key="a.id" class="club-appt" :class="a.status">
            <div class="club-appt-date" :aria-label="formatDate(a.date)"><small>{{dateParts(a.date).weekday}}</small><strong>{{dateParts(a.date).day}}</strong><small>{{dateParts(a.date).month}}</small></div>
            <div class="club-appt-body">
              <div class="club-appt-top"><strong class="club-appt-service">{{a.service}}</strong><span class="profile-pill" :class="a.status">{{statusLabel(a.status)}}</span></div>
              <p class="club-appt-meta"><span><Clock3 :size="13" aria-hidden="true"/><time :datetime="a.date+'T'+a.time">{{a.time}}</time></span><span><UserRound :size="13" aria-hidden="true"/>{{a.barber}}</span></p>
              <p v-if="a.price_cents!=null" class="club-appt-price">S/ {{(Number(a.price_cents)/100).toFixed(2)}}</p>
            </div>
          </article>
        </section>
        <section class="profile-card profile-list">
          <h2><Clock3 :size="22"/> Historial de reservas</h2>
          <p v-if="!profile.history.length" class="profile-empty">Todavía no hay citas en tu historial.</p>
          <article v-for="a in profile.history" :key="a.id" class="club-appt" :class="a.status">
            <div class="club-appt-date" :aria-label="formatDate(a.date)"><small>{{dateParts(a.date).weekday}}</small><strong>{{dateParts(a.date).day}}</strong><small>{{dateParts(a.date).month}}</small></div>
            <div class="club-appt-body">
              <div class="club-appt-top"><strong class="club-appt-service">{{a.service}}</strong><span class="profile-pill" :class="a.status">{{statusLabel(a.status)}}</span></div>
              <p class="club-appt-meta"><span><Clock3 :size="13" aria-hidden="true"/><time :datetime="a.date+'T'+a.time">{{a.time}}</time></span><span><UserRound :size="13" aria-hidden="true"/>{{a.barber}}</span></p>
              <p v-if="a.price_cents!=null" class="club-appt-price">S/ {{(Number(a.price_cents)/100).toFixed(2)}}</p>
            </div>
          </article>
          <div v-if="profile.total>0" class="profile-history-footer">
            <p class="profile-history-count">Mostrando {{profile.from}}–{{profile.to}} de {{profile.total}} reservas</p>
            <nav v-if="profile.last_page>1" class="profile-pagination" aria-label="Paginación del historial">
              <button class="profile-secondary" :disabled="busy || profile.page<=1" @click="changePage(profile.page-1)"><ArrowLeft :size="15"/> Anterior</button>
              <span>Página {{profile.page}} de {{profile.last_page}}</span>
              <button class="profile-secondary" :disabled="busy || profile.page>=profile.last_page" @click="changePage(profile.page+1)">Siguiente <ArrowRight :size="15"/></button>
            </nav>
          </div>
        </section>
      </template>
    </div>
  </main>
</template>
