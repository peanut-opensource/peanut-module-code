<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Settings\Contract;

use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Context\TenantSystemContext;
use PeanutAdmin\Kernel\Sequence\BusinessNumberGenerator;
use PeanutAdmin\Kernel\Sequence\BusinessNumberRule;
use PeanutAdmin\Kernel\Sequence\MySqlSequenceStore;
use PeanutAdmin\Kernel\Sequence\SequenceGenerator;
use think\facade\Db;

final class TenantBusinessNumbers
{
    public static function next(
        TenantContext|TenantSystemContext $context,
        string $key,
        BusinessNumberRule $rule,
    ): string {
        // Use the writer and participate in the caller's transaction, including rollback.
        return Db::transaction(static function ($connection) use ($context, $key, $rule): string {
            $table = (string) $connection->getConfig('prefix') . 'business_sequence';
            $store = new MySqlSequenceStore($connection->getPdo(), $context->tenantId, $table);
            return (new BusinessNumberGenerator(new SequenceGenerator($store)))->next($key, $rule);
        });
    }
}
