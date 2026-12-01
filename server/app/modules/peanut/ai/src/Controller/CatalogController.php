<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai\Controller;

use app\adminapi\controller\BaseAdminController;
use app\common\exception\BusinessException;
use app\common\execution\CurrentExecutionContext;
use app\common\execution\ExecutionContextStore;
use PeanutAdmin\Kernel\Tenancy\TenantScope;
use PeanutAdmin\Modules\Ai\Service\Catalog;
use PeanutAdmin\Modules\Ai\Service\Generation;
use PeanutAdmin\Modules\Ai\Service\ProviderClient;
use PeanutAdmin\Modules\Task\Contract\TaskJobRuntime;
use think\event\HttpEnd;
use think\facade\Db;
use think\response\Json;

final class CatalogController extends BaseAdminController
{
    public function catalog(): Json
    {
        $catalog = app()->make(Catalog::class)->listing($this->tenantAdminContext());
        if ($catalog['can_configure']) {
            $catalog['subscription_accounts'] = app()->make(ProviderClient::class)->accounts($this->scope());
        }
        return $this->data($catalog);
    }

    public function save(): Json
    {
        $input = $this->request->post();
        $tenant = $this->tenantAdminContext();
        $catalog = app()->make(Catalog::class);
        if (($input['kind'] ?? null) === 'provider' && array_key_exists('first_credential', $input)) {
            $access = $input['first_credential'];
            if (!is_array($access)) {
                throw BusinessException::invalid('AI_PROVIDER_CREDENTIAL_INVALID', '请填写首个凭据');
            }
            $credential = [
                'kind' => 'credential', 'provider' => $input['key'] ?? null,
                'key' => 'primary', 'name' => '主要凭据', 'enabled' => true,
                'models' => ['*'], 'secret' => $access['secret'] ?? '',
                'subscription_account' => $access['subscription_account'] ?? '',
            ];
            $this->assertAuthorizedAccount($credential);
            return $this->data(Db::transaction(function () use ($catalog, $tenant, $input, $credential): array {
                $provider = $catalog->save($tenant, $input);
                $catalog->save($tenant, $credential);
                return $provider;
            }));
        }
        $this->assertAuthorizedAccount($input);
        return $this->data($catalog->save($tenant, $input));
    }

    private function assertAuthorizedAccount(array $input): void
    {
        $account = $input['subscription_account'] ?? '';
        if (($input['kind'] ?? null) === 'credential' && $account !== '' && ($input['enabled'] ?? false) === true
            && !in_array($account, array_column(app()->make(ProviderClient::class)->accounts($this->scope()), 'key'), true)) {
            throw BusinessException::invalid('AI_SUBSCRIPTION_ACCOUNT_INVALID', '请选择已授权的订阅账户');
        }
    }

    public function discover(): Json
    {
        return $this->data(app()->make(ProviderClient::class)->discover(
            $this->scope(), $this->request->post('provider'), $this->request->post('credential'),
        ));
    }

    public function generate(): Json
    {
        return $this->data(app()->make(Generation::class)->submit($this->tenantAdminContext(), $this->request->post()));
    }

    public function generateText(): Json
    {
        return $this->data(app()->make(Generation::class)->generateText($this->tenantAdminContext(), $this->request->post()))
            ->header(['Cache-Control' => 'no-store']);
    }

    public function streamText(): TextStreamResponse
    {
        $context = app()->make(CurrentExecutionContext::class)->admin();
        $contexts = app()->make(ExecutionContextStore::class);
        $produce = app()->make(Generation::class)->prepareStreamText($context->tenant, $this->request->post());

        return new TextStreamResponse(static fn (callable $onDelta, callable $continue): array =>
            $contexts->run($context, static fn (): array => $produce($onDelta, $continue)));
    }

    public function requestStatus(): Json
    {
        return $this->data(app()->make(Generation::class)->status(
            $this->tenantAdminContext(), $this->request->get('task_id'), $this->request->get('request_key'),
            $this->request->get('view') !== 'prompt',
        ))->header(['Cache-Control' => 'no-store']);
    }

    public function tasks(): Json
    {
        return $this->data(app()->make(Generation::class)->tasks(
            $this->tenantAdminContext(), $this->request->get('page', 1),
        ))->header(['Cache-Control' => 'no-store']);
    }

    public function taskThumbnails(): Json
    {
        return $this->data(app()->make(Generation::class)->thumbnails(
            $this->tenantAdminContext(), $this->request->get('task_ids'),
        ))->header(['Cache-Control' => 'no-store']);
    }

    public function runTask(): Json
    {
        $tenant = $this->tenantAdminContext();
        $jobKey = app()->make(Generation::class)->manualJob($tenant, $this->request->post('task_id'));
        $response = $this->data(['accepted' => $jobKey !== null])->header(['Cache-Control' => 'no-store']);
        if ($jobKey !== null) {
            $runtime = app()->make(TaskJobRuntime::class);
            $workerId = 'ai-manual-' . bin2hex(random_bytes(8));
            // HttpEnd runs after the admin context has unwound; the native claim arbitrates concurrent requests.
            app()->event->listen(HttpEnd::class, static function ($sent) use ($response, $runtime, $tenant, $workerId, $jobKey): void {
                if ($sent === $response) {
                    $runtime->runTenant($tenant->tenantId, $workerId, $jobKey);
                }
            });
        }
        return $response;
    }

    private function scope(): TenantScope
    {
        $tenant = $this->tenantAdminContext();
        return TenantScope::fromTrustedContext($tenant->tenantId, $tenant->requestId);
    }
}
