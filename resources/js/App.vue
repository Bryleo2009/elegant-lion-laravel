<script setup>
import { useToastFeedback } from './toastFeedback.js'
import ToastNotice from './ToastNotice.vue'
import AnnouncementBar from './AnnouncementBar.vue'
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { ArrowRight, ArrowLeft, ArrowUpRight, Check, CheckCircle2, CalendarDays, CalendarOff, Clock3, UserRound, UsersRound, Scissors, ShieldCheck, Lock, Menu, X, LogOut, Plus, ChevronLeft, ChevronRight, Ban, ListFilter, Settings2, Phone, MessageCircle, Download, Trash2, Crown, AlertCircle, Pencil, Save, ClipboardCheck, Wifi, Upload, ImagePlus, Power, Megaphone, Tag } from 'lucide-vue-next'
import ClientProfile from './ClientProfile.vue'
import PortalSettings from './PortalSettings.vue'
import BarberPortal from './BarberPortal.vue'
import BarberAccount from './BarberAccount.vue'
import {optimizeBarberPhoto, formatPhotoBytes} from './barber-photo.js'
import { normalizePhone, validateBookingContact } from './bookingValidation.js'
import { appointmentDisplayState, sortAppointmentsForDisplay, timeKeyInZone, whatsappContactUrl } from './appointmentPresentation.js'

// URL pública: Vue no debe convertir la imagen en una importación de Vite.
const logoUrl = '/logo.png'
const isLogin = /^\/login\/?$/.test(window.location.pathname)
const isAdmin = window.location.pathname.startsWith('/admin')
const isBarber = /^\/barbero\/?$/.test(window.location.pathname)
const isProfile = /^\/perfil\/?$/.test(window.location.pathname)
const user = ref(null)
const loading = ref(false)
const busy = ref(false)
const message = ref('')
const error = ref('')
useToastFeedback(error, message)
const setup = ref({ barbers: [], services: [], today: '', days_ahead: 60 })
const step = ref(1)
const barberId = ref(null)
const serviceId = ref(null)
const date = ref('')
const time = ref('')
const times = ref([])
const loadingTimes = ref(false)
const availabilityPreview = ref({})
const previewLoaded = ref(false)
const alternativeLoading = ref(false)
const name = ref('')
const phone = ref('')
const clientLookupState = ref('idle')
const clientLookupError = ref('')
const restrictionContactUrl = computed(() => {
  const number = String(setup.value.booking_contact_whatsapp || '').replace(/\D/g, '')
  return number ? `https://wa.me/${number}?text=${encodeURIComponent('Hola, quisiera coordinar una reserva en Elegant Lion.')}` : ''
})
const contactTouched = ref({ name: false, phone: false })
const contactSubmitted = ref(false)
const bookingId = ref(crypto.randomUUID())
const booked = ref(null)
const auth = ref({ email: '', password: '' })
const activeTab = ref('agenda')
const adminDate = ref('')
const agendaBarberId = ref('')
const appointments = ref([])
const adminNowKey = ref(timeKeyInZone())
const stats = ref({total: 0, confirmed: 0, completed: 0, no_show: 0})
const barbers = ref([])
const services = ref([])
const clients = ref([])
const clientsLoading = ref(false)
let clientRequestSequence = 0
const clientSearch = ref('')
const restrictionHistory = ref(null)
const newClient = ref({name: '', phone: '', notes: ''})
const newBarber = ref({name: '', subtitle: '', photo: null})
const editingBarber = ref(null)
const accountBarber = ref(null)
const barberPhotoInput = ref(null)
const barberPhotoAccept = 'image/jpeg,image/png,image/webp'
const barberPhotoPreview = ref('')
const barberPhotoError = ref('')
const barberPhotoLimits = ref(null)
const barberPhotoProcessing = ref(false)
const barberPhotoOriginal = ref(null)
let barberPhotoSequence = 0
const barberPhotoAvailable = computed(() => !!barberPhotoLimits.value?.enabled && barberPhotoLimits.value.max_bytes >= 1024)
const barberPhotoLimitText = computed(() => barberPhotoAvailable.value ? formatPhotoBytes(barberPhotoLimits.value.max_bytes) : '')
const barberPhotoUrl = computed(() => barberPhotoPreview.value || (!newBarber.value.remove_photo ? editingBarber.value?.photo_url : '') || '')
const barberPhotoSize = computed(() => {
  const size = newBarber.value.photo?.size || 0
  return size >= 1024 * 1024 ? (size / (1024 * 1024)).toFixed(1) + ' MB' : Math.max(1, Math.round(size / 1024)) + ' KB'
})
const newService = ref({name: '', duration_minutes: 30, price: ''})
const scheduleBarber = ref(null)
const rules = ref([])
const scheduleBookingDays = ref(3)
const timeOffs = ref([])
const offDay = ref('')
const offEnd = ref('')
const offReason = ref('')
const installPrompt = ref(null)
const canInstallApp = ref(false)
const isIosDevice = /iphone|ipad|ipod/i.test(window.navigator.userAgent)
const showManual = ref(false)
const manual = ref({barber_id: null, service_id: null, date: '', time: '', client_name: '', phone: '', notes: ''})
const manualSlots = ref([])
const bookingQuote = ref(null)
const manualQuote = ref(null)
const announcements = ref([])
const quoteReady = computed(() => bookingQuote.value !== null && !loadingTimes.value)
let manualQuoteSequence = 0
let announcementsTimer = null
const weekNames = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado']
const tabs = [
  {id:'agenda', label:'Agenda', icon:CalendarDays},
  {id:'horarios', label:'Horarios', icon:Clock3},
  {id:'equipo', label:'Barberos', icon:Scissors},
  {id:'clientes', label:'Clientes', icon:UsersRound},
  {id:'servicios', label:'Servicios', icon:Settings2},
  {id:'avisos', label:'Avisos', icon:Megaphone},
  {id:'precios', label:'Precios', icon:Tag},
]

function statusLabel(s) { return ({confirmed:'Confirmada',completed:'Atendida',cancelled:'Cancelada',no_show:'No asistió'})[s] || s }
function money(cents) { return 'S/ ' + (Number(cents || 0) / 100).toFixed(2) }
function localDateAdd(iso, days) {
  if (!iso) return ''
  const d = new Date(`${iso}T12:00:00Z`)
  d.setUTCDate(d.getUTCDate() + days)
  return d.toISOString().slice(0,10)
}
function dateLabel(d) {
  if (!d) return ''
  const parts = new Date(`${d}T12:00:00Z`).toLocaleDateString('es-PE', { day: 'numeric', month: 'long', timeZone:'UTC' })
  return parts
}
function weekDay(d) { return new Date(`${d}T12:00:00Z`).toLocaleDateString('es-PE', {weekday:'short', timeZone:'UTC'}).replace('.','') }
const selectedBarber = computed(() => setup.value.barbers.find(b => b.id === barberId.value))
const selectedService = computed(() => setup.value.services.find(s => s.id === serviceId.value))
const selectedBookingDays = computed(() => Math.max(1, Number(selectedBarber.value?.booking_days_ahead || setup.value.days_ahead || 3)))
const bookingMaxDate = computed(() => localDateAdd(setup.value.today, selectedBookingDays.value - 1))
const nextDays = computed(() => Array.from({length:selectedBookingDays.value}, (_,i)=>localDateAdd(setup.value.today,i)))
const previewDays = computed(() => Math.min(3, Math.max(1, ...setup.value.barbers.map(b => Number(b.booking_days_ahead || setup.value.days_ahead || 3)))))
const previewDates = computed(() => Array.from({length:previewDays.value}, (_,i)=>localDateAdd(setup.value.today,i)))
const alternativeBarbers = computed(() => setup.value.barbers
  .filter(b => b.id !== barberId.value)
  .map(b => ({...b, slots: availabilityPreview.value[date.value]?.[b.id] || []}))
  .filter(b => b.slots.length > 0))
function noPreviewSlots(barber) {
  return previewLoaded.value && previewDates.value.every(day => !(availabilityPreview.value[day]?.[barber.id] || []).length)
}
function dayWithoutSlots(day) {
  return !!availabilityPreview.value[day] && !(availabilityPreview.value[day]?.[barberId.value] || []).length
}
const contactErrors = computed(() => validateBookingContact({ name: name.value, phone: phone.value, existingClient: clientLookupState.value === 'found' }))
const visibleContactErrors = computed(() => ({
  name: (contactTouched.value.name || contactSubmitted.value) ? contactErrors.value.name : '',
  phone: (contactTouched.value.phone || contactSubmitted.value) ? contactErrors.value.phone : '',
}))
const canBook = computed(() => quoteReady.value && barberId.value && serviceId.value && date.value && time.value
  && ['found', 'new'].includes(clientLookupState.value)
  && !contactErrors.value.name && !contactErrors.value.phone)
const validClientPhone = computed(() => /^9\d{8}$/.test(normalizePhone(phone.value)))
const contactReadyToSubmit = computed(() => quoteReady.value && !busy.value
  && (!validClientPhone.value || ['found', 'new'].includes(clientLookupState.value)))
const activeBarbers = computed(() => barbers.value.filter(barber => barber.active))
const displayedAppointments = computed(() => sortAppointmentsForDisplay(appointments.value, adminNowKey.value))
const manualBookingMaxDate = computed(() => {
  const barber = barbers.value.find(item => item.id === manual.value.barber_id)
  return localDateAdd(setup.value.today, Math.max(1, Number(barber?.booking_days_ahead || 3)) - 1)
})

