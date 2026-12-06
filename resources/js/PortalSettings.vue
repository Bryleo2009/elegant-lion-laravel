<script setup>
import { ref, computed, onMounted } from 'vue'
import { Megaphone, Tag, Pencil, Trash2, Plus, Save, X, CalendarDays } from 'lucide-vue-next'
const props = defineProps({ mode:String, api:Function, services:Array, today:String })
const isNotice = computed(() => props.mode === 'avisos')
const endpoint = computed(() => '/api/admin/'+(isNotice.value?'announcements':'temporary-prices'))
const items = ref([])
const editing = ref(null)
const busy = ref(false)
const error = ref('')
const message = ref('')
const form = ref({})
const money = cents => 'S/ '+(Number(cents)/100).toFixed(2)
const types = {info:'Informativo',warning:'Importante',promotion:'Promoción'}
const today = computed(() => props.today || new Intl.DateTimeFormat('en-CA',{timeZone:'America/Lima',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date()))
function reset() {
  editing.value = null
  form.value = {title:'',message:'',type:'info',service_id:props.services?.[0]?.id || '',price:'',starts_on:today.value,ends_on:today.value,active:true}
}
function state(item) {
  return !Number(item.active)?'Desactivado':item.ends_on<today.value?'Finalizado':item.starts_on>today.value?'Programado':'Vigente'
}
function edit(item) {
  editing.value = item.id
  form.value = {...item,active:!!Number(item.active),price:(Number(item.price_cents||0)/100).toFixed(2)}
  error.value=''; message.value=''
}
async function load() {
  items.value = (await props.api(endpoint.value)).items
}
async function save() {
  if (busy.value) return
  busy.value=true;error.value='';message.value=''
  try {
    const {starts_on,ends_on,active,title,message:body,type,service_id,price} = form.value
    const payload = isNotice.value ? {starts_on,ends_on,active,title,message:body,type}
      : {starts_on,ends_on,active,service_id,price_cents:Math.round(Number(price)*100)}
    await props.api(endpoint.value+(editing.value?'/'+editing.value:''),{method:editing.value?'PATCH':'POST',body:payload})
    reset(); await load(); message.value='Configuración guardada.'
  } catch(e) { error.value=e.message } finally {busy.value=false}
}
async function remove(item) {
  if (busy.value || !window.confirm('¿Eliminar esta configuración?')) return
  busy.value=true;error.value='';message.value=''
  try {
    await props.api(endpoint.value+'/'+item.id,{method:'DELETE'})
    if (editing.value===item.id) reset()
    await load(); message.value='Configuración eliminada.'
  } catch(e) { error.value=e.message } finally {busy.value=false}
}
onMounted(async () => {reset(); busy.value=true;try {await load()} catch(e){error.value=e.message} finally {busy.value=false}})
</script>
<template>
  <div class="panel-head"><div><span class="overline">CONFIGURACIÓN</span><h2>{{isNotice?'Avisos':'Precios temporales'}}</h2><p class="section-description">{{isNotice?'Publica mensajes durante un rango de fechas.':'Define precios especiales según la fecha de la cita.'}}</p></div><span class="counter">{{items.length}} registros</span></div>
  <p v-if="error" role="alert" class="settings-error">{{error}}</p>
  <p v-if="message" role="status" class="settings-success">{{message}}</p>
  <div class="settings-list">
    <article v-for="item in items" :key="item.id" class="settings-item">
      <div class="settings-item-copy">
        <div class="settings-item-heading"><strong>{{isNotice?item.title:item.service_name}}</strong><span class="settings-state" :class="{'current':state(item)==='Vigente'}">{{state(item)}}</span></div>
        <p v-if="isNotice" class="settings-message">{{item.message}}</p>
        <p v-else class="settings-price"><strong>{{money(item.price_cents)}}</strong> <small>Base: {{money(item.base_price_cents)}}</small></p>
        <small class="settings-dates"><CalendarDays :size="14"/>{{item.starts_on}} al {{item.ends_on}}<template v-if="isNotice"> · {{types[item.type]}}</template></small>
      </div>
      <div class="settings-actions"><button class="icon-button" type="button" @click="edit(item)" :disabled="busy" aria-label="Editar"><Pencil :size="16"/></button><button class="icon-button delete-button" type="button" @click="remove(item)" :disabled="busy" aria-label="Eliminar"><Trash2 :size="16"/></button></div>
    </article>
    <div v-if="!items.length && !busy" class="quiet-empty">Todavía no hay configuraciones.</div>
  </div>
  <div class="divider"></div>
  <h3 class="subheading">{{editing?'Editar configuración':isNotice?'Nuevo aviso':'Nuevo precio temporal'}}</h3>
  <form class="settings-form" @submit.prevent="save">
    <template v-if="isNotice">
      <label class="form-label">Título<input v-model="form.title" required maxlength="120" placeholder="Horario especial por fiestas"/></label>
      <label class="form-label">Tipo<select v-model="form.type"><option v-for="(label,key) in types" :key="key" :value="key">{{label}}</option></select></label>
      <label class="form-label settings-full">Mensaje<textarea v-model="form.message" required maxlength="1000" rows="3" placeholder="Escribe el aviso para tus clientes…"/></label>
    </template>
    <template v-else>
      <label class="form-label">Servicio<select v-model="form.service_id" required :disabled="!!editing"><option disabled value="">Selecciona servicio</option><option v-for="s in services" :key="s.id" :value="s.id">{{s.name}} · {{money(s.price_cents)}}</option></select></label>
      <label class="form-label">Precio temporal (S/)<input v-model="form.price" required type="number" min="0" max="999999.99" step="0.01" placeholder="35.00"/></label>
    </template>
    <label class="form-label">Desde<input v-model="form.starts_on" type="date" required @change="form.ends_on && form.ends_on<form.starts_on && (form.ends_on=form.starts_on)"/></label>
    <label class="form-label">Hasta<input v-model="form.ends_on" type="date" :min="form.starts_on" required/></label>
    <label class="settings-check settings-full"><input type="checkbox" v-model="form.active"/> Habilitado</label>
    <p class="field-hint settings-full">{{isNotice?'Visible automáticamente durante las fechas seleccionadas (ambas incluidas).':'Si eliges la misma fecha en ambos campos, aplica solo ese día. No se permiten rangos activos superpuestos para un mismo servicio. Las reservas anteriores conservan el precio acordado.'}}</p>
    <div class="settings-actions settings-full"><button class="gold-button" type="submit" :disabled="busy"><component :is="editing?Save:Plus" :size="16"/> {{busy?'Guardando…':editing?'Guardar cambios':'Crear'}}</button><button v-if="editing" class="secondary-button" type="button" @click="reset" :disabled="busy"><X :size="16"/> Cancelar</button></div>
  </form>
</template>
