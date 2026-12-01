<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai\Contract;

use PeanutAdmin\Kernel\Context\AuthorizedOperationContext;
use PeanutAdmin\Kernel\Tenancy\TenantScope;

/**
 * The optional subscription addon binds this interface in its ModuleProvider.
 * The addon owns scoped account lookup, authorization, secrets, and transport.
 */
interface SubscriptionAdapter
{
    /** @return list<array{key: string, name: string}> Enabled accounts visible in this scope. */
    public function accounts(TenantScope $scope): array;

    /** @return list<array{id: string, owner: string}> */
    public function discover(TenantScope $scope, string $account): array;

    /**
     * @param array{capability: string, protocol: string, model: string, prompt: string, max_output_tokens: int, parameters: array} $request
     * @return array{status: 'running'|'succeeded'|'failed'|'unknown', remote_id?: string, result?: array, error?: string}
     */
    public function submit(
        TenantScope $scope,
        string $account,
        array $request,
        string $idempotencyKey,
        AuthorizedOperationContext $authorization,
    ): array;

    /**
     * A bounded observation of the same remote attempt.
     * @return array{status: 'running'|'succeeded'|'failed'|'unknown', result?: array, error?: string}
     */
    public function query(TenantScope $scope, string $account, string $remoteId): array;
}
