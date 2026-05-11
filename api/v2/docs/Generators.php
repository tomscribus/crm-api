<?php
/**
 * Generators - exporters for Postman / Bruno / N8N from the route registry.
 *
 * All generated artefacts use `{{baseUrl}}` and `{{token}}` variables so
 * consumers can wire their own values in one click.
 */

final class Generators
{
    private const BASE_URL_VAR = '{{baseUrl}}';
    private const TOKEN_VAR    = '{{token}}';
    private const DEFAULT_BASE = 'https://api.groupeverlaine.com/api/v2';

    /**
     * Postman Collection v2.1.0 - importable in Postman / Insomnia.
     *
     * @param array<int, array{method:string, pattern:string}> $routes
     * @return array<string,mixed>
     */
    public static function postman(array $routes): array
    {
        $items = [];
        foreach (self::groupByPrefix($routes) as $group => $entries) {
            $children = [];
            foreach ($entries as $r) {
                $children[] = [
                    'name'    => $r['method'] . ' ' . $r['pattern'],
                    'request' => [
                        'method' => $r['method'],
                        'header' => [
                            ['key' => 'Authorization', 'value' => 'Bearer ' . self::TOKEN_VAR, 'type' => 'text'],
                            ['key' => 'Accept',        'value' => 'application/json', 'type' => 'text'],
                            ['key' => 'Content-Type',  'value' => 'application/json', 'type' => 'text', 'disabled' => !in_array($r['method'], ['POST', 'PUT', 'PATCH'], true)],
                        ],
                        'url'  => [
                            'raw'   => self::BASE_URL_VAR . '/index.php?_path=' . $r['pattern'],
                            'host'  => [self::BASE_URL_VAR],
                            'path'  => ['index.php'],
                            'query' => [['key' => '_path', 'value' => $r['pattern']]],
                        ],
                        'body' => self::needsBody($r['method']) ? ['mode' => 'raw', 'raw' => '{}'] : null,
                    ],
                ];
            }
            $items[] = ['name' => $group, 'item' => $children];
        }

        return [
            'info' => [
                'name'        => 'Groupe Verlaine API v2',
                'description' => "Import into Postman.\n\n1. Create a collection variable `baseUrl` (default: `" . self::DEFAULT_BASE . "`).\n2. Create a collection variable `token` (your `gvk_xxx` PAT).\n3. Send any request.",
                'schema'      => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
            ],
            'variable' => [
                ['key' => 'baseUrl', 'value' => self::DEFAULT_BASE, 'type' => 'string'],
                ['key' => 'token',   'value' => 'gvk_replace_me',   'type' => 'string'],
            ],
            'item' => $items,
        ];
    }

    /**
     * Bruno collection (zipped). Returns a string of binary zip data.
     *
     * @param array<int, array{method:string, pattern:string}> $routes
     */
    public static function brunoZip(array $routes): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'gvk-bruno-');
        // tempnam creates a file but ZipArchive wants a non-existent / overwritable path.
        @unlink($tmp);

        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE) !== true) {
            throw new RuntimeException('Cannot create Bruno zip');
        }

        $zip->addFromString('bruno.json', json_encode([
            'version' => 1,
            'name'    => 'Groupe Verlaine API v2',
            'type'    => 'collection',
        ], JSON_PRETTY_PRINT));

        $zip->addFromString('environments/Production.bru', <<<BRU
vars {
  baseUrl: https://api.groupeverlaine.com/api/v2
  token: gvk_replace_me
}
BRU);

        foreach (self::groupByPrefix($routes) as $group => $entries) {
            $i = 1;
            foreach ($entries as $r) {
                $name = $r['method'] . ' ' . $r['pattern'];
                $safe = preg_replace('#[^a-zA-Z0-9._-]+#', '_', $name);
                $body = self::needsBody($r['method']) ? "body:json {\n  {}\n}\n" : '';
                $bru  = <<<BRU
meta {
  name: {$name}
  type: http
  seq: {$i}
}

{$r['method']} {
  url: {{baseUrl}}/index.php?_path={$r['pattern']}
}

headers {
  Authorization: Bearer {{token}}
  Accept: application/json
}

{$body}
BRU;
                $zip->addFromString($group . '/' . $safe . '.bru', $bru);
                $i++;
            }
        }

        $zip->close();
        $data = (string) file_get_contents($tmp);
        @unlink($tmp);
        return $data;
    }

    /**
     * N8N workflow snippet - one HTTP Request node per group prefix, pre-wired
     * with Header Auth credentials. Importable as a JSON workflow.
     *
     * @param array<int, array{method:string, pattern:string}> $routes
     * @return array<string,mixed>
     */
    public static function n8n(array $routes): array
    {
        $nodes = [
            [
                'parameters' => [],
                'name'       => 'Manual Trigger',
                'type'       => 'n8n-nodes-base.manualTrigger',
                'typeVersion'=> 1,
                'position'   => [200, 200],
                'id'         => 'trigger',
            ],
        ];
        $connections = ['Manual Trigger' => ['main' => [[]]]];

        $y = 200;
        $i = 0;
        foreach (self::groupByPrefix($routes) as $group => $entries) {
            // One example call per group (the first), so the user has a
            // working starting point without 100 dead nodes.
            $r = $entries[0] ?? null;
            if ($r === null) continue;

            $i++;
            $name = ucfirst($group) . ' ' . strtoupper($r['method']);
            $nodes[] = [
                'parameters' => [
                    'method'  => strtoupper($r['method']),
                    'url'     => '={{ $vars.baseUrl }}/index.php',
                    'authentication' => 'genericCredentialType',
                    'genericAuthType' => 'httpHeaderAuth',
                    'sendQuery' => true,
                    'queryParameters' => [
                        'parameters' => [['name' => '_path', 'value' => $r['pattern']]],
                    ],
                    'options' => ['timeout' => 30000],
                ],
                'name'        => $name,
                'type'        => 'n8n-nodes-base.httpRequest',
                'typeVersion' => 4.2,
                'position'    => [500, $y],
                'id'          => 'node_' . $i,
                'credentials' => [
                    'httpHeaderAuth' => ['id' => 'gvk_pat', 'name' => 'Groupe Verlaine PAT'],
                ],
            ];
            $y += 120;
        }

        return [
            'name'        => 'Groupe Verlaine API v2 (sample)',
            'nodes'       => $nodes,
            'connections' => $connections,
            'meta'        => [
                'instructions' => 'Set N8N variable `baseUrl` to https://api.groupeverlaine.com/api/v2 and create an HTTP Header Auth credential named `Groupe Verlaine PAT` with `Name=Authorization` and `Value=Bearer gvk_xxx`.',
            ],
            'pinData'     => new stdClass(),
        ];
    }

    /**
     * @param array<int, array{method:string, pattern:string}> $routes
     * @return array<string, array<int, array{method:string, pattern:string}>>
     */
    private static function groupByPrefix(array $routes): array
    {
        $groups = [];
        foreach ($routes as $r) {
            $key = self::groupOf($r['pattern']);
            $groups[$key][] = $r;
        }
        ksort($groups);
        return $groups;
    }

    private static function groupOf(string $pattern): string
    {
        // Same convention as DocsController : webhooks live under /me/* but
        // logically belong to their own folder in clients.
        if (str_starts_with($pattern, '/me/webhooks')) {
            return 'webhooks';
        }
        $segments = explode('/', trim($pattern, '/'));
        return $segments[0] ?: 'meta';
    }

    private static function needsBody(string $method): bool
    {
        return in_array(strtoupper($method), ['POST', 'PUT', 'PATCH'], true);
    }
}
