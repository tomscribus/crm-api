<?php
/**
 * OpenApiSchemas - JSON Schema fragments referenced from the OpenAPI 3.1 spec.
 *
 * Anything that is part of the public contract (request body, response shape)
 * lives here, declared once and referenced via $ref so that generated SDKs
 * (TS / Python / N8N) get strong typing.
 */

final class OpenApiSchemas
{
    /**
     * @return array<string, array<string,mixed>>
     */
    public static function components(): array
    {
        return [
            'Error' => [
                'type'        => 'object',
                'description' => 'Standard error envelope (always English on the wire).',
                'required'    => ['code', 'message'],
                'properties'  => [
                    'code'       => ['type' => 'string', 'example' => 'INVALID_FIELD'],
                    'message'    => ['type' => 'string', 'example' => 'Email is invalid'],
                    'field'      => ['type' => 'string', 'nullable' => true, 'description' => 'Set on INVALID_FIELD.'],
                    'fields'     => ['type' => 'array', 'items' => ['type' => 'string'], 'nullable' => true, 'description' => 'Set on MISSING_FIELDS.'],
                    'capability' => ['type' => 'string', 'nullable' => true, 'description' => 'Set on FORBIDDEN.'],
                    'request_id' => ['type' => 'string', 'nullable' => true, 'description' => 'Set on INTERNAL_ERROR.'],
                ],
            ],
            'Capability' => [
                'type'        => 'string',
                'description' => 'Dotted capability id, e.g. `projects.export`.',
                'example'     => 'projects.export',
            ],
            'Me' => [
                'type'       => 'object',
                'required'   => ['user', 'auth', 'capabilities'],
                'properties' => [
                    'user' => [
                        'type' => 'object',
                        'properties' => [
                            'id_crmuser'    => ['type' => 'integer'],
                            'user_name'     => ['type' => 'string'],
                            'email'         => ['type' => 'string', 'format' => 'email'],
                            'id_profil'     => ['type' => 'integer'],
                            'id_team'       => ['type' => 'integer'],
                            'id_affiliate'  => ['type' => 'integer'],
                            'id_installator'=> ['type' => 'integer'],
                            'id_vendor'     => ['type' => 'integer'],
                        ],
                    ],
                    'auth' => [
                        'type' => 'object',
                        'properties' => [
                            'source'   => ['type' => 'string', 'enum' => ['cookie', 'bearer']],
                            'token_id' => ['type' => 'integer', 'nullable' => true],
                        ],
                    ],
                    'capabilities' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Capability']],
                ],
            ],
            'Token' => [
                'type'       => 'object',
                'description' => 'Personal Access Token metadata. The raw token is only returned ONCE on creation.',
                'properties' => [
                    'id'           => ['type' => 'integer'],
                    'label'        => ['type' => 'string'],
                    'prefix'       => ['type' => 'string', 'description' => 'First 12 chars of the token (display only).'],
                    'created_at'   => ['type' => 'integer', 'description' => 'Unix timestamp.'],
                    'last_used_at' => ['type' => 'integer', 'nullable' => true],
                    'expires_at'   => ['type' => 'integer', 'nullable' => true],
                    'revoked_at'   => ['type' => 'integer', 'nullable' => true],
                    'status'       => ['type' => 'string', 'enum' => ['active', 'expired', 'revoked']],
                ],
            ],
            'TokenCreated' => [
                'type'       => 'object',
                'required'   => ['token', 'id'],
                'properties' => [
                    'id'         => ['type' => 'integer'],
                    'token'      => ['type' => 'string', 'description' => 'Raw token (gvk_xxx). Returned only once.'],
                    'prefix'     => ['type' => 'string'],
                    'label'      => ['type' => 'string'],
                    'created_at' => ['type' => 'integer'],
                    'expires_at' => ['type' => 'integer', 'nullable' => true],
                ],
            ],
            'Lead' => [
                'type'       => 'object',
                'description' => 'A lead injection event from `iso_injections_track`.',
                'properties' => [
                    'id'                => ['type' => 'integer'],
                    'date'              => ['type' => 'string', 'format' => 'date-time'],
                    'firstname'         => ['type' => 'string'],
                    'lastname'          => ['type' => 'string'],
                    'email'             => ['type' => 'string', 'format' => 'email'],
                    'phone'             => ['type' => 'string'],
                    'postcode'          => ['type' => 'string'],
                    'source'            => ['type' => 'string'],
                    'utm_source'        => ['type' => 'string'],
                    'utm_medium'        => ['type' => 'string'],
                    'utm_campaign'      => ['type' => 'string'],
                    'utm_content'       => ['type' => 'string'],
                    'utm_term'          => ['type' => 'string'],
                    'is_valid'          => ['type' => 'boolean'],
                    'is_duplicate'      => ['type' => 'boolean'],
                    'is_fraudulent'     => ['type' => 'boolean'],
                    'id_status_traque'  => ['type' => 'integer', 'nullable' => true],
                    'id_project'        => ['type' => 'integer', 'nullable' => true],
                ],
            ],
            'LeadList' => [
                'type'       => 'object',
                'required'   => ['data', 'total'],
                'properties' => [
                    'data'  => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Lead']],
                    'total' => ['type' => 'integer'],
                    'page'  => ['type' => 'integer'],
                    'page_size' => ['type' => 'integer'],
                ],
            ],
            'LeadStats' => [
                'type'       => 'object',
                'properties' => [
                    'total'      => ['type' => 'integer'],
                    'valid'      => ['type' => 'integer'],
                    'duplicate'  => ['type' => 'integer'],
                    'fraudulent' => ['type' => 'integer'],
                ],
            ],
            'LeadInjectInput' => [
                'type'       => 'object',
                'required'   => ['email'],
                'properties' => [
                    'firstname'    => ['type' => 'string'],
                    'lastname'     => ['type' => 'string'],
                    'email'        => ['type' => 'string', 'format' => 'email'],
                    'phone'        => ['type' => 'string'],
                    'postcode'     => ['type' => 'string'],
                    'sourcepage'   => ['type' => 'string', 'description' => 'Identifier of the source page (defaults to `inject-lead-provider`).'],
                    'utm_source'   => ['type' => 'string'],
                    'utm_medium'   => ['type' => 'string'],
                    'utm_campaign' => ['type' => 'string'],
                    'utm_content'  => ['type' => 'string'],
                    'utm_term'     => ['type' => 'string'],
                ],
            ],
            'LeadInjectResult' => [
                'type'       => 'object',
                'required'   => ['ok', 'signal'],
                'properties' => [
                    'ok'     => ['type' => 'boolean'],
                    'signal' => ['type' => 'string', 'enum' => ['OK', 'DUPLICATE', 'FRAUDULENT', 'REJECTED', 'UPSTREAM_ERROR']],
                    'status' => ['type' => 'integer'],
                    'body'   => ['type' => 'string'],
                ],
            ],
            'SalesUser' => [
                'type'       => 'object',
                'properties' => [
                    'id_crmuser'  => ['type' => 'integer'],
                    'user_name'   => ['type' => 'string'],
                    'email'       => ['type' => 'string', 'format' => 'email'],
                    'id_profil'   => ['type' => 'integer'],
                    'id_team'     => ['type' => 'integer'],
                    'is_inactive' => ['type' => 'boolean'],
                ],
            ],
            'SalesPerformanceRow' => [
                'type'       => 'object',
                'properties' => [
                    'id_crmuser'      => ['type' => 'integer'],
                    'user_name'       => ['type' => 'string'],
                    'leads_received'  => ['type' => 'integer'],
                    'leads_qualified' => ['type' => 'integer'],
                    'projects_signed' => ['type' => 'integer'],
                    'turnover_signed' => ['type' => 'number', 'format' => 'float'],
                    'avg_basket'      => ['type' => 'number', 'format' => 'float'],
                ],
            ],
            'FunnelNode' => [
                'type'       => 'object',
                'properties' => [
                    'key'   => ['type' => 'string'],
                    'label' => ['type' => 'string'],
                    'count' => ['type' => 'integer'],
                    'children' => [
                        'type'  => 'array',
                        'items' => ['$ref' => '#/components/schemas/FunnelNode'],
                    ],
                ],
            ],
            'FunnelStructure' => [
                'type'       => 'object',
                'properties' => [
                    'stages' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'key'   => ['type' => 'string'],
                                'label' => ['type' => 'string'],
                            ],
                        ],
                    ],
                ],
            ],
            'PennylaneInvoice' => [
                'type'       => 'object',
                'properties' => [
                    'id'              => ['type' => 'string'],
                    'reference'       => ['type' => 'string'],
                    'date'            => ['type' => 'string', 'format' => 'date'],
                    'customer_name'   => ['type' => 'string'],
                    'amount'          => ['type' => 'number', 'format' => 'float'],
                    'currency'        => ['type' => 'string'],
                    'status'          => ['type' => 'string'],
                    'due_date'        => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                ],
            ],
            'PennylanePayment' => [
                'type'       => 'object',
                'properties' => [
                    'id'              => ['type' => 'string'],
                    'date'            => ['type' => 'string', 'format' => 'date'],
                    'amount'          => ['type' => 'number', 'format' => 'float'],
                    'method'          => ['type' => 'string'],
                    'invoice_id'      => ['type' => 'string', 'nullable' => true],
                ],
            ],
            'Setting' => [
                'type'       => 'object',
                'description' => 'A settings/tag entry. `kind` is the path segment (e.g. `status_com`).',
                'properties' => [
                    'id'    => ['type' => 'integer'],
                    'name'  => ['type' => 'string'],
                    'color' => ['type' => 'string', 'description' => 'CSS color, possibly empty.'],
                ],
                'additionalProperties' => true,
            ],
            'Webhook' => [
                'type'       => 'object',
                'description' => 'A webhook subscription. The `secret` is only returned ONCE (on creation) under a sibling `secret` key — never inside this object.',
                'properties' => [
                    'id'                   => ['type' => 'integer'],
                    'crm_user_id'          => ['type' => 'integer'],
                    'url'                  => ['type' => 'string', 'format' => 'uri'],
                    'events'               => ['type' => 'array', 'items' => ['type' => 'string']],
                    'description'          => ['type' => 'string'],
                    'active'               => ['type' => 'boolean'],
                    'created_at'           => ['type' => 'integer'],
                    'last_delivery_ts'     => ['type' => 'integer', 'nullable' => true],
                    'last_delivery_status' => ['type' => 'integer', 'nullable' => true, 'description' => 'Last HTTP status code returned by the consumer.'],
                ],
            ],
            'WebhookCreated' => [
                'type'       => 'object',
                'required'   => ['data', 'secret'],
                'properties' => [
                    'data'   => ['$ref' => '#/components/schemas/Webhook'],
                    'secret' => [
                        'type' => 'string',
                        'description' => 'HMAC secret used to sign deliveries. Returned ONCE on creation — store it now, you cannot read it again.',
                    ],
                ],
            ],
            'WebhookCreateInput' => [
                'type'       => 'object',
                'required'   => ['url', 'events'],
                'properties' => [
                    'url'         => ['type' => 'string', 'format' => 'uri', 'description' => 'http(s) endpoint that will receive POSTs.'],
                    'events'      => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string']],
                    'description' => ['type' => 'string', 'maxLength' => 200],
                ],
            ],
            'WebhookPatchInput' => [
                'type'       => 'object',
                'description' => 'All fields optional. Send only what you want to change.',
                'properties' => [
                    'url'         => ['type' => 'string', 'format' => 'uri'],
                    'events'      => ['type' => 'array', 'items' => ['type' => 'string']],
                    'description' => ['type' => 'string', 'maxLength' => 200],
                    'active'      => ['type' => 'boolean'],
                ],
            ],
            'WebhookTestResult' => [
                'type'       => 'object',
                'properties' => [
                    'ok'             => ['type' => 'boolean'],
                    'response_code'  => ['type' => 'integer', 'description' => '0 if the connection itself failed (DNS, TLS, timeout).'],
                    'response_body'  => ['type' => 'string', 'description' => 'First 2 KB of the response body (for debugging).'],
                    'duration_ms'    => ['type' => 'integer'],
                    'signature_used' => ['type' => 'string', 'description' => 'Exact value of the `X-GVK-Signature` header sent.'],
                ],
            ],
            'WebhookDelivery' => [
                'type'       => 'object',
                'properties' => [
                    'id'                 => ['type' => 'integer'],
                    'event'              => ['type' => 'string'],
                    'status'             => ['type' => 'string', 'enum' => ['pending', 'delivered', 'failed']],
                    'attempts'           => ['type' => 'integer'],
                    'next_retry_at'      => ['type' => 'integer'],
                    'last_response_code' => ['type' => 'integer', 'nullable' => true],
                    'last_response_body' => ['type' => 'string', 'nullable' => true],
                    'created_at'         => ['type' => 'integer'],
                    'delivered_at'       => ['type' => 'integer', 'nullable' => true],
                ],
            ],
            'Pagination' => [
                'type' => 'object',
                'properties' => [
                    'page'      => ['type' => 'integer'],
                    'page_size' => ['type' => 'integer'],
                    'total'     => ['type' => 'integer'],
                ],
            ],
        ];
    }

    /**
     * Reusable parameter components.
     *
     * @return array<string, array<string,mixed>>
     */
    public static function parameters(): array
    {
        return [
            'page'     => ['name' => 'page',     'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1, 'default' => 1]],
            'pageSize' => ['name' => 'page_size','in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50]],
            'q'        => ['name' => 'q',        'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Free-text search query.'],
            'sort'     => ['name' => 'sort',     'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Sort field, e.g. `date_create:desc`.'],
            'dateStart'=> ['name' => 'date_start','in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'format' => 'date']],
            'dateEnd'  => ['name' => 'date_end', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'format' => 'date']],
            'idemKey'  => [
                'name' => 'Idempotency-Key', 'in' => 'header', 'required' => false,
                'schema' => ['type' => 'string', 'maxLength' => 80, 'pattern' => '^[A-Za-z0-9._:\\-]+$'],
                'description' => 'Optional client-chosen key for safe retries. Same key + same payload returns the cached response.',
            ],
        ];
    }

    /**
     * Reusable response components.
     *
     * @return array<string, array<string,mixed>>
     */
    public static function responses(): array
    {
        $errorRef = ['$ref' => '#/components/schemas/Error'];
        $jsonError = ['application/json' => ['schema' => $errorRef]];

        return [
            'Unauthorized' => ['description' => 'Authentication required (LOGIN_REQUIRED)', 'content' => $jsonError],
            'Forbidden'    => ['description' => 'Insufficient permissions (FORBIDDEN)',     'content' => $jsonError],
            'NotFound'     => ['description' => 'Resource not found (NOT_FOUND)',           'content' => $jsonError],
            'BadRequest'   => ['description' => 'Validation error (BAD_REQUEST / INVALID_FIELD / MISSING_FIELDS)', 'content' => $jsonError],
            'Conflict'     => ['description' => 'Conflict (CONFLICT / IDEMPOTENCY_KEY_MISMATCH)', 'content' => $jsonError],
            'TooMany'      => ['description' => 'Rate limited (TOO_MANY_REQUESTS / TOKEN_LIMIT_REACHED)', 'content' => $jsonError, 'headers' => [
                'Retry-After' => ['schema' => ['type' => 'integer'], 'description' => 'Seconds to wait before retrying.'],
            ]],
            'Internal'     => ['description' => 'Server error (INTERNAL_ERROR / UPSTREAM_ERROR / SERVICE_UNAVAILABLE)', 'content' => $jsonError],
        ];
    }
}
