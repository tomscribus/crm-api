<?php
/**
 * Endpoints d'envoi en masse (email + SMS) pour des projets sélectionnés.
 *
 *  GET  /api/v2/ref/mail-templates
 *  GET  /api/v2/ref/sms-templates
 *  POST /api/v2/projects/bulk/email   { ids:int[], subject, msg, id_mailtype? }
 *  POST /api/v2/projects/bulk/sms     { ids:int[], msg }
 *
 * Logique d'envoi :
 *  - email : reproduit MultiMailController::sendContactsMail (sans pièces jointes uploadées)
 *  - sms   : reproduit SmsController::sendContactsSms (mêmes règles 06/07 → +33)
 */

require_once __DIR__ . '/../legacy/LegacyAcl.php';
require_once __DIR__ . '/../domain/Capabilities.php';

class MessagingApiController
{
    public static function mailTemplates(): void
    {
        $rows = MailType::find('');
        $out = [];
        if ($rows) {
            foreach ($rows as $r) {
                $out[] = [
                    'id'      => (int)$r['id_mailtype'],
                    'name'    => $r['name_mailtype'] ?? '',
                    'subject' => $r['subject'] ?? '',
                    'body'    => $r['body'] ?? '',
                ];
            }
        }
        Response::ok(['data' => $out]);
    }

    public static function smsTemplates(): void
    {
        $rows = SMSType::find('');
        $out = [];
        if ($rows) {
            foreach ($rows as $r) {
                $out[] = [
                    'id'   => (int)$r['id_smstype'],
                    'name' => $r['name_smstype'] ?? '',
                    'msg'  => $r['msg'] ?? '',
                ];
            }
        }
        Response::ok(['data' => $out]);
    }

    /**
     * POST /api/v2/projects/bulk/email
     */
    public static function bulkEmail(): void
    {
        self::requireCap(Caps::PROJECTS_BULK_EMAIL);
        global $URL;
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $body = Request::json();
        Request::require($body, ['ids', 'subject', 'msg']);

        $ids = self::cleanIds($body['ids']);
        if (!$ids) Response::invalidField('ids', 'No project selected');

        $subjectTpl = (string)$body['subject'];
        $msgTpl     = (string)$body['msg'];

        $sent = 0;
        $skipped = [];
        foreach ($ids as $idProject) {
            $project = Project::findOne(['id_project' => $idProject]);
            if (!$project) { $skipped[] = ['id' => $idProject, 'reason' => 'NOT_FOUND']; continue; }
            $contact = Contact::findOne(['c.id_contact' => (int)$project->id_contact]);
            if (!$contact || !LegacyAcl::canAccessProject($contact, $idProject)) {
                $skipped[] = ['id' => $idProject, 'reason' => 'FORBIDDEN'];
                continue;
            }
            if (!$contact->email) {
                $skipped[] = ['id' => $idProject, 'reason' => 'EMAIL_EMPTY'];
                continue;
            }

            $prest   = Prestation::findOne(['p.id_project' => $idProject]);
            $msg     = stripcslashes(MailType::replaceVars($contact, $project, $prest, $msgTpl));
            $subject = stripcslashes(MailType::replaceVars($contact, $project, $prest, stripcslashes($subjectTpl)));

            $pixel = substr(str_shuffle("0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ"), 0, 8);

            Mbox::create([
                '`from`'           => trim(preg_replace('/(.*)<(.*)>/', '\\2', $currentUser->email)),
                '`to`'             => $contact->email,
                'subject'          => $subject,
                'body'             => Tool::handle_google_drive_links_in_text($msgTpl),
                'date'             => date('Y-m-d H:i:s'),
                'uid'              => '',
                'iid'              => '',
                'id_crmuser'       => (int)$currentUser->id_crmuser,
                'id_contact'       => (int)$contact->id_contact,
                'status'           => 1,
                'sent'             => 1,
                'readby'           => 0,
                'is_attachments'   => 0,
                'link_attachments' => '',
                'pixel'            => $pixel,
            ]);

            $emailData = (object)[
                'email'      => $contact->email,
                'first_name' => $contact->first_name,
                'last_name'  => $contact->last_name,
                'subject'    => $subject,
                'msg'        => $msg . '<br><img src="' . $URL . 'mailboxv2/inc/mboxpixel.php?emailPixel=' . $pixel . '" />',
                'doc'        => [],
            ];

            if (MailEngine::sendMail('mail-contact', $emailData)) {
                CrmAction::create([
                    'id_crmuser'     => (int)$currentUser->id_crmuser,
                    'table_action'   => 'Contacts',
                    'id_entity'      => (int)$contact->id_contact,
                    'id_sub_entity'  => $idProject,
                    'type_action'    => 'ENVOI EMAIL (BULK)',
                    'date_action'    => date('Y-m-d H:i:s'),
                    'details_action' => $subject,
                ]);
                $sent++;
            } else {
                $skipped[] = ['id' => $idProject, 'reason' => 'SMTP_ERROR'];
            }
        }

        Response::ok(['sent' => $sent, 'skipped' => $skipped]);
    }

