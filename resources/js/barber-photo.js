// Optimize on the device, before PHP receives the multipart request.
export const MAX_SOURCE_BYTES = 25 * 1024 * 1024
export const MAX_SOURCE_PIXELS = 64_000_000
export const TARGET_BYTES = 512 * 1024
export const MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp']

export function fitDimensions(width, height, maxSide) {
  if (![width, height, maxSide].every(n => Number.isFinite(n) && n > 0)) throw new Error('La imagen no tiene dimensiones válidas.')
  const scale = Math.min(1, maxSide / Math.max(width, height))
  return { width: Math.max(1, Math.round(width * scale)), height: Math.max(1, Math.round(height * scale)) }
}

export function formatPhotoBytes(bytes) {
  if (bytes >= 1024 * 1024) return (Math.floor(bytes / (1024 * 1024) * 100) / 100).toLocaleString('es-PE', {maximumFractionDigits:2}) + ' MB'
  return Math.floor(bytes / 1024) + ' KB'
}

export function validatePhotoSource(file, limits) {
  if (!limits?.enabled || !Number.isFinite(limits.max_bytes) || limits.max_bytes < 1024) {
    throw new Error('La carga de fotografías no está disponible en el servidor.')
  }
  if (!file || !MIME_TYPES.includes(file.type)) throw new Error('Selecciona una imagen JPG, PNG o WEBP.')
  if (!file.size) throw new Error('El archivo está vacío. Selecciona otra imagen.')
  if (file.size > MAX_SOURCE_BYTES) throw new Error('La fotografía original supera 25 MB. Selecciona una imagen más pequeña.')
}

function canvasBlob(canvas, type, quality) {
  return new Promise((resolve, reject) => {
    canvas.toBlob(blob => blob ? resolve(blob) : reject(new Error('No se pudo comprimir la fotografía.')), type, quality)
  })
}

async function loadPhoto(file) {
  const url = URL.createObjectURL(file)
  const image = new Image()
  try {
    await new Promise((resolve, reject) => {
      image.onload = resolve
      image.onerror = () => reject(new Error('La fotografía no es válida o no se puede abrir.'))
      image.src = url
    })
    return {image, release: () => URL.revokeObjectURL(url)}
  } catch (error) {
    URL.revokeObjectURL(url)
    throw error
  }
}

export async function optimizeBarberPhoto(file, limits) {
  validatePhotoSource(file, limits)
  const target = Math.min(TARGET_BYTES, limits.max_bytes)
  const maxSide = Math.min(1024, limits.max_dimension || 4096)
  const {image, release} = await loadPhoto(file)
  let canvas
  try {
    const width = image.naturalWidth, height = image.naturalHeight
    if (!width || !height || width * height > MAX_SOURCE_PIXELS) {
      throw new Error('La fotografía tiene una resolución demasiado grande. Selecciona una imagen de hasta 64 megapíxeles.')
    }
    if (file.size <= target && Math.max(width, height) <= maxSide) return file

    canvas = document.createElement('canvas')
    const ctx = canvas.getContext('2d')
    if (!ctx) throw new Error('El navegador no permite optimizar esta imagen.')
    let side = maxSide
    // Try progressively smaller dimensions and quality; never exceed the server limit.
    for (let round = 0; round < 10; round++) {
      const size = fitDimensions(width, height, side)
      canvas.width = size.width
      canvas.height = size.height
      ctx.drawImage(image, 0, 0, size.width, size.height)
      for (const quality of [0.85, 0.72, 0.58, 0.42]) {
        let blob = await canvasBlob(canvas, 'image/webp', quality)
        if (blob.type !== 'image/webp') {
          // Some browsers do not encode WebP. Flatten transparency for JPEG fallback.
          ctx.globalCompositeOperation = 'destination-over'
          ctx.fillStyle = '#ffffff'
          ctx.fillRect(0, 0, size.width, size.height)
          ctx.globalCompositeOperation = 'source-over'
          blob = await canvasBlob(canvas, 'image/jpeg', quality)
        }
        if (MIME_TYPES.includes(blob.type) && blob.size > 0 && blob.size <= target) {
          const ext = blob.type === 'image/webp' ? 'webp' : blob.type === 'image/jpeg' ? 'jpg' : 'png'
          return new File([blob], 'foto-barbero.' + ext, {type:blob.type, lastModified:Date.now()})
        }
      }
      side = Math.max(32, Math.floor(side * 0.72))
    }
    throw new Error('No se pudo reducir la imagen al tamaño admitido ('+formatPhotoBytes(limits.max_bytes)+'). Selecciona otra fotografía.')
  } finally {
    release()
    if (canvas) { canvas.width = 0; canvas.height = 0 }
  }
}
