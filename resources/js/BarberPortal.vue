<script setup>
import {ref,computed,onMounted,onBeforeUnmount} from 'vue'
import {CalendarDays,Clock3,UserRound,LogOut,LockKeyhole,ArrowLeft,ArrowRight,Phone,MessageCircle,RefreshCw,Pencil,Plus,X,Save} from 'lucide-vue-next'
const props = defineProps({api:Function})
const profile=ref(null), loading=ref(true), busy=ref(false), error=ref(''), notice=ref('')
const auth=ref({email:'',password:''}), password=ref({current_password:'',password:'',password_confirmation:''})
const tab=ref('agenda'), appointments=ref([]), rules=ref([]), timeOffs=ref([])
const editingSchedule=ref(false), scheduleDraft=ref([]), scheduleLoading=ref(false), scheduleReady=ref(false)
const hours=Array.from({length:48},(_,i)=>String(Math.floor(i/2)).padStart(2,'0')+':'+(i%2?'30':'00'))
const today=()=>new Intl.DateTimeFormat('en-CA',{timeZone:'America/Lima',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date())
const date=ref(today())
const week=['Domingo','Lunes','Martes','Miércoles','Jueves','Viernes','Sábado']
const weekdays=[1,2,3,4,5,6,0]
const labels={confirmed:'Confirmada',completed:'Atendida',cancelled:'Cancelada',no_show:'No asistió'}
const money=c=>'S/ '+(Number(c)/100).toFixed(2)
const stats=computed(()=>[{label:'Citas',value:appointments.value.length},{label:'Confirmadas',value:appointments.value.filter(a=>a.status==='confirmed').length},{label:'Atendidas',value:appointments.value.filter(a=>a.status==='completed').length}])
let sequence=0,timer
function csrf(r) {if(r.csrf_token) document.querySelector('meta[name="csrf-token"]').content=r.csrf_token}
function clear() {editingSchedule.value=false;scheduleDraft.value=[];scheduleReady.value=false;sequence++;profile.value=null;appointments.value=[];rules.value=[];timeOffs.value=[];password.value={current_password:'',password:'',password_confirmation:''};auth.value.password='';tab.value='agenda'}
function failed(e) {if(e.status===401 || e.status===403)clear();error.value=e.message}
async function loadAgenda() {
  const id=++sequence
  try {const r=await props.api('/api/barber/agenda?date='+encodeURIComponent(date.value));if(id===sequence)appointments.value=r.appointments}
  catch(e){if(id===sequence){appointments.value=[];failed(e)}}
}
async function loadSchedules() {
  scheduleLoading.value=true;scheduleReady.value=false
  const current=profile.value?.id
  try{const r=await props.api('/api/barber/schedules');if(profile.value?.id===current){rules.value=r.rules;timeOffs.value=r.time_offs;scheduleReady.value=true}}
  catch(e){failed(e)}finally{scheduleLoading.value=false}
}
function beginScheduleEdit(){
  if(!scheduleReady.value||busy.value)return
  scheduleDraft.value=weekdays.map(weekday=>({weekday,blocks:(rules.value.find(r=>r.weekday===weekday)?.blocks||[]).map(b=>({...b}))}))
  editingSchedule.value=true;error.value='';notice.value=''
}
function cancelScheduleEdit(){editingSchedule.value=false;scheduleDraft.value=[]}
function addBlock(rule){
  if(rule.blocks.length<4)rule.blocks.push({opens_at:'09:00',closes_at:'18:00'})
}
async function saveSchedule(){
  if(busy.value||!editingSchedule.value)return
  busy.value=true;error.value='';notice.value=''
  try{
    const r=await props.api('/api/barber/schedules',{method:'PUT',body:{rules:scheduleDraft.value}})
    cancelScheduleEdit();await loadSchedules()
    if(profile.value)notice.value=r.message
  }catch(e){failed(e)}finally{busy.value=false}
}
async function selectTab(value){
  if(busy.value||value===tab.value)return
  if(editingSchedule.value && !window.confirm('¿Salir sin guardar los cambios de horario?'))return
  cancelScheduleEdit();tab.value=value;error.value='';notice.value=''
  if(value==='agenda')await loadAgenda();if(value==='horarios')await loadSchedules()
}
async function login(){
  busy.value=true;error.value=''
  try{const r=await props.api('/api/barber/login',{method:'POST',body:auth.value});csrf(r);profile.value=r.profile;auth.value.password='';await loadAgenda()}
  catch(e){auth.value.password='';failed(e)}finally{busy.value=false}
}
async function logout(){
  busy.value=true
  try{await props.api('/api/barber/logout',{method:'POST'});clear();error.value='';notice.value=''}catch(e){failed(e)}finally{busy.value=false}
}
async function changePassword(){
  busy.value=true;error.value='';notice.value=''
  try{const r=await props.api('/api/barber/password',{method:'PATCH',body:password.value});csrf(r);password.value={current_password:'',password:'',password_confirmation:''};notice.value='Contraseña actualizada.'}catch(e){failed(e)}finally{busy.value=false}
}
function moveDay(delta){const d=new Date(date.value+'T12:00:00Z');d.setUTCDate(d.getUTCDate()+delta);date.value=d.toISOString().slice(0,10);appointments.value=[];loadAgenda()}
onMounted(async()=>{try{profile.value=(await props.api('/api/barber/session')).profile;if(profile.value)await loadAgenda()}catch(e){failed(e)}finally{loading.value=false}timer=setInterval(async()=>{if(!profile.value)return;if(tab.value==='agenda')await loadAgenda();else {try{const r=await props.api('/api/barber/session');if(!r.profile)clear();else profile.value=r.profile}catch(e){failed(e)}}},60000)})
onBeforeUnmount(()=>{clearInterval(timer);sequence++})
</script>
<template>
  <main class="profile-portal barber-portal">
    <div class="profile-container">
      <div class="profile-heading"><div><p class="profile-overline">ELEGANT LION · PERSONAL</p><h1>Mi espacio</h1><p>Tu agenda y tus horarios de trabajo.</p></div><a href="/admin" class="profile-secondary">Administración</a></div>
      <p v-if="error" class="profile-error" role="alert">{{error}}</p>
      <p v-if="notice" class="settings-success" role="status">{{notice}}</p>
      <div v-if="loading" class="profile-card" role="status">Cargando…</div>
      <section v-else-if="!profile" class="profile-card profile-access">
        <div class="profile-icon"><LockKeyhole :size="26"/></div><h2>Acceso de barberos</h2><p>Utiliza las credenciales que te asignó la administración.</p>
        <form class="profile-form barber-login-form" @submit.prevent="login">
          <label for="barber-email">Correo electrónico</label><input id="barber-email" type="email" v-model="auth.email" required autocomplete="username"/>
          <label for="barber-password">Contraseña</label><input id="barber-password" type="password" v-model="auth.password" required autocomplete="current-password"/>
          <button type="submit" class="profile-primary" :disabled="busy">{{busy?'Ingresando…':'Iniciar sesión'}} <ArrowRight :size="17"/></button>
        </form>
      </section>
      <template v-else>
        <section class="profile-card profile-summary">
          <div class="profile-identity"><span class="profile-avatar"><img v-if="profile.photo_url" :src="profile.photo_url" alt="" @error="profile.photo_url=null"/><template v-else>{{profile.name.charAt(0).toUpperCase()}}</template></span><div class="profile-identity-copy"><p class="profile-overline">BARBERO</p><h2>{{profile.name}}</h2><p>{{profile.subtitle || 'Profesional'}}</p></div></div>
          <button type="button" class="profile-secondary" :disabled="busy" @click="logout"><LogOut :size="16"/> Salir</button>
        </section>
        <nav class="barber-portal-nav" aria-label="Mi espacio">
          <button v-for="item in [{id:'agenda',label:'Mis citas',icon:CalendarDays},{id:'horarios',label:'Mis horarios',icon:Clock3},{id:'perfil',label:'Mi perfil',icon:UserRound}]" :key="item.id" :class="{active:tab===item.id}" :aria-pressed="tab===item.id" @click="selectTab(item.id)"><component :is="item.icon" :size="18"/>{{item.label}}</button>
        </nav>
        <section v-if="tab==='agenda'" class="profile-card profile-list">
          <h2><CalendarDays :size="22"/> Mis citas</h2>
          <div class="barber-date-controls"><button type="button" class="profile-secondary" aria-label="Día anterior" @click="moveDay(-1)"><ArrowLeft :size="17"/></button><input v-model="date" type="date" aria-label="Fecha de la agenda" @change="appointments=[];loadAgenda()"/><button type="button" class="profile-secondary" aria-label="Día siguiente" @click="moveDay(1)"><ArrowRight :size="17"/></button><button type="button" class="profile-secondary" aria-label="Actualizar agenda" @click="loadAgenda"><RefreshCw :size="17"/></button></div>
          <div class="barber-portal-stats"><div v-for="s in stats" :key="s.label"><strong>{{s.value}}</strong><small>{{s.label}}</small></div></div>
          <p v-if="!appointments.length" class="profile-empty">No hay citas para esta fecha.</p>
          <article v-for="a in appointments" :key="a.id" class="profile-appointment">
            <div class="profile-appointment-main"><div class="profile-appointment-date"><Clock3 :size="19"/><strong>{{a.time}} – {{a.end_time}}</strong></div><strong>{{a.client_name}}</strong><p>{{a.service}}<span v-if="a.price_cents!=null"> · {{money(a.price_cents)}}</span></p><div class="barber-contact-links"><a :href="'tel:'+a.phone"><Phone :size="14"/> {{a.phone}}</a><a :href="'https://wa.me/51'+a.phone" target="_blank" rel="noopener noreferrer"><MessageCircle :size="14"/> WhatsApp</a></div></div>
            <span class="profile-pill" :class="a.status">{{labels[a.status]||a.status}}</span>
          </article>
        </section>
        <section v-else-if="tab==='horarios'" class="profile-card profile-list">
          <div class="barber-schedule-heading"><h2><Clock3 :size="22"/> Mis horarios</h2><button v-if="!editingSchedule" type="button" class="profile-secondary" :disabled="busy||!scheduleReady" @click="beginScheduleEdit"><Pencil :size="15"/> Editar</button></div>
          <p>Configura tus días y bloques de atención. Los cambios solo afectan nuevas reservas; respeta las citas ya confirmadas.</p>
          <p v-if="scheduleLoading" role="status">Cargando horarios…</p>
          <template v-else-if="scheduleReady">
            <form v-if="editingSchedule" class="barber-schedule-form" @submit.prevent="saveSchedule">
              <fieldset v-for="rule in scheduleDraft" :key="rule.weekday" class="barber-schedule-day" :disabled="busy">
                <legend>{{week[rule.weekday]}}</legend>
                <small v-if="!rule.blocks.length">Sin atención</small>
                <div v-for="(block,i) in rule.blocks" :key="i" class="barber-schedule-block">
                  <label>Desde<select v-model="block.opens_at" required><option v-for="h in hours" :key="h" :value="h">{{h}}</option></select></label>
                  <label>Hasta<select v-model="block.closes_at" required><option v-for="h in hours" :key="h" :value="h">{{h}}</option></select></label>
                  <button type="button" class="profile-secondary barber-remove-block" @click="rule.blocks.splice(i,1)" :aria-label="'Quitar bloque de '+week[rule.weekday]"><X :size="16"/></button>
                </div>
                <button v-if="rule.blocks.length<4" type="button" class="barber-add-block" @click="addBlock(rule)"><Plus :size="15"/> {{rule.blocks.length?'Agregar bloque':'Habilitar día'}}</button>
              </fieldset>
              <div class="barber-schedule-buttons"><button type="submit" class="profile-primary" :disabled="busy"><Save :size="16"/> {{busy?'Guardando…':'Guardar horarios'}}</button><button type="button" class="profile-secondary" :disabled="busy" @click="cancelScheduleEdit">Cancelar</button></div>
            </form>
            <div v-else v-for="day in weekdays" :key="day" class="barber-week-row"><strong>{{week[day]}}</strong><div><template v-if="rules.find(r=>r.weekday===day)?.blocks.length"><span v-for="b in rules.find(r=>r.weekday===day).blocks" :key="b.opens_at">{{b.opens_at}} – {{b.closes_at}}</span></template><small v-else>Sin atención</small></div></div>
          </template>
          <h2>Ausencias programadas</h2><p v-if="!timeOffs.length">No tienes ausencias próximas.</p><div v-for="t in timeOffs" :key="t.id" class="barber-week-row"><strong>{{String(t.day).slice(0,10)}}<template v-if="t.ends_on && t.ends_on!==t.day"> al {{String(t.ends_on).slice(0,10)}}</template></strong><small>{{t.reason||'Ausencia'}}</small></div>
        </section>
        <section v-else class="profile-card profile-list">
          <h2><UserRound :size="22"/> Mi perfil</h2><p>{{profile.email}}</p>
          <h3>Cambiar contraseña</h3>
          <form class="profile-form barber-login-form" @submit.prevent="changePassword">
            <label for="barber-current-password">Contraseña actual</label><input id="barber-current-password" v-model="password.current_password" type="password" required autocomplete="current-password"/>
            <label for="barber-new-password">Nueva contraseña</label><input id="barber-new-password" v-model="password.password" type="password" required minlength="12" maxlength="72" autocomplete="new-password"/>
            <label for="barber-confirm-password">Confirmar contraseña</label><input id="barber-confirm-password" v-model="password.password_confirmation" type="password" required minlength="12" maxlength="72" autocomplete="new-password"/>
            <button class="profile-primary" type="submit" :disabled="busy">Guardar contraseña</button>
          </form>
        </section>
      </template>
    </div>
  </main>
</template>