    /**
     * POST /api/v2/projects/bulk/sms
     */
    public static function bulkSms(): void
    {
        self::requireCap(Caps::PROJECTS_BULK_SMS);
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $body = Request::json();
        Request::require($body, ['ids', 'msg']);

        $ids = self::cleanIds($body['ids']);
        if (!$ids) Response::invalidField('ids', 'No project selected');

        @ini_set('max_execution_time', '0');

        $msgTpl = (string)$body['msg'];
        $sent = 0;
        $skipped = [];

        foreach ($ids as $idProject) {
            $project = Project::findOne(['id_project' => $idProject]);
            if (!$project) { $skipped[] = ['id' => $idProject, 'reason' => 'NOT_FOUND']; continue; }
            $contact = Contact::findOne(['c.id_contact' => (int)$project->id_contact]);
            if (!$contact || !LegacyAcl::canAccessProject($contact, $idProject)) {
                $skipped[] = ['id' => $idProject, 'reason' => 'FORBIDDEN'];
                continue;
            }

            $prest = Prestation::findOne(['p.id_project' => $idProject]);
            $body  = stripcslashes(Tool::getReplaceText($msgTpl, $prest, $contact));

            $phone   = (string)($contact->tel1 ?? '');
            $fullnum = '';
            if (strlen($phone) === 10 && (substr($phone, 0, 2) === '06' || substr($phone, 0, 2) === '07')) {
                $fullnum = '+33' . substr($phone, 1);
            }
            if ($fullnum === '') {
                $skipped[] = ['id' => $idProject, 'reason' => 'NOT_FR_MOBILE'];
                continue;
            }

            $sms = SMS::SendMessage($body, $fullnum);
            if (strpos((string)$sms, '<result>0000</result>') !== false) {
                CrmAction::create([
                    'id_crmuser'     => (int)$currentUser->id_crmuser,
                    'table_action'   => 'Contacts',
                    'id_entity'      => (int)$contact->id_contact,
                    'id_sub_entity'  => $idProject,
                    'type_action'    => 'ENVOI SMS (BULK)',
                    'date_action'    => date('Y-m-d H:i:s'),
                    'details_action' => $body,
                ]);
                Contact::update(['date_update' => date('Y-m-d H:i:s')], ['id_contact' => (int)$contact->id_contact]);
                $sent++;
            } else {
                $skipped[] = ['id' => $idProject, 'reason' => 'SMS_FAILED'];
            }

            usleep(800 * 1000);
        }

        Response::ok(['sent' => $sent, 'skipped' => $skipped]);
    }

    private static function cleanIds($raw): array
    {
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $v) {
            $i = (int)$v;
            if ($i > 0) $out[] = $i;
        }
        return array_values(array_unique($out));
    }

    private static function requireCap(string $cap): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], $cap);
    }
}
