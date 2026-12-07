// Etikettendruck: Druckliste, Einzeldruck, Agent-Status.
// Vorlage und Bandbreite merkt sich der Browser (localStorage), damit Einzeldruck
// und Druckliste dieselben Einstellungen nutzen.
import { ref } from 'vue'
import { useToast } from 'vue-toastification'
import api from '@/services/api'

const VORLAGE_KEY = 'druck-vorlage'
const BAND_KEY = 'druck-bandbreite'

export const VORLAGEN = [
  { id: 'nur_qr', name: 'Nur QR' },
  { id: 'qr_kennung', name: 'QR + Kennung' },
  { id: 'qr_angaben', name: 'QR + Angaben' },
]

export const ART_NAMEN = { item: 'Gegenstand', box: 'Box', room: 'Raum' }

// Geteilt zwischen allen Komponenten (ein Status für die ganze App)
const status = ref(null)

export function useDruck() {
  const toast = useToast()

  function gemerkteVorlage() {
    return localStorage.getItem(VORLAGE_KEY) || 'qr_kennung'
  }

  function gemerkteBandbreite() {
    const band = Number(localStorage.getItem(BAND_KEY))
    return band || null
  }

  function merken(vorlage, bandbreite) {
    if (vorlage) localStorage.setItem(VORLAGE_KEY, vorlage)
    if (bandbreite) localStorage.setItem(BAND_KEY, String(bandbreite))
  }

  async function ladeStatus() {
    try {
      const res = await api.get('/print/status')
      status.value = res.data.data
    } catch (e) {
      console.error('Druckstatus nicht geladen:', e)
    }
    return status.value
  }

  // Bandbreite: gemerkt, sonst die vom Agent gemeldete, sonst Standard vom Server
  function standardBandbreite() {
    return gemerkteBandbreite() || status.value?.standard_bandbreite || 24
  }

  // eintraege: [{ art: 'item'|'box'|'room', id }]
  async function zurDruckliste(eintraege) {
    if (!eintraege.length) return false
    try {
      const res = await api.post('/print/list', { eintraege })
      toast.success(res.data.message)
      return true
    } catch (e) {
      // Fehlermeldung zeigt der API-Interceptor
      return false
    }
  }

  // Sofort drucken (ein Auftrag). eintraege: [{ art, id, override_text? }]
  async function drucken(eintraege, { vorlage, bandbreite, ausListe = false } = {}) {
    const res = await api.post('/print/jobs', {
      eintraege,
      vorlage: vorlage || gemerkteVorlage(),
      bandbreite: bandbreite || standardBandbreite(),
      aus_liste: ausListe,
    })
    const daten = res.data.data
    for (const hinweis of daten.hinweise || []) toast.info(hinweis)
    if (daten.agent_online) {
      toast.success(res.data.message)
    } else {
      toast.warning(res.data.message)
    }
    ladeStatus()
    return daten
  }

  return {
    status,
    ladeStatus,
    zurDruckliste,
    drucken,
    gemerkteVorlage,
    standardBandbreite,
    merken,
  }
}
