import { readonly, shallowRef, watch } from 'vue'

export const TOAST_DURATION = 3000
const current = shallowRef(null)
export const activeToast = readonly(current)
let timer
let sequence = 0

export function dismissToast() {
  clearTimeout(timer)
  timer = undefined
  current.value = null
}

export function showToast(message, type = 'success') {
  if (!message) return
  clearTimeout(timer)
  const id = ++sequence
  current.value = { id, message: String(message), type }
  timer = setTimeout(() => {
    if (current.value?.id === id) dismissToast()
  }, TOAST_DURATION)
}

// Consume operation feedback as events so identical consecutive messages
// still display and each new notification receives a full three seconds.
export function useToastFeedback(error, success, ...additionalErrors) {
  const bind = (source, type) => {
    if (!source) return
    watch(source, value => {
      if (!value) return
      showToast(value, type)
      source.value = ''
    }, { flush: 'sync' })
  }
  bind(error, 'error')
  bind(success, 'success')
  additionalErrors.forEach(source => bind(source, 'error'))
}
