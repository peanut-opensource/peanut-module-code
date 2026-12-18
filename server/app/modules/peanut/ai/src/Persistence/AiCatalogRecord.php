<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai\Persistence;

use PeanutAdmin\Kernel\Persistence\Model\TenantModel;
use PeanutAdmin\Kernel\Tenancy\TenantScope;
use think\db\Connection;
use think\db\Query;

final class AiCatalogRecord extends TenantModel
{
    protected $name = 'ai_catalog';

    /** Keep the existing array-row contract and the model's connection. */
    public static function rows(TenantScope $scope): Query
    {
        $model = new self();
        $connection = $model->getQuery()->getConnection();
        if (!$connection instanceof Connection) {
            throw new \LogicException('AI_QUERY_CONNECTION_UNSUPPORTED');
        }
        $query = $connection->newQuery()->name($model->getName());
        if (!$query instanceof Query) {
            throw new \LogicException('AI_QUERY_DRIVER_UNSUPPORTED');
        }
        $model->scopeTenant($query, $scope);
        return $query;
    }
}
