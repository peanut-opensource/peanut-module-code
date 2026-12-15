<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Payment\Model;

use PeanutAdmin\Kernel\Sequence\BusinessNumberRule;
use PeanutAdmin\Modules\Settings\Contract\TenantBusinessNumbers;
use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Context\TenantSystemContext;
use app\common\model\TenantOwnedModel;

/**
 * 退款日志模型
 *
 * @property int $handle_id
 * @property int $id
 * @property string|null $refund_msg
 * @property int $refund_status
 * @property string|null $sn
 */
class RefundLog extends TenantOwnedModel
{
    protected $name = 'refund_log';

    /** The log has a global unique index. Even a 19-digit tenant ID fits in 32 characters. */
    public static function generateSn(TenantContext|TenantSystemContext $context): string
    {
        return TenantBusinessNumbers::next(
            $context,
            'payment.refund.log',
            new BusinessNumberRule('R' . $context->tenantId . '-', '', 11, 'never'),
        );
    }
}
