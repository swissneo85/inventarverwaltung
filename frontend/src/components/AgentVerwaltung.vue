<template>
  <details class="card agent-verwaltung" @toggle="$event.target.open && laden()">
    <summary>Drucker-PCs verwalten</summary>
    <p class="muted klein">
      Auf jedem PC mit Etikettendrucker läuft die <a :href="download">druck-agent.exe</a>.
      Beim ersten Start meldet sie sich hier; nach «Zulassen» druckt sie.
      Entfernen macht ihr Token ungültig, sie muss sich dann neu koppeln.
    </p>
    <p v-if="!agents.length" class="muted">Noch kein Drucker-PC gekoppelt.</p>
    <div v-for="a in agents" :key="a.id" class="agent">
      <div>
        <strong>{{ a.name }}</strong>
        <span class="status" :class="a.kopplung">{{ KOPPLUNG[a.kopplung] }}</span>
        <span v-if="a.kopplung === 'zugelassen'" class="status" :class="{ online: a.online }">{{ a.online ? 'online' : 'offline' }}</span>
        <div class="muted klein">
          {{ a.drucker || 'Drucker unbekannt' }}<span v-if="a.ip_address"> · {{ a.ip_address }}</span>
          <span v-if="a.version"> · Version {{ a.version }}</span>
          <span v-if="a.zuletzt_gesehen"> · zuletzt {{ new Date(a.zuletzt_gesehen).toLocaleString('de-CH') }}</span>
        </div>
      </div>
      <div class="knoepfe">
        <button v-if="a.kopplung !== 'zugelassen'" type="button" class="btn btn-primary" @click="aktion(a, 'zulassen')">Zulassen</button>
        <button type="button" class="btn btn-secondary" @click="entfernen(a)">Entfernen</button>
      </div>
    </div>
  </details>
</template>

<script setup>
import { ref } from 'vue'
import { useToast } from 'vue-toastification'
import api from '@/services/api'
import { useDruck } from '@/composables/useDruck'

defineProps({ download: { type: String, default: '' } })

const KOPPLUNG = { wartet: 'wartet auf Zulassung', zugelassen: 'zugelassen', abgelehnt: 'abgelehnt' }
const toast = useToast()
const { ladeStatus } = useDruck()
const agents = ref([])

async function laden() {
  try {
    agents.value = (await api.get('/print/agents')).data.data
  } catch (e) {
    toast.error('Drucker-PCs nicht geladen')
  }
}

async function aktion(a, was) {
  try {
    toast.success((await api.post(`/print/agents/${a.id}/${was}`)).data.message)
  } catch (e) {
    toast.error(e.response?.data?.message || 'Hat nicht geklappt')
  }
  laden()
  ladeStatus()
}

async function entfernen(a) {
  if (!confirm(`Drucker-PC «${a.name}» entfernen? Er muss sich danach neu koppeln.`)) return
  try {
    toast.success((await api.delete(`/print/agents/${a.id}`)).data.message)
  } catch (e) {
    toast.error(e.response?.data?.message || 'Hat nicht geklappt')
  }
  laden()
  ladeStatus()
}
</script>

<style scoped>
.agent-verwaltung summary { cursor: pointer; font-weight: 600; }
.agent {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 0.5rem;
  padding: 0.6rem 0;
  border-top: 1px solid #e5e7eb;
}
.knoepfe { display: flex; gap: 0.5rem; }
.status {
  margin-left: 0.5rem;
  padding: 0.1rem 0.45rem;
  border-radius: 999px;
  font-size: 0.75rem;
  background: #f3f4f6;
  color: #4b5563;
}
.status.wartet { background: #dbeafe; color: #1e3a8a; }
.status.abgelehnt { background: #fee2e2; color: #991b1b; }
.status.online { background: #d1fae5; color: #065f46; }
.klein { font-size: 0.8rem; }
</style>
