<?php
/**
 * WebhooksApiController - personal webhook subscriptions for the current user.
 *
 * Cap : `webhooks.manage` (each user manages their own).
 *
 * Endpoints :
 *   GET    /me/webhooks                      → list my subscriptions
 *   GET    /me/webhooks/events               → list of supported events (catalog)
 *   POST   /me/webhooks                      → create + return secret ONCE
 *   GET    /me/webhooks/:id                  → fetch a single subscription
 *   PATCH  /me/webhooks/:id                  → enable/disable, change url/events
 *   DELETE /me/webhooks/:id                  → remove + purge deliveries
 *   POST   /me/webhooks/:id/test             → enqueue + dispatch a `test.ping`
 *   GET    /me/webhooks/:id/deliveries       → recent deliveries (debug)
 */

require_once __DIR__ . '/../domain/Webhooks.php';
require_once __DIR__ . '/../domain/Capabilities.php';
require_once __DIR__ . '/../legacy/LegacyAcl.php';

final class WebhooksApiController
{
    public static function index(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        $userId = self::userId();
        Response::ok(['data' => Webhooks::fromGlobals()->listForUser($userId)]);
    }

    public static function events(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        Response::ok(['data' => Webhooks::ALL_EVENTS]);
    }

    public static function create(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        $userId = self::userId();
        $body = Request::json();

        $url = trim((string) ($body['url'] ?? ''));
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            Response::invalidField('url', 'A valid http(s) URL is required');
        }
        if (!preg_match('#^https?://#i', $url)) {
            Response::invalidField('url', 'URL must use http or https');
        }

        $events = $body['events'] ?? [];
        if (!is_array($events) || $events === []) {
            Response::invalidField('events', 'At least one event is required');
        }
        $invalid = array_values(array_diff($events, Webhooks::ALL_EVENTS));
        if ($invalid !== []) {
            Response::invalidField('events', 'Unknown event: ' . implode(', ', $invalid));
        }

        $description = trim((string) ($body['description'] ?? ''));
        if (strlen($description) > 200) {
            Response::invalidField('description', 'Description is limited to 200 characters');
        }

