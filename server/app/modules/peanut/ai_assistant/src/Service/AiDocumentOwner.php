<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\AiAssistant\Service;

use app\common\exception\BusinessException;
use app\common\execution\CurrentExecutionContext;
use PeanutAdmin\Modules\AiAssistant\Model\GenerationTask;
use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Module\ModuleException;
use PeanutAdmin\Modules\Document\Contract\DocumentOwnerPolicy;
use PeanutAdmin\Modules\Document\Contract\DocumentOwnerReference;
use PeanutAdmin\Modules\Document\Contract\DocumentOwnerState;
use PeanutAdmin\Modules\Document\Service\DocumentOwnerLifecycle;
use PeanutAdmin\Modules\Identity\Contract\AdminDirectoryQuery;
use PeanutAdmin\Modules\Task\Contract\TaskJobRuntime;

final readonly class AiDocumentOwner implements DocumentOwnerPolicy
{
    public function __construct(private AiAccess $access, private CurrentExecutionContext $current) {}
    public function authorizationPermissionKeys(string $action): array
    {
        if (!in_array($action, ['view','create','edit','version.create'], true)) {
            throw BusinessException::forbidden('AI_RESULT_DOCUMENT_ACTION_DENIED', '固定候选不开放覆盖、删除或发布');
        }
        return ['peanut.ai-assistant.view','peanut.ai-assistant.use','peanut.ai-assistant.review'];
    }
    public function resolveOwner(TenantContext $c, DocumentOwnerReference $owner, bool $forUpdate = false): DocumentOwnerState
    {
        return $this->resolvePersistedOwner($c->tenantId, $owner, $forUpdate);
    }
    public function resolvePersistedOwner(int $tenantId, DocumentOwnerReference $owner, bool $forUpdate = false): DocumentOwnerState
    {
        if ($tenantId !== $this->current->tenantId() || $owner->moduleKey !== 'peanut.ai-assistant' || $owner->objectType !== 'task' || !preg_match('/^[1-9][0-9]*$/D', $owner->objectId) || !preg_match('/^result_[a-f0-9]{40}$/D', $owner->slot)) {
            throw BusinessException::notFound('AI_DOCUMENT_OWNER_INVALID', '固定候选所有者无效');
        }
        $r = GenerationTask::where('tenant_id', $tenantId)->where('id', (int) $owner->objectId)->lock($forUpdate)->find() ?? throw BusinessException::notFound('AI_NOT_FOUND', '实际业务任务不存在');
        $d = AiAccess::data($r);
        if ($owner->slot !== AiCandidateGuard::slot((string) $r->job_key, $d['candidate']['sha256'] ?? '')) {
            throw BusinessException::notFound('AI_DOCUMENT_OWNER_INVALID', '固定候选所有者位置不匹配');
        }
        return new DocumentOwnerState($tenantId, $owner, false, (string) $r->version);
    }
    public function authorize(TenantContext $c, string $action, DocumentOwnerState $owner): void
    {
        $this->authorizationPermissionKeys($action);
        $r = $this->access->candidateTask($c, (int) $owner->reference->objectId, $action === 'view');
        $d = AiAccess::data($r);
        AiCandidateGuard::authorizeDocument($action, $d, $c->memberId, (string) $r->job_key, $owner->reference->slot);
        app()->make(AiSources::class)->readable($c, AiAccess::decode($r->source_snapshot));
        app()->make(AiConfiguration::class)->recheck($c, AiAccess::decode($r->sealed_config));
    }
    public function stateRevision(DocumentOwnerState $owner): string
    {
        return $owner->revision;
    }

    /** Read-only admission for this owner's fixed key replacement. */
    public function assertKeyReplacementReady(): void
    {
        $jobs = app()->make(TaskJobRuntime::class)->jobs();
        if (!self::ownerMethodAvailable($jobs, 'hasUnfinishedAiAssistantJobs')
            || !self::ownerMethodAvailable(DocumentOwnerLifecycle::class, 'transferAiTaskOwnerIdentity')
            || !self::ownerMethodAvailable(AdminDirectoryQuery::class, 'tenantIdsForModuleKeyReplacement')) {
            throw new ModuleException('MODULE_KEY_REPLACEMENT_OWNER_REQUIRED', 'Adopt the Task and Document owner versions for this transition.');
        }
        foreach (app()->make(AdminDirectoryQuery::class)->tenantIdsForModuleKeyReplacement() as $tenantId) {
            if ($jobs->hasUnfinishedAiAssistantJobs((int) $tenantId)) {
                throw new ModuleException('MODULE_KEY_REPLACEMENT_TASKS_PENDING',
                    'Stop accepting new AI Assistant tasks and drain the current jobs before replacing its key.');
            }
        }
    }

    /** Keep the runtime compatibility gate for independently adopted owner packages. */
    private static function ownerMethodAvailable(object|string $owner, string $method): bool
    {
        return method_exists($owner, $method);
    }

    /** Uses Document's owned storage within the host lifecycle transaction. */
    public function transferKeyRecords(): void
    {
        $documents = app()->make(DocumentOwnerLifecycle::class);
        foreach (app()->make(AdminDirectoryQuery::class)->tenantIdsForModuleKeyReplacement() as $tenantId) {
            $documents->transferAiTaskOwnerIdentity((int) $tenantId);
        }
    }
}
