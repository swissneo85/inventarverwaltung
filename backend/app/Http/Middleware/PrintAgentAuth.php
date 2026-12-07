<?php

namespace App\Http\Middleware;

use App\Models\PrintAgent;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Zugang für den Druck-Agent (druck-agent.exe). Nur direkte Anfragen aus dem LAN
 * an http://192.168.10.7:8080 kommen durch:
 *
 * 1. Kein Proxy: Anfragen mit Weiterleitungs-Headern (X-Forwarded-*, Forwarded, X-Real-IP, Via),
 *    vom Proxy selbst (PRINT_AGENT_PROXY_IPS, Standard der NPM 192.168.10.5) oder an einen
 *    öffentlichen Hostnamen (APP_URL, MCP_URL) werden abgewiesen. Der MCP-Host ist über den
 *    NPM öffentlich erreichbar (Allowlist mit den von allen Claude-Nutzern geteilten IPs).
 * 2. IP-Allowlist (PRINT_AGENT_ALLOWED_IPS), geprüft gegen die echte Verbindungs-IP
 *    (REMOTE_ADDR), nicht gegen eine aus X-Forwarded-For abgeleitete.
 * 3. Token des Agents als «Authorization: Bearer …» (eigenes Token pro Agent, siehe PrintAgent).
 *    Unbekannt → 401, noch nicht zugelassen oder abgelehnt → 403 mit «kopplung».
 *    Mit Parameter «kopplung» (Route /pair) nur 1. und 2.: Dort meldet sich ein neuer Agent an.
 *
 * Der zugelassene Agent liegt danach in $request->attributes «print_agent».
 */
class PrintAgentAuth
{
    /** Header, die ein Proxy setzt. Der Agent schickt keinen davon. */
    public const PROXY_HEADER = [
        'X-Forwarded-For', 'X-Forwarded-Host', 'X-Forwarded-Proto', 'X-Forwarded-Port',
        'X-Forwarded-Prefix', 'X-Forwarded-Scheme', 'X-Forwarded-Server', 'X-Real-IP',
        'X-Original-Forwarded-For', 'Forwarded', 'Via',
    ];

    public function handle(Request $request, Closure $next, ?string $modus = null): Response
    {
        if ($grund = $this->ueberProxy($request)) {
            return $this->antwort("Nur direkte Anfragen aus dem LAN ({$grund}).", 403);
        }

        $direkt = (string) $request->server('REMOTE_ADDR');
        if (! IpUtils::checkIp($direkt, config('etiketten.agent_erlaubte_ips'))) {
            return $this->antwort('Zugriff nur aus dem lokalen Netz.', 403);
        }

        if ($modus === 'kopplung') {
            return $next($request);
        }

        $agent = PrintAgent::mitToken((string) $request->bearerToken());
        if (! $agent) {
            return $this->antwort('Unbekannter Druck-Agent. Bitte neu koppeln.', 401, ['kopplung' => 'unbekannt']);
        }
        if (! $agent->istZugelassen()) {
            $agent->forceFill(['last_seen_at' => now(), 'ip_address' => $direkt])->save();
            $text = $agent->kopplung() === 'abgelehnt'
                ? 'Dieser Druck-Agent wurde abgelehnt.'
                : 'Druck-Agent wartet auf die Zulassung in der Web-App (Druckliste).';

            return $this->antwort($text, 403, ['kopplung' => $agent->kopplung()]);
        }

        $request->attributes->set('print_agent', $agent);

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

    private function antwort(string $meldung, int $status, array $daten = []): Response
    {
        return response()->json(['success' => false, 'message' => $meldung] + $daten, $status);
    }
}
