<template>
  <div class="drucker-status" :class="{ online: agent?.online }">
    <span class="punkt" aria-hidden="true"></span>
    <span v-if="!status">Druckerstatus wird geladen…</span>
    <template v-else-if="agent?.online">
      <span>Drucker bereit<span v-if="agent.bandbreite"> · {{ agent.bandbreite }}-mm-Band eingelegt</span></span>
    </template>
    <template v-else>
      <span>Drucker offline – Aufträge warten, bis der PC läuft<span v-if="status.offen"> ({{ status.offen }} offen)</span></span>
    </template>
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
import { computed, onMounted } from 'vue'
import { useDruck } from '@/composables/useDruck'

const props = defineProps({
  // gewählte Bandbreite, für die Warnung «passt nicht zum eingelegten Band»
  bandbreite: { type: Number, default: null },
})

const { status, ladeStatus } = useDruck()
const agent = computed(() => status.value?.agent)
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

onMounted(ladeStatus)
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
.band-warnung {
  margin-top: 0.5rem;
  padding: 0.5rem 0.75rem;
  border-radius: 8px;
  background: #fef3c7;
  color: #92400e;
  font-size: 0.85rem;
}
</style>
