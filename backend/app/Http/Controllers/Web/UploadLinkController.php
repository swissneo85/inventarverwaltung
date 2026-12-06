<?php

namespace App\Http\Controllers\Web;

use App\Actions\ActionException;
use App\Actions\UploadLinks\UseUploadLink;
use App\Http\Controllers\Controller;
use App\Mcp\Support\Protokoll;
use App\Models\UploadLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite /u/{token}: Fotos und Dokumente vom Handy zu einem Gegenstand hochladen,
 * ohne Anmeldung, nur mit dem Link aus upload-link-erstellen (MCP-Plan 3.1).
 */
class UploadLinkController extends Controller
{
    public function show(string $token): Response
    {
        $link = UploadLink::gueltig($token);
        if (! $link) {
            return $this->abgelaufen();
        }

        return $this->ohneCache(response()->view('upload.seite', [
            'link' => $link,
            'arten' => UseUploadLink::ARTEN,
            'meldung' => session('meldung'),
        ]));
    }

    public function store(Request $request, UseUploadLink $use, string $token): Response
    {
        $link = UploadLink::gueltig($token);
        if (! $link) {
            return $this->abgelaufen();
        }

        $art = (string) $request->input('art');
        $mimes = $art === 'foto' ? 'jpeg,jpg,png,gif,webp,heic,heif' : 'pdf,jpg,jpeg,png,gif,webp';

        $validator = Validator::make($request->all(), [
            'art' => 'required|in:'.implode(',', array_keys(UseUploadLink::ARTEN)),
            'dateien' => 'required|array|min:1|max:'.$link->verbleibend(),
            'dateien.*' => "file|max:15360|mimes:{$mimes}",
        ], [
            'dateien.required' => 'Bitte mindestens eine Datei wählen.',
            'dateien.max' => 'Mit diesem Link gehen nur noch :max Dateien.',
            'dateien.*.max' => 'Eine Datei ist grösser als 15 MB.',
            'dateien.*.mimes' => $art === 'foto' ? 'Fotos: JPEG, PNG, GIF, WebP oder HEIC.' : 'Dokumente: PDF oder Bild.',
            'art.*' => 'Bitte wählen, was hochgeladen wird.',
        ]);

        if ($validator->fails()) {
            return $this->ohneCache(redirect()->to("/u/{$token}")->withErrors($validator));
        }

        $kennung = $link->item?->display_id ?? '';
        $artText = UseUploadLink::ARTEN[$art];

        try {
            $anzahl = $use->handle($link, array_values($request->file('dateien')), $art);
        } catch (ActionException $e) {
            Protokoll::upload($link->user, $kennung, "{$artText}: ".$e->getMessage(), 'fehler');

            if ($e->status === 410 || $e->status === 403) {
                return $this->abgelaufen($e->getMessage());
            }

            return $this->ohneCache(redirect()->to("/u/{$token}")->withErrors(['dateien' => $e->getMessage()]));
        }

        Protokoll::upload($link->user, $kennung, "{$anzahl} × {$artText} zu {$kennung} hochgeladen");

        $text = $anzahl === 1 ? '1 Datei hochgeladen.' : "{$anzahl} Dateien hochgeladen.";

        return $this->ohneCache(redirect()->to("/u/{$token}")->with('meldung', $text));
    }

    private function abgelaufen(string $grund = 'Der Link ist abgelaufen oder aufgebraucht.'): Response
    {
        return $this->ohneCache(response()->view('upload.abgelaufen', ['grund' => $grund], 410));
    }

    private function ohneCache(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('X-Frame-Options', 'DENY');

        return $response;
    }
}
