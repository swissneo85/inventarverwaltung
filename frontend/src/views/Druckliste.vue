<template>
  <div class="druckliste-page">
    <div class="page-header">
      <h1>Druckliste</h1>
      <button v-if="eintraege.length" type="button" class="btn btn-secondary" @click="leeren">Liste leeren</button>
    </div>

    <div class="card einstellungen">
      <div class="auswahl">
        <label>
          Vorlage
          <select v-model="vorlage" @change="einstellungGeaendert">
            <option v-for="v in VORLAGEN" :key="v.id" :value="v.id">{{ v.name }}</option>
          </select>
        </label>
        <label>
          Band
          <select v-model.number="bandbreite" @change="einstellungGeaendert">
            <option v-for="b in bandbreiten" :key="b" :value="b">{{ b }} mm</option>
          </select>
        </label>
      </div>
      <DruckerStatus :bandbreite="bandbreite" verwaltung />
    </div>

    <div v-if="laedt" class="card leer">Wird geladen…</div>

    <div v-else-if="!eintraege.length" class="card leer">
      <p>Die Druckliste ist leer.</p>
      <p class="muted">
        Etiketten sammeln: bei einem Gegenstand, einer Box oder einem Raum auf «Zur Druckliste» tippen,
        oder in den Listen «Auswählen» benutzen. Mit dem Filter «Ohne Etikett» findest du, was noch keines hat.
      </p>
    </div>

    <template v-else>
      <div class="card eintraege">
        <div v-for="e in eintraege" :key="e.id" class="eintrag">
          <span class="kennung">{{ e.kennung }}</span>
          <div class="eintrag-text">
            <div class="name">{{ e.name }}</div>
            <input
              v-if="vorlage === 'qr_angaben'"
              v-model="e.override_text"
              type="text"
              maxlength="120"
              :placeholder="e.art === 'box' ? `Inhaltsvermerk: ${e.standard_text}` : `Text: ${e.standard_text}`"
              class="override"
              @change="overrideSpeichern(e)"
            >
            <div v-if="e.etikett_gedruckt_am" class="muted klein">Etikett schon gedruckt am {{ datum(e.etikett_gedruckt_am) }}</div>
          </div>
          <button type="button" class="entfernen" title="Von der Liste nehmen" @click="entfernen(e)">✕</button>
        </div>
      </div>

      <div class="card vorschau-karte">
        <div class="vorschau-kopf">
          <h2>Vorschau</h2>
          <span v-if="etiketten.length" class="muted">
            {{ etiketten.length }} {{ etiketten.length === 1 ? 'Etikett' : 'Etiketten' }} · etwa {{ gesamtMm }} mm Band
          </span>
        </div>
        <p v-for="h in hinweise" :key="h" class="hinweis">{{ h }}</p>
        <div class="streifen" :class="{ veraltet: vorschauLaedt }">
          <template v-for="(et, i) in etiketten" :key="i">
            <span v-if="i > 0" class="halbschnitt" title="Halbschnitt"></span>
            <img :src="et.bild" :alt="`Etikett ${et.kennung}`" class="etikett-bild">
          </template>
        </div>
        <p class="muted klein">Zwischen den Etiketten macht der Drucker einen Halbschnitt, am Schluss einen Vollschnitt.</p>
      </div>

      <div class="aktionen">
        <button type="button" class="btn btn-primary" :disabled="druckt || !etiketten.length" @click="allesDrucken">
          {{ druckt ? 'Wird gesendet…' : `Drucken (${eintraege.length})` }}
        </button>
      </div>
    </template>

    <div class="card auftraege" v-if="status?.auftraege?.length">
      <h2>Letzte Aufträge</h2>
      <div v-for="a in status.auftraege" :key="a.id" class="auftrag">
        <span class="auftrag-id">#{{ a.id }}</span>
        <span :class="['auftrag-status', a.status]">{{ STATUS[a.status] || a.status }}</span>
        <span>{{ a.anzahl }} × {{ a.bandbreite }} mm</span>
        <span class="muted">{{ a.erstellt_von }} · {{ datum(a.erstellt_am) }}</span>
        <span v-if="a.fehler" class="fehler">{{ a.fehler }}</span>
      </div>
    </div>

    <details class="card teststreifen">
      <summary>Teststreifen zum Einstellen</summary>
      <p class="muted klein">
        Druckt dieselbe Kennung mit Ruhezone 0, 1 und 2 Modulen («RZ 0» bis «RZ 2») und danach «Nur QR»
        zum Prüfen der Zentrierung. Mit dem Handy scannen und die beste Ruhezone in der Konfiguration eintragen.
      </p>
      <div class="auswahl">
        <label>
          Band
          <select v-model.number="testBand">
            <option v-for="b in bandbreiten" :key="b" :value="b">{{ b }} mm</option>
          </select>
        </label>
        <label>
          Kennung
          <input v-model="testKennung" type="text" maxlength="8" class="test-kennung">
        </label>
        <button type="button" class="btn btn-secondary" @click="teststreifen">Teststreifen drucken</button>
      </div>
    </details>

    <AgentVerwaltung v-if="auth.isAdmin" :download="status?.agent_download || ''" />
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { debounce } from 'lodash'
import { useToast } from 'vue-toastification'
import api from '@/services/api'
import { useDruck, VORLAGEN } from '@/composables/useDruck'
import DruckerStatus from '@/components/DruckerStatus.vue'
import AgentVerwaltung from '@/components/AgentVerwaltung.vue'
import { useAuthStore } from '@/stores/auth'

