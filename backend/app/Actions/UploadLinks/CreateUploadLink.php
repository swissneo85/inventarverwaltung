<?php

namespace App\Actions\UploadLinks;

use App\Models\Item;
use App\Models\UploadLink;
use App\Models\User;

/**
 * Erzeugt einen Upload-Link zu einem Gegenstand: 15 Minuten gültig, mehrmals benutzbar,
 * insgesamt bis 10 Dateien (Entscheid 3). Hochgeladen wird im Namen von $user.
 */
class CreateUploadLink
{
    public const MINUTEN = 15;

    public const MAX_DATEIEN = 10;

    /** @return array{link: UploadLink, url: string} */
    public function handle(Item $item, User $user): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $link = UploadLink::create([
            'token_hash' => UploadLink::hash($token),
            'item_id' => $item->id,
            'user_id' => $user->id,
            'expires_at' => now()->addMinutes(self::MINUTEN),
            'max_files' => self::MAX_DATEIEN,
        ]);

        return ['link' => $link, 'url' => rtrim((string) config('app.url'), '/').'/u/'.$token];
    }
}
