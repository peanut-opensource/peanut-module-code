<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Platform\Authorization;

use PeanutAdmin\Modules\Identity\Menu\MenuBindingRows;
use PeanutAdmin\Kernel\Context\PlatformContext;
use PeanutAdmin\Modules\Identity\Menu\MenuNavigation;
use think\facade\Db;

final readonly class PlatformMenuNavigation
{
    public function __construct(private PlatformRoleDirectGrantStore $grants) {}

    /**
     * @return list<array{key:string,route_path:?string,name:?string,icon:string,sort_order:int,is_show:bool}>
     */
    public function presentation(): array
    {
        $rows = Db::name('system_menu')->where('scope', 'platform')->where('source', '<>', 'custom')
            ->whereIn('type', ['group', 'page'])->where('status', 'active')
            ->field('key,route_path,name,icon,sort_order,is_show,is_disable,upstream_defaults_json')
            ->select()->toArray();

        return array_map(static function (array $row): array {
            $defaults = $row['upstream_defaults_json'] === null
                ? [] : json_decode($row['upstream_defaults_json'], true, 32, JSON_THROW_ON_ERROR);
            return [
                'key' => $row['key'],
                'route_path' => $row['route_path'],
                'name' => $row['name'] === ($defaults['name'] ?? null) ? null : $row['name'],
                'icon' => (string) $row['icon'],
                'sort_order' => (int) $row['sort_order'],
                'is_show' => (bool) $row['is_show'] && !(bool) $row['is_disable'],
            ];
        }, $rows);
    }

    /**
     * Navigation link nodes are granted explicitly; an API permission or a
     * granted parent cannot make a link visible.
     *
     * @return list<array{key:string,parent_key:?string,name:string,icon:string,route_path:string,navigation_mode:string}>
     */
    public function linksFor(PlatformContext $actor): array
    {
        if ($this->grants->source() !== 'direct') {
            return [];
        }

        $rows = Db::name('system_menu')->alias('menu')
            ->join('platform_role_node node', 'node.node_key = menu.key')
            ->join('platform_role role', 'role.id = node.platform_role_id')
            ->join('platform_role_direct_state state', 'state.platform_role_id = role.id AND state.role_revision = role.revision')
            ->join('platform_operator_role membership', 'membership.platform_role_id = role.id')
            ->join('platform_operator operator', 'operator.id = membership.platform_operator_id')
            ->where('operator.id', $actor->operatorId)
            ->where('operator.account_id', $actor->accountId)
            ->where('operator.status', 'active')
            ->where('role.status', 'active')
            ->where('state.explicit_empty', 0)
            ->where('menu.scope', 'platform')
            ->where('menu.type', 'link')
            ->where('menu.status', 'active')
            ->where('menu.is_show', 1)
            ->where('menu.is_disable', 0)
            ->field('menu.*')
            ->order('menu.sort_order,menu.key')
            ->select()->toArray();

        $links = [];
        foreach ($rows as $row) {
            if (!$this->isValidLink($row, $actor->clientKey)) {
                continue;
            }
            $links[$row['key']] = [
                'key' => $row['key'],
                'parent_key' => $row['parent_key'],
                'name' => $row['name'],
                'icon' => (string) $row['icon'],
                'route_path' => $row['route_path'],
                'navigation_mode' => $row['navigation_mode'],
            ];
        }
        return array_values($links);
    }

    /**
     * @param list<array<string,mixed>> $platformMenus
     * @return array<string,list<string>> Valid link nodes keyed by menu identity, including explicit empty API sets.
     */
    public function roleLinkApis(array $platformMenus): array
    {
        $menuKeys = [];
        foreach ($platformMenus as $row) {
            if ($row['scope'] === 'platform' && $row['type'] === 'link' && $row['status'] === 'active'
                && !(bool) $row['is_disable'] && $this->isValidLink($row, 'platform-web')) {
                $menuKeys[(int) $row['id']] = $row['key'];
            }
        }
        if ($menuKeys === [] || $this->grants->source() !== 'direct') {
            return [];
        }

        $links = array_fill_keys(array_values($menuKeys), []);
        $bindings = MenuBindingRows::edges(0)
            ->whereIn('menu_id', array_keys($menuKeys))->order('api_id')
            ->field('menu_id,api_id')->select()->toArray();
        foreach ($bindings as $binding) {
            $links[$menuKeys[(int) $binding['menu_id']]][] = $binding['api_id'];
        }
        return $links;
    }

    /** @param array<string,mixed> $row */
    private function isValidLink(array $row, string $clientKey): bool
    {
        $clients = $row['client_keys_json'];
        if (is_string($clients)) {
            $clients = json_decode($clients, true, 16, JSON_THROW_ON_ERROR);
        }
        return preg_match('/^platform\.[a-z0-9][a-z0-9_-]*(?:\.[a-z0-9][a-z0-9_-]*)*$/D', $row['key']) === 1
            && is_array($clients) && in_array($clientKey, $clients, true)
            && MenuNavigation::validLinkTarget($row['navigation_mode'] ?? 'route', (string) $row['route_path']);
    }
}
