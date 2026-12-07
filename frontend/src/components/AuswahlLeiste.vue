<template>
  <button v-if="!auswahl.aktiv.value" type="button" class="btn btn-secondary auswahl-start" @click="auswahl.starten()">
    ☑ Auswählen
  </button>

  <Teleport to="body">
    <div v-if="auswahl.aktiv.value" class="auswahl-leiste" role="toolbar" aria-label="Auswahl">
      <span class="anzahl">{{ auswahl.anzahl.value }} ausgewählt</span>
      <button type="button" class="btn btn-secondary" @click="auswahl.alle(liste)">Alle ({{ liste.length }})</button>
      <button type="button" class="btn btn-primary" :disabled="!auswahl.anzahl.value || sendet" @click="zurListe">
        🏷️ Zur Druckliste
      </button>
      <button type="button" class="btn btn-secondary" @click="auswahl.beenden()">Fertig</button>
    </div>
  </Teleport>
</template>

<script setup>
import { ref } from 'vue'
import { useDruck } from '@/composables/useDruck'

const props = defineProps({
  auswahl: { type: Object, required: true }, // aus useAuswahl()
  art: { type: String, required: true }, // item | box | room
  liste: { type: Array, default: () => [] }, // aktuell angezeigte Einträge
})

const { zurDruckliste } = useDruck()
const sendet = ref(false)

async function zurListe() {
  sendet.value = true
  try {
    const eintraege = [...props.auswahl.ids.value].map(id => ({ art: props.art, id }))
    // Der Server nimmt höchstens 100 auf einmal
    let ok = true
    for (let i = 0; i < eintraege.length && ok; i += 100) {
      ok = await zurDruckliste(eintraege.slice(i, i + 100))
    }
    if (ok) props.auswahl.beenden()
  } finally {
    sendet.value = false
  }
}
</script>

<style scoped>
.auswahl-leiste {
  position: fixed;
  left: 50%;
  bottom: 1rem;
  transform: translateX(-50%);
  z-index: 900;
  display: flex;
  align-items: center;
  gap: 0.5rem;
  flex-wrap: wrap;
  justify-content: center;
  padding: 0.6rem 0.8rem;
  background: white;
  border-radius: 12px;
  box-shadow: 0 6px 24px rgba(0, 0, 0, 0.18);
  max-width: calc(100vw - 2rem);
}
.anzahl { font-weight: 600; padding: 0 0.4rem; }
</style>
