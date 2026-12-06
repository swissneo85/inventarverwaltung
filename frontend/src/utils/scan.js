// Erkennt, was ein gescannter oder eingetippter Text meint.
// Gleiche Regeln für Kamera, manuelle Eingabe und die Adresse /scan/:code.
//
// Ergebnis:
//   { art: 'pfad', pfad: '/boxes/12' }   → direkt öffnen
//   { art: 'token', token: 'abc…' }       → beim Server nachfragen (POST /api/scan)
//   { art: 'fremd', text: 'https://…' }   → fremde Adresse, nur anzeigen, nie öffnen
//   { art: 'unbekannt', text }            → nichts erkannt
//   { art: 'leer' }

const PFADE = { I: '/items/', B: '/boxes/', R: '/rooms/' }

// Alte QR-Codes enthalten «…/scan/{qr_token}» (32 Zeichen, zufällig)
const TOKEN = /^[A-Za-z0-9]{16,64}$/

export function resolveScan(eingabe) {
  const text = String(eingabe ?? '').trim()
  if (!text) return { art: 'leer' }

  // Kennungen I12, B12, R12 (auch «b 12», «B-12»), so stehen sie auf den Etiketten
  const kennung = text.match(/^([IBR])\s*-?\s*(\d+)$/i)
  if (kennung) {
    return { art: 'pfad', pfad: PFADE[kennung[1].toUpperCase()] + kennung[2] }
  }

  // Adressen: nur Pfade der eigenen App übernehmen. Die Domain wird nicht geprüft,
  // weil sie wechseln kann; geöffnet wird ohnehin nur der Pfad innerhalb der App.
  let url = null
  try {
    url = new URL(text)
  } catch {
    // keine Adresse
  }
  if (url && (url.protocol === 'http:' || url.protocol === 'https:')) {
    const pfad = url.pathname.replace(/\/+$/, '')

    const alt = pfad.match(/^\/scan\/([^/]+)$/)
    if (alt) return resolveScan(decodeURIComponent(alt[1]))

    const seite = pfad.match(/^\/(items|boxes|rooms)\/(\d+)$/)
    if (seite) return { art: 'pfad', pfad: `/${seite[1]}/${seite[2]}` }

    return { art: 'fremd', text }
  }

  if (TOKEN.test(text)) return { art: 'token', token: text }

  return { art: 'unbekannt', text }
}
