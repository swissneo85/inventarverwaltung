<template>
  <div class="page">
    <div class="page-header">
      <h1>Protokolle</h1>
      <div class="tabs">
        <button :class="{ active: tab === 'login' }" @click="tab = 'login'">Logins</button>
        <button :class="{ active: tab === 'mcp' }" @click="tab = 'mcp'">Claude (MCP)</button>
      </div>
    </div>

    <!-- Login-Protokoll -->
    <template v-if="tab === 'login'">
      <div v-if="loginLaedt" class="loading">Wird geladen...</div>
      <div v-else class="card">
        <table>
          <thead>
            <tr>
              <th>Zeit</th>
              <th>Benutzer</th>
              <th>IP</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="log in logins" :key="log.id">
              <td>{{ formatDateTime(log.login_at) }}</td>
              <td>{{ log.username }}</td>
              <td>{{ log.ip_address }}</td>
              <td><span class="badge" :class="log.success ? 'badge-success' : 'badge-primary'">{{ log.success ? 'OK' : 'Fehl' }}</span></td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>

    <!-- MCP-Protokoll -->
    <template v-else>
      <p class="hinweis">
        Was Claude im Namen eines Benutzers gelesen und geändert hat, dazu Uploads über Upload-Links.
        Einträge werden nach {{ aufbewahrung }} Tagen gelöscht.
      </p>

      <div class="filter">
        <label class="check">
          <input v-model="filter.nur_aenderungen" type="checkbox" @change="mcpLaden()"> nur Änderungen
        </label>
        <select v-model="filter.user_id" @change="mcpLaden()">
          <option value="">Alle Benutzer</option>
          <option v-for="b in filterWerte.benutzer" :key="b.user_id" :value="b.user_id">{{ b.username }}</option>
        </select>
        <select v-model="filter.werkzeug" @change="mcpLaden()">
          <option value="">Alle Werkzeuge</option>
          <option v-for="w in filterWerte.werkzeuge" :key="w" :value="w">{{ w }}</option>
        </select>
        <select v-model="filter.status" @change="mcpLaden()">
          <option value="">Jeder Status</option>
          <option value="ok">OK</option>
          <option value="abgelehnt">Abgelehnt</option>
          <option value="fehler">Fehler</option>
        </select>
      </div>

      <div v-if="mcpLaedt && !mcp.length" class="loading">Wird geladen...</div>
      <div v-else-if="!mcp.length" class="card leer">Keine Einträge.</div>
      <div v-else class="card">
        <table>
          <thead>
            <tr>
              <th>Zeit</th>
              <th>Benutzer</th>
              <th>Werkzeug</th>
              <th>Objekte</th>
              <th>Was</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            <template v-for="log in mcp" :key="log.id">
              <tr class="zeile" @click="offen = offen === log.id ? null : log.id">
                <td class="zeit">{{ formatDateTime(log.created_at) }}</td>
                <td>{{ log.username || '–' }}</td>
                <td>
                  <span class="werkzeug" :class="{ aendernd: log.aendernd }">{{ log.werkzeug }}</span>
                </td>
                <td class="objekte">
                  <router-link
                    v-for="k in kennungen(log.objekte)"
                    :key="k"
                    :to="link(k)"
                    class="kennung"
                    @click.stop
                  >{{ k }}</router-link>
                  <span v-if="rest(log.objekte)" class="rest">{{ rest(log.objekte) }}</span>
                </td>
                <td class="was">{{ log.zusammenfassung }}</td>
                <td><span class="badge" :class="badge(log.status)">{{ statusText(log.status) }}</span></td>
              </tr>
              <tr v-if="offen === log.id" class="details">
                <td colspan="6">
                  <div><strong>Programm:</strong> {{ log.client || '–' }} · <strong>IP:</strong> {{ log.ip_address || '–' }}</div>
                  <div v-if="log.eingaben"><strong>Eingaben:</strong></div>
                  <pre v-if="log.eingaben">{{ JSON.stringify(log.eingaben, null, 2) }}</pre>
                </td>
              </tr>
            </template>
          </tbody>
        </table>
        <div v-if="seite < letzteSeite" class="mehr">
          <button class="btn btn-secondary" :disabled="mcpLaedt" @click="mcpLaden(seite + 1)">Mehr laden</button>
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import { ref, reactive, watch, onMounted } from 'vue'
import api from '@/services/api'
import { useToast } from 'vue-toastification'
import { formatDateTime } from '@/utils/dateFormat'

const toast = useToast()
const tab = ref('login')

// Logins
const logins = ref([])
const loginLaedt = ref(true)

// MCP
const mcp = ref([])
const mcpLaedt = ref(false)
const mcpGeladen = ref(false)
const seite = ref(1)
const letzteSeite = ref(1)
const offen = ref(null)
const aufbewahrung = ref(180)
const filterWerte = reactive({ werkzeuge: [], benutzer: [] })
const filter = reactive({ nur_aenderungen: false, user_id: '', werkzeug: '', status: '' })