        $created = Webhooks::fromGlobals()->create($userId, $url, $events, $description);
        $hook = Webhooks::fromGlobals()->findForUser($created['id'], $userId);
        Response::created([
            'data'   => $hook,
            'secret' => $created['secret'], // returned ONCE on creation only
        ]);
    }

    public static function show(array $params): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        $userId = self::userId();
        $id = (int) ($params['id'] ?? 0);
        $hook = Webhooks::fromGlobals()->findForUser($id, $userId);
        if ($hook === null) Response::notFound('Webhook not found');
        Response::ok(['data' => $hook]);
    }

    public static function update(array $params): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        $userId = self::userId();
        $id = (int) ($params['id'] ?? 0);
        $store = Webhooks::fromGlobals();
        if ($store->findForUser($id, $userId) === null) Response::notFound('Webhook not found');

        $body = Request::json();
        $patch = [];
        if (array_key_exists('url', $body)) {
            $url = trim((string) $body['url']);
            if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
                Response::invalidField('url', 'A valid http(s) URL is required');
            }
            $patch['url'] = $url;
        }
        if (array_key_exists('events', $body)) {
            $events = $body['events'];
            if (!is_array($events) || $events === []) {
                Response::invalidField('events', 'At least one event is required');
            }
            $invalid = array_values(array_diff($events, Webhooks::ALL_EVENTS));
            if ($invalid !== []) {
                Response::invalidField('events', 'Unknown event: ' . implode(', ', $invalid));
            }
            $patch['events'] = $events;
        }
        if (array_key_exists('description', $body)) {
            $desc = trim((string) $body['description']);
            if (strlen($desc) > 200) Response::invalidField('description', 'Limited to 200 characters');
            $patch['description'] = $desc;
        }
        if (array_key_exists('active', $body)) {
            $patch['active'] = (bool) $body['active'];
        }

        $store->update($id, $userId, $patch);
        Response::ok(['data' => $store->findForUser($id, $userId)]);
    }

    public static function delete(array $params): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        $userId = self::userId();
        $id = (int) ($params['id'] ?? 0);
        $store = Webhooks::fromGlobals();
        if ($store->findForUser($id, $userId) === null) Response::notFound('Webhook not found');
        $store->delete($id, $userId);
        Response::ok(['ok' => true]);
    }

    /**
     * Send a synchronous `test.ping` event to the registered URL and return the
     * downstream HTTP status. Useful for the user to debug their endpoint before
     * relying on background delivery.
     */
    public static function test(array $params): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        $userId = self::userId();
        $id = (int) ($params['id'] ?? 0);
        $store = Webhooks::fromGlobals();
        $hook = $store->findForUser($id, $userId);
        if ($hook === null) Response::notFound('Webhook not found');
        $internal = $store->findInternal($id);
        if ($internal === null) Response::notFound('Webhook not found');

        $body = json_encode([
            'id'    => bin2hex(random_bytes(8)),
            'event' => 'test.ping',
            'ts'    => time(),
            'data'  => ['hello' => 'world', 'sent_by' => 'test endpoint'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        require_once __DIR__ . '/../tools/WebhookSender.php';
        $result = WebhookSender::send((string) $internal['url'], (string) $internal['secret'], 'test.ping', (string) $body);

        Response::ok([
            'ok'              => $result['ok'],
            'response_code'   => $result['code'],
            'response_body'   => $result['body'],
            'duration_ms'     => $result['duration_ms'],
            'signature_used'  => $result['signature'],
        ]);
    }

    /**
     * Récupère un projet par son id et émet l'événement `project.signed` vers
     * toutes les souscriptions actives abonnées à cet événement.
     * Body : { "project_id": int }
     */
    public static function testProjectSigned(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);

        $body      = Request::json();
        $projectId = (int) ($body['project_id'] ?? 0);
        if ($projectId <= 0) {
            Response::invalidField('project_id', 'A valid project id is required');
        }

        $project = Project::findOne(['id_project' => $projectId]);
        if (!$project) Response::notFound('Project not found');

        $contact = Contact::findOne(['c.id_contact' => (int) $project->id_contact]);
        if (!$contact) Response::notFound('Linked contact not found');

        if (!LegacyAcl::canAccessProject($contact, $projectId)) {
            Response::forbidden();
        }

        $stCom             = $project->id_status_com > 0 ? Setting::getStatusCom(['id_status_com' => $project->id_status_com]) : null;
        $stConf            = $project->id_status_conf > 0 ? Setting::getStatusConf(['id_status_conf' => $project->id_status_conf]) : null;
        $masterCom         = $project->id_master_com > 0 ? Master::getMasterCom(['id_master_com' => $project->id_master_com]) : null;
        $masterChantier    = $project->id_master_chantier > 0 ? Master::getMasterChantier(['id_master_chantier' => $project->id_master_chantier]) : null;
        $masterPayment     = $project->id_master_payment > 0 ? Master::getMasterPayment(['id_master_payment' => $project->id_master_payment]) : null;
        $masterAdmin       = $project->id_master_admin > 0 ? Master::getMasterAdmin(['id_master_admin' => $project->id_master_admin]) : null;
        $masterFacturation = $project->id_master_facturation > 0 ? Master::getMasterFacturation(['id_master_facturation' => $project->id_master_facturation]) : null;
        $masterUlt         = $project->id_master_ultimate > 0 ? Master::getMasterUltimate(['id_master_ultimate' => $project->id_master_ultimate]) : null;
        $crmCom            = $project->id_crmuser > 0 ? CrmUser::findOne(['u.id_crmuser' => $project->id_crmuser]) : null;
        $crmAssist         = $project->id_crmuser_assist > 0 ? CrmUser::findOne(['u.id_crmuser' => $project->id_crmuser_assist]) : null;
        $vendor            = isset($project->id_vendor) && $project->id_vendor > 0 ? Vendor::findOne(['id_vendor' => (int) $project->id_vendor]) : null;
        $agency            = $project->id_affiliate > 0 ? AffiliateAgency::findOne(['id_affiliate' => $project->id_affiliate]) : null;

        $payload = [
            'id_project'         => (int) $project->id_project,
            'id_contact'         => (int) $project->id_contact,
            'name_project'       => $project->name_project ?? '',
            'type_dossier'       => $project->type_dossier ?? '',
            'type_dossier_lib'   => ProjectsApiController::resolveTypesDossier($project->type_dossier ?? ''),
            'date_create'        => $project->date_create ?? null,
            'date_update'        => $project->date_update ?? null,
            'date_next_recall'   => $project->date_next_recall ?? null,
            'campain'            => $project->campain ?? '',
            'source'             => $project->source ?? '',
            'note'               => $project->note ?? '',
            'revenu_fiscal'      => isset($project->revenu_fiscal) ? (int) $project->revenu_fiscal : null,
            'nb_foyer'           => isset($project->nb_foyer) ? (int) $project->nb_foyer : null,
            'nb_person'          => isset($project->nb_person) ? (int) $project->nb_person : null,
            'type_preca'         => $project->type_preca ?? '',
            'precampr'           => $project->precampr ?? '',
            'status_com'         => $stCom ? ['id' => (int) $stCom->id_status_com, 'name' => $stCom->name_status_com, 'color' => $stCom->color_status_com ?? ''] : null,
            'status_conf'        => $stConf ? ['id' => (int) $stConf->id_status_conf, 'name' => $stConf->name_status_conf, 'color' => $stConf->color_status_conf ?? ''] : null,
            'master_com'         => ProjectsApiController::serializeMaster($masterCom, 'com'),
            'master_chantier'    => ProjectsApiController::serializeMaster($masterChantier, 'chantier'),
            'master_payment'     => ProjectsApiController::serializeMaster($masterPayment, 'payment'),
            'master_admin'       => ProjectsApiController::serializeMaster($masterAdmin, 'admin'),
            'master_facturation' => ProjectsApiController::serializeMaster($masterFacturation, 'facturation'),
            'master_ultimate'    => ProjectsApiController::serializeMaster($masterUlt, 'ultimate'),
            'metiers' => [
                'cee'         => ProjectsApiController::statusByTable('iso_status_cee',         'id_status_cee',        (int) ($project->status_cee ?? 0)),
                'mpr'         => ProjectsApiController::statusByTable('iso_status_mpr',         'id_status_mpr',        (int) ($project->status_mpr ?? 0)),
                'pose'        => ProjectsApiController::statusByTable('iso_status_pose',        'id_status_pose',       (int) ($project->status_pose ?? 0)),
                'mairie'      => ProjectsApiController::statusByTable('iso_status_mairie',      'id_status_mairie',     (int) ($project->status_dpm ?? 0)),
                'consuel'     => ProjectsApiController::statusByTable('iso_status_consuel',     'id_status_consuel',    (int) ($project->status_consuel ?? 0)),
                'enedis'      => ProjectsApiController::statusByTable('iso_status_enedis',      'id_status_enedis',     (int) ($project->status_enedis ?? 0)),
                'paiement'    => ProjectsApiController::statusByTable('iso_status_paiement',    'id_status_paiement',   (int) ($project->status_paiement ?? 0)),
                'financement' => ProjectsApiController::statusByTable('iso_status_financement', 'id_status_finance',    (int) ($project->status_financement ?? 0)),
                'conformite'  => ProjectsApiController::statusByTable('iso_status_conformite',  'id_status_conformite', (int) ($project->status_conformite ?? 0)),
                'controle'    => ProjectsApiController::statusByTable('iso_status_controle',    'id_status_controle',   (int) ($project->status_controle ?? 0)),
            ],
            'commercial' => $crmCom    ? ['id' => (int) $crmCom->id_crmuser,    'user_name' => $crmCom->user_name,    'email' => $crmCom->email ?? ''] : null,
            'assistant'  => $crmAssist ? ['id' => (int) $crmAssist->id_crmuser, 'user_name' => $crmAssist->user_name] : null,
            'vendor'     => $vendor    ? ['id' => (int) $vendor->id_vendor,     'name' => $vendor->name_vendor] : null,
            'agency'     => $agency    ? ['id' => (int) $agency->id_affiliate,  'name' => $agency->name_agency ?? '', 'date_open' => $agency->date_open_agency ?? null] : null,
        ];

        $count = Webhooks::fromGlobals()->emit('project.signed', $payload);
        Response::ok(['ok' => true, 'enqueued' => $count]);
    }

    public static function deliveries(array $params): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        $userId = self::userId();
        $id = (int) ($params['id'] ?? 0);
        $store = Webhooks::fromGlobals();
        if ($store->findForUser($id, $userId) === null) Response::notFound('Webhook not found');
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 50;
        Response::ok(['data' => $store->listDeliveries($id, $userId, $limit)]);
    }

    private static function userId(): int
    {
        $user = $GLOBALS['currentUser'] ?? null;
        $id = (int) ($user->id_crmuser ?? 0);
        if ($id <= 0) Response::unauthorized();
        return $id;
    }
}
