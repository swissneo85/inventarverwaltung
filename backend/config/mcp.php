<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Adresse des MCP-Servers
    |--------------------------------------------------------------------------
    |
    | Eigene Subdomain nur für MCP und OAuth, z. B. https://inventar-mcp.<Domain>.
    | Die Routen /mcp, /oauth/* und /.well-known/* gibt es nur auf diesem Host.
    | Ist MCP_URL leer, ist der MCP-Server ausgeschaltet.
    |
    */

    'url' => env('MCP_URL'),

    /*
    |--------------------------------------------------------------------------
    | Erlaubte Redirect-Adressen bei der Client-Registrierung (DCR)
    |--------------------------------------------------------------------------
    |
    | claude.ai meldet sich mit https://claude.ai/api/mcp/auth_callback an.
    | localhost ist für den MCP Inspector beim Testen erlaubt.
    |
    */

    'redirect_domains' => [
        'https://claude.ai',
        'https://claude.com',
        'http://localhost',
    ],

    'custom_schemes' => [],

    'allowed_origins' => [
        'https://claude.ai',
        'https://claude.com',
    ],

    /*
    |--------------------------------------------------------------------------
    | Authorization Server
    |--------------------------------------------------------------------------
    |
    | Issuer laut RFC 8414. null heisst url('/'), auf dem MCP-Host also MCP_URL.
    |
    */

    'authorization_server' => null,

    /*
    |--------------------------------------------------------------------------
    | Aufrufe pro Minute und Benutzer
    |--------------------------------------------------------------------------
    */

    'rate_limit' => (int) env('MCP_RATE_LIMIT', 120),

    'tool_search' => [
        'max_tool_calls' => 10,
        'max_output_bytes' => 65_536,
    ],

    'clients' => [],

];
