<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Member\Model;

use PeanutAdmin\Kernel\Sequence\BusinessNumberRule;
use PeanutAdmin\Modules\Settings\Contract\TenantBusinessNumbers;
use app\common\model\TenantOwnedModel;
use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Context\TenantSystemContext;
use think\model\concern\SoftDelete;

class MemberBalanceLog extends TenantOwnedModel
{
    use SoftDelete;

    protected $name = 'member_balance_log';
    protected $deleteTime = 'delete_time';

    public static function generateSn(TenantContext|TenantSystemContext $context): string
    {
        return TenantBusinessNumbers::next($context, 'member.balance', new BusinessNumberRule('B', 'Ymd', 11, 'day'));
    }
}
