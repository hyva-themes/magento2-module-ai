<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Hyva\Ai\Setup\Patch\Data;

use Magento\Framework\Acl\AclResource\Config\Reader\Filesystem as AclResourceReader;
use Magento\Framework\Acl\AclResource\TreeBuilder as AclResourceTreeBuilder;
use Magento\Framework\Acl\Data\CacheInterface as AclDataCache;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Add explicit rules for the Hyvä AI ACL resources to existing admin roles that have no rule for them.
 *
 * Roles saved before a resource existed have no rule for it. Before Magento 2.4.8, such a role can inherit the
 * permission of the parent resource (before 2.4.5 always, in 2.4.5 to 2.4.7 once any role has a rule for the
 * resource). Restricted roles with any Content permission could then keep using the AI endpoint (Hyva_Ai::process),
 * and roles with any Stores > Configuration permission could open the Hyvä AI settings (Hyva_Ai::config).
 *
 * For Hyva_Ai::process, a role gets an allow rule if it allows the parent resource and denies nothing below it, as if
 * the resource had been there when the role was saved with the parent fully selected. The role form stores a rule for
 * every resource that exists when the role is saved, so a resource without a rule was added later and doesn't count as
 * unselected. Such a role could use the endpoint before, since it only needed Content.
 *
 * Hyva_Ai::config only gets deny rules. 1.3.1 left granting it to the merchant, and from Magento 2.4.8 a role without
 * a rule doesn't have it, so allowing it here would give roles the provider API key settings they don't have now.
 *
 * All other roles without a rule get a deny rule. Roles with all resources keep their access, and roles that already
 * have a rule for a resource are not changed.
 *
 * The resource tree is read from the acl.xml files, not from the cache: a tree cached before the upgrade, for example
 * when only setup:db-data:upgrade runs, lacks the new resources. A resource that an acl.xml file disables is not in
 * the tree and is skipped.
 */
class AddAiAclRulesForExistingRoles implements DataPatchInterface
{
    /**
     * The resources to add rules for, and whether roles that fully allow the parent resource are allowed them.
     */
    private const RESOURCES = [
        'Hyva_Ai::process' => true,
        'Hyva_Ai::config' => false,
    ];
    private const ALL_RESOURCES = 'Magento_Backend::all';

    /**
     * @param ModuleDataSetupInterface $moduleDataSetup
     * @param AclDataCache $aclDataCache
     * @param AclResourceReader $aclResourceReader
     * @param AclResourceTreeBuilder $aclResourceTreeBuilder
     */
    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
        private readonly AclDataCache $aclDataCache,
        private readonly AclResourceReader $aclResourceReader,
        private readonly AclResourceTreeBuilder $aclResourceTreeBuilder
    ) {
    }

    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $roleTable = $this->moduleDataSetup->getTable('authorization_role');
        $ruleTable = $this->moduleDataSetup->getTable('authorization_rule');

        $resources = $this->aclResourceReader->read()['config']['acl']['resources'] ?? [];
        $tree = $this->aclResourceTreeBuilder->build($resources);

        $rows = [];
        foreach (self::RESOURCES as $resourceId => $allowForFullParent) {
            $parent = $this->findParent($tree, $resourceId);
            if ($parent === null) {
                // Disabled in an acl.xml file: then only roles with all resources have it.
                continue;
            }
            $parentId = (string) $parent['id'];
            $belowParent = array_diff($this->getSubtreeIds($parent['children']), array_keys(self::RESOURCES));

            $rolesWithRule = $connection->select()
                ->from($ruleTable, ['role_id'])
                ->where('resource_id IN (?)', [$resourceId, self::ALL_RESOURCES])
                ->where('resource_id = ? OR permission = \'allow\'', $resourceId);

            $roleIds = $connection->fetchCol(
                $connection->select()
                    ->from($roleTable, ['role_id'])
                    ->where('role_type = ?', 'G')
                    ->where('role_id NOT IN (?)', $rolesWithRule)
            );
            if (!$roleIds) {
                continue;
            }

            $rolesAllowingParent = $allowForFullParent ? $connection->fetchCol(
                $connection->select()
                    ->from($ruleTable, ['role_id'])
                    ->where('role_id IN (?)', $roleIds)
                    ->where('resource_id = ?', $parentId)
                    ->where('permission = ?', 'allow')
            ) : [];
            $rolesDenyingBelowParent = $belowParent && $rolesAllowingParent ? $connection->fetchCol(
                $connection->select()
                    ->distinct()
                    ->from($ruleTable, ['role_id'])
                    ->where('role_id IN (?)', $roleIds)
                    ->where('resource_id IN (?)', $belowParent)
                    ->where('permission = ?', 'deny')
            ) : [];
            $rolesToAllow = array_flip(array_diff($rolesAllowingParent, $rolesDenyingBelowParent));

            foreach ($roleIds as $roleId) {
                $rows[] = [
                    'role_id' => (int) $roleId,
                    'resource_id' => $resourceId,
                    'privileges' => '',
                    'permission' => isset($rolesToAllow[$roleId]) ? 'allow' : 'deny',
                ];
            }
        }

        if ($rows) {
            $connection->insertMultiple($ruleTable, $rows);
            $this->aclDataCache->clean();
        }

        return $this;
    }

    /**
     * The tree node that has the given resource as a direct child, or null if the resource isn't in the tree.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @param string $resourceId
     * @return array{id: string, children: array<int, array<string, mixed>>}|null
     */
    private function findParent(array $nodes, string $resourceId): ?array
    {
        foreach ($nodes as $node) {
            $children = is_array($node['children'] ?? null) ? $node['children'] : [];
            foreach ($children as $child) {
                if (isset($node['id']) && ($child['id'] ?? null) === $resourceId) {
                    return ['id' => (string) $node['id'], 'children' => $children];
                }
            }
            $parent = $this->findParent($children, $resourceId);
            if ($parent !== null) {
                return $parent;
            }
        }

        return null;
    }

    /**
     * The IDs of the given nodes and all nodes below them.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @return string[]
     */
    private function getSubtreeIds(array $nodes): array
    {
        $ids = [];
        foreach ($nodes as $node) {
            if (isset($node['id'])) {
                $ids[] = [(string) $node['id']];
            }
            $children = is_array($node['children'] ?? null) ? $node['children'] : [];
            $ids[] = $this->getSubtreeIds($children);
        }

        return array_merge(...$ids);
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
