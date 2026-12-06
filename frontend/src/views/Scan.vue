<template>
  <div class="scan-page">
    <div class="page-header">
      <h1>QR-Code scannen</h1>
      <p>Scannen Sie einen QR-Code oder geben Sie die ID manuell ein.</p>
    </div>

    <!-- Camera Scanner -->
    <div class="card scan-card">
      <h2>Kamera-Scanner</h2>

      <div v-if="!cameraSupported" class="https-warning">
        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <circle cx="12" cy="12" r="10"></circle>
          <line x1="12" y1="8" x2="12" y2="12"></line>
          <line x1="12" y1="16" x2="12.01" y2="16"></line>
        </svg>
        <span>Kamerazugriff erfordert HTTPS. Bitte manuelle Eingabe verwenden.</span>
      </div>

      <div v-else class="camera-container">
        <!-- Kamera nicht aktiv: grosser Start-Button -->
        <div v-if="!cameraActive" class="scanner-start">
          <button @click="startCamera" class="btn-scan-start" :disabled="cameraLoading">
            📷 {{ cameraLoading ? 'Wird gestartet…' : 'Kamera starten' }}
          </button>
        </div>

        <!-- Kamera aktiv: Video + Stop-Button -->
        <div v-else class="scanner-active">
          <video ref="videoEl" autoplay playsinline muted class="scanner-video"></video>
          <canvas ref="canvasEl" class="camera-canvas"></canvas>
          <div class="scanner-overlay">
            <div class="scanner-frame"></div>
          </div>
          <button @click="stopCamera" class="btn-scan-stop">✕ Stoppen</button>
        </div>

        <div v-if="cameraError" class="camera-error">{{ cameraError }}</div>
        <div v-if="scanError" class="camera-error">{{ scanError }}</div>
      </div>
    </div>

    <!-- Manuelle Eingabe: Enter und Knopf schicken beide das Formular ab -->
    <div class="card scan-card">
      <h2>Manuelle Eingabe</h2>
      <p>Nummer vom Etikett eingeben, z. B. B12, I123 oder R3</p>

      <form @submit.prevent="handleScan(scanCode)" class="scan-form">
        <div class="form-group">
          <input
            v-model="scanCode"
            type="text"
            placeholder="z. B. B12"
            class="scan-input"
            autocapitalize="characters"
            autocomplete="off"
            enterkeyhint="go"
          />
        </div>
        <button type="submit" class="btn-primary" :disabled="!scanCode.trim() || suchen">Öffnen</button>
      </form>
      <div v-if="manualError" class="camera-error manual-error">{{ manualError }}</div>
    </div>
  </div>
</template>

<script setup>
import { ref, watch, onUnmounted } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import jsQR from 'jsqr'
import api from '@/services/api'
import { resolveScan } from '@/utils/scan'

const router = useRouter()
const route = useRoute()

const scanCode = ref('')
const scanError = ref('')
const manualError = ref('')
const suchen = ref(false)

const videoEl = ref(null)
const canvasEl = ref(null)
const cameraActive = ref(false)
const cameraLoading = ref(false)
const cameraError = ref('')
const cameraSupported = ref(!!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia))

let stream = null
let rafId = null
let lastScanned = ''

// /scan/:token beobachten statt nur beim ersten Laden: Vue verwendet die Seite weiter,
// wenn sie von /scan auf /scan/xyz wechselt (z. B. Link aus der Handykamera).
watch(
  () => route.params.token,
  async (token) => {
    if (token) {
      scanCode.value = String(token)
      await handleScan(String(token), { ersetzen: true })
    }
  },
  { immediate: true }
)

onUnmounted(() => {
  stopCamera()
})

async function startCamera() {
  cameraLoading.value = true
  cameraError.value = ''
  scanError.value = ''
  try {
    stream = await navigator.mediaDevices.getUserMedia({
      video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } }
    })
    cameraActive.value = true

    // iOS Safari braucht mehr Zeit als nextTick um das video-Element zu mounten
    await new Promise(resolve => setTimeout(resolve, 100))

    if (!videoEl.value) {
      cameraError.value = 'Kamera konnte nicht initialisiert werden'
      stopCamera()
      return
    }

    videoEl.value.srcObject = stream
    await videoEl.value.play()
    scanLoop()
  } catch (err) {
    cameraActive.value = false
    if (err.name === 'NotAllowedError') {
      cameraError.value = 'Kamera-Zugriff verweigert — bitte in den Einstellungen des Browsers erlauben'
    } else {
      cameraError.value = 'Kamera-Fehler: ' + (err.message || err)
    }
  } finally {
    cameraLoading.value = false
  }
}

function stopCamera() {
  if (rafId) { cancelAnimationFrame(rafId); rafId = null }
  if (stream) { stream.getTracks().forEach(t => t.stop()); stream = null }
  cameraActive.value = false
}