async function api(path, options = {}) {
  const token = document.querySelector('meta[name="csrf-token"]')?.content || ''
  const response = await fetch(path, {
    credentials: 'same-origin',
    headers: { 'Accept': 'application/json', ...(options.body instanceof FormData ? {} : {'Content-Type': 'application/json'}), 'X-CSRF-TOKEN': token },
    ...options,
    body: options.body instanceof FormData ? options.body : options.body ? JSON.stringify(options.body) : undefined,
  })
  let data = {}
  try { data = await response.json() } catch (_) {}
  if (!response.ok) {
    const violations = data.errors ? Object.values(data.errors).flat().join(' ') : null
    const err = new Error(response.status === 413 ? 'El archivo supera el límite de carga del servidor. Intenta con una imagen más pequeña.' : violations || data.message || `Error HTTP ${response.status}`)
    err.status = response.status
    err.code = data.code
    err.data = data
    if ((isAdmin || isBarber) && response.status === 401) window.location.replace('/login')
    throw err
  }
  return data
}
function notify(msg) { message.value = msg; error.value = '' }
function fail(e) { error.value = e.message || 'No se pudo procesar la solicitud.'; message.value = '' }
async function initSetup() {
  try {
    setup.value = await api('/api/public/setup')
    date.value = setup.value.today
    adminDate.value = setup.value.today
    manual.value.date = setup.value.today
  } catch(e) { fail(e) }
}
let manuallySelectedBarber = false
const stepLabel = computed(() => step.value === 1 ? (serviceId.value ? 'Barbero' : 'Servicio') : step.value === 2 ? 'Horario' : 'Confirmación')
const primaryStepOneLabel = computed(() => !serviceId.value ? 'Elige un servicio para continuar' : !barberId.value ? 'Elige un barbero para continuar' : 'Ver horarios disponibles')
function changeService() { serviceId.value = null }
function chooseBarber(id) {
  manuallySelectedBarber = true
  barberId.value = id
}
let previewRequest = 0
async function loadInitialAvailability() {
  const requestId = ++previewRequest
  previewLoaded.value = false
  availabilityPreview.value = {}
  if (isAdmin || isBarber || isLogin || isProfile || !serviceId.value || !setup.value.today || !setup.value.barbers.length) return
  try {
    const params = new URLSearchParams({service_id: serviceId.value, date: setup.value.today, days: previewDays.value})
    const result = await api('/api/public/availability-overview?' + params)
    if (requestId !== previewRequest) return
    availabilityPreview.value = {...availabilityPreview.value, ...result.dates}
    previewLoaded.value = true
  } catch (e) { if (requestId === previewRequest) fail(e) }
}
watch([serviceId, () => setup.value.today], loadInitialAvailability)

async function loadDayAlternatives(requestId) {
  alternativeLoading.value = true
  try {
    const params = new URLSearchParams({service_id: serviceId.value, date: date.value, days: 1})
    const result = await api('/api/public/availability-overview?' + params)
    if (requestId === lastRequest) availabilityPreview.value = {...availabilityPreview.value, ...result.dates}
  } catch (e) { if (requestId === lastRequest) fail(e) }
  finally { if (requestId === lastRequest) alternativeLoading.value = false }
}
let lastRequest = 0
async function loadTimes() {
  const id = ++lastRequest
  bookingQuote.value = null
  time.value = ''
  times.value = []
  alternativeLoading.value = false
  if (!barberId.value || !serviceId.value || !date.value) return
  loadingTimes.value = true
  try {
    const params = new URLSearchParams({barber_id:barberId.value, service_id:serviceId.value, date:date.value})
    const result = await api('/api/public/availability?' + params)
    if (id === lastRequest) {
      times.value = result.slots
      bookingQuote.value = result.quote
      if (!result.slots.length) await loadDayAlternatives(id)
    }
  } catch(e) { if (id === lastRequest) fail(e) }
  finally { if (id === lastRequest) loadingTimes.value = false }
}
watch([barberId, serviceId, date], () => {
  if (isAdmin || isBarber || isLogin || isProfile) return
  if (date.value && bookingMaxDate.value && date.value > bookingMaxDate.value) { date.value = setup.value.today; return }
  bookingId.value = crypto.randomUUID(); booked.value = null; loadTimes()
})
watch([time, name, phone], () => { if (!busy.value) bookingId.value = crypto.randomUUID() })

