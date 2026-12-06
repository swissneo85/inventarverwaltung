<?php

namespace App\Actions\UploadLinks;

use App\Actions\ActionException;
use App\Actions\Documents\StoreDocument;
use App\Actions\Images\StoreImage;
use App\Models\UploadLink;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Lädt Dateien über einen Upload-Link hoch. «foto» → Foto des Gegenstands (StoreImage),
 * sonst Dokument dieses Typs (StoreDocument). Die Plätze werden vorher atomar
 * reserviert, damit zwei gleichzeitige Uploads die Grenze nicht überschreiten.
 */
class UseUploadLink
{
    public const ARTEN = ['foto' => 'Foto', 'quittung' => 'Rechnung/Quittung', 'anleitung' => 'Anleitung', 'garantie' => 'Garantieschein'];

    public function __construct(private StoreImage $images, private StoreDocument $documents) {}

    /**
     * @param  list<UploadedFile>  $dateien
     * @return int Anzahl gespeicherter Dateien
     *
     * @throws ActionException 410 abgelaufen/aufgebraucht, 403 Benutzer darf nicht mehr, 422 Dateityp
     */
    public function handle(UploadLink $link, array $dateien, string $art): int
    {
        $user = $link->user;
        if (! $user || ! $user->active || ! $user->canEdit()) {
            throw new ActionException('Dieser Link gilt nicht mehr.', 403);
        }

        $anzahl = count($dateien);
        $reserviert = DB::table('upload_links')
            ->where('id', $link->id)
            ->where('expires_at', '>', now())
            ->whereRaw('files_uploaded + ? <= max_files', [$anzahl])
            ->increment('files_uploaded', $anzahl);

        if ($reserviert === 0) {
            $link->refresh();
            throw new ActionException($link->expires_at->isPast()
                ? 'Der Link ist abgelaufen.'
                : "Mit diesem Link gehen nur noch {$link->verbleibend()} Dateien.", 410);
        }

        $gespeichert = 0;
        try {
            foreach ($dateien as $datei) {
                $art === 'foto'
                    ? $this->images->handle($link->item, $datei)
                    : $this->documents->handle($link->item, $datei, $art);
                $gespeichert++;
            }
        } finally {
            if ($gespeichert < $anzahl) {
                DB::table('upload_links')->where('id', $link->id)->decrement('files_uploaded', $anzahl - $gespeichert);
            }
        }

        return $gespeichert;
    }
}