const STATUS = { pending: 'wartet', printing: 'druckt', done: 'gedruckt', failed: 'Fehler' }

const toast = useToast()
const auth = useAuthStore()
const { status, ladeStatus, drucken, gemerkteVorlage, standardBandbreite, merken } = useDruck()

const eintraege = ref([])
const etiketten = ref([])
const hinweise = ref([])
const laedt = ref(true)
const vorschauLaedt = ref(false)
const druckt = ref(false)
const vorlage = ref(gemerkteVorlage())
const bandbreite = ref(24)
const testBand = ref(12)
const testKennung = ref('I145')

const bandbreiten = computed(() => status.value?.bandbreiten || [9, 12, 18, 24])
const gesamtMm = computed(() => Math.round(etiketten.value.reduce((s, e) => s + e.breite_mm, 0)))

function datum(iso) {
  return iso ? new Date(iso).toLocaleString('de-CH', { dateStyle: 'short', timeStyle: 'short' }) : ''
}

async function ladeListe() {
  const res = await api.get('/print/list')
  eintraege.value = res.data.data
}

async function vorschauLaden() {
  if (!eintraege.value.length) {
    etiketten.value = []
    hinweise.value = []
    return
  }
  vorschauLaedt.value = true
  try {
    const res = await api.post('/print/preview', {
      vorlage: vorlage.value,
      bandbreite: bandbreite.value,
      eintraege: auftragsEintraege(),
    })
    etiketten.value = res.data.data.etiketten
    hinweise.value = res.data.data.hinweise
  } finally {
    vorschauLaedt.value = false
  }
}
const vorschauSpaeter = debounce(vorschauLaden, 250)

function auftragsEintraege() {
  return eintraege.value.map(e => ({ art: e.art, id: e.ziel_id, override_text: e.override_text || null }))
}

function einstellungGeaendert() {
  merken(vorlage.value, bandbreite.value)
  vorschauSpaeter()
}

async function overrideSpeichern(e) {
  await api.patch(`/print/list/${e.id}`, { override_text: e.override_text || null })
  vorschauSpaeter()
}

async function entfernen(e) {
  const res = await api.delete(`/print/list/${e.id}`)
  eintraege.value = res.data.data
  vorschauSpaeter()
}

async function leeren() {
  if (!confirm('Alle Einträge von der Druckliste nehmen?')) return
  await api.delete('/print/list')
  eintraege.value = []
  vorschauLaden()
}

async function allesDrucken() {
  druckt.value = true
  try {
    await drucken(auftragsEintraege(), { vorlage: vorlage.value, bandbreite: bandbreite.value, ausListe: true })
    await ladeListe()
    vorschauLaden()
  } finally {
    druckt.value = false
  }
}