const PFADE = { I: '/items/', B: '/boxes/', R: '/rooms/' }

function kennungen(objekte) {
  return (objekte || '').split(' ').filter(k => /^[IBR]\d+$/.test(k))
}
function rest(objekte) {
  const m = (objekte || '').match(/\(\+\d+\)$/)
  return m ? m[0] : ''
}
function link(k) {
  return PFADE[k[0]] + k.slice(1)
}
function badge(status) {
  return status === 'ok' ? 'badge-success' : status === 'abgelehnt' ? 'badge-warnung' : 'badge-primary'
}
function statusText(status) {
  return { ok: 'OK', abgelehnt: 'Abgelehnt', fehler: 'Fehler' }[status] || status
}

async function mcpLaden(neueSeite = 1) {
  mcpLaedt.value = true
  try {
    const params = { page: neueSeite, per_page: 100 }
    if (filter.nur_aenderungen) params.nur_aenderungen = 1
    if (filter.user_id) params.user_id = filter.user_id
    if (filter.werkzeug) params.werkzeug = filter.werkzeug
    if (filter.status) params.status = filter.status

    const res = await api.get('/logs/mcp', { params })
    const daten = res.data.data
    mcp.value = neueSeite === 1 ? daten.data : [...mcp.value, ...daten.data]
    seite.value = daten.current_page
    letzteSeite.value = daten.last_page
  } catch (e) {
    toast.error('Fehler beim Laden')
  } finally {
    mcpLaedt.value = false
  }
}

async function filterLaden() {
  try {
    const res = await api.get('/logs/mcp/filter')
    filterWerte.werkzeuge = res.data.data.werkzeuge
    filterWerte.benutzer = res.data.data.benutzer
    aufbewahrung.value = res.data.data.aufbewahrung_tage
  } catch (e) {
    // Filter sind nur eine Hilfe
  }
}

watch(tab, (neu) => {
  if (neu === 'mcp' && !mcpGeladen.value) {
    mcpGeladen.value = true
    filterLaden()
    mcpLaden()
  }
})

onMounted(async () => {
  try {
    const res = await api.get('/logs/login')
    logins.value = res.data.data?.data || res.data.data
  } catch (e) {
    toast.error('Fehler beim Laden')
  } finally {
    loginLaedt.value = false
  }
})
</script>

<style scoped>
.page { max-width: 1200px; margin: 0 auto; }
.page-header { margin-bottom: 1.5rem; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 1rem; }
.page-header h1 { font-size: 1.5rem; }
.tabs { display: flex; gap: 0.25rem; background: #f3f4f6; padding: 0.25rem; border-radius: 0.5rem; }
.tabs button { border: none; background: none; padding: 0.4rem 0.9rem; border-radius: 0.375rem; cursor: pointer; font-size: 0.875rem; color: #4b5563; }
.tabs button.active { background: #fff; color: #111827; font-weight: 600; box-shadow: 0 1px 2px rgba(0, 0, 0, 0.08); }
.hinweis { color: #6b7280; font-size: 0.875rem; margin-bottom: 1rem; }
.filter { display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: center; margin-bottom: 1rem; }
.filter select { padding: 0.4rem 0.6rem; border: 1px solid #d1d5db; border-radius: 0.375rem; background: #fff; font-size: 0.875rem; }
.check { display: flex; align-items: center; gap: 0.4rem; font-size: 0.875rem; cursor: pointer; }
table { width: 100%; border-collapse: collapse; }
th, td { padding: 0.75rem; text-align: left; border-bottom: 1px solid #f3f4f6; vertical-align: top; }
th { font-size: 0.75rem; color: #6b7280; }
.zeile { cursor: pointer; }
.zeile:hover { background: #f9fafb; }
.zeit { white-space: nowrap; font-size: 0.875rem; }
.werkzeug { font-family: ui-monospace, monospace; font-size: 0.8rem; color: #4b5563; }
.werkzeug.aendernd { color: #b45309; font-weight: 600; }
.objekte { white-space: nowrap; }
.kennung { display: inline-block; margin-right: 0.35rem; font-size: 0.8rem; font-weight: 600; color: #3b82f6; text-decoration: none; }
.kennung:hover { text-decoration: underline; }
.rest { font-size: 0.75rem; color: #6b7280; }
.was { font-size: 0.875rem; color: #374151; max-width: 420px; }
.details td { background: #f9fafb; font-size: 0.8rem; color: #374151; }
.details pre { margin: 0.4rem 0 0; white-space: pre-wrap; word-break: break-word; font-size: 0.75rem; }
.badge-warnung { background: #fef3c7; color: #92400e; }
.mehr { padding: 1rem; text-align: center; }
.leer { padding: 2rem; text-align: center; color: #6b7280; }
.loading { padding: 2rem; text-align: center; color: #6b7280; }
@media (max-width: 768px) {
  .card { overflow-x: auto; }
}
</style>
