<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\AiAssistant\Model;

use app\common\model\TenantOwnedModel;

/**
 * @property int $id
 * @property int|string $created_by
 * @property string $actor_binding
 * @property int|string $created_at
 * @property string $details
 * @property string|null $job_key
 * @property string $request_hash
 * @property string $request_id
 * @property string $sealed_config
 * @property string $source_snapshot
 * @property string $status
 * @property string $title
 * @property int|string $updated_at
 * @property int|string $version
 */
final class GenerationTask extends TenantOwnedModel
{
    protected $name = 'ai_assistant_task';
    protected $pk = 'id';
    protected $autoWriteTimestamp = false;
    protected $schema = ['id' => 'int','tenant_id' => 'int','title' => 'string','status' => 'string','version' => 'int','created_by' => 'int','details' => 'string','request_id' => 'string','created_at' => 'int','updated_at' => 'int','source_snapshot' => 'string','sealed_config' => 'string','actor_binding' => 'string','job_key' => 'string','request_hash' => 'string',];
}