async function teststreifen() {
  const res = await api.post('/print/test', { bandbreite: testBand.value, kennung: testKennung.value.trim() || 'I145' })
  toast.success(res.data.message)
  ladeStatus()
}

onMounted(async () => {
  try {
    await Promise.all([ladeListe(), ladeStatus()])
    bandbreite.value = standardBandbreite()
    testBand.value = bandbreite.value
    await vorschauLaden()
  } finally {
    laedt.value = false
  }
})
</script>

<style scoped>
.druckliste-page { max-width: 1000px; display: flex; flex-direction: column; gap: 1rem; }
.page-header { display: flex; align-items: center; justify-content: space-between; gap: 1rem; }
.card { padding: 1rem 1.25rem; }
h2 { font-size: 1rem; margin-bottom: 0.5rem; }
.muted { color: var(--text-muted); }
.klein { font-size: 0.8rem; }

.einstellungen { display: flex; flex-direction: column; gap: 0.75rem; }
.auswahl { display: flex; gap: 0.75rem; flex-wrap: wrap; align-items: flex-end; }
.auswahl label { display: flex; flex-direction: column; gap: 0.25rem; font-size: 0.85rem; font-weight: 500; }
.auswahl select, .auswahl input { padding: 0.5rem; border: 1px solid #d1d5db; border-radius: 8px; min-height: 40px; }
.test-kennung { width: 7rem; text-transform: uppercase; }

.leer p + p { margin-top: 0.5rem; font-size: 0.9rem; }

.eintraege { padding: 0.25rem 0; }
.eintrag {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding: 0.6rem 1.25rem;
  border-bottom: 1px solid #f3f4f6;
}
.eintrag:last-child { border-bottom: none; }
.kennung { font-weight: 700; font-family: ui-monospace, monospace; min-width: 4rem; }
.eintrag-text { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 0.3rem; }
.name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.override { padding: 0.4rem 0.6rem; border: 1px solid #d1d5db; border-radius: 6px; min-height: 36px; width: 100%; }
.entfernen {
  border: none;
  background: none;
  color: #9ca3af;
  font-size: 1.1rem;
  width: 44px;
  height: 44px;
  border-radius: 8px;
}
.entfernen:hover { background: var(--bg-danger); color: var(--text-danger); }

.vorschau-kopf { display: flex; align-items: baseline; justify-content: space-between; gap: 1rem; flex-wrap: wrap; }
.streifen {
  display: flex;
  align-items: center;
  overflow-x: auto;
  padding: 0.75rem;
  background: #f3f4f6;
  border-radius: 8px;
  margin: 0.5rem 0;
  transition: opacity 0.15s;
}
.streifen.veraltet { opacity: 0.5; }
.etikett-bild {
  image-rendering: pixelated;
  height: 96px;
  background: white;
  flex-shrink: 0;
}
.halbschnitt {
  align-self: stretch;
  border-left: 2px dashed #9ca3af;
  margin: 0 2px;
  flex-shrink: 0;
}
.hinweis { font-size: 0.85rem; color: #92400e; }

.aktionen { display: flex; justify-content: flex-end; }

.auftrag {
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
  align-items: center;
  font-size: 0.85rem;
  padding: 0.35rem 0;
  border-bottom: 1px solid #f3f4f6;
}
.auftrag:last-child { border-bottom: none; }
.auftrag-id { font-family: ui-monospace, monospace; color: var(--text-muted); }
.auftrag-status { padding: 0.1rem 0.5rem; border-radius: 99px; font-size: 0.75rem; font-weight: 600; background: #f3f4f6; }
.auftrag-status.pending { background: #fef3c7; color: #92400e; }
.auftrag-status.printing { background: var(--bg-accent); color: var(--text-accent); }
.auftrag-status.done { background: #d1fae5; color: #065f46; }
.auftrag-status.failed { background: var(--bg-danger); color: var(--text-danger); }
.fehler { color: var(--text-danger); width: 100%; }

.teststreifen summary { cursor: pointer; font-weight: 600; }
.teststreifen[open] summary { margin-bottom: 0.5rem; }
.teststreifen p { margin-bottom: 0.75rem; }
</style>