let clientLookupTimer
let clientLookupSequence = 0
function onPhoneInput(event) {
  const digits = normalizePhone(event.target.value).slice(0, 9)
  event.target.value = digits
  phone.value = digits
}
function lookupClientByPhone() {
  clearTimeout(clientLookupTimer)
  const sequence = ++clientLookupSequence
  clientLookupState.value = 'idle'
  clientLookupError.value = ''
  if (!validClientPhone.value) return

  clientLookupState.value = 'checking'
  clientLookupTimer = setTimeout(async () => {
    try {
      const response = await api('/api/public/client-lookup?phone=' + encodeURIComponent(normalizePhone(phone.value)))
      if (sequence !== clientLookupSequence) return
      if (response.restricted) {
        name.value = ''
        clientLookupState.value = 'restricted'
      } else if (response.exists) {
        name.value = ''
        clientLookupState.value = 'found'
      } else {
        name.value = ''
        clientLookupState.value = 'new'
      }
    } catch (e) {
      if (sequence !== clientLookupSequence) return
      clientLookupError.value = e.status === 429
        ? 'Demasiados intentos. Espera un minuto antes de volver a consultar.'
        : 'No se pudo consultar el cliente. Vuelve a intentarlo.'
      clientLookupState.value = 'error'
    }
  }, 350)
}
watch(phone, () => {
  name.value = ''
  contactTouched.value.name = false
  lookupClientByPhone()
})
async function confirmBooking() {
  contactSubmitted.value = true
  if (!canBook.value || busy.value) return
  busy.value = true; error.value = ''
  try {
    const result = await api('/api/bookings', { method:'POST', body: {
      barber_id:barberId.value, service_id:serviceId.value, date:date.value, time:time.value,
      client_name:clientLookupState.value === 'found' ? null : name.value.trim(), phone:normalizePhone(phone.value), idempotency_key:bookingId.value,
      expected_price_cents:bookingQuote.value.price_cents,
    }})
    booked.value = result.appointment
    step.value = 3
  } catch(e) {
    if (e.code === 'BOOKING_RESTRICTED') {
      clientLookupState.value = 'restricted'
      error.value = ''
    } else {
      fail(e)
      if (e.status === 409) { bookingId.value = crypto.randomUUID(); await loadTimes(); step.value = 2 }
    }
  } finally { busy.value = false }
}
function resetBooking() {
  booked.value = null; step.value = 1; name.value = ''; phone.value = ''; time.value = ''
  clearTimeout(clientLookupTimer); clientLookupSequence++; clientLookupState.value = 'idle'; clientLookupError.value = ''
  contactTouched.value = { name: false, phone: false }; contactSubmitted.value = false
  bookingId.value = crypto.randomUUID(); loadTimes()
}
async function checkSession() {
  try {
    const res = await api('/api/admin/session')
    if (!res.user) { window.location.replace('/login'); return }
    user.value = res.user
    await loadAdmin()
  } catch(e) { fail(e) }
}
async function login() {
  if (busy.value) return
  busy.value = true; error.value = ''
  try {
    const res = await api('/api/login', {method:'POST', body: auth.value})
    auth.value.password = ''
    window.location.replace(res.role === 'admin' ? '/admin' : '/barbero')
  } catch(e) { auth.value.password = ''; fail(e); busy.value = false }
}
async function logout() {
  try {
    await api('/api/logout', {method:'POST'})
    user.value = null; activeTab.value = 'agenda'
    window.location.replace('/login')
  } catch(e) { fail(e) }
}
async function loadAdmin() {
  if (!user.value) return
  try {
    const [b,s] = await Promise.all([api('/api/admin/barbers'),api('/api/admin/services')])
    barbers.value = b.barbers; services.value = s.services
    barberPhotoLimits.value = b.photo_limits || null
    if (!activeBarbers.value.some(b => b.id === scheduleBarber.value)) scheduleBarber.value = activeBarbers.value[0]?.id ?? null
    if (agendaBarberId.value && !activeBarbers.value.some(b => String(b.id) === String(agendaBarberId.value))) agendaBarberId.value = ''
    if (!activeBarbers.value.some(b => b.id === manual.value.barber_id)) manual.value.barber_id = activeBarbers.value[0]?.id ?? null
    manual.value.service_id ||= services.value.filter(s=>s.active)[0]?.id
    await loadTab()
  } catch(e) { fail(e) }
}
async function loadTab() {
  if (activeTab.value === 'agenda') await loadAgenda()
  if (activeTab.value === 'horarios') await loadSchedules()
  if (activeTab.value === 'clientes') await loadClients()
}
async function switchTab(tab) {
  activeTab.value = tab; error.value = ''; await loadTab()
}
let agendaRequest = 0
async function loadAgenda() {
  if (!adminDate.value) return
  const requestId = ++agendaRequest
  const params = new URLSearchParams({ date: adminDate.value })
  if (agendaBarberId.value) params.set('barber_id', agendaBarberId.value)
  try {
    adminNowKey.value = timeKeyInZone()
    const r = await api('/api/admin/appointments?' + params)
    if (requestId !== agendaRequest) return
    appointments.value = r.appointments; stats.value = r.stats
  } catch(e) { if (requestId === agendaRequest) fail(e) }
}
async function changeStatus(a, status) {
  const text = {completed:'marcar como atendida',no_show:'registrar como inasistencia',cancelled:'cancelar'}[status]
  if (!window.confirm(`¿Seguro que deseas ${text} la reserva de ${a.client?.name}?`)) return
  busy.value = true
  try {
    await api(`/api/admin/appointments/${a.id}/status`, {method:'PATCH', body:{status}})
    notify('Estado actualizado'); await loadAgenda()
  } catch(e) { fail(e) } finally { busy.value = false }
}
async function viewRestrictionHistory(c) {
  busy.value = true
  try {
    const result = await api(`/api/admin/clients/${c.id}/booking-restriction`)
    restrictionHistory.value = { name: c.name, items: result.restrictions }
  } catch(e) { fail(e) } finally { busy.value = false }
}
async function restrictClient(c, appointmentId) {
  if (!window.confirm(`¿Restringir las reservas online de ${c.name}? Solo podrá reservar mediante coordinación con la barbería hasta que lo habilites.`)) return
  busy.value = true
  try {
    await api(`/api/admin/clients/${c.id}/booking-restriction`, {method:'POST', body:{appointment_id:appointmentId}})
    notify('Reservas online restringidas')
    if (activeTab.value === 'agenda') await loadAgenda()
    else await loadClients()
  } catch(e) { fail(e) } finally { busy.value = false }
}
async function releaseClient(c) {
  if (!window.confirm(`¿Habilitar nuevamente las reservas online de ${c.name}?`)) return
  busy.value = true
  try {
    await api(`/api/admin/clients/${c.id}/booking-restriction`, {method:'DELETE'})
    notify('Reservas online habilitadas')
    if (activeTab.value === 'agenda') await loadAgenda()
    else await loadClients()
  } catch(e) { fail(e) } finally { busy.value = false }
}
function manualForClient(c) {
  openManual()
  manual.value.client_name = c.name
  manual.value.phone = c.phone
}
async function loadClients() {
  const requestId = ++clientRequestSequence
  clientsLoading.value = true
  try {
    const result = await api('/api/admin/clients?search=' + encodeURIComponent(clientSearch.value))
    if (requestId === clientRequestSequence) clients.value = result.clients
  } catch(e) {
    if (requestId === clientRequestSequence) fail(e)
  } finally {
    if (requestId === clientRequestSequence) clientsLoading.value = false
  }
}
async function saveClient() {
  busy.value = true
  try {
    await api('/api/admin/clients', {method:'POST',body:newClient.value})
    newClient.value = {name:'',phone:'',notes:''}; notify('Cliente registrado'); await loadClients()
  } catch(e) { fail(e) } finally { busy.value = false }
}
async function editClient(c) {
  const next = window.prompt('Nombre del cliente', c.name)
  if (!next || next === c.name) return
  try { await api(`/api/admin/clients/${c.id}`, {method:'PATCH',body:{name:next}}); notify('Cliente actualizado'); await loadClients() }
  catch(e) { fail(e) }
}
async function toggleClient(c) {
  if (c.active && !window.confirm(`¿Archivar a ${c.name}? Su historial permanecerá guardado.`)) return
  try { await api(`/api/admin/clients/${c.id}`, {method:'PATCH',body:{active:!c.active}}); notify('Cliente actualizado'); await loadClients() }
  catch(e) { fail(e) }
}
function clearBarberPhotoPreview() {
  if (barberPhotoPreview.value) URL.revokeObjectURL(barberPhotoPreview.value)
  barberPhotoPreview.value = ''
}
function resetBarberPhotoSelection() {
  barberPhotoSequence++
  barberPhotoProcessing.value = false
  barberPhotoOriginal.value = null
  clearBarberPhotoPreview()
  newBarber.value.photo = null
  barberPhotoError.value = ''
  if (barberPhotoInput.value) barberPhotoInput.value.value = ''
}
function resetBarberForm() {
  resetBarberPhotoSelection()
  editingBarber.value = null
  newBarber.value = {name:'',subtitle:'',photo:null,remove_photo:false}
}
async function chooseBarberPhoto(file) {
  if (!file || busy.value || barberPhotoProcessing.value) return
  const previousRemoval = !!newBarber.value.remove_photo
  resetBarberPhotoSelection()
  newBarber.value.remove_photo = previousRemoval
  const sequence = barberPhotoSequence
  barberPhotoProcessing.value = true
  try {
    const optimized = await optimizeBarberPhoto(file, barberPhotoLimits.value)
    if (sequence !== barberPhotoSequence) return
    barberPhotoPreview.value = URL.createObjectURL(optimized)
    barberPhotoOriginal.value = {name:file.name, size:file.size, optimized:optimized !== file}
    newBarber.value.photo = optimized
    newBarber.value.remove_photo = false
  } catch(e) {
    if (sequence === barberPhotoSequence) barberPhotoError.value = e.message || 'No se pudo procesar la fotografía.'
  } finally {
    if (sequence === barberPhotoSequence) barberPhotoProcessing.value = false
  }
}
function selectBarberPhoto(event) {
  chooseBarberPhoto(event.target.files?.[0])
  // Permite seleccionar de nuevo el mismo archivo; FormData utiliza el File guardado.
  event.target.value = ''
}
function removeBarberPhoto() {
  const hadNewPhoto = !!newBarber.value.photo
  resetBarberPhotoSelection()
  // Descartar una foto nueva recupera la foto ya guardada, si existe.
  if (!hadNewPhoto) newBarber.value.remove_photo = !!editingBarber.value?.photo_url
}
function restoreBarberPhoto() {
  resetBarberPhotoSelection()
  newBarber.value.remove_photo = false
}
function barberPhotoFailed() {
  if (newBarber.value.photo) {
    resetBarberPhotoSelection()
    barberPhotoError.value = 'No se pudo previsualizar esta imagen. Selecciona otra.'
  } else if (editingBarber.value) editingBarber.value = {...editingBarber.value, photo_url: null}
}
function verifyBarberPhoto(url) {
  return new Promise(resolve => {
    const image = new Image()
    let timer
    const finish = ok => {
      clearTimeout(timer)
      image.onload = image.onerror = null
      resolve(ok)
    }
    image.onload = () => finish(true)
    image.onerror = () => finish(false)
    timer = setTimeout(() => finish(false), 10000)
    image.src = url
  })
}
async function saveBarber() {
  if (busy.value || barberPhotoProcessing.value || barberPhotoError.value) return
  if (newBarber.value.photo && (!barberPhotoAvailable.value || newBarber.value.photo.size > barberPhotoLimits.value.max_bytes)) {
    barberPhotoError.value = 'El límite de carga cambió. Selecciona nuevamente la fotografía.'
    return
  }
  busy.value = true
  try {
    const payload = new FormData()
    payload.append('name', newBarber.value.name.trim())
    payload.append('subtitle', newBarber.value.subtitle || '')
    const uploadingPhoto = !!newBarber.value.photo
    if (uploadingPhoto) {
      payload.append('photo', newBarber.value.photo)
      payload.append('photo_upload', '1')
    }
    if (editingBarber.value) {
      payload.append('_method','PATCH')
      if (newBarber.value.remove_photo) payload.append('remove_photo','1')
    }
    const id = editingBarber.value?.id
    const result = await api(id ? '/api/admin/barbers/'+id : '/api/admin/barbers', {method:'POST',body:payload})
    if (uploadingPhoto && (!result.barber?.photo_url || result.barber.photo_url === editingBarber.value?.photo_url)) {
      barberPhotoError.value = 'El servidor no confirmó la nueva fotografía. Vuelve a intentar la carga.'
      return
    }
    const savedPhotoUrl = uploadingPhoto ? result.barber.photo_url : null
    resetBarberForm()
    await loadAdmin()
    if (savedPhotoUrl && !(await verifyBarberPhoto(savedPhotoUrl))) {
      fail(new Error('Los datos se guardaron, pero la fotografía no se puede mostrar. Contacta con soporte.'))
    } else {
      notify(id ? 'Barbero actualizado' : 'Barbero agregado')
    }
  } catch(e) {
    if (e.status === 413 || e.data?.errors?.photo) barberPhotoError.value = e.message
    else fail(e)
  } finally { busy.value = false }
}
function editBarber(b) {
  resetBarberPhotoSelection()
  editingBarber.value = b
  newBarber.value = {name:b.name, subtitle:b.subtitle || '', photo:null, remove_photo:false}
  if (barberPhotoInput.value) barberPhotoInput.value.value = ''
  document.getElementById('barber-editor')?.scrollIntoView({behavior:'smooth',block:'nearest'})
}
async function toggleBarber(b) {
  if (b.active && !window.confirm('Al desactivarlo no aparecerá para nuevas reservas. Las citas actuales seguirán registradas. ¿Continuar?')) return
  try { await api(`/api/admin/barbers/${b.id}`, {method:'PATCH',body:{active:!b.active}}); notify('Disponibilidad de barbero actualizada'); await loadAdmin() }
  catch(e) { fail(e) }
}
async function deleteBarber(b) {
  if (busy.value || !window.confirm(`¿Eliminar definitivamente a "${b.name}"? Se conservará el historial de sus reservas y se eliminarán sus horarios.`)) return
  busy.value = true
  try {
    let result
    try {
      result = await api(`/api/admin/barbers/${b.id}`, {method:'DELETE'})
    } catch(e) {
      if (e.code !== 'BARBER_PENDING_APPOINTMENTS') throw e
      if (!window.confirm(`Este barbero tiene ${e.data.pending_count} citas pendientes o en curso. ¿Confirmas cancelar todas esas citas y eliminar al barbero? Deberás coordinar las citas afectadas con los clientes.`)) return
      result = await api(`/api/admin/barbers/${b.id}`, {method:'DELETE',body:{cancel_pending:true}})
    }
    if (editingBarber.value?.id === b.id) resetBarberForm()
    if (String(agendaBarberId.value) === String(b.id)) agendaBarberId.value = ''
    if (Number(scheduleBarber.value) === Number(b.id)) scheduleBarber.value = null
    if (Number(manual.value.barber_id) === Number(b.id)) manual.value.barber_id = null
    setup.value.barbers = setup.value.barbers.filter(barber => barber.id !== b.id)
    await loadAdmin()
    notify(result.cancelled ? 'Barbero eliminado; '+result.cancelled+' citas canceladas.' : 'Barbero eliminado. Historial conservado.')
  } catch(e) { fail(e) } finally { busy.value = false }
}
async function loadSchedules() {
  if (!scheduleBarber.value) {
    rules.value = []
    timeOffs.value = []
    return
  }
  try {
    const r = await api('/api/admin/schedules?barber_id=' + scheduleBarber.value)
    scheduleBookingDays.value = Number(r.barber?.booking_days_ahead || 3)
    rules.value = r.rules.map(x => ({weekday:x.weekday,blocks:(x.blocks || []).map(block => ({opens_at:block.opens_at.slice(0,5),closes_at:block.closes_at.slice(0,5)}))}))
    timeOffs.value = r.time_offs
  } catch(e) { fail(e) }
}
async function saveSchedule() {
  if (!scheduleBarber.value) return
  busy.value = true
  try {
    const r = await api('/api/admin/schedules', {method:'PUT',body:{barber_id:scheduleBarber.value,booking_days_ahead:Number(scheduleBookingDays.value),rules:rules.value}})
    notify(r.message); await loadSchedules()
  } catch(e) { fail(e) } finally { busy.value = false }
}
async function blockDay() {
  if (!offDay.value || !scheduleBarber.value) return
  busy.value = true
  try {
    await api('/api/admin/time-offs', {method:'POST',body:{barber_id:scheduleBarber.value,day:offDay.value,ends_on:offEnd.value || offDay.value,reason:offReason.value}})
    offDay.value = ''; offEnd.value = ''; offReason.value = ''; notify('Rango bloqueado'); await loadSchedules()
  } catch(e) { fail(e) } finally { busy.value = false }
}
async function unblockDay(off) {
  try { await api(`/api/admin/time-offs/${off.id}`,{method:'DELETE'}); notify('Día habilitado'); await loadSchedules() }
  catch(e) { fail(e) }
}
async function saveService() {
  busy.value = true
  try {
    await api('/api/admin/services', {method:'POST',body:{name:newService.value.name,duration_minutes:Number(newService.value.duration_minutes),price_cents:Math.round(Number(newService.value.price || 0)*100),active:true}})
    newService.value = {name:'',duration_minutes:30,price:''}; notify('Servicio creado'); await loadAdmin()
  } catch(e) { fail(e) } finally { busy.value = false }
}
async function updateService(s) {
  busy.value = true
  try {
    await api(`/api/admin/services/${s.id}`, {method:'PATCH',body:{name:s.name,duration_minutes:Number(s.duration_minutes),price_cents:Number(s.price_cents),active:s.active}})
    notify('Servicio actualizado'); await loadAdmin()
  } catch(e) { fail(e) } finally { busy.value = false }
}
async function deleteService(s) {
  if (!window.confirm(`¿Eliminar el servicio “${s.name}”? Esta acción solo será posible si no tiene reservas registradas.`)) return
  busy.value = true
  try { await api(`/api/admin/services/${s.id}`, {method:'DELETE'}); notify('Servicio eliminado'); await loadAdmin() }
  catch(e) { fail(e) } finally { busy.value = false }
}
function addScheduleBlock(rule) {
  if (rule.blocks.length >= 4) return
  const previous = rule.blocks[rule.blocks.length - 1]
  if (!previous) { rule.blocks.push({opens_at:'10:00',closes_at:'19:00'}); return }
  if (previous.closes_at >= '23:30') return
  const [hours, minutes] = previous.closes_at.split(':').map(Number)
  const closingMinutes = Math.min(hours * 60 + minutes + 60, 23 * 60 + 30)
  const closesAt = `${String(Math.floor(closingMinutes / 60)).padStart(2,'0')}:${String(closingMinutes % 60).padStart(2,'0')}`
  rule.blocks.push({opens_at:previous.closes_at,closes_at:closesAt})
}
function removeScheduleBlock(rule, index) { rule.blocks.splice(index, 1) }
async function installApp() {
  if (!installPrompt.value) {
    window.alert('En iPhone o iPad: abre Compartir y elige “Agregar a pantalla de inicio”.')
    return
  }
  await installPrompt.value.prompt()
  await installPrompt.value.userChoice
  installPrompt.value = null; canInstallApp.value = false
}
async function loadManualSlots() {
  const requestId = ++manualQuoteSequence
  manualQuote.value = null
  manual.value.time = ''; manualSlots.value = []
  if (!manual.value.barber_id || !manual.value.service_id || !manual.value.date) return
  try {
    const p = new URLSearchParams({barber_id:manual.value.barber_id,service_id:manual.value.service_id,date:manual.value.date})
    const result = await api('/api/public/availability?' + p)
    if (requestId === manualQuoteSequence) { manualSlots.value = result.slots; manualQuote.value = result.quote }
  } catch(e) { fail(e) }
}
async function saveManual() {
  if (!manualQuote.value || busy.value) return
  busy.value = true
  try {
    await api('/api/admin/appointments', {method:'POST',body:{...manual.value,idempotency_key:bookingId.value,expected_price_cents:manualQuote.value.price_cents}})
    showManual.value = false; bookingId.value = crypto.randomUUID()
    adminDate.value = manual.value.date; notify('Cita registrada'); await loadAgenda()
  } catch(e) {
    fail(e)
    if (e.status === 409) { bookingId.value = crypto.randomUUID(); await loadManualSlots() }
  } finally { busy.value = false }
}
function openManual() {
  manual.value = {barber_id:barbers.value.filter(b=>b.active)[0]?.id,service_id:services.value.filter(s=>s.active)[0]?.id,date:adminDate.value,time:'',client_name:'',phone:'',notes:''}
  bookingId.value = crypto.randomUUID(); showManual.value = true; loadManualSlots()
}
async function refreshAnnouncements() {
  try { announcements.value = (await api('/api/public/announcements')).announcements }
  catch (_) { /* Keep the last successful snapshot during a transient network error. */ }
}
let adminClock = null
onMounted(async () => {
  window.addEventListener('beforeinstallprompt', captureInstallPrompt)
  window.addEventListener('appinstalled', clearInstallPrompt)
  if (isBarber || isLogin) return
  await initSetup()
  if (isAdmin) {
    adminClock = window.setInterval(() => {
      adminNowKey.value = timeKeyInZone()
      if (user.value && activeTab.value === 'agenda') loadAgenda()
    }, 60000)
    await checkSession()
  } else {
    await refreshAnnouncements()
    announcementsTimer = window.setInterval(refreshAnnouncements, 60000)
    if (!isProfile) await loadTimes()
  }
})
function captureInstallPrompt(event) { event.preventDefault(); installPrompt.value = event; canInstallApp.value = true }
function clearInstallPrompt() { installPrompt.value = null; canInstallApp.value = false }
onBeforeUnmount(() => {
  clearBarberPhotoPreview()
  if (adminClock) window.clearInterval(adminClock)
  if (announcementsTimer) window.clearInterval(announcementsTimer)
  window.removeEventListener('beforeinstallprompt', captureInstallPrompt)
  window.removeEventListener('appinstalled', clearInstallPrompt)
})
</script>

