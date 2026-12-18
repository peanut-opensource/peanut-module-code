<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai\Persistence;

use PeanutAdmin\Kernel\Persistence\Model\TenantModel;
use PeanutAdmin\Kernel\Tenancy\TenantScope;
use think\db\BaseQuery;

final class AiCatalogRecord extends TenantModel
{
    protected $name = 'ai_catalog';

    /** Keep the existing array-row contract and the model's connection. */
    public static function rows(TenantScope $scope): BaseQuery
    {
        $model = new self();
        $query = $model->getQuery()->getConnection()->newQuery()->name($model->getName());
        $model->scopeTenant($query, $scope);
        return $query;
    }
}
