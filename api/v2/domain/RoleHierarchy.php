<?php
/**
 * RoleHierarchy - calcul de la fermeture transitive des rôles parents.
 *
 * → L'IdP expose les rôles avec leur `parent_role_id` (cf. `IdpClient::listRoles`).
 * → C'est ici qu'on applique la sémantique d'héritage UNION : un rôle hérite
 *   de toutes les caps de ses ancêtres. Pas de soustraction côté hiérarchie
 *   (les overrides individuels servent à ça, cf. `UserCapabilityOverridesStore`).
 * → Pure helper, pas d'I/O. Reçoit la liste brute des rôles en argument.
 */

final class RoleHierarchy
{
    /** @var array<string, ?string> roleId → parentId|null */
    private array $parents = [];

    /**
     * @param array<int, array{id:string, parent_role_id?:?string}> $roles
     */
    public function __construct(array $roles)
    {
        foreach ($roles as $r) {
            if (!isset($r['id'])) continue;
            $id     = (string)$r['id'];
            $parent = isset($r['parent_role_id']) && $r['parent_role_id'] !== null
                && $r['parent_role_id'] !== '' ? (string)$r['parent_role_id'] : null;
            $this->parents[$id] = $parent;
        }
    }

    /**
     * Retourne la chaîne d'ancêtres d'un rôle (parent direct, grand-parent, …).
     * @return string[]  ordre : du parent direct vers la racine.
     */
    public function ancestorsOf(string $roleId): array
    {
        $out  = [];
        $seen = [];
        $cur  = $this->parents[$roleId] ?? null;
        while ($cur !== null && !isset($seen[$cur])) {
            $seen[$cur] = true;
            $out[] = $cur;
            $cur = $this->parents[$cur] ?? null;
        }
        return $out;
    }

    /**
     * Étend une liste de rôles avec tous leurs ancêtres (union dédupliquée).
     * @param string[] $roleIds
     * @return string[]
     */
    public function expandWithAncestors(array $roleIds): array
    {
        $out = [];
        foreach ($roleIds as $id) {
            $id = (string)$id;
            if ($id === '') continue;
            $out[$id] = true;
            foreach ($this->ancestorsOf($id) as $a) $out[$a] = true;
        }
        return array_keys($out);
    }
}
