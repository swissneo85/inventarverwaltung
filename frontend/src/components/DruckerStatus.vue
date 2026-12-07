<template>
  <!-- Neue Drucker-PCs, die sich gekoppelt haben (nur Admin) -->
  <div v-for="k in kopplungen" :key="k.id" class="kopplung">
    <div>
      <strong>Neuer Drucker – zulassen?</strong>
      <div class="klein">
        «{{ k.name }}»<span v-if="k.drucker"> · {{ k.drucker }}</span><span v-if="k.ip_address"> · {{ k.ip_address }}</span>
      </div>
    </div>
    <div class="knoepfe">
      <button type="button" class="btn btn-primary" @click="koppeln(k, 'zulassen')">Zulassen</button>
      <button type="button" class="btn btn-secondary" @click="koppeln(k, 'ablehnen')">Ablehnen</button>
    </div>
  </div>

  <div class="drucker-status" :class="{ online: agent?.online }">
    <span class="punkt" aria-hidden="true"></span>
    <span v-if="!status">Druckerstatus wird geladen…</span>
    <template v-else-if="agent?.online && druckerProblem">
      <span class="problem">PC verbunden, aber Drucker: {{ agent.druckerstatus }}</span>
    </template>
    <template v-else-if="agent?.online">
      <span v-if="agent.bandbreite">Drucker bereit · {{ agent.bandbreite }}-mm-Band eingelegt</span>
      <span v-else class="problem">Drucker verbunden – bitte das eingelegte Band wählen, vorher wird nichts gedruckt</span>
    </template>
    <template v-else-if="!agent?.id">
      <span>
        Noch kein Drucker verbunden.
        <a v-if="verwaltung && auth.isAdmin && status.agent_download" :href="status.agent_download">druck-agent.exe herunterladen</a>
      </span>
    </template>
    <template v-else>
      <span>Drucker offline – Aufträge warten, bis der PC läuft<span v-if="status.offen"> ({{ status.offen }} offen)</span></span>
    </template>
  </div>

  <!-- Der Windows-Treiber meldet das Band nicht: hier einstellen -->
  <div v-if="verwaltung && auth.isEditor && agent?.id && agent.bandbreite_quelle !== 'drucker'" class="band-einstellen">
    <label>
      Eingelegtes Band
      <select :value="agent.bandbreite || ''" @change="bandEinstellen($event.target.value)">
        <option value="">unbekannt</option>
        <option v-for="b in status.bandbreiten" :key="b" :value="b">{{ b }} mm</option>
      </select>
    </label>
    <span class="klein">Der Drucker meldet das Band nicht. Nach jedem Bandwechsel hier anpassen.</span>
  </div>

  <div v-if="bandPasstNicht" class="band-warnung">
    Gewählt sind {{ bandbreite }} mm, eingelegt ist {{ agent.bandbreite }}-mm-Band.
    Der Auftrag wartet, bis das passende Band eingelegt ist.
  </div>
  <div v-for="w in wartenAufBand" :key="w.band" class="band-warnung">
    {{ w.anzahl }} {{ w.anzahl === 1 ? 'Auftrag wartet' : 'Aufträge warten' }} auf {{ w.band }}-mm-Band.
  </div>
</template>

<script setup>
import { computed, onMounted, onBeforeUnmount } from 'vue'
import { useToast } from 'vue-toastification'
import api from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { useDruck } from '@/composables/useDruck'

const props = defineProps({
  // gewählte Bandbreite, für die Warnung «passt nicht zum eingelegten Band»
  bandbreite: { type: Number, default: null },
  // Druckliste: Kopplung, Band einstellen und laufend aktualisieren
  verwaltung: { type: Boolean, default: false },
})

const auth = useAuthStore()
const toast = useToast()
const { status, ladeStatus } = useDruck()
const agent = computed(() => status.value?.agent)
// Der Agent meldet «bereit, …», sonst den Grund (offline, kein Band, kein Drucker gefunden)
const druckerProblem = computed(() => {
  const text = agent.value?.druckerstatus
  return !!text && !text.startsWith('bereit')
})
const kopplungen = computed(() => (props.verwaltung ? status.value?.kopplungen || [] : []))
const bandPasstNicht = computed(() =>
  props.bandbreite && agent.value?.bandbreite && agent.value.bandbreite !== props.bandbreite
)

// Aufträge für ein anderes als das eingelegte Band holt der Agent nicht ab
const wartenAufBand = computed(() => {
  const eingelegt = agent.value?.bandbreite
  if (!eingelegt) return []
  return Object.entries(status.value?.offen_nach_band || {})
    .filter(([band]) => Number(band) !== eingelegt)
    .map(([band, anzahl]) => ({ band: Number(band), anzahl }))
})

async function koppeln(k, aktion) {
  try {
    const res = await api.post(`/print/agents/${k.id}/${aktion}`)
    toast.success(res.data.message)
  } catch (e) {
    toast.error(e.response?.data?.message || 'Hat nicht geklappt')
  }
  ladeStatus()
}

async function bandEinstellen(wert) {
  try {
    const res = await api.patch(`/print/agents/${agent.value.id}/band`, { bandbreite: wert ? Number(wert) : null })
    toast.success(res.data.message)
  } catch (e) {
    toast.error(e.response?.data?.message || 'Band nicht gespeichert')
  }
  ladeStatus()
}

// Auf der Druckliste laufend aktualisieren: neue Kopplungen, online/offline, Auftragsstand
let timer = null
onMounted(() => {
  ladeStatus()
  if (props.verwaltung) timer = setInterval(() => { if (!document.hidden) ladeStatus() }, 5000)
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<style scoped>
.drucker-status {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  font-size: 0.85rem;
  color: #6b7280;
}
.punkt {
  width: 10px;
  height: 10px;
  border-radius: 50%;
  background: #9ca3af;
  flex-shrink: 0;
}
.online { color: #065f46; }
.online .punkt { background: #10b981; }
.online .problem { color: #92400e; }
.drucker-status:has(.problem) .punkt { background: #f59e0b; }
.band-warnung {
  margin-top: 0.5rem;
  padding: 0.5rem 0.75rem;
  border-radius: 8px;
  background: #fef3c7;
  color: #92400e;
  font-size: 0.85rem;
}
.kopplung {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  margin-bottom: 0.75rem;
  padding: 0.75rem;
  border-radius: 8px;
  background: #dbeafe;
  color: #1e3a8a;
}
.knoepfe { display: flex; gap: 0.5rem; }
.band-einstellen {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem 1rem;
  margin-top: 0.5rem;
  font-size: 0.85rem;
}
.band-einstellen label { display: flex; align-items: center; gap: 0.5rem; }
.klein { font-size: 0.8rem; color: #6b7280; }
.kopplung .klein { color: inherit; }
</style>
