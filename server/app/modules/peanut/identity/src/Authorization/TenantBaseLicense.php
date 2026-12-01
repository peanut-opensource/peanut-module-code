<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Authorization;

/** Common capabilities of an active tenant. No commercial license row is needed. */
final class TenantBaseLicense
{
    public const WORKBENCH_NODE = 'core.workbench.index';
    public const WORKBENCH_CAPABILITY = 'workbench/index';

    public static function coversApi(array $endpoint): bool
    {
        return self::isAdminApi($endpoint, 'GET', '/adminapi/v1/workbench/index');
    }

    public static function isAdminApi(array $endpoint, string $method, string $path): bool
    {
        return ($endpoint['module_key'] ?? null) === 'peanut.admin'
            && ($endpoint['audience'] ?? null) === 'tenant'
            && ($endpoint['access_mode'] ?? null) === 'tenant_permission'
            && ($endpoint['status'] ?? null) === 'active'
            && ($endpoint['method'] ?? null) === $method
            && ($endpoint['path'] ?? null) === $path;
    }
}
