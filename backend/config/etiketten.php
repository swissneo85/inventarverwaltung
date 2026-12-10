<?php

/*
|--------------------------------------------------------------------------
| Etiketten (Brother PT-P710BT, TZe-Band)
|--------------------------------------------------------------------------
|
| Die Etiketten werden auf dem Server als monochromes PNG in Druckauflösung
| gerendert (App\Support\Etiketten\EtikettRenderer). Der Druck-Agent auf dem
| Windows-PC druckt sie nur noch 1:1. Vorschau = Druck.
|
| Höhe = bedruckbare Höhe des Bandes in Pixeln bei 180 dpi (1 mm = 7.09 px).
| Werte laut Brother-Rasterreferenz zum PT-P710BT: 24 mm → 128 px (18 mm),
| 18 mm → 112 px, 12 mm → 70 px, 9 mm → 50 px. Nach dem Testdruck über die Umgebung
| justierbar, ohne neuen Build (docker-compose.yml auf der VM):
|   ETIKETT_HOEHE_12=70  ETIKETT_RUHEZONE_12=1  usw.
|
| Ruhezone = weisser Rand um den QR-Code in Modulen, senkrecht innerhalb der
| bedruckbaren Höhe. Der unbedruckbare Bandrand ist ohnehin weiss und zählt
| beim Scannen mit. Darum kann sie auf 12 mm kleiner als 2 sein: Dann werden
| die Module grösser (besser lesbar). Waagrecht gilt immer mindestens 2 Module.
|
*/

return [
    'dpi' => 180,

    'baender' => [
        9 => [
            // 50 px ≈ 7 mm: QR-Modul 2 px bei Ruhezone 0, 1 und 2. RZ 2 füllt die ganze Höhe
            // bis an den Bandrand; im Test (10.12.2026) las das Handy RZ 1 am sichersten
            'hoehe_px' => (int) env('ETIKETT_HOEHE_9', 50),
            'ruhezone' => (int) env('ETIKETT_RUHEZONE_9', 1),
            'angaben' => false,
        ],
        12 => [
            'hoehe_px' => (int) env('ETIKETT_HOEHE_12', 70),
            'ruhezone' => (int) env('ETIKETT_RUHEZONE_12', 1),
            // «QR + Angaben» passt auf 12 mm nicht lesbar → Rückfall auf qr_kennung
            'angaben' => false,
        ],
        18 => [
            'hoehe_px' => (int) env('ETIKETT_HOEHE_18', 112),
            'ruhezone' => (int) env('ETIKETT_RUHEZONE_18', 2),
            'angaben' => true,
        ],
        24 => [
            'hoehe_px' => (int) env('ETIKETT_HOEHE_24', 128),
            'ruhezone' => (int) env('ETIKETT_RUHEZONE_24', 2),
            'angaben' => true,
        ],
    ],

    // Wenn der Agent noch keine Bandbreite gemeldet hat
    'standard_bandbreite' => (int) env('ETIKETT_STANDARD_BANDBREITE', 24),

    // Kleinste Schrift in Pixeln (16 px ≈ 6.4 pt). Zu langer Text wird gekürzt, nie kleiner.
    'min_schrift_px' => (int) env('ETIKETT_MIN_SCHRIFT_PX', 16),

    // Grösste Schrift der Angaben-Zeilen (sonst wird es auf 24 mm mit zwei Zeilen riesig)
    'max_schrift_px' => 30,

    // Breite des Textblocks höchstens (danach wird gekürzt, «…»)
    'max_text_mm' => (float) env('ETIKETT_MAX_TEXT_MM', 60),

    // Abstand zwischen QR-Code und Text sowie rechter Rand hinter dem Text
    'abstand_mm' => 1.5,
    'rand_rechts_mm' => 1.5,

    // Höchstens so viele Etiketten pro Auftrag
    'max_etiketten' => 100,

    // Agent gilt als offline, wenn der letzte Heartbeat älter ist
    'agent_offline_nach_s' => (int) env('PRINT_AGENT_OFFLINE_NACH_S', 30),

    // Auftrag auf «printing» länger als das → zurück auf «pending» (Phase 2)
    'claim_timeout_s' => (int) env('PRINT_CLAIM_TIMEOUT_S', 300),
    'max_versuche' => 3,

    // Erledigte und fehlgeschlagene Aufträge (mit PNGs) nach so vielen Tagen löschen
    'aufbewahrung_tage' => 30,

    // Agent-API: nur direkt aus dem LAN (Token pro Agent über die Kopplung, siehe PrintAgent)
    // Download der druck-agent.exe (GitHub-Release), wird in der Web-App verlinkt
    'agent_download' => env('PRINT_AGENT_DOWNLOAD', 'https://github.com/swissneo85/inventarverwaltung/releases/latest/download/druck-agent.exe'),
    'agent_erlaubte_ips' => array_filter(array_map('trim', explode(',', (string) env('PRINT_AGENT_ALLOWED_IPS', '192.168.10.0/24,127.0.0.1')))),
    // Reverse-Proxy (Nginx Proxy Manager): Anfragen von dort sind nie direkt und werden abgewiesen
    'agent_proxy_ips' => array_filter(array_map('trim', explode(',', (string) env('PRINT_AGENT_PROXY_IPS', '192.168.10.5')))),
];
