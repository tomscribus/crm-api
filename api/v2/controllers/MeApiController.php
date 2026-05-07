<?php
/**
 * GET /api/v2/me - profil + droits de l'utilisateur courant.
 */

class MeApiController
{
    public static function show(): void
    {
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];
        /** @var string[] $currentCaps */
        $currentCaps = $GLOBALS['currentCaps'] ?? [];

        Response::ok([
            'capabilities' => $currentCaps,
            'auth' => [
                'source'   => (string)($GLOBALS['currentAuthSource'] ?? 'cookie'),
                'token_id' => $GLOBALS['currentTokenId'] ?? null,
            ],
            'user' => [
                'id_crmuser'     => (int)$currentUser->id_crmuser,
                'user_name'      => $currentUser->user_name,
                'email'          => $currentUser->email ?? '',
                'id_profil'      => (int)$currentUser->id_profil,
                'id_team'        => (int)($currentUser->id_team ?? 0),
                'id_affiliate'   => (int)($currentUser->id_affiliate ?? 0),
                'id_installator' => (int)($currentUser->id_installator ?? 0),
                'id_vendor'      => (int)($currentUser->id_vendor ?? 0),
            ],
        ]);
    }
}
