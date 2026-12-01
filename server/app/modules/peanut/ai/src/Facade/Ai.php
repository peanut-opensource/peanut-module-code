<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai\Facade;

use app\common\exception\BusinessException;
use app\common\execution\CurrentExecutionContext;
use app\common\infrastructure\module\ModuleExecutionBoundary;
use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Modules\Ai\Service\Catalog;
use PeanutAdmin\Modules\Ai\Service\Generation;

final class Ai
{
    public static function generateText(string $prompt, string $requestKey, array $parameters = [], ?string $provider = null, ?string $model = null, ?string $credential = null): array
    {
        return app()->make(Generation::class)->generateText(
            self::tenant(), self::input('text', $prompt, $requestKey, $parameters, $provider, $model, $credential),
        );
    }

    /** $onDelta receives each text fragment. $continue may return false to abort the upstream HTTP transfer. */
    public static function streamText(string $prompt, string $requestKey, callable $onDelta, array $parameters = [], ?string $provider = null, ?string $model = null, ?string $credential = null, ?callable $continue = null): array
    {
        $produce = app()->make(Generation::class)->prepareStreamText(
            self::tenant(), self::input('text', $prompt, $requestKey, $parameters, $provider, $model, $credential),
        );
        return $produce($onDelta, $continue);
    }

    public static function submitText(string $prompt, string $requestKey, array $parameters = [], ?string $provider = null, ?string $model = null, ?string $credential = null): int
    {
        return self::submit('text', $prompt, $requestKey, $parameters, $provider, $model, $credential);
    }

    public static function generateImage(string $prompt, string $requestKey, array $parameters = [], ?string $provider = null, ?string $model = null, ?string $credential = null): int
    {
        return self::submit('image', $prompt, $requestKey, $parameters, $provider, $model, $credential);
    }

    public static function generateVideo(string $prompt, string $requestKey, array $parameters = [], ?string $provider = null, ?string $model = null, ?string $credential = null): int
    {
        return self::submit('video', $prompt, $requestKey, $parameters, $provider, $model, $credential);
    }

    public static function getTask(int $taskId): array
    {
        return app()->make(Generation::class)->status(self::tenant(), $taskId, null);
    }

    private static function submit(string $capability, string $prompt, string $requestKey, array $parameters, ?string $provider, ?string $model, ?string $credential): int
    {
        $result = app()->make(Generation::class)->submit(
            self::tenant(), self::input($capability, $prompt, $requestKey, $parameters, $provider, $model, $credential),
        );
        return $result['task_id'];
    }

    private static function input(string $capability, string $prompt, string $requestKey, array $parameters, ?string $provider, ?string $model, ?string $credential): array
    {
        return [
            'capability' => $capability,
            'prompt' => $prompt,
            'request_key' => $requestKey,
            'parameters' => $parameters,
            'provider' => $provider,
            'model' => $model,
            'credential' => $credential,
        ];
    }

    private static function tenant(): TenantContext
    {
        app()->make(ModuleExecutionBoundary::class)->assertHttp('peanut.ai', 'service.generate');
        $tenant = app()->make(CurrentExecutionContext::class)->tenantAdmin();
        if (!app()->make(Catalog::class)->allowed($tenant, 'use')) {
            throw BusinessException::forbidden('AI_USE_FORBIDDEN', '当前账号没有 AI 使用权限');
        }
        return $tenant;
    }
}
