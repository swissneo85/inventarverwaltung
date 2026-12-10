<template>
  <button type="button" class="btn btn-secondary" title="Etikett auf die Druckliste setzen" @click="zurListe">
    🏷️ Zur Druckliste
  </button>
  <button type="button" class="btn btn-secondary" title="Etikett sofort drucken" @click="oeffnen">
    Drucken…
  </button>

  <Teleport to="body">
    <div v-if="offen" class="druck-backdrop" @click.self="offen = false">
      <div class="druck-dialog card" role="dialog" aria-label="Etikett drucken">
        <h2>Etikett {{ kennung }} drucken</h2>

        <div class="spar-hinweis">
          Lieber auf die Druckliste? Mehrere Etiketten auf einmal sparen Band.
        </div>

        <div class="auswahl">
          <label>
            Vorlage
            <select v-model="vorlage" @change="vorschauLaden">
              <option v-for="v in VORLAGEN" :key="v.id" :value="v.id">{{ v.name }}</option>
            </select>
          </label>
          <label>
            Band
            <select v-model.number="bandbreite" @change="vorschauLaden">
              <option v-for="b in bandbreiten" :key="b" :value="b">{{ b }} mm</option>
            </select>
          </label>
        </div>

        <DruckerStatus :bandbreite="bandbreite" />

        <div class="vorschau">
          <span v-if="laedt" class="muted">Vorschau wird erstellt…</span>
          <img v-else-if="bild" :src="bild" :alt="`Etikett ${kennung}`" class="etikett-bild">
        </div>
        <p v-for="h in hinweise" :key="h" class="hinweis">{{ h }}</p>

        <div class="knoepfe">
          <button type="button" class="btn btn-secondary" @click="offen = false">Abbrechen</button>
          <button type="button" class="btn btn-secondary" @click="zurListe(); offen = false">Auf die Druckliste</button>
          <button type="button" class="btn btn-primary" :disabled="druckt" @click="jetztDrucken">Jetzt drucken</button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<script setup>
import { ref, computed } from 'vue'
import api from '@/services/api'
import { useDruck, VORLAGEN } from '@/composables/useDruck'
import DruckerStatus from '@/components/DruckerStatus.vue'

const props = defineProps({
  art: { type: String, required: true }, // item | box | room
  id: { type: Number, required: true },
})

const { status, ladeStatus, zurDruckliste, drucken, gemerkteVorlage, standardBandbreite, merken } = useDruck()

const offen = ref(false)
const vorlage = ref(gemerkteVorlage())
const bandbreite = ref(24)
const bild = ref(null)
const hinweise = ref([])
const laedt = ref(false)
const druckt = ref(false)

const kennung = computed(() => ({ item: 'I', box: 'B', room: 'R' }[props.art]) + props.id)
const bandbreiten = computed(() => status.value?.bandbreiten || [9, 12, 18, 24])

function zurListe() {
  zurDruckliste([{ art: props.art, id: props.id }])
}

async function oeffnen() {
  offen.value = true
  await ladeStatus()
  vorlage.value = gemerkteVorlage()
  bandbreite.value = standardBandbreite()
  vorschauLaden()
}

async function vorschauLaden() {
  laedt.value = true
  try {
    const res = await api.post('/print/preview', {
      vorlage: vorlage.value,
      bandbreite: bandbreite.value,
      eintraege: [{ art: props.art, id: props.id }],
    })
    bild.value = res.data.data.etiketten[0]?.bild
    hinweise.value = res.data.data.hinweise
  } finally {
    laedt.value = false
  }
}

async function jetztDrucken() {
  druckt.value = true
  try {
    merken(vorlage.value, bandbreite.value)
    await drucken([{ art: props.art, id: props.id }], { vorlage: vorlage.value, bandbreite: bandbreite.value })
    offen.value = false
  } finally {
    druckt.value = false
  }
}
</script>

<style scoped>
.druck-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(0, 0, 0, 0.4);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 1000;
  padding: 1rem;
}
.druck-dialog {
  width: 100%;
  max-width: 520px;
  padding: 1.25rem;
  display: flex;
  flex-direction: column;
  gap: 0.85rem;
}
h2 { font-size: 1.15rem; }
.spar-hinweis {
  padding: 0.6rem 0.8rem;
  border-radius: 8px;
  background: var(--bg-accent);
  color: var(--text-accent);
  font-size: 0.9rem;
}
.auswahl { display: flex; gap: 0.75rem; flex-wrap: wrap; }
.auswahl label { display: flex; flex-direction: column; gap: 0.25rem; font-size: 0.85rem; font-weight: 500; }
.auswahl select { padding: 0.5rem; border: 1px solid #d1d5db; border-radius: 8px; min-height: 40px; }
.vorschau {
  min-height: 60px;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 0.75rem;
  background: #f3f4f6;
  border-radius: 8px;
  overflow-x: auto;
}
.etikett-bild {
  /* 180 dpi → am Bildschirm etwa doppelt so gross wie gedruckt, pixelscharf */
  image-rendering: pixelated;
  height: 96px;
  background: white;
  box-shadow: 0 0 0 1px #d1d5db;
}
.hinweis { font-size: 0.85rem; color: #92400e; }
.muted { color: var(--text-muted); font-size: 0.85rem; }
.knoepfe { display: flex; gap: 0.5rem; justify-content: flex-end; flex-wrap: wrap; }
</style>