<template>
  <div class="site">
    <header class="site-header">
      <div class="header-inner wrap">
        <a href="/" class="brand" aria-label="Elegant Lion, inicio">
          <img :src="logoUrl" alt="Logo Elegant Lion" class="brand-logo" />
          <span class="brand-title">ELEGANT LION <small>BARBERSHOP</small></span>
        </a>
        <div class="header-actions"><a v-if="isAdmin || isBarber || isLogin" href="/" class="header-link"><ArrowLeft :size="15" /> Reservas</a><a v-else href="/login" class="header-link staff-header-link" aria-label="Acceso del personal" title="Acceso del personal"><Lock :size="16" /><span class="staff-header-label">Personal</span></a><button v-if="!isAdmin && !isBarber && !isLogin && !isProfile && (canInstallApp || isIosDevice)" class="install-button" @click="installApp"><Download :size="15"/> Instalar app</button><a v-if="!isAdmin && !isBarber && !isLogin" :href="isProfile ? '/' : '/perfil'" class="header-link profile-header-link"><template v-if="isProfile"><CalendarDays :size="15"/> Reservar</template><template v-else><Scissors :size="15"/> Mis cortes</template></a></div>
      </div>
    </header>

    <AnnouncementBar v-if="!isAdmin && !isBarber && !isLogin" :announcements="announcements" />
    <ToastNotice />
    <BarberPortal v-if="isBarber" :api="api"/>
    <ClientProfile v-else-if="isProfile" :api="api" :contact-url="restrictionContactUrl"/>
    <main v-else-if="!isAdmin && !isLogin" class="booking-portal">
      <aside class="booking-story" aria-label="Resumen de tu reserva">
  <div class="story-inner">
    <div class="story-intro">
      <p class="story-kicker">Reservas online</p>
      <h1>Reserva tu cita</h1>
      <p class="story-description">Elige servicio, barbero y horario. Recibes la confirmación al instante y pagas en el local.</p>
    </div>

    <ul class="story-points">
      <li><Check :size="16" /> Sin crear cuenta</li>
      <li><Check :size="16" /> Horarios actualizados en tiempo real</li>
      <li><Check :size="16" /> Confirmación inmediata</li>
    </ul>

    <section v-if="!booked" class="story-summary" aria-live="polite">
      <h2>Tu reserva</h2>
      <dl>
        <div>
          <dt>Servicio</dt>
          <dd :class="{ pending: !selectedService }">
            {{ selectedService?.name || 'Por elegir' }}
            <small v-if="selectedService">{{ selectedService.duration_minutes }} min</small>
          </dd>
        </div>
        <div>
          <dt>Barbero</dt>
          <dd :class="{ pending: !selectedBarber }">{{ selectedBarber?.name || 'Por elegir' }}</dd>
        </div>
        <div>
          <dt>Fecha y hora</dt>
          <dd :class="{ pending: !time }">{{ time ? `${dateLabel(date)} · ${time}` : 'Por elegir' }}</dd>
        </div>
        <div class="total">
          <dt>Total en el local</dt>
          <dd>{{step===1 ? money(selectedService?.price_cents) : quoteReady ? money(bookingQuote.price_cents) : 'Por calcular'}}<small v-if="step===1">Precio base</small><small v-else-if="bookingQuote?.temporary">Tarifa temporal</small></dd>
        </div>
      </dl>
    </section>
  </div>
