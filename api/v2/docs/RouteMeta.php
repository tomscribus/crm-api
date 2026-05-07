<?php
/**
 * RouteMeta - per-route OpenAPI metadata.
 *
 * Static map keyed on `METHOD path` — values describe summary, requestBody
 * and the canonical 200 response shape. Anything not listed here falls back
 * to a generic shape derived from the route pattern.
 */

final class RouteMeta
{
    /**
     * @return array<string, array{summary?:string, description?:string, requestBody?:array, response?:array, params?:array<int, array<string,mixed>|string>}>
     */
    public static function map(): array
    {
        $idem = ['$ref' => '#/components/parameters/idemKey'];

        return [
            // ── Meta ────────────────────────────────────────────────────
            'GET /'             => ['summary' => 'Documentation (HTML)', 'response' => ['contentType' => 'text/html']],
            'GET /docs'         => ['summary' => 'Documentation (HTML)', 'response' => ['contentType' => 'text/html']],
            'GET /explorer'     => ['summary' => 'Swagger UI explorer',  'response' => ['contentType' => 'text/html']],
            'GET /openapi.json' => ['summary' => 'OpenAPI 3.1 spec'],
            'GET /health'       => ['summary' => 'Health check', 'response' => ['inline' => [
                'type' => 'object', 'properties' => [
                    'ok'      => ['type' => 'boolean'], 'service' => ['type' => 'string'], 'ts' => ['type' => 'integer'],
                ],
            ]]],

            // ── Me ──────────────────────────────────────────────────────
            'GET /me'                  => ['summary' => 'Current user (capabilities + auth source)', 'response' => ['$ref' => '#/components/schemas/Me']],
            'GET /me/api-tokens'       => ['summary' => 'List my Personal Access Tokens', 'response' => ['array' => '#/components/schemas/Token']],
            'POST /me/api-tokens'      => [
                'summary' => 'Create a new Personal Access Token',
                'requestBody' => [
                    'type' => 'object', 'required' => ['label'],
                    'properties' => [
                        'label'    => ['type' => 'string', 'maxLength' => 100],
                        'ttl_days' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Optional expiry in days.'],
                    ],
                ],
                'response' => ['$ref' => '#/components/schemas/TokenCreated'],
            ],
            'DELETE /me/api-tokens/:id' => ['summary' => 'Revoke a Personal Access Token'],

            // ── Reference data ──────────────────────────────────────────
            'GET /ref/status-com'      => ['summary' => 'List business statuses (commercial)'],
            'GET /ref/types-dossier'   => ['summary' => 'List case types'],
            'GET /ref/crmusers'        => ['summary' => 'List CRM users (sales/assistants)'],
            'GET /ref/teams'           => ['summary' => 'List CRM teams'],
            'GET /ref/master-ultimate' => ['summary' => 'List master statuses (ultimate)'],
            'GET /ref/campains'        => ['summary' => 'List campaigns'],
            'GET /ref/vendors'         => ['summary' => 'List vendors'],
            'GET /ref/free-filters'    => ['summary' => 'List free filters'],
            'GET /ref/status/:family'  => ['summary' => 'List statuses for a metier family (cee, mpr, pose, ...)'],
            'GET /ref/mail-templates'  => ['summary' => 'List email templates'],
            'GET /ref/sms-templates'   => ['summary' => 'List SMS templates'],

            // ── Estimates / Estimate-items / Materials / Projects (clean) ──
            'GET /estimates' => [
                'summary'  => 'List estimates (iso_prestations, paginated)',
                'params'   => [
                    ['$ref' => '#/components/parameters/page'],
                    ['$ref' => '#/components/parameters/pageSize'],
                    [
                        'name' => 'project_id', 'in' => 'query', 'required' => false,
                        'schema' => ['type' => 'integer'], 'description' => 'Filter by project',
                    ],
                    [
                        'name' => 'contact_id', 'in' => 'query', 'required' => false,
                        'schema' => ['type' => 'integer'], 'description' => 'Filter by contact',
                    ],
                ],
                'response' => ['$ref' => '#/components/schemas/EstimateList'],
            ],
            'GET /estimates/:id' => ['summary' => 'Get a single estimate', 'response' => ['$ref' => '#/components/schemas/Estimate']],

            'GET /estimate-items' => [
                'summary'  => 'List estimate items (iso_prestations_materials, paginated)',
                'params'   => [
                    ['$ref' => '#/components/parameters/page'],
                    ['$ref' => '#/components/parameters/pageSize'],
                    [
                        'name' => 'estimate_id', 'in' => 'query', 'required' => false,
                        'schema' => ['type' => 'integer'], 'description' => 'Filter by estimate',
                    ],
                    [
                        'name' => 'material_id', 'in' => 'query', 'required' => false,
                        'schema' => ['type' => 'integer'], 'description' => 'Filter by material',
                    ],
                    [
                        'name' => 'operation_type_id', 'in' => 'query', 'required' => false,
                        'schema' => ['type' => 'integer'], 'description' => 'Filter by operation type',
                    ],
                ],
                'response' => ['$ref' => '#/components/schemas/EstimateItemList'],
            ],
            'GET /estimate-items/:id' => ['summary' => 'Get a single estimate item', 'response' => ['$ref' => '#/components/schemas/EstimateItem']],

            'GET /materials' => [
                'summary'  => 'List materials catalog (iso_materials, paginated)',
                'params'   => [
                    ['$ref' => '#/components/parameters/page'],
                    ['$ref' => '#/components/parameters/pageSize'],
                    [
                        'name' => 'operation_type_id', 'in' => 'query', 'required' => false,
                        'schema' => ['type' => 'integer'], 'description' => 'Filter by operation type',
                    ],
                    [
                        'name' => 'category', 'in' => 'query', 'required' => false,
                        'schema' => ['type' => 'string'], 'description' => 'Filter by category',
                    ],
                    [
                        'name' => 'brand', 'in' => 'query', 'required' => false,
                        'schema' => ['type' => 'string'], 'description' => 'Filter by brand',
                    ],
                    [
                        'name' => 'is_hidden', 'in' => 'query', 'required' => false,
                        'schema' => ['type' => 'boolean'], 'description' => 'Include hidden materials',
                    ],
                ],
                'response' => ['$ref' => '#/components/schemas/MaterialList'],
            ],
            'GET /materials/:id' => ['summary' => 'Get a single material', 'response' => ['$ref' => '#/components/schemas/Material']],

            // ── Projects ────────────────────────────────────────────────
            'GET /projects'     => [
                'summary'  => 'List projects (iso_projects, paginated)',
                'params'   => [
                    ['$ref' => '#/components/parameters/page'],
                    ['$ref' => '#/components/parameters/pageSize'],
                    [
                        'name' => 'contact_id', 'in' => 'query', 'required' => false,
                        'schema' => ['type' => 'integer'], 'description' => 'Filter by contact',
                    ],
                    [
                        'name' => 'sales_user_id', 'in' => 'query', 'required' => false,
                        'schema' => ['type' => 'integer'], 'description' => 'Filter by sales user (id_crmuser)',
                    ],
                    [
                        'name' => 'status_com_id', 'in' => 'query', 'required' => false,
                        'schema' => ['type' => 'integer'], 'description' => 'Filter by commercial status',
                    ],
                    [
                        'name' => 'vendor_id', 'in' => 'query', 'required' => false,
                        'schema' => ['type' => 'integer'], 'description' => 'Filter by vendor',
                    ],
                    ['$ref' => '#/components/parameters/dateStart'],
                    ['$ref' => '#/components/parameters/dateEnd'],
                ],
                'response' => ['$ref' => '#/components/schemas/ProjectList'],
            ],
            'GET /projects/:id' => ['summary' => 'Get a single project', 'response' => ['$ref' => '#/components/schemas/Project']],
            'PATCH /projects/:id/status-com'  => ['summary' => 'Change a project commercial status', 'params' => [$idem]],
            'PATCH /projects/:id/status-conf' => ['summary' => 'Change a project confirmation status', 'params' => [$idem]],
            'PATCH /projects/:id/recall'      => ['summary' => 'Set a recall date on a project', 'params' => [$idem]],
            'PATCH /projects/:id/note'        => ['summary' => 'Update a project note', 'params' => [$idem]],
            'GET /projects/:id/comments'  => ['summary' => 'List comments on a project'],
            'POST /projects/:id/comments' => ['summary' => 'Add a comment on a project', 'params' => [$idem]],
            'GET /projects/:id/activity'  => ['summary' => 'List activity history of a project'],

            'POST /projects/bulk/status-com'   => ['summary' => 'Bulk update commercial status', 'params' => [$idem]],
            'POST /projects/bulk/assign'       => ['summary' => 'Bulk assign sales/assistant/DPM', 'params' => [$idem]],
            'POST /projects/bulk/status/:family' => ['summary' => 'Bulk update metier status (cee/mpr/pose/...)', 'params' => [$idem]],
            'POST /projects/bulk/campain'      => ['summary' => 'Bulk assign a campaign', 'params' => [$idem]],
            'POST /projects/bulk/vendor'       => ['summary' => 'Bulk assign a vendor', 'params' => [$idem]],
            'POST /projects/bulk/type-dossier' => ['summary' => 'Bulk assign a case type', 'params' => [$idem]],
            'POST /projects/bulk/free-filter'  => ['summary' => 'Bulk assign a free filter', 'params' => [$idem]],
            'POST /projects/bulk/email'        => ['summary' => 'Bulk send email', 'params' => [$idem]],
            'POST /projects/bulk/sms'          => ['summary' => 'Bulk send SMS', 'params' => [$idem]],
            'POST /projects/bulk/duplicate'    => ['summary' => 'Bulk duplicate projects', 'params' => [$idem]],
            'POST /projects/bulk/recycle'      => ['summary' => 'Bulk recycle projects', 'params' => [$idem]],
            'DELETE /projects/bulk'            => ['summary' => 'Bulk delete projects', 'params' => [$idem]],
            'POST /projects/import/preview'    => ['summary' => 'Preview an XLSX project import', 'params' => [$idem]],
            'POST /projects/import/process'    => ['summary' => 'Process an XLSX project import', 'params' => [$idem]],

            // ── Contacts ────────────────────────────────────────────────
            'GET /contacts/:id' => ['summary' => 'Get a single contact'],

            // ── Saved views ─────────────────────────────────────────────
            'GET /me/views'           => ['summary' => 'List my saved views'],
            'POST /me/views'          => ['summary' => 'Create a saved view'],
            'GET /me/views/share-targets' => ['summary' => 'List users/profiles I can share views with'],
            'PATCH /me/views/:id'     => ['summary' => 'Update a saved view'],
            'DELETE /me/views/:id'    => ['summary' => 'Delete a saved view'],
            'GET /me/views/:id/shares' => ['summary' => 'List shares of a saved view'],
            'PUT /me/views/:id/shares' => ['summary' => 'Replace shares of a saved view'],

            // ── Settings ────────────────────────────────────────────────
            'GET /settings'             => ['summary' => 'List settings kinds'],
            'GET /settings/:kind'       => ['summary' => 'List entries for a settings kind', 'response' => ['array' => '#/components/schemas/Setting']],
            'POST /settings/:kind'      => ['summary' => 'Create a settings entry'],
            'PATCH /settings/:kind/:id' => ['summary' => 'Update a settings entry'],
            'DELETE /settings/:kind/:id' => ['summary' => 'Delete a settings entry'],
            'PATCH /settings/:kind/order' => ['summary' => 'Reorder settings entries'],

            // ── Admin ───────────────────────────────────────────────────
            'GET /admin/capabilities'                => ['summary' => 'Capabilities catalog'],
            'GET /admin/role-capabilities'           => ['summary' => 'Role × capabilities matrix'],
            'PUT /admin/role-capabilities/:role_id'  => ['summary' => 'Set capabilities of a role'],
            'POST /admin/role-capabilities/seed'     => ['summary' => 'Seed defaults for roles missing entries'],
            'GET /admin/roles/:role_id/users'        => ['summary' => 'List IdP users in a role'],
            'PUT /admin/roles/:role_id/parent'       => ['summary' => 'Change a role parent (proxied to IdP)'],
            'GET /admin/users/:user_id/capability-overrides' => ['summary' => 'Get a user grant/deny overrides'],
            'PUT /admin/users/:user_id/capability-overrides' => ['summary' => 'Set a user grant/deny overrides'],

            // ── Leads ───────────────────────────────────────────────────
            'GET /leads' => [
                'summary'  => 'List injected leads',
                'params'   => [
                    ['$ref' => '#/components/parameters/page'],
                    ['$ref' => '#/components/parameters/pageSize'],
                    ['$ref' => '#/components/parameters/q'],
                    ['$ref' => '#/components/parameters/dateStart'],
                    ['$ref' => '#/components/parameters/dateEnd'],
                ],
                'response' => ['$ref' => '#/components/schemas/LeadList'],
            ],
            'GET /leads/stats' => ['summary' => 'Lead injection stats', 'response' => ['$ref' => '#/components/schemas/LeadStats']],
            'GET /leads/:id'   => ['summary' => 'Get a single lead', 'response' => ['$ref' => '#/components/schemas/Lead']],
            'POST /leads/inject' => [
                'summary'    => 'Inject a new lead',
                'params'     => [$idem],
                'requestBody' => ['$ref' => '#/components/schemas/LeadInjectInput'],
                'response'   => ['$ref' => '#/components/schemas/LeadInjectResult'],
            ],

            // ── Sales ───────────────────────────────────────────────────
            'GET /sales/users'       => ['summary' => 'List sales users', 'response' => ['array' => '#/components/schemas/SalesUser']],
            'GET /sales/categories'  => ['summary' => 'Sales categories'],
            'GET /sales/performance' => ['summary' => 'Sales performance metrics', 'response' => ['array' => '#/components/schemas/SalesPerformanceRow']],
            'GET /sales/details'     => ['summary' => 'Sales details (drill-down)'],
            'GET /sales/deals'       => [
                'summary'  => 'Signed deals grouped by commercial (for commission calculation)',
                'response' => ['array' => '#/components/schemas/CommercialDeals'],
                'params'   => [
                    ['$ref' => '#/components/parameters/dateStart'],
                    ['$ref' => '#/components/parameters/dateEnd'],
                    ['$ref' => '#/components/parameters/page'],
                    ['$ref' => '#/components/parameters/pageSize'],
                    [
                        'name'        => 'commercial_id',
                        'in'          => 'query',
                        'required'    => false,
                        'schema'      => ['type' => 'integer'],
                        'description' => 'Filter to a single commercial (id_crmuser)',
                    ],
                ],
            ],

            // ── Reporting ───────────────────────────────────────────────
            'GET /reporting/bootstrap'         => ['summary' => 'Reporting bootstrap (refs + defaults)'],
            'GET /reporting/funnel'            => ['summary' => 'Funnel data', 'response' => ['array' => '#/components/schemas/FunnelNode']],
            'GET /reporting/funnel/structure'  => ['summary' => 'Funnel structure', 'response' => ['$ref' => '#/components/schemas/FunnelStructure']],
            'GET /reporting/funnel/node'       => ['summary' => 'Funnel single node'],
            'GET /reporting/funnel/nodes'      => ['summary' => 'Funnel nodes (batch)'],
            'GET /reporting/funnel/by-source'  => ['summary' => 'Funnel by acquisition source'],
            'GET /reporting/funnel/by-vendor'  => ['summary' => 'Funnel by vendor'],
            'GET /reporting/funnel/details'    => ['summary' => 'Funnel stage details (project drill-down)'],
            'POST /reporting/funnel/builder'   => ['summary' => 'Custom funnel builder (executes a list of provider steps)', 'params' => [$idem]],
            'GET /reporting/conversions/years' => ['summary' => 'Conversion rates by year'],
            'GET /reporting/conversions/months'=> ['summary' => 'Conversion rates by month'],
            'GET /reporting/conversions/weeks' => ['summary' => 'Conversion rates by week'],
            'GET /reporting/conversions/distribution' => ['summary' => 'Conversion distribution'],
            'GET /reporting/treasury/performance' => ['summary' => 'Treasury performance'],
            'GET /reporting/treasury/details'  => ['summary' => 'Treasury details'],
            'GET /reporting/refs/sources'      => ['summary' => 'Reporting reference: sources'],
            'GET /reporting/refs/types-opes'   => ['summary' => 'Reporting reference: type ope'],
            'GET /reporting/refs/vendors'      => ['summary' => 'Reporting reference: vendors'],
            'GET /reporting/refs/conversion-types' => ['summary' => 'Reporting reference: conversion types'],

            // ── Integrations ────────────────────────────────────────────
            'GET /integrations/pennylane/invoices' => [
                'summary' => 'List Pennylane invoices',
                'params'  => [
                    ['$ref' => '#/components/parameters/dateStart'],
                    ['$ref' => '#/components/parameters/dateEnd'],
                ],
                'response' => ['array' => '#/components/schemas/PennylaneInvoice'],
            ],
            'GET /integrations/pennylane/payments' => [
                'summary' => 'List Pennylane payments',
                'params'  => [
                    ['$ref' => '#/components/parameters/dateStart'],
                    ['$ref' => '#/components/parameters/dateEnd'],
                ],
                'response' => ['array' => '#/components/schemas/PennylanePayment'],
            ],

            // ── Webhooks ────────────────────────────────────────────────
            'GET /me/webhooks' => [
                'summary'  => 'List my webhook subscriptions',
                'response' => ['array' => '#/components/schemas/Webhook'],
            ],
            'GET /me/webhooks/events' => [
                'summary'  => 'Catalog of supported webhook event names',
                'response' => ['inline' => [
                    'type' => 'object',
                    'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'string']]],
                ]],
            ],
            'POST /me/webhooks' => [
                'summary'     => 'Create a webhook subscription (returns the secret ONCE)',
                'params'      => [$idem],
                'requestBody' => ['$ref' => '#/components/schemas/WebhookCreateInput'],
                'response'    => ['$ref' => '#/components/schemas/WebhookCreated'],
            ],
            'GET /me/webhooks/:id'    => ['summary' => 'Get one of my webhook subscriptions', 'response' => ['$ref' => '#/components/schemas/Webhook']],
            'PATCH /me/webhooks/:id'  => [
                'summary'     => 'Update a webhook subscription (url, events, active, description)',
                'params'      => [$idem],
                'requestBody' => ['$ref' => '#/components/schemas/WebhookPatchInput'],
                'response'    => ['$ref' => '#/components/schemas/Webhook'],
            ],
            'DELETE /me/webhooks/:id' => ['summary' => 'Delete a webhook subscription (and its delivery log)'],
            'POST /me/webhooks/:id/test' => [
                'summary'  => 'Send a synchronous `test.ping` to the webhook URL',
                'params'   => [$idem],
                'response' => ['$ref' => '#/components/schemas/WebhookTestResult'],
            ],
            'GET /me/webhooks/:id/deliveries' => [
                'summary'  => 'List recent delivery attempts (debug)',
                'response' => ['array' => '#/components/schemas/WebhookDelivery'],
            ],
            'POST /me/webhooks/test/project-signed' => [
                'summary'     => 'Emit a `project.signed` event to all active subscriptions (test)',
                'requestBody' => [
                    'type' => 'object', 'required' => ['project_id'],
                    'properties' => [
                        'project_id' => ['type' => 'integer', 'description' => 'Id of the project to use as payload'],
                    ],
                ],
                'response' => ['inline' => [
                    'type' => 'object',
                    'properties' => [
                        'ok'       => ['type' => 'boolean'],
                        'enqueued' => ['type' => 'integer', 'description' => 'Number of deliveries enqueued'],
                    ],
                ]],
            ],
        ];
    }

    public static function for(string $method, string $pattern): array
    {
        $key = strtoupper($method) . ' ' . $pattern;
        return self::map()[$key] ?? [];
    }
}
