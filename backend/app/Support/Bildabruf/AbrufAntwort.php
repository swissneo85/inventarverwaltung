<?php

namespace App\Support\Bildabruf;

/**
 * Ergebnis einer Übertragung. $fehler ist gesetzt, wenn keine vollständige
 * Antwort kam: 'zu_gross', 'zeit', 'tls' oder 'verbindung'.
 */
final class AbrufAntwort
{
    /** @param  array<string, string>  $header  Namen klein geschrieben */
    public function __construct(
        public readonly int $status = 0,
        public readonly array $header = [],
        public readonly string $inhalt = '',
        public readonly ?string $fehler = null,
    ) {}

    public function header(string $name): ?string
    {
        return $this->header[strtolower($name)] ?? null;
    }

    public function istWeiterleitung(): bool
    {
        return in_array($this->status, [301, 302, 303, 307, 308], true);
    }
}
