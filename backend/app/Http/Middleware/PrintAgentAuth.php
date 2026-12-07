<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Zugang für den Druck-Agent (print-agent/ auf Peters PC):
 * 1. nur aus dem LAN (PRINT_AGENT_ALLOWED_IPS, Standard 192.168.10.0/24 und 127.0.0.1),
 * 2. mit dem Token aus PRINT_AGENT_TOKEN als «Authorization: Bearer …».
 * Ohne Token in der Umgebung ist die Agent-API aus (503).
 */
class PrintAgentAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $erlaubt = config('etiketten.agent_erlaubte_ips');
        if (! IpUtils::checkIp((string) $request->ip(), $erlaubt)) {
            return $this->antwort('Zugriff nur aus dem lokalen Netz.', 403);
        }

        $token = (string) config('etiketten.agent_token');
        if ($token === '') {
            return $this->antwort('Agent-API nicht eingerichtet (PRINT_AGENT_TOKEN fehlt).', 503);
        }

        if (! hash_equals($token, (string) $request->bearerToken())) {
            return $this->antwort('Token fehlt oder ist falsch.', 401);
        }

        return $next($request);
    }

    private function antwort(string $meldung, int $status): Response
    {
        return response()->json(['success' => false, 'message' => $meldung], $status);
    }
}
