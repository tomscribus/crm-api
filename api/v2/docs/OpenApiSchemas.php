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
            'CommercialDeal' => [
                'type'       => 'object',
                'properties' => [
                    'project_id'   => ['type' => 'integer'],
                    'project_name' => ['type' => 'string'],
                    'ca'           => ['type' => 'number', 'format' => 'float'],
                    'date_signed'  => ['type' => 'string', 'format' => 'date-time'],
                    'date_create'  => ['type' => 'string', 'format' => 'date-time'],
                ],
            ],
            'CommercialDeals' => [
                'type'       => 'object',
                'properties' => [
                    'commercial' => [
                        'type'       => 'object',
                        'properties' => [
                            'id'    => ['type' => 'integer'],
                            'name'  => ['type' => 'string'],
                            'email' => ['type' => 'string', 'format' => 'email'],
                        ],
                    ],
                    'deals'    => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/CommercialDeal']],
                    'total_ca' => ['type' => 'number', 'format' => 'float'],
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

            // ── Estimates (iso_prestations) ──────────────────────────────
            'EstimateCommercial' => [
                'type'       => 'object',
                'description' => 'Profile of the commercial who created the estimate.',
                'properties' => [
                    'id'           => ['type' => 'integer', 'description' => 'id_crmuser of the commercial.'],
                    'category'     => [
                        'type'     => 'string',
                        'nullable' => true,
                        'enum'     => ['interne', 'affilie', 'grand_compte'],
                        'description' => 'Commercial category derived from their team.',
                    ],
                    'id_affiliate' => ['type' => 'integer', 'nullable' => true, 'description' => 'Affiliate id (null if interne/grand_compte).'],
                    'affiliation'  => ['type' => 'string',  'nullable' => true, 'description' => 'Affiliate agency name (null if interne/grand_compte).'],
                ],
            ],
            'EstimateLine' => [
                'type'       => 'object',
                'description' => 'A line item embedded inside an estimate (subset of EstimateItem).',
                'properties' => [
                    'id'                  => ['type' => 'integer'],
                    'operation_type_id'   => ['type' => 'integer'],
                    'operation_type_name' => ['type' => 'string'],
                    'operation_category'  => [
                        'type'     => 'string',
                        'nullable' => true,
                        'enum'     => ['PAC', 'PV', 'ITE', 'ITI', 'VMC', 'BALLON', 'POELE', 'BORNE'],
                        'description' => 'High-level category derived from operation_type_id.',
                    ],
                    'material_name'       => ['type' => 'string'],
                    'description'         => ['type' => 'string'],
                    'quantity'           => ['type' => 'number', 'format' => 'float'],
                    'quantity_estimate'  => ['type' => 'number', 'format' => 'float'],
                    'unit_price_ht'      => ['type' => 'number', 'format' => 'float'],
                    'total_ht'           => ['type' => 'number', 'format' => 'float'],
                    'total_ttc'          => ['type' => 'number', 'format' => 'float'],
                    'power_kwc'          => ['type' => 'number', 'format' => 'float', 'description' => 'Power in kWc (PV only, 0 otherwise).'],
                    'material_brand'     => ['type' => 'string', 'nullable' => true, 'description' => 'Brand of the material (brand_material).'],
                ],
            ],
            'Estimate' => [
                'type'       => 'object',
                'description' => 'A quote/estimate (iso_prestations), enriched with commercial profile and line items.',
                'properties' => [
                    'id'                => ['type' => 'integer'],
                    'project_id'        => ['type' => 'integer'],
                    'contact_id'        => ['type' => 'integer'],
                    'name'              => ['type' => 'string'],
                    'quote_ref'         => ['type' => 'string'],
                    'invoice_ref'       => ['type' => 'string'],
                    'quote_date'        => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                    'signed'            => ['type' => 'boolean', 'description' => 'True if date_devis_signed is set and non-zero.'],
                    'invoice_date'      => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                    'scheduled_date'    => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                    'installation_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                    'total_ht'          => ['type' => 'number', 'format' => 'float'],
                    'total_ttc'         => ['type' => 'number', 'format' => 'float'],
                    'created_at'        => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                    'created_by'        => ['type' => 'integer'],
                    'affiliation_lead'   => [
                        'type'     => 'string',
                        'nullable' => true,
                        'enum'     => ['Groupe Verlaine', 'Mon agence', 'Autre agence'],
                        'description' => 'Affiliation of the lead source relative to the authenticated commercial. Null on GET /estimates/:id.',
                    ],
                    'commercial_origin'  => [
                        'type'     => 'string',
                        'nullable' => true,
                        'enum'     => ['Groupe Verlaine', 'Mon agence', 'Autre agence'],
                        'description' => 'Origin of the commercial relative to the project zone. Null on GET /estimates/:id.',
                    ],
                    'zone_type'          => [
                        'type'     => 'string',
                        'nullable' => true,
                        'enum'     => ['zone_libre', 'zone_exclusive', 'ma_zone_autre_affilie', 'zone_autre_affilie'],
                        'description' => 'Zone classification relative to the authenticated affilié. Null for non-affilié commercials.',
                    ],
                    'commercial'        => ['$ref' => '#/components/schemas/EstimateCommercial'],
                    'lines'             => [
                        'type'        => 'array',
                        'items'       => ['$ref' => '#/components/schemas/EstimateLine'],
                        'description' => 'All line items belonging to this estimate.',
                    ],
                ],
            ],
            'EstimateList' => [
                'type'       => 'object',
                'properties' => [
                    'data'     => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Estimate']],
                    'total'    => ['type' => 'integer'],
                    'page'     => ['type' => 'integer'],
                    'pages'    => ['type' => 'integer'],
                    'per_page' => ['type' => 'integer'],
                ],
            ],

            // ── Estimate items (iso_prestations_materials) ───────────────
            'EstimateItem' => [
                'type'       => 'object',
                'description' => 'A line item within an estimate (iso_prestations_materials).',
                'properties' => [
                    'id'                => ['type' => 'integer'],
                    'estimate_id'       => ['type' => 'integer'],
                    'material_id'       => ['type' => 'integer'],
                    'material_pac_id'   => ['type' => 'integer'],
                    'operation_type_id' => ['type' => 'integer'],
                    'description'       => ['type' => 'string'],
                    'unit'              => ['type' => 'string'],
                    'quantity'          => ['type' => 'number', 'format' => 'float'],
                    'quantity_estimate' => ['type' => 'number', 'format' => 'float'],
                    'quantity_invoiced' => ['type' => 'number', 'format' => 'float'],
                    'quantity_ordered'  => ['type' => 'integer'],
                    'unit_price_ttc'    => ['type' => 'number', 'format' => 'float'],
                    'unit_price_ht'     => ['type' => 'number', 'format' => 'float'],
                    'vat_rate'          => ['type' => 'number', 'format' => 'float'],
                    'total_ht'          => ['type' => 'number', 'format' => 'float'],
                    'total_vat'         => ['type' => 'number', 'format' => 'float'],
                    'total_ttc'         => ['type' => 'number', 'format' => 'float'],
                ],
            ],
            'EstimateItemList' => [
                'type'       => 'object',
                'properties' => [
                    'data'     => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/EstimateItem']],
                    'total'    => ['type' => 'integer'],
                    'page'     => ['type' => 'integer'],
                    'pages'    => ['type' => 'integer'],
                    'per_page' => ['type' => 'integer'],
                ],
            ],

            // ── Materials (iso_materials) ────────────────────────────────
            'Material' => [
                'type'       => 'object',
                'description' => 'A product/material from the catalog (iso_materials).',
                'properties' => [
                    'id'                           => ['type' => 'integer'],
                    'operation_type_id'            => ['type' => 'integer'],
                    'name'                         => ['type' => 'string'],
                    'ref'                          => ['type' => 'string'],
                    'description'                  => ['type' => 'string'],
                    'brand'                        => ['type' => 'string'],
                    'category'                     => ['type' => 'string'],
                    'class'                        => ['type' => 'string'],
                    'unit'                         => ['type' => 'string'],
                    'price'                        => ['type' => 'number', 'format' => 'float'],
                    'min_sale_price'               => ['type' => 'number', 'format' => 'float'],
                    'max_sale_price'               => ['type' => 'number', 'format' => 'float'],
                    'is_fixed_price'               => ['type' => 'boolean'],
                    'vat_rate'                     => ['type' => 'number', 'format' => 'float'],
                    'deee_price'                   => ['type' => 'number', 'format' => 'float'],
                    'installation_price'           => ['type' => 'number', 'format' => 'float'],
                    'includes_installation'        => ['type' => 'boolean'],
                    'pennylane_ref'                => ['type' => 'string'],
                    'pennylane_account'            => ['type' => 'string'],
                    'pennylane_installation_ref'   => ['type' => 'string'],
                    'pennylane_installation_account' => ['type' => 'string'],
                    'pac_type'                     => ['type' => 'integer'],
                    'scop'                         => ['type' => 'number', 'format' => 'float'],
                    'etas'                         => ['type' => 'string'],
                    'etas_low_temp'                => ['type' => 'number', 'format' => 'float'],
                    'power_kw'                     => ['type' => 'number', 'format' => 'float'],
                    'power_watt'                   => ['type' => 'number', 'format' => 'float'],
                    'panel_count'                  => ['type' => 'integer'],
                    'thickness'                    => ['type' => 'number', 'format' => 'float'],
                    'resistance'                   => ['type' => 'number', 'format' => 'float'],
                    'ratio'                        => ['type' => 'number', 'format' => 'float'],
                    'acermi_ref'                   => ['type' => 'string'],
                    'vmc_type'                     => ['type' => 'integer'],
                    'lumens_per_watt'              => ['type' => 'integer'],
                    'color_rendering_index'        => ['type' => 'integer'],
                    'r9'                           => ['type' => 'number', 'format' => 'float'],
                    'power_factor'                 => ['type' => 'number', 'format' => 'float'],
                    'lifetime_hours'               => ['type' => 'integer'],
                    'harmonic_distortion'          => ['type' => 'integer'],
                    'impact_protection_ik'         => ['type' => 'number', 'format' => 'float'],
                    'is_accessory'                 => ['type' => 'boolean'],
                    'is_hot_water'                 => ['type' => 'boolean'],
                    'is_renovation'                => ['type' => 'boolean'],
                    'is_professional'              => ['type' => 'boolean'],
                    'is_maintenance'               => ['type' => 'boolean'],
                    'is_repair'                    => ['type' => 'boolean'],
                    'is_fixed_vat'                 => ['type' => 'boolean'],
                    'is_default'                   => ['type' => 'boolean'],
                    'is_hidden'                    => ['type' => 'boolean'],
                    'installation_description'     => ['type' => 'string'],
                    'document_url'                 => ['type' => 'string'],
                    'position'                     => ['type' => 'number', 'format' => 'float'],
                    'extra_info'                   => ['type' => 'string'],
                ],
            ],
            'MaterialList' => [
                'type'       => 'object',
                'properties' => [
                    'data'     => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Material']],
                    'total'    => ['type' => 'integer'],
                    'page'     => ['type' => 'integer'],
                    'pages'    => ['type' => 'integer'],
                    'per_page' => ['type' => 'integer'],
                ],
            ],

            // ── Projects — clean read endpoint (iso_projects) ────────────
            'Project' => [
                'type'       => 'object',
                'description' => 'A CRM project (iso_projects).',
                'properties' => [
                    'id'                           => ['type' => 'integer'],
                    'contact_id'                   => ['type' => 'integer'],
                    'name'                         => ['type' => 'string'],
                    'operation_types'              => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Parsed type_dossier CSV.'],
                    'created_at'                   => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                    'updated_at'                   => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                    'dispatched_at'                => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                    'sales_user_id'                => ['type' => 'integer'],
                    'assistant_user_id'            => ['type' => 'integer'],
                    'creator_user_id'              => ['type' => 'integer'],
                    'vendor_id'                    => ['type' => 'integer'],
                    'agency_id'                    => ['type' => 'integer'],
                    'mandator_id'                  => ['type' => 'integer'],
                    'contributor_id'               => ['type' => 'integer'],
                    'installer_id'                 => ['type' => 'integer'],
                    'status_com_id'                => ['type' => 'integer'],
                    'status_conf_id'               => ['type' => 'integer'],
                    'status_cee_id'                => ['type' => 'integer'],
                    'status_mpr_id'                => ['type' => 'integer'],
                    'status_installation_id'       => ['type' => 'integer'],
                    'status_permit_id'             => ['type' => 'integer'],
                    'status_financing_id'          => ['type' => 'integer'],
                    'status_consuel_id'            => ['type' => 'integer'],
                    'status_enedis_id'             => ['type' => 'integer'],
                    'status_payment_id'            => ['type' => 'integer'],
                    'status_compliance_id'         => ['type' => 'integer'],
                    'status_inspection_id'         => ['type' => 'integer'],
                    'source'                       => ['type' => 'string'],
                    'source_url'                   => ['type' => 'string'],
                    'source_page'                  => ['type' => 'string'],
                    'campaign'                     => ['type' => 'string'],
                    'utm_source'                   => ['type' => 'string'],
                    'utm_medium'                   => ['type' => 'string'],
                    'utm_campaign'                 => ['type' => 'string'],
                    'utm_content'                  => ['type' => 'string'],
                    'utm_term'                     => ['type' => 'string'],
                    'gclid'                        => ['type' => 'string', 'nullable' => true],
                    'msclkid'                      => ['type' => 'string', 'nullable' => true],
                    'site_address'                 => ['type' => 'string'],
                    'site_address2'                => ['type' => 'string'],
                    'site_zip'                     => ['type' => 'string'],
                    'site_city'                    => ['type' => 'string'],
                    'site_insee_code'              => ['type' => 'string'],
                    'site_lng'                     => ['type' => 'number', 'format' => 'float'],
                    'site_lat'                     => ['type' => 'number', 'format' => 'float'],
                    'site_cadastre'                => ['type' => 'string'],
                    'fiscal_income'                => ['type' => 'number', 'format' => 'float'],
                    'household_size'               => ['type' => 'integer'],
                    'occupant_count'               => ['type' => 'integer'],
                    'precarity_type'               => ['type' => 'integer'],
                    'mpr_precarity'                => ['type' => 'integer'],
                    'occupation_type'              => ['type' => 'string'],
                    'property_type'                => ['type' => 'integer'],
                    'climate_zone'                 => ['type' => 'string'],
                    'total_m2'                     => ['type' => 'number', 'format' => 'float'],
                    'activity_sector_id'           => ['type' => 'integer'],
                    'total_ttc'                    => ['type' => 'number', 'format' => 'float'],
                    'total_ht'                     => ['type' => 'number', 'format' => 'float'],
                    'total_contribution'           => ['type' => 'number', 'format' => 'float'],
                    'total_anah'                   => ['type' => 'number', 'format' => 'float'],
                    'total_cumac'                  => ['type' => 'number', 'format' => 'float'],
                    'total_discount_ttc'           => ['type' => 'number', 'format' => 'float'],
                    'installation_date'            => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                    'scheduled_date'               => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                    'next_recall_at'               => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                    'cee_date'                     => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                    'mpr_date'                     => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                    'payment_date'                 => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                    'financing_date'               => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                    'consuel_date'                 => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                    'enedis_date'                  => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                    'permit_date'                  => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                    'purchase_order_status'        => ['type' => 'string', 'nullable' => true, 'enum' => ['COMMANDE_A_FAIRE', 'COMMANDE_EN_COURS', 'COMMANDE_EN_ATTENTE', 'COMMANDE_EXPEDIEE', 'COMMANDE_LIVREE']],
                    'purchase_order_shipping_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                    'comment'                      => ['type' => 'string'],
                    'metadata'                     => ['type' => 'object', 'nullable' => true, 'additionalProperties' => true],
                    'mpr_number'                   => ['type' => 'string'],
                    'total_kw'                     => ['type' => 'number', 'format' => 'float'],
                    'potential_score'              => ['type' => 'number', 'format' => 'float'],
                ],
            ],
            'ProjectList' => [
                'type'       => 'object',
                'properties' => [
                    'data'     => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Project']],
                    'total'    => ['type' => 'integer'],
                    'page'     => ['type' => 'integer'],
                    'pages'    => ['type' => 'integer'],
                    'per_page' => ['type' => 'integer'],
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