function scanLoop() {
  if (!cameraActive.value || !videoEl.value || !canvasEl.value) return

  const video = videoEl.value
  const canvas = canvasEl.value

  if (video.readyState === video.HAVE_ENOUGH_DATA) {
    canvas.width = video.videoWidth
    canvas.height = video.videoHeight
    const ctx = canvas.getContext('2d', { willReadFrequently: true })
    ctx.drawImage(video, 0, 0, canvas.width, canvas.height)
    const imageData = ctx.getImageData(0, 0, canvas.width, canvas.height)
    const code = jsQR(imageData.data, imageData.width, imageData.height, { inversionAttempts: 'dontInvert' })

    if (code && code.data && code.data !== lastScanned) {
      lastScanned = code.data
      handleQrResult(code.data)
    }
  }

  rafId = requestAnimationFrame(scanLoop)
}

async function handleQrResult(data) {
  const ok = await handleScan(data, { kamera: true })
  // Denselben Code erst nach 3 Sekunden wieder auswerten
  if (!ok) setTimeout(() => { lastScanned = '' }, 3000)
}

/**
 * Wertet Kamera, manuelle Eingabe und /scan/:token gleich aus.
 * Gibt true zurück, wenn eine Seite geöffnet wird.
 */
async function handleScan(data, { kamera = false, ersetzen = false } = {}) {
  const fehler = kamera ? scanError : manualError
  scanError.value = ''
  manualError.value = ''

  const ergebnis = resolveScan(data ?? scanCode.value)

  if (ergebnis.art === 'leer') return false

  if (ergebnis.art === 'pfad') return oeffnen(ergebnis.pfad, ersetzen)

  if (ergebnis.art === 'token') {
    suchen.value = true
    try {
      const res = await api.post('/scan', { token: ergebnis.token })
      const { type, data: objekt } = res.data.data
      return oeffnen(type === 'box' ? `/boxes/${objekt.id}` : `/items/${objekt.id}`, ersetzen)
    } catch (e) {
      fehler.value = e.response?.status === 404
        ? 'Diesen QR-Code kennt das Inventar nicht.'
        : 'Der QR-Code konnte nicht geprüft werden. Bitte nochmals versuchen.'
      return false
    } finally {
      suchen.value = false
    }
  }

  if (ergebnis.art === 'fremd') {
    // Nur anzeigen, nie öffnen
    fehler.value = 'Dieser QR-Code gehört nicht zum Inventar: ' + ergebnis.text
    return false
  }

  fehler.value = kamera
    ? 'Unbekannter QR-Code: ' + ergebnis.text
    : 'Nicht erkannt. Bitte die Nummer vom Etikett eingeben, z. B. B12.'
  return false
}

function oeffnen(pfad, ersetzen) {
  stopCamera()
  ersetzen ? router.replace(pfad) : router.push(pfad)
  return true
}
</script>

<style lang="scss" scoped>
.scan-page {
  max-width: 600px;
  margin: 0 auto;
}

.page-header {
  text-align: center;
  margin-bottom: 2rem;

  h1 { font-size: 1.5rem; font-weight: 600; margin: 0 0 0.5rem; }
  p { color: #6b7280; margin: 0; }
}

.scan-card {
  padding: 1.5rem;
  margin-bottom: 1.5rem;

  h2 { font-size: 1.125rem; font-weight: 600; margin: 0 0 0.5rem; }
  p { color: #6b7280; margin: 0 0 1rem; }
}

/* Camera */
.camera-container { display: flex; flex-direction: column; gap: 1rem; }

.scanner-start {
  padding: 0.5rem 0;
}

.btn-scan-start {
  width: 100%;
  padding: 1.25rem;
  background: #3b82f6;
  color: white;
  border: none;
  border-radius: 0.75rem;
  font-size: 1.1rem;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 0.5rem;

  &:disabled { opacity: 0.6; cursor: not-allowed; }
  &:hover:not(:disabled) { background: #2563eb; }
}

.scanner-active {
  position: relative;
  width: 100%;
  background: #000;
  border-radius: 8px;
  overflow: hidden;
  aspect-ratio: 4/3;
}

.scanner-video {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.camera-canvas {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  opacity: 0;
  pointer-events: none;
}

.scanner-overlay {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgba(0,0,0,0.4);
}

.scanner-frame {
  width: 60%;
  aspect-ratio: 1;
  border: 3px solid #22c55e;
  border-radius: 12px;
  box-shadow: 0 0 0 9999px rgba(0,0,0,0.4);
}

.btn-scan-stop {
  position: absolute;
  top: 0.75rem;
  right: 0.75rem;
  padding: 0.4rem 1rem;
  background: #ef4444;
  color: white;
  border: none;
  border-radius: 0.5rem;
  cursor: pointer;
  font-size: 0.875rem;

  &:hover { background: #dc2626; }
}

.camera-error {
  color: #dc2626;
  font-size: 0.875rem;
  text-align: center;
}

.https-warning {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  padding: 0.75rem 1rem;
  background: #fef3c7;
  border: 1px solid #f59e0b;
  border-radius: 8px;
  color: #92400e;
  font-size: 0.875rem;
}

/* Manual input */
.scan-form { display: flex; gap: 0.75rem; }

.scan-input {
  flex: 1;
  padding: 0.75rem 1rem;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  font-size: 1rem;

  &:focus {
    outline: none;
    border-color: #3b82f6;
    box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
  }
}

.manual-error { margin-top: 0.75rem; text-align: left; }
</style>
