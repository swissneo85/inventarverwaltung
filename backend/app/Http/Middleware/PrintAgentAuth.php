<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Zugang für den Druck-Agent (print-agent/ auf Peters PC). Nur direkte Anfragen aus dem LAN
 * an http://192.168.10.7:8080 kommen durch:
 *
 * 1. Kein Proxy: Anfragen mit Weiterleitungs-Headern (X-Forwarded-*, Forwarded, X-Real-IP, Via),
 *    vom Proxy selbst (PRINT_AGENT_PROXY_IPS, Standard der NPM 192.168.10.5) oder an einen
 *    öffentlichen Hostnamen (APP_URL, MCP_URL) werden abgewiesen. So hilft es nichts, über die
 *    öffentliche Domain oder den MCP-Host zu kommen, auch nicht mit gültigem Token.
 * 2. IP-Allowlist (PRINT_AGENT_ALLOWED_IPS), geprüft gegen die echte Verbindungs-IP
 *    (REMOTE_ADDR), nicht gegen eine aus X-Forwarded-For abgeleitete.
 * 3. Token aus PRINT_AGENT_TOKEN als «Authorization: Bearer …». Ohne Token ist die API aus (503).
 */
class PrintAgentAuth
{
    /** Header, die ein Proxy setzt. Der Agent schickt keinen davon. */
    public const PROXY_HEADER = [
        'X-Forwarded-For', 'X-Forwarded-Host', 'X-Forwarded-Proto', 'X-Forwarded-Port',
        'X-Forwarded-Prefix', 'X-Forwarded-Scheme', 'X-Forwarded-Server', 'X-Real-IP',
        'X-Original-Forwarded-For', 'Forwarded', 'Via',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($grund = $this->ueberProxy($request)) {
            return $this->antwort("Nur direkte Anfragen aus dem LAN ({$grund}).", 403);
        }

        $direkt = (string) $request->server('REMOTE_ADDR');
        if (! IpUtils::checkIp($direkt, config('etiketten.agent_erlaubte_ips'))) {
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

    /** Grund, warum die Anfrage über einen Proxy kam, oder null. */
    private function ueberProxy(Request $request): ?string
    {
        foreach (self::PROXY_HEADER as $header) {
            if ($request->headers->has($header)) {
                return "Header {$header}";
            }
        }

        $direkt = (string) $request->server('REMOTE_ADDR');
        $proxies = config('etiketten.agent_proxy_ips');
        if ($proxies && IpUtils::checkIp($direkt, $proxies)) {
            return 'Anfrage vom Reverse-Proxy';
        }

        // Host-Header direkt aus der Anfrage, nicht über getHost() (das X-Forwarded-Host beachten könnte)
        $host = strtolower(preg_replace('/:\d+$/', '', (string) $request->server('HTTP_HOST')));
        $oeffentlich = array_filter(array_map(
            fn ($url) => strtolower((string) parse_url((string) $url, PHP_URL_HOST)),
            [config('app.url'), config('mcp.url')],
        ));
        if ($host !== '' && in_array($host, $oeffentlich, true)) {
            return 'öffentlicher Hostname';
        }

        return null;
    }

    private function antwort(string $meldung, int $status): Response
    {
        return response()->json(['success' => false, 'message' => $meldung], $status);
    }
}
