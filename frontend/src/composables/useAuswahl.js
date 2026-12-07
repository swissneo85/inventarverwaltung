// Mehrfachauswahl in Listen (Gegenstände, Boxen, Räume), z. B. für die Druckliste.
//
// So eingebaut: Der Ergebnis-Container bekommt @click.capture="auswahl.klick",
// jede Karte/Zeile :data-auswahl-id="x.id" und :class="{ ausgewaehlt: auswahl.hat(x.id) }".
// Im Auswahlmodus wählt ein Klick aus statt die Detailseite zu öffnen.
import { ref, computed } from 'vue'

export function useAuswahl() {
  const aktiv = ref(false)
  const ids = ref(new Set())

  const anzahl = computed(() => ids.value.size)

  function hat(id) {
    return ids.value.has(id)
  }

  function umschalten(id) {
    const neu = new Set(ids.value)
    if (neu.has(id)) neu.delete(id)
    else neu.add(id)
    ids.value = neu
  }

  function alle(liste) {
    ids.value = new Set(liste.map(x => x.id))
  }

  function starten() {
    aktiv.value = true
  }

  function beenden() {
    aktiv.value = false
    ids.value = new Set()
  }

  // Klick abfangen, bevor Links oder @click der Karte reagieren
  function klick(event) {
    if (!aktiv.value) return
    const el = event.target.closest('[data-auswahl-id]')
    if (!el) return
    event.preventDefault()
    event.stopPropagation()
    umschalten(Number(el.dataset.auswahlId))
  }

  return { aktiv, ids, anzahl, hat, umschalten, alle, starten, beenden, klick }
}
