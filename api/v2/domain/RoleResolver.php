<?php
/**
 * RoleResolver - dérive les capabilities d'un utilisateur à partir des rôles
 *                portés par le JWT IdP.
 *
 * → Source de vérité : table locale `sales_role_capabilities` (gérée par
 *   l'admin sales via `/api/v2/admin/role-capabilities`).
 * → Aucun fallback "rôle hardcodé Verlaine" au runtime : si la matrice est
 *   vide pour un rôle, l'utilisateur n'a aucune cap (sécurité par défaut).
 *   Le mapping legacy (`legacy/LegacyRoles.php`) ne sert plus QUE pour le
 *   seed initial de la matrice.
 */

require_once __DIR__ . '/RoleCapabilitiesStore.php';
require_once __DIR__ . '/UserCapabilityOverridesStore.php';
require_once __DIR__ . '/RoleHierarchy.php';
require_once __DIR__ . '/IdpClient.php';
require_once __DIR__ . '/Capabilities.php';
require_once __DIR__ . '/../Config.php';

final class RoleResolver
{
    private RoleCapabilitiesStore $caps;
    private UserCapabilityOverridesStore $overrides;
    private ?IdpClient $idp;

    public function __construct(
        ?RoleCapabilitiesStore $caps = null,
        ?UserCapabilityOverridesStore $overrides = null,
        ?IdpClient $idp = null,
    ) {
        $this->caps      = $caps      ?? new RoleCapabilitiesStore();
        $this->overrides = $overrides ?? new UserCapabilityOverridesStore();
        $this->idp       = $idp;
    }

    /**
     * Capabilities effectives pour un user.
     *
     * Pipeline :
     *   1. Bootstrap : un rôle listé dans `ADMIN_BOOTSTRAP_ROLES` → toutes les caps.
     *   2. Sinon : union des caps de tous les rôles JWT + leurs ancêtres
     *      (héritage UNION via la hiérarchie IdP).
     *   3. Application des overrides user : grant ajoute, deny retire.
     *   4. Le deny l'emporte toujours sur le grant.
     *
     * @param string[] $jwtRoles Rôles fournis par l'IdP dans le claim `roles`.
     * @param string|null $userId UUID du user IdP (pour les overrides).
     * @return string[] Capabilities applicables (Caps::*).
     */
    public function capabilitiesFor(array $jwtRoles, ?string $userId = null): array
    {
        $bootstrap = Config::getList('ADMIN_BOOTSTRAP_ROLES');
        $isBootstrap = $bootstrap && array_intersect($jwtRoles, $bootstrap);

        if ($isBootstrap) {
            $effective = Caps::all();
        } else {
            $expanded = $this->expandRolesWithAncestors($jwtRoles);
            $effective = $this->caps->capabilitiesForRoles($expanded);
        }

        if ($userId !== null && $userId !== '') {
            $ov = $this->overrides->forUser($userId);
            if ($ov['grant']) {
                $effective = array_values(array_unique(array_merge($effective, $ov['grant'])));
            }
            if ($ov['deny']) {
                $deny = array_flip($ov['deny']);
                $effective = array_values(array_filter($effective, static fn($c) => !isset($deny[$c])));
            }
        }

        sort($effective);
        return $effective;
    }

    /**
     * Étend la liste des rôles JWT avec leurs ancêtres via l'IdP.
     * Si l'appel IdP échoue (transient), on retombe gracieusement sur la
     * liste sans ancêtres : sécurité par défaut = moins de droits, pas plus.
     *
     * @param string[] $jwtRoles
     * @return string[]
     */
    private function expandRolesWithAncestors(array $jwtRoles): array
    {
        try {
            $idp   = $this->idp ?? new IdpClient();
            $roles = $idp->listRoles();
            $h     = new RoleHierarchy($roles);
            return $h->expandWithAncestors($jwtRoles);
        } catch (Throwable $e) {
            return $jwtRoles;
        }
    }
}