</aside>

      <section class="booking-workspace" aria-label="Reservar cita">
        <div class="booking-card" v-if="!booked">
          <div class="booking-status">
            <span class="booking-status-online"><i></i> Reservas online</span>
            <strong>Paso {{step}} de 3<span class="booking-status-step"> · {{stepLabel}}</span></strong>
          </div>
          <div class="booking-progress" aria-label="Progreso de reserva"><span :style="{width:(step/3*100)+'%'}"></span></div>
          <ol class="booking-steps" aria-label="Pasos de la reserva">
            <li :class="{active:step===1,done:step>1}"><span>1</span> Servicio</li>
            <li :class="{active:step===2,done:step>2}"><span>2</span> Horario</li>
            <li :class="{active:step===3}"><span>3</span> Confirmación</li>
          </ol>

          <template v-if="step === 1">
            <header class="booking-heading">
              <p>COMENCEMOS</p>
              <h2>¿Qué hacemos por ti?</h2>
              <span>Pagas en el local · sin crear cuenta</span>
            </header>
            <fieldset class="booking-fieldset">
              <legend>Servicio</legend>
              <div v-if="selectedService" class="selected-service-bar">
                <Check :size="18" aria-hidden="true" />
                <span><strong>{{selectedService.name}}</strong> · {{selectedService.duration_minutes}} min · {{money(selectedService.price_cents)}}</span>
                <button type="button" @click="changeService">Cambiar</button>
              </div>
              <div v-else class="service-choice-grid">
                <button v-for="s in setup.services" :key="s.id" type="button" class="service-choice" :class="{selected:serviceId===s.id}" @click="serviceId=s.id" :aria-pressed="serviceId===s.id">
                  <span class="choice-icon"><Scissors :size="18" /></span>
                  <span class="choice-copy"><strong>{{s.name}}</strong><small>{{s.duration_minutes}} min</small></span>
                  <strong class="choice-price">{{money(s.price_cents)}}</strong>
                  <span class="choice-check"><Check :size="15" /></span>
                </button>
              </div>
              <div v-if="!setup.services.length" class="booking-empty">No hay servicios disponibles por el momento.</div>
            </fieldset>
            <p v-if="!serviceId" class="booking-hint">Después eliges barbero y horario</p>
            <fieldset v-else class="booking-fieldset">
              <legend>Profesional</legend>
              <div class="barber-choice-grid">
                <button v-for="b in setup.barbers" :key="b.id" type="button" class="barber-choice" :class="{selected:barberId===b.id}" @click="chooseBarber(b.id)" :aria-pressed="barberId===b.id">
                  <span class="barber-avatar"><img v-if="b.photo_url" :src="b.photo_url" alt="" @error="b.photo_url=null"/><template v-else>{{b.name.substring(0,1).toUpperCase()}}</template></span>
                  <span><strong>{{b.name}}</strong><small>{{b.subtitle || 'Barbero profesional'}}</small><small v-if="noPreviewSlots(b)" class="barber-unavailable">Sin turnos en los próximos {{previewDays}} días</small></span>
                  <span class="choice-check"><Check :size="15" /></span>
                </button>
              </div>
              <div v-if="!setup.barbers.length" class="booking-empty">No hay profesionales disponibles por el momento.</div>
            </fieldset>
            <a v-if="!serviceId" href="/perfil" class="booking-profile-link">¿Ya reservaste? <strong>Ver mis cortes</strong> <ArrowRight :size="15" aria-hidden="true"/></a>
            <button class="booking-primary" :disabled="!barberId||!serviceId" @click="step=2">{{primaryStepOneLabel}} <ArrowRight v-if="barberId && serviceId" :size="19"/></button>
          </template>

          <template v-else-if="step === 2">
            <button class="booking-back" @click="step=1"><ArrowLeft :size="16"/> Cambiar servicio</button>
            <header class="booking-heading compact">
              <p>ELIGE TU MOMENTO</p>
              <h2>¿Cuándo vienes?</h2>
              <span>Los horarios se actualizan en tiempo real.</span>
            </header>
            <fieldset class="booking-fieldset">
              <legend>Fecha</legend>
              <div class="date-choice-row" role="group" aria-label="Fechas disponibles">
                <button v-for="d in nextDays" :key="d" type="button" class="date-choice" :class="{selected:date===d, 'without-slots':dayWithoutSlots(d)}" :aria-pressed="date===d" @click="date=d">
                  <small>{{weekDay(d)}}</small><strong>{{d.slice(-2)}}</strong><span>{{new Date(`${d}T12:00:00Z`).toLocaleDateString('es-PE',{month:'short',timeZone:'UTC'}).replace('.','')}}</span>
                </button>
              </div>
            </fieldset>
            <fieldset class="booking-fieldset">
              <legend>Hora disponible</legend>
              <div v-if="loadingTimes" class="booking-empty loading"><span></span> Consultando la agenda…</div>
              <template v-else-if="!times.length">
                <div class="booking-empty"><CalendarOff :size="21"/><div><strong>Este profesional no tiene horarios para este día.</strong><small>Puedes elegir otra fecha o un profesional disponible.</small></div></div>
                <div v-if="alternativeLoading" class="booking-alternatives-status" role="status">Buscando horarios con otros profesionales…</div>
                <div v-else-if="alternativeBarbers.length" class="booking-alternatives">
                  <strong>Otros profesionales disponibles el {{dateLabel(date)}}</strong>
                  <div class="barber-alternative-grid">
                    <button v-for="b in alternativeBarbers" :key="b.id" type="button" class="barber-alternative" @click="chooseBarber(b.id)">
                      <span>{{b.name}} <small>{{b.slots.length}} {{b.slots.length===1 ? 'horario' : 'horarios'}}</small></span><ArrowRight :size="16"/>
                    </button>
                  </div>
                </div>
              </template>
              <div v-else class="time-choice-grid"><button v-for="t in times" :key="t" type="button" :aria-pressed="time===t" class="time-choice" :class="{selected:time===t}" @click="time=t"><Clock3 :size="15"/> {{t}}</button></div>
            </fieldset>
            <div class="mobile-selection"><span>{{selectedService?.name}} · {{selectedBarber?.name}}</span><strong>{{quoteReady?money(bookingQuote.price_cents):'Por calcular'}}</strong></div>
            <button class="booking-primary" :disabled="!time || !quoteReady" @click="step=3">Revisar y confirmar <ArrowRight :size="19"/></button>
          </template>

          <template v-else-if="step === 3">
            <button class="booking-back" @click="step=2"><ArrowLeft :size="16"/> Cambiar horario</button>
            <header class="booking-heading compact">
              <p>ÚLTIMO PASO</p>
              <h2>Confirma tu reserva</h2>
              <span>Revisa los detalles y dinos cómo podemos identificarte.</span>
            </header>
            <div class="booking-review">
              <div><span><Scissors :size="16"/> Servicio</span><strong>{{selectedService?.name}}</strong></div>
              <div><span><UserRound :size="16"/> Profesional</span><strong>{{selectedBarber?.name}}</strong></div>
              <div><span><CalendarDays :size="16"/> Fecha y hora</span><strong>{{dateLabel(date)}} · {{time}}</strong></div>
              <div v-if="bookingQuote?.temporary" class="temporary-price-info"><span>Tarifa especial para la fecha elegida</span><strong>{{money(bookingQuote.base_price_cents)}} precio base</strong></div>
               <div class="review-total"><span>Total a pagar en el local</span><strong>{{quoteReady?money(bookingQuote.price_cents):'Por calcular'}}</strong></div>
            </div>
            <form class="booking-contact" @submit.prevent="confirmBooking" novalidate>
              <div class="contact-grid">
                <label :class="{invalid:visibleContactErrors.phone}">
                  <span>Número de celular</span>
                  <input :value="phone" @input="onPhoneInput" @blur="contactTouched.phone=true" :aria-invalid="!!visibleContactErrors.phone" aria-describedby="phone-help phone-error" required autocomplete="tel-national" type="tel" inputmode="numeric" maxlength="9" placeholder="987654321" />
                  <small v-if="!visibleContactErrors.phone" id="phone-help" class="field-help">9 dígitos, sin código de país.</small>
                  <small id="phone-error" class="field-error" aria-live="polite">{{visibleContactErrors.phone}}</small>
                  <small v-if="clientLookupState==='checking'" class="field-help client-lookup-feedback" role="status">Buscando tu registro…</small>
                  <small v-if="clientLookupState==='error'" class="field-error client-lookup-feedback" role="alert">{{clientLookupError}} <button type="button" class="lookup-retry" @click="lookupClientByPhone">Reintentar</button></small>
                </label>
                <div v-if="clientLookupState==='restricted'" class="booking-restricted-notice" role="status">
                  <Ban :size="22"/>
                  <div><strong>Reserva mediante coordinación</strong><p>Tus próximas citas deben coordinarse directamente con la barbería. Escríbenos para solicitar un horario.</p>
                    <a v-if="restrictionContactUrl" :href="restrictionContactUrl" target="_blank" rel="noopener noreferrer" class="booking-primary restriction-contact"><MessageCircle :size="18"/> Contactar por WhatsApp</a>
                    <p v-else>Comunícate directamente con la barbería.</p>
                  </div>
                </div>
                <div v-else-if="clientLookupState==='found'" class="registered-client" role="status">
                  <CheckCircle2 :size="18" />
                  <span>Ya encontramos tu registro. Usaremos tus datos guardados para la reserva.</span>
                </div>
                <label v-else-if="clientLookupState==='new'" :class="{invalid:visibleContactErrors.name}">
                  <span>Nombre completo</span>
                  <input v-model="name" @blur="contactTouched.name=true" :aria-invalid="!!visibleContactErrors.name" aria-describedby="name-error" required autocomplete="name" maxlength="120" placeholder="Ej. Juan Pérez" />
                  <small class="field-help">Te registraremos al confirmar tu primera reserva.</small>
                  <small id="name-error" class="field-error" aria-live="polite">{{visibleContactErrors.name}}</small>
                </label>
              </div>
              <button v-if="clientLookupState!=='restricted'" class="booking-primary" :disabled="!contactReadyToSubmit" type="submit">{{busy ? 'Confirmando tu reserva…' : 'Confirmar reserva'}} <ArrowRight :size="19"/></button>
            </form>
            <p class="booking-reassurance"><ShieldCheck :size="15"/> Tus datos se usan únicamente para gestionar esta cita.</p>
          </template>
        </div>

        <div v-else class="booking-card booking-success" role="status">
          <div class="success-mark"><Check :size="28" /></div>
          <p class="success-kicker">RESERVA CONFIRMADA</p>
          <h2>Listo, {{booked.name.split(' ')[0]}}.</h2>
          <p>Tu cita quedó registrada. Te esperamos en Elegant Lion.</p>
          <div class="booking-review success-review">
            <div><span>Número de reserva</span><strong>#{{booked.id}}</strong></div>
            <div><span>Servicio</span><strong>{{booked.service}}</strong></div>
            <div><span>Profesional</span><strong>{{booked.barber}}</strong></div>
            <div><span>Fecha y hora</span><strong>{{dateLabel(booked.date)}} · {{booked.time}}</strong></div>
             <div v-if="booked.price_cents!=null" class="review-total"><span>Total en el local</span><strong>{{money(booked.price_cents)}}</strong></div>
          </div>
          <button class="booking-primary" @click="resetBooking">Hacer otra reserva <ArrowRight :size="19"/></button>
        </div>
      </section>
    </main>

    <main v-else class="wrap admin-page">
      <template v-if="isLogin">
        <section class="login-panel">
          <img :src="logoUrl" alt="Elegant Lion" class="login-logo" />
          <div class="eyebrow small-eyebrow centered">ACCESO PRIVADO</div>
          <h1>Iniciar sesión</h1>
          <p>Accede a tu espacio de trabajo.</p>
          <form @submit.prevent="login" class="login-form">
            <label class="form-label">Correo electrónico<input v-model="auth.email" type="email" required autocomplete="username" placeholder="correo@ejemplo.com" /></label>
            <label class="form-label">Contraseña<input v-model="auth.password" type="password" required autocomplete="current-password" placeholder="Tu contraseña" /></label>
            <button class="btn-main" :disabled="busy" type="submit">{{busy ? 'Ingresando…' : 'Iniciar sesión'}}<ArrowRight :size="18"/></button>
          </form>
          <small class="login-foot">Acceso para administradores y barberos.</small>
        </section>
      </template>
      <section v-else-if="!user" class="login-panel" role="status"><p>Cargando tu panel…</p><a href="/login" class="header-link">Volver al acceso</a></section>
      <template v-else>
        <div class="admin-heading"><div><div class="eyebrow small-eyebrow">ELEGANT LION / BACK OFFICE</div><h1>Buen día, {{user.name.split(' ')[0]}}<span class="gold-dot">.</span></h1></div><button class="logout" @click="logout"><LogOut :size="18"/><span>Salir</span></button></div>
        <div class="admin-shell">
          <nav class="admin-nav" aria-label="Secciones de administración">
            <span class="admin-nav-label">Navegación</span>
            <button v-for="tab in tabs" :key="tab.id" :class="{active:activeTab===tab.id}" @click="switchTab(tab.id)"><component :is="tab.icon" :size="18"/><span>{{tab.label}}</span></button>
          </nav>
          <section class="admin-content">
            <template v-if="activeTab==='agenda'">
              <div class="panel-head"><div><span class="overline">GESTIÓN DE CITAS</span><h2>Agenda</h2></div><button class="gold-button" @click="openManual"><Plus :size="17"/> Nueva cita</button></div>
              <div class="agenda-toolbar">
                <div class="date-toolbar"><button class="icon-button" @click="adminDate=localDateAdd(adminDate,-1);loadAgenda()" aria-label="Día anterior"><ChevronLeft :size="20"/></button><input aria-label="Fecha de agenda" type="date" v-model="adminDate" @change="loadAgenda"/><button class="icon-button" @click="adminDate=localDateAdd(adminDate,1);loadAgenda()" aria-label="Día siguiente"><ChevronRight :size="20"/></button><button class="today-button" @click="adminDate=setup.today;loadAgenda()">Hoy</button></div>
                <label class="form-label agenda-barber-filter"><span>Barbero</span><select v-model="agendaBarberId" @change="loadAgenda" aria-label="Filtrar agenda por barbero"><option value="">Todos los barberos</option><option v-for="barber in activeBarbers" :key="barber.id" :value="String(barber.id)">{{barber.name}}</option></select></label>
              </div>
              <div class="metric-grid"><div class="metric"><small>Reservas</small><strong>{{stats.total}}</strong><span>del día</span></div><div class="metric"><small>Por atender</small><strong>{{stats.confirmed}}</strong><span>confirmadas</span></div><div class="metric"><small>Atendidas</small><strong>{{stats.completed}}</strong><span>completadas</span></div><div class="metric"><small>No asistieron</small><strong>{{stats.no_show}}</strong><span>ausencias</span></div></div>
              <div class="list-header"><h3>Reservas del día</h3><span>{{dateLabel(adminDate)}}</span></div>
              <div v-if="!appointments.length" class="admin-empty"><CalendarDays :size="30"/> {{agendaBarberId ? 'Este barbero no tiene reservas para esta fecha.' : 'Aún no hay reservas para esta fecha.'}}</div>
              <div v-else class="appointment-list">
                <template v-for="(a,index) in displayedAppointments" :key="a.id">
                  <div v-if="appointmentDisplayState(a,adminNowKey)!=='upcoming' && (index===0 || appointmentDisplayState(displayedAppointments[index-1],adminNowKey)==='upcoming')" class="appointment-history-divider"><span>Historial del día</span><small>Finalizadas o con hora vencida</small></div>
                  <article class="appointment-card" :class="[`is-${appointmentDisplayState(a,adminNowKey)}`,{'is-muted':appointmentDisplayState(a,adminNowKey)!=='upcoming'}]">
                    <div class="appt-time"><strong>{{a.time || a.starts_at?.slice(11,16)}}</strong><small>{{a.service?.duration_minutes}} MIN</small></div>
                    <div class="appt-main"><div class="appt-top"><strong>{{a.client?.name}}</strong><span v-if="a.client?.booking_restricted" class="restriction-badge">Restringido</span><span v-if="appointmentDisplayState(a,adminNowKey)==='past'" class="status-pill past">Hora pasada</span><span v-else class="status-pill" :class="a.status">{{a.status==='completed' && a.auto_completed ? 'Atendida (automática)' : statusLabel(a.status)}}</span></div><p>{{a.service?.name}} · {{a.barber_name || a.barber?.name || 'Profesional eliminado'}}<span v-if="a.price_cents!=null"> · {{money(a.price_cents)}}</span></p><div class="appointment-contact"><a :href="'tel:'+a.client?.phone" class="phone-link"><Phone :size="12"/> {{a.client?.phone}}</a><a :href="whatsappContactUrl(a.client?.phone,a.client?.name)" target="_blank" rel="noopener noreferrer" class="whatsapp-link" aria-label="Contactar por WhatsApp"><MessageCircle :size="14"/> WhatsApp</a><template v-if="['no_show','cancelled'].includes(a.status) || a.client?.booking_restricted"><button v-if="a.client?.booking_restricted" type="button" class="booking-restriction-action enable" @click="releaseClient(a.client)" :disabled="busy"><ShieldCheck :size="14"/> Habilitar reservas</button><button v-else type="button" class="booking-restriction-action restrict" @click="restrictClient(a.client,a.id)" :disabled="busy"><Ban :size="14"/> Restringir reservas</button></template></div><div v-if="a.status==='confirmed' || (a.status==='completed' && a.auto_completed)" class="appt-actions"><button v-if="a.status==='confirmed'" @click="changeStatus(a,'completed')" :disabled="busy"><CheckCircle2 :size="14"/> Atendió</button><button @click="changeStatus(a,'no_show')" :disabled="busy"><Ban :size="14"/> {{a.status==='completed' ? 'Corregir: no asistió' : 'No asistió'}}</button><button v-if="a.status==='confirmed'" @click="changeStatus(a,'cancelled')" :disabled="busy" class="danger-text">Cancelar</button></div></div>
                  </article>
                </template>
              </div>
            </template>

            <template v-else-if="activeTab==='horarios'">
              <div class="panel-head"><div><span class="overline">DISPONIBILIDAD</span><h2>Horarios</h2></div></div>
              <p class="section-description">Organiza los turnos de cada barbero y bloquea días sin atención.</p>
              <div class="schedule-settings"><label class="form-label select-barber">Barbero<select v-model="scheduleBarber" @change="loadSchedules" :disabled="!activeBarbers.length"><option v-if="!activeBarbers.length" :value="null" disabled>No hay barberos activos</option><option v-for="b in activeBarbers" :key="b.id" :value="b.id">{{b.name}}</option></select></label><label class="form-label booking-window">Días disponibles para reservar<input type="number" v-model.number="scheduleBookingDays" min="1" max="90"/><small>Incluye el día de hoy.</small></label></div>
              <h3 class="subheading">Horario semanal</h3>
              <div class="rules schedule-rules"><section v-for="r in rules" :key="r.weekday" class="schedule-day"><div class="schedule-day-head"><strong>{{weekNames[r.weekday]}}</strong><button class="text-action" @click="addScheduleBlock(r)" :disabled="r.blocks.length>=4"><Plus :size="14"/> Agregar bloque</button></div><div v-if="!r.blocks.length" class="closed-day">Sin atención</div><div v-for="(block,index) in r.blocks" :key="index" class="schedule-block"><span class="block-number">{{index+1}}</span><input type="time" v-model="block.opens_at" step="1800" :aria-label="`Inicio ${weekNames[r.weekday]} bloque ${index+1}`"/><span>a</span><input type="time" v-model="block.closes_at" step="1800" :aria-label="`Fin ${weekNames[r.weekday]} bloque ${index+1}`"/><button class="icon-button block-remove" @click="removeScheduleBlock(r,index)" aria-label="Eliminar bloque"><X :size="16"/></button></div></section></div>
              <p class="field-hint">Los cambios no cancelan las reservas que ya fueron confirmadas.</p>
              <button class="gold-button save-button" @click="saveSchedule" :disabled="busy||!rules.length"><Save :size="17"/> Guardar horarios</button>
              <div class="divider"></div>
              <h3 class="subheading">Días bloqueados</h3><p class="section-description">Vacaciones, feriados o ausencias. El rango incluye ambas fechas y solo afecta al barbero seleccionado.</p>
              <form class="inline-form time-off-form" @submit.prevent="blockDay"><label class="form-label">Desde<input type="date" v-model="offDay" :min="setup.today" @change="!offEnd||offEnd<offDay ? offEnd=offDay : null" required/></label><label class="form-label">Hasta<input type="date" v-model="offEnd" :min="offDay||setup.today" required/></label><label class="form-label">Motivo (opcional)<input v-model="offReason" placeholder="Descanso, viaje…"/></label><button class="secondary-button" type="submit" :disabled="busy||!scheduleBarber"><CalendarOff :size="16"/> Bloquear rango</button></form>
              <div class="simple-list"><div v-for="off in timeOffs" :key="off.id" class="simple-row time-off-row"><span><CalendarOff :size="17"/><span><strong>{{dateLabel(off.day.slice(0,10))}}<template v-if="off.ends_on && off.ends_on.slice(0,10)!==off.day.slice(0,10)"> — {{dateLabel(off.ends_on.slice(0,10))}}</template></strong><small>{{off.reason || 'Sin atención'}}</small></span></span><button @click="unblockDay(off)" class="text-action">Habilitar</button></div><div v-if="!timeOffs.length" class="quiet-empty">No hay rangos bloqueados para este barbero.</div></div>
            </template>

            <template v-else-if="activeTab==='equipo'">
              <div class="panel-head"><div><span class="overline">PERSONAL</span><h2>Barberos</h2></div><span class="counter">{{barbers.length}} en total</span></div>
              <div class="simple-list">
                <div v-for="b in barbers" :key="b.id" class="simple-row staff-row barber-directory-row">
                  <span class="staff-info">
                    <span class="staff-avatar"><img v-if="b.photo_url" :src="b.photo_url" alt="" @error="b.photo_url=null"/><template v-else>{{b.name[0]}}</template></span>
                    <span class="barber-directory-copy">
                      <strong>{{b.name}}</strong><small>{{b.subtitle || 'Barbero'}}</small>
                      <small class="barber-account-state" :class="{enabled:b.account?.barber_access_enabled && b.active}">{{!b.account?'Sin acceso':b.account.barber_access_enabled && b.active?'Acceso habilitado':'Acceso deshabilitado'}}</small><small class="barber-directory-meta"><span class="barber-state" :class="{inactive:!b.active}"><span aria-hidden="true" class="barber-state-dot"></span>{{b.active?'Activo':'Inactivo'}}</span><span v-if="b.pending_appointments_count">{{b.pending_appointments_count}} {{b.pending_appointments_count===1?'cita pendiente':'citas pendientes'}}</span></small>
                    </span>
                  </span>
                  <span class="row-controls barber-directory-actions">
                    <button type="button" class="icon-button" @click="accountBarber=b" :disabled="busy" :aria-label="'Gestionar acceso de '+b.name" title="Gestionar acceso"><ShieldCheck :size="16"/></button><button type="button" class="icon-button" @click="editBarber(b)" :disabled="busy" :aria-label="'Editar a '+b.name" title="Editar"><Pencil :size="16"/></button>
                    <button type="button" class="icon-button barber-toggle-button" :class="{inactive:!b.active}" @click="toggleBarber(b)" :disabled="busy" :aria-label="(b.active?'Desactivar a ':'Activar a ')+b.name" :title="b.active?'Desactivar':'Activar'"><Power :size="16"/></button>
                    <button class="icon-button delete-button" type="button" @click="deleteBarber(b)" :disabled="busy" :aria-label="'Eliminar a '+b.name" title="Eliminar"><Trash2 :size="16"/></button>
                  </span>
                </div>
                <div v-if="!barbers.length" class="quiet-empty">Aún no hay barberos registrados.</div>
              </div>
              <div class="divider"></div>
              <section id="barber-editor" class="barber-editor">
                <h3 class="subheading">{{editingBarber?'Editar barbero':'Agregar barbero'}}</h3>
                <form class="barber-editor-form" @submit.prevent="saveBarber">
                  <div class="barber-editor-photo photo-uploader compact-photo-uploader">
                    <div class="compact-photo-row">
                      <div class="compact-photo-preview">
                        <span class="staff-avatar barber-editor-avatar">
                          <img v-if="barberPhotoUrl" :src="barberPhotoUrl" alt="Foto del barbero" @error="barberPhotoFailed"/>
                          <ImagePlus v-else :size="24" aria-hidden="true"/>
                        </span>
                      </div>
                      <div class="compact-photo-copy">
                        <strong>Foto del barbero</strong>
                        <small v-if="barberPhotoProcessing" role="status">Optimizando fotografía…</small>
                        <small v-else-if="newBarber.photo" class="compact-photo-selected">{{barberPhotoOriginal?.name || newBarber.photo.name}}</small>
                        <small v-if="newBarber.photo && barberPhotoOriginal?.optimized" class="compact-photo-selected">{{formatPhotoBytes(barberPhotoOriginal.size)}} → {{barberPhotoSize}} · Optimizada</small>
                        <small v-else-if="newBarber.photo">{{barberPhotoSize}} · Lista para guardar</small>
                        <small v-else-if="newBarber.remove_photo">Se quitará al guardar.</small>
                        <small v-else-if="!barberPhotoProcessing && barberPhotoAvailable">JPG, PNG o WEBP · Máx. de envío {{barberPhotoLimitText}}</small>
                        <small v-else-if="!barberPhotoProcessing">Carga no disponible en el servidor.</small>
                      </div>
                      <div class="compact-photo-actions">
                        <input ref="barberPhotoInput" type="file" :accept="barberPhotoAccept" hidden :disabled="busy || barberPhotoProcessing || !barberPhotoAvailable" @change="selectBarberPhoto"/>
                        <button type="button" class="icon-button compact-photo-upload" :disabled="busy || barberPhotoProcessing || !barberPhotoAvailable" @click="barberPhotoInput?.click()" :aria-label="barberPhotoUrl?'Cambiar fotografía':'Subir fotografía'" :title="barberPhotoUrl?'Cambiar fotografía':'Subir fotografía'"><Upload :size="18"/></button>
                        <button v-if="barberPhotoUrl" type="button" class="icon-button delete-button" :disabled="busy" @click="removeBarberPhoto" :aria-label="newBarber.photo?'Descartar foto seleccionada':'Quitar foto'" :title="newBarber.photo?'Descartar foto seleccionada':'Quitar foto'"><X :size="16"/></button>
                        <button v-else-if="newBarber.remove_photo" type="button" class="icon-button" :disabled="busy" @click="restoreBarberPhoto" aria-label="Restaurar foto actual" title="Restaurar foto actual"><ArrowLeft :size="16"/></button>
                      </div>
                    </div>
                    <div v-if="barberPhotoError" class="photo-upload-error" role="alert"><AlertCircle :size="15"/><span>{{barberPhotoError}}</span><button type="button" class="text-action" :disabled="busy" @click="resetBarberPhotoSelection">Continuar sin esta foto</button></div>
                  </div>
                  <label class="form-label">Nombre<input v-model="newBarber.name" required minlength="2" maxlength="100" placeholder="Nombre completo"/></label>
                  <label class="form-label">Descripción<input v-model="newBarber.subtitle" maxlength="120" placeholder="Especialista en degradados"/></label>
                  <div class="barber-editor-actions"><button class="gold-button" type="submit" :disabled="busy || barberPhotoProcessing || !!barberPhotoError"><component :is="editingBarber?Save:Plus" :size="16"/> {{editingBarber?'Guardar cambios':'Agregar barbero'}}</button><button v-if="editingBarber" type="button" class="secondary-button" @click="resetBarberForm" :disabled="busy">Cancelar</button></div>
                </form>
              </section>
              <p class="field-hint">Eliminar un barbero conserva su historial de reservas. Si tiene citas pendientes, deberás confirmar su cancelación.</p>
            </template>

            <template v-else-if="activeTab==='clientes'">
              <div class="panel-head client-panel-head">
                <div><span class="overline">DIRECTORIO</span><h2>Clientes</h2><p class="section-description">Consulta el historial y gestiona las reservas de tus clientes.</p></div>
                <span class="counter">{{clients.length}} {{clients.length===1?'cliente visible':'clientes visibles'}}</span>
              </div>
              <form class="search-row client-search" @submit.prevent="loadClients">
                <input v-model="clientSearch" type="search" aria-label="Buscar cliente por nombre o celular" placeholder="Buscar por nombre o celular…"/>
                <button type="submit" class="secondary-button" :disabled="clientsLoading">Buscar</button>
                <button v-if="clientSearch" type="button" class="text-action" @click="clientSearch='';loadClients()" :disabled="clientsLoading">Limpiar</button>
              </form>
              <div class="client-directory" :aria-busy="clientsLoading">
                <div v-if="clientsLoading && !clients.length" class="quiet-empty" role="status">Buscando clientes…</div>
                <article v-for="c in clients" :key="c.id" class="client-card" :class="{archived:!c.active,'client-restricted':c.booking_restricted}">
                  <div class="client-card-summary">
                    <div class="client-identity">
                      <div class="client-avatar" aria-hidden="true">{{c.name.substring(0,1).toUpperCase()}}</div>
                      <div class="client-data">
                        <div class="client-name"><strong>{{c.name}}</strong></div>
                        <a :href="'tel:'+c.phone"><Phone :size="14"/> {{c.phone}}</a>
                        <div class="client-statuses">
                          <span v-if="!c.active" class="archived-badge">Archivado</span>
                          <span v-if="c.booking_restricted" class="restriction-badge"><Ban :size="12"/> Reservas restringidas</span>
                          <span v-else-if="c.active" class="client-active-badge"><CheckCircle2 :size="12"/> Reservas habilitadas</span>
                        </div>
                      </div>
                    </div>
                    <dl class="client-metrics" aria-label="Historial de citas">
                      <div><dt>Atendidas</dt><dd>{{c.visits ?? 0}}</dd></div>
                      <div :class="{'metric-alert':Number(c.no_shows)>0}"><dt>Inasistencias</dt><dd>{{c.no_shows ?? 0}}</dd></div>
                      <div :class="{'metric-cancelled':Number(c.cancellations)>0}"><dt>Canceladas</dt><dd>{{c.cancellations ?? 0}}</dd></div>
                    </dl>
                  </div>
                  <p v-if="c.booking_restricted" class="client-restriction-info"><ShieldCheck :size="15"/> Las próximas citas se coordinan directamente con la barbería.</p>
                  <p v-if="c.notes" class="client-notes">{{c.notes}}</p>
                  <div class="client-actions">
                    <div class="client-action-group">
                      <a :href="whatsappContactUrl(c.phone,c.name)" target="_blank" rel="noopener noreferrer" class="whatsapp-link"><MessageCircle :size="15"/> WhatsApp</a>
                      <button v-if="c.booking_restricted" type="button" class="gold-button client-book-action" @click="manualForClient(c)" :disabled="busy"><CalendarDays :size="15"/> Asignar cita</button>
                      <button v-if="c.booking_restricted" type="button" class="booking-restriction-action enable" @click="releaseClient(c)" :disabled="busy"><ShieldCheck :size="14"/> Habilitar reservas</button>
                      <button v-else-if="c.last_restrictable_appointment_id" type="button" class="booking-restriction-action restrict" @click="restrictClient(c,c.last_restrictable_appointment_id)" :disabled="busy"><Ban :size="14"/> Restringir reservas</button>
                    </div>
                    <div class="client-action-group client-management-actions">
                      <button v-if="c.last_restrictable_appointment_id || c.booking_restricted" type="button" class="text-action" @click="viewRestrictionHistory(c)" :disabled="busy"><Clock3 :size="15"/> Historial de restricciones</button>
                      <button type="button" class="text-action" @click="editClient(c)" :disabled="busy"><Pencil :size="15"/> Editar</button>
                      <button type="button" class="text-action" @click="toggleClient(c)" :disabled="busy">{{c.active?'Archivar':'Reactivar'}}</button>
                    </div>
                  </div>
                </article>
                <div v-if="!clientsLoading && !clients.length" class="admin-empty client-empty"><UsersRound :size="28"/>{{clientSearch?'No se encontraron clientes con esa búsqueda.':'Aún no hay clientes registrados.'}}</div>
              </div>
              <section class="client-register">
                <h3 class="subheading">Registrar cliente</h3>
                <p class="section-description">Agrega un cliente al directorio sin crear una cita.</p>
                <form class="inline-form" @submit.prevent="saveClient">
                  <label class="form-label">Nombre<input v-model="newClient.name" required minlength="3" placeholder="Nombre y apellido"/></label>
                  <label class="form-label">Celular<input v-model="newClient.phone" required inputmode="numeric" placeholder="987654321"/></label>
                  <button class="secondary-button" type="submit" :disabled="busy"><Plus :size="16"/> Registrar</button>
                </form>
                <p class="field-hint">Las inasistencias se registran en Agenda. Archivar un cliente no elimina su historial.</p>
              </section>
            </template>

            <PortalSettings v-else-if="['avisos','precios'].includes(activeTab)" :key="activeTab" :mode="activeTab" :api="api" :services="services" :today="setup.today"/>
            <template v-else-if="activeTab==='servicios'">
              <div class="panel-head"><div><span class="overline">TU CARTA</span><h2>Servicios</h2></div></div>
              <div class="service-admin-list"><div v-for="s in services" :key="s.id" class="service-edit"><label class="form-label">Servicio<input v-model="s.name" /></label><label class="form-label">Minutos<input type="number" v-model.number="s.duration_minutes" min="15" max="180" step="15"/></label><label class="form-label">Precio (S/)<input type="number" min="0" step="0.01" :value="(Number(s.price_cents)/100).toFixed(2)" @change="s.price_cents=Math.round(Number($event.target.value||0)*100)"/></label><label class="service-toggle"><input type="checkbox" v-model="s.active"/> Visible</label><div class="service-actions"><button class="icon-button" @click="updateService(s)" aria-label="Guardar servicio"><Save :size="17"/></button><button class="icon-button delete-button" @click="deleteService(s)" aria-label="Eliminar servicio"><Trash2 :size="17"/></button></div></div></div>
              <div class="divider"></div><h3 class="subheading">Nuevo servicio</h3><form class="inline-form" @submit.prevent="saveService"><label class="form-label">Nombre<input v-model="newService.name" required placeholder="Corte premium"/></label><label class="form-label">Minutos<input type="number" v-model.number="newService.duration_minutes" required min="15" max="180" step="15"/></label><label class="form-label">Precio (S/)<input type="number" v-model="newService.price" required min="0" step="0.01" placeholder="35.00"/></label><button class="secondary-button" type="submit" :disabled="busy"><Plus :size="16"/> Crear</button></form><p class="field-hint">Los servicios se muestran al cliente con el precio en soles y la duración estimada.</p>
            </template>
          </section>
        </div>
      </template>
    </main>
    <footer class="footer wrap">
      <span class="footer-copy">© {{new Date().getFullYear()}} Elegant Lion Barbershop</span>
      <div class="footer-branding">
        <span class="footer-motto">ESTILO · PRECISIÓN · ELEGANCIA</span>
        <a class="footer-developer" href="https://www.ofsystem.com.pe/" target="_blank" rel="noopener noreferrer" aria-label="OfSystem, desarrollador de Elegant Lion">
          <span>DESARROLLADO POR</span>
          <img :src="'/ofsystem-logo-blanco.png'" alt="OfSystem" width="118" height="35" loading="lazy" decoding="async"/>
        </a>
      </div>
    </footer>
    <BarberAccount v-if="accountBarber" :barber="accountBarber" :api="api" @close="accountBarber=null" @saved="accountBarber=null;loadAdmin();notify('Acceso del barbero actualizado')"/>
    <div v-if="restrictionHistory" class="modal-backdrop" @click.self="restrictionHistory=null"><section class="modal" role="dialog" aria-modal="true" aria-labelledby="restriction-history-title"><div class="modal-head"><h2 id="restriction-history-title">Historial de restricciones</h2><button class="icon-button" @click="restrictionHistory=null" aria-label="Cerrar"><X :size="19"/></button></div><p>{{restrictionHistory.name}}</p><div v-if="!restrictionHistory.items.length" class="quiet-empty">No hay restricciones registradas.</div><div v-else class="simple-list"><article v-for="r in restrictionHistory.items" :key="r.id" class="simple-row"><div><strong>{{r.released_at ? 'Levantada' : 'Vigente'}} · Cita #{{r.appointment_id}}</strong><p>{{r.reason}}</p><small>{{r.restricted_at}} · {{r.restricted_by_name || 'Usuario no disponible'}}</small><p v-if="r.released_at">Habilitada: {{r.released_at}} · {{r.released_by_name || 'Usuario no disponible'}}<br/>{{r.release_reason}}</p></div></article></div></section></div>
    <div v-if="showManual" class="modal-backdrop" @click.self="showManual=false" role="presentation"><section class="modal" role="dialog" aria-modal="true" aria-labelledby="manual-title"><div class="modal-head"><h2 id="manual-title">Nueva reserva manual</h2><button class="icon-button" @click="showManual=false" aria-label="Cerrar"><X :size="19"/></button></div><form @submit.prevent="saveManual" class="manual-form"><label class="form-label">Barbero<select v-model="manual.barber_id" @change="loadManualSlots"><option v-for="b in activeBarbers" :key="b.id" :value="b.id">{{b.name}}</option></select></label><label class="form-label">Servicio<select v-model="manual.service_id" @change="loadManualSlots"><option v-for="s in services.filter(s=>s.active)" :key="s.id" :value="s.id">{{s.name}}</option></select></label><label class="form-label">Fecha<input type="date" :min="setup.today" :max="manualBookingMaxDate" v-model="manual.date" @change="loadManualSlots" required/></label><label class="form-label">Hora<select v-model="manual.time" required><option disabled value="">Selecciona horario</option><option v-for="t in manualSlots" :key="t">{{t}}</option></select></label><label class="form-label">Nombre del cliente<input v-model="manual.client_name" minlength="3" required placeholder="Nombre completo"/></label><label class="form-label">Celular<input v-model="manual.phone" required inputmode="numeric" placeholder="987654321"/></label><label class="form-label full">Notas (opcional)<input v-model="manual.notes" maxlength="1000" placeholder="Observaciones internas"/></label><p v-if="manualQuote" class="full manual-price-summary">Total: <strong>{{money(manualQuote.price_cents)}}</strong><span v-if="manualQuote.temporary"> · Tarifa temporal</span></p><button class="btn-main full" :disabled="busy||!manual.time||!manualQuote">{{busy?'Guardando…':'Crear cita'}} <ArrowRight :size="18"/></button></form></section></div>
  </div>
</template>
