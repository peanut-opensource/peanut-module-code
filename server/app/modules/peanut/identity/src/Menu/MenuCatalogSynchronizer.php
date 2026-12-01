<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Menu;

use PeanutAdmin\Kernel\Module\CompiledModuleRegistry;
use PeanutAdmin\Kernel\Module\ModuleException;
use think\facade\Db;

final readonly class MenuCatalogSynchronizer
{
    public const MENU_STEP_CATALOG = 'menus';
    public const MENU_STEP_API_DEFAULTS = 'api-defaults';

    public function __construct(private \PeanutAdmin\Kernel\Menu\MenuCatalogRepository $repository) {}

    /** Return whether the native synchronization changed an authored direct API binding. */
    public function synchronize(
        CompiledModuleRegistry $registry,
        ?string $menuStep = null,
        array $platformActions = [],
    ): bool
    {
        $hostDefaults = CoreMenuCatalog::tenantOperationDefaults();
        $directDefaults = [];
        $memberDefaults = ['core.workbench.index' => true];
        $legacyPlatform = (new \PeanutAdmin\Modules\Identity\Platform\Authorization\PlatformRoleDirectGrantStore())->source() === 'legacy';
        $definitions = [...CoreMenuCatalog::definitions($legacyPlatform), ...CoreMenuCatalog::platformPrerequisiteOperations(), ...$platformActions];
        foreach ($registry->menus as $menu) {
            $definition = $this->definition($menu);
            $definitions[] = $definition;
            if (array_key_exists('api_bindings', $menu)) {
                $directDefaults[$definition->key] = [
                    'definition' => $definition,
                    'apisByOwner' => [$definition->moduleKey => $menu['api_bindings']],
                ];
            }
            if (($menu['default_member'] ?? false) === true) {
                if ($definition->scope !== 'tenant' || !in_array($definition->type, ['page', 'operation'], true)) {
                    throw new ModuleException('MODULE_MANIFEST_INVALID', "Ordinary member default must be a tenant page or read operation: {$definition->key}.");
                }
                $memberDefaults[$definition->key] = true;
            }
        }
        $pageDefinitions = array_column($definitions, null, 'key');
        foreach (CoreMenuCatalog::tenantPageDefaults() as $key => $endpoints) {
            if (isset($pageDefinitions[$key])) {
                $directDefaults[$key] ??= ['definition' => $pageDefinitions[$key], 'apisByOwner' => []];
                $directDefaults[$key]['apisByOwner']['peanut.admin'] = $endpoints;
            }
        }
        foreach (CoreMenuCatalog::tenantSettingsOperations() as $entry) {
            if (isset($pageDefinitions[$entry['definition']->parentKey])) {
                $hostDefaults[] = $entry;
            }
        }
        foreach ($hostDefaults as $entry) {
            $definitions[] = $entry['definition'];
            $directDefaults[$entry['definition']->key] = [
                'definition' => $entry['definition'], 'apisByOwner' => ['peanut.admin' => $entry['endpoints']],
                'capabilities' => $entry['capabilities'] ?? [],
            ];
        }
        if ($menuStep !== self::MENU_STEP_API_DEFAULTS) {
            foreach ($definitions as $definition) {
                $this->repository->synchronize($definition, $registry->revision);
            }
            $this->repository->retireMissing(array_map(
                static fn(\PeanutAdmin\Kernel\Menu\MenuDefinition $definition): string => $definition->key,
                $definitions,
            ));
        }

        if ($menuStep === self::MENU_STEP_CATALOG || $directDefaults === []) {
            return false;
        }
        return $this->synchronizeTenantOperationDefaults(
            $directDefaults,
            $memberDefaults,
            array_column($definitions, 'key'),
        );
    }

    /** @param array<string,array{definition:\PeanutAdmin\Kernel\Menu\MenuDefinition,apisByOwner:array<string,list<array{string,string}>>,capabilities?:list<string>}> $defaults */
    private function synchronizeTenantOperationDefaults(array $defaults, array $memberDefaults, array $scopeKeys): bool
    {
        // The catalog applier already synchronized the generated API catalogue in this transaction.
        $routePaths = [];
        $apiOwners = [];
        foreach ($defaults as $entry) {
            foreach ($entry['apisByOwner'] as $owner => $endpoints) {
                $apiOwners[$owner] = true;
                foreach ($endpoints as [, $path]) {
                    $routePaths[] = strtolower($path);
                }
            }
        }
        $apiIds = [];
        $rows = Db::name('system_api')->where('audience', 'tenant')->where('access_mode', 'tenant_permission')
            ->where('status', 'active')->whereIn('module_key', array_keys($apiOwners))
            ->whereIn('path', array_values(array_unique($routePaths)))->field('id,module_key,method,path')->select()->toArray();
        foreach ($rows as $row) {
            $apiIds[$row['module_key']][$row['method']][$row['path']] = $row['id'];
        }

        $query = Db::name('system_menu')->where('scope', 'tenant')->where('source', 'module')->where('status', 'active');
        $query->where(static function ($query) use ($defaults, $scopeKeys): void {
            $query->whereIn('key', array_keys($defaults))->whereOr(static function ($marked) use ($scopeKeys): void {
                $marked->where('default_member', 1)->whereIn('key', $scopeKeys);
            });
        })->field('id,key,module_key,default_member');
        $rows = $query->order('id')->lock(true)->select()->toArray();
        $menus = array_column($rows, null, 'key');
        $menuIds = array_column($rows, 'id');
        $state = Db::name('menu_api_binding_state')->where('tenant_id', 0)->whereIn('menu_id', $menuIds);
        // Use current reads after locking the menu. An earlier consistent read may predate a platform override.
        $states = array_column($state->order('menu_id')->lock(true)->select()->toArray(), null, 'menu_id');
        $existing = [];
        $rows = Db::name('menu_api_binding')->where('tenant_id', 0)->whereIn('menu_id', $menuIds)
            ->field('menu_id,api_id')->order('menu_id,api_id')->lock(true)->select()->toArray();
        foreach ($rows as $row) {
            $existing[$row['menu_id']][] = $row['api_id'];
        }

        $changed = false;
        foreach ($defaults as $entry) {
            $definition = $entry['definition'];
            $menuKey = $definition->key;
            $menu = $menus[$menuKey] ?? null;
            if ($menu === null || $menu['module_key'] !== $definition->moduleKey) {
                throw new ModuleException('MENU_API_DEFAULT_NODE_MISSING', "The authored menu {$menuKey} was not registered by its module.");
            }
            $menuId = $menu['id'];
            $isMemberDefault = isset($memberDefaults[$menuKey]);
            if (($entry['capabilities'] ?? []) !== []) {
                $keys = Db::name('tenant_node_capability')->where('menu_id', $menuId)->column('capability_key');
                foreach (array_diff($entry['capabilities'], $keys) as $key) {
                    Db::name('tenant_node_capability')->insert([
                        'menu_id' => $menuId, 'capability_key' => $key, 'module_key' => 'core', 'is_core' => 1,
                    ]);
                    $changed = true;
                }
            }
            if ((bool) ($states[$menuId]['platform_override'] ?? false) && !$isMemberDefault) {
                continue;
            }
            $ids = [];
            foreach ($entry['apisByOwner'] as $owner => $endpoints) {
                foreach ($endpoints as [$method, $path]) {
                    $ids[] = $apiIds[$owner][$method][strtolower($path)] ?? throw new ModuleException(
                        'MENU_API_DEFAULT_ENDPOINT_MISSING', "The authored menu {$menuKey} references an unavailable API: {$method} {$path}.",
                    );
                }
            }
            $ids = array_values(array_unique($ids));
            sort($ids, SORT_STRING);
            if ($isMemberDefault) {
                foreach ($entry['apisByOwner'] as $endpoints) {
                    foreach ($endpoints as [$method]) {
                        if (!in_array($method, ['GET', 'HEAD'], true)) {
                            throw new ModuleException('MODULE_MANIFEST_INVALID', "Ordinary member node {$menuKey} includes a non-read API.");
                        }
                    }
                }
                $changed = $this->synchronizeMemberDefault($menu, $ids) || $changed;
            }
            if ((bool) ($states[$menuId]['platform_override'] ?? false)) {
                continue;
            }
            if ($ids === ($existing[$menuId] ?? [])) {
                continue;
            }

            // Only the authored tenant baseline is written. A tenant override takes precedence, even when empty.
            $state = ['menu_id' => $menuId, 'tenant_id' => 0];
            if (isset($states[$menuId])) {
                Db::name('menu_api_binding_state')->where($state)->update(['revision' => (int) $states[$menuId]['revision'] + 1]);
                Db::name('menu_api_binding')->where($state)->delete();
            } else {
                Db::name('menu_api_binding_state')->insert($state + ['revision' => 1]);
            }
            if ($ids !== []) {
                Db::name('menu_api_binding')->insertAll(array_map(
                    static fn(string $apiId): array => $state + ['api_id' => $apiId],
                    $ids,
                ));
            }
            $changed = true;
        }
        foreach ($menus as $key => $menu) {
            if ((int) $menu['default_member'] === 1 && !isset($memberDefaults[$key])) {
                $changed = $this->synchronizeMemberDefault($menu, null) || $changed;
            }
        }

        return $changed;
    }

    /** A null list removes the author marker. The pinned author APIs never inherit live overrides. */
    private function synchronizeMemberDefault(array $menu, ?array $ids): bool
    {
        $menuId = (int) $menu['id'];
        $existing = Db::name('tenant_default_member_api')->where('menu_id', $menuId)->order('api_id')->column('api_id');
        $memberDefault = $ids !== null;
        $ids ??= [];
        $changed = (bool) $menu['default_member'] !== $memberDefault || $existing !== $ids;
        if (!$changed) {
            return false;
        }
        Db::name('system_menu')->where('id', $menuId)->update(['default_member' => (int) $memberDefault]);
        Db::name('tenant_default_member_api')->where('menu_id', $menuId)->delete();
        if ($ids !== []) {
            Db::name('tenant_default_member_api')->insertAll(array_map(
                static fn(string $id): array => ['menu_id' => $menuId, 'api_id' => $id],
                $ids,
            ));
        }
        return true;
    }

    /** Fixed definition metadata for deployment catalog fingerprints, not user menu access.
     * @return list<array<string, mixed>>
     */
    public function revisionRows(): array
    {
        return Db::name('system_menu')
            ->field('id,key,module_key,status,manifest_digest')->order('id')->select()->toArray();
    }

    /** @param list<string> $moduleKeys */
    public function activeCount(array $moduleKeys): int
    {
        return $moduleKeys === [] ? 0 : (int) Db::table('pa_system_menu')
            ->whereIn('module_key', $moduleKeys)->where('status', 'active')->count();
    }

    /** 定向目录同步时保留非目标模块的活动菜单键，不返回用户权限或菜单私有数据。
     * @param list<string> $moduleKeys
     * @return list<string>
     */
    public function activeKeysOutsideModules(array $moduleKeys): array
    {
        $query = Db::name('system_menu')->where('status', 'active')->whereNotIn('module_key', $moduleKeys);
        if ((new \PeanutAdmin\Modules\Identity\Platform\Authorization\PlatformRoleDirectGrantStore())->source() === 'direct') {
            $query->where('key', '<>', 'platform.permission.bundle.list');
        }
        return array_map('strval', $query->order('key')->column('key'));
    }

    /** @param array<string, mixed> $menu */
    private function definition(array $menu): \PeanutAdmin\Kernel\Menu\MenuDefinition
    {
        if (($menu['scope'] ?? null) === 'tenant' && ($menu['type'] ?? null) === 'page'
            && !array_key_exists('parent_key', $menu)) {
            throw new ModuleException('MODULE_MANIFEST_INVALID', 'Tenant page menus must declare a category parent_key; explicit null reserves an intentional root entry.');
        }
        $clients = $menu['client_keys'] ?? null;
        if (!is_array($clients) || !array_is_list($clients)) {
            throw new ModuleException('MODULE_MANIFEST_INVALID', 'Menu client keys are invalid.');
        }

        $navigationMode = $this->optionalString($menu, 'navigation_mode');
        if ($navigationMode !== null && !property_exists(\PeanutAdmin\Kernel\Menu\MenuDefinition::class, 'navigationMode')) {
            throw new ModuleException('MODULE_MENU_NAVIGATION_CORE_NOT_READY', 'Module menu opening modes require an updated Core.');
        }

        return new \PeanutAdmin\Kernel\Menu\MenuDefinition(
            $this->requiredString($menu, 'key'),
            $this->requiredString($menu, 'module_key'),
            $this->requiredString($menu, 'scope'),
            $this->optionalString($menu, 'parent_key'),
            $this->requiredString($menu, 'type'),
            $this->requiredString($menu, 'name'),
            $this->optionalString($menu, 'route_name'),
            $this->optionalString($menu, 'route_path'),
            $this->optionalString($menu, 'component_key'),
            $this->optionalString($menu, 'required_permission'),
            array_map('strval', $clients),
            (int) ($menu['sort_order'] ?? 0),
            $this->optionalString($menu, 'icon'),
            $navigationMode,
        );
    }

    /** @param array<string, mixed> $values */
    private function requiredString(array $values, string $key): string
    {
        $value = $values[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new ModuleException('MODULE_MANIFEST_INVALID', "Menu field {$key} is required.");
        }

        return $value;
    }

    /** @param array<string, mixed> $values */
    private function optionalString(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new ModuleException('MODULE_MANIFEST_INVALID', "Menu field {$key} is invalid.");
        }

        return $value;
    }
}
