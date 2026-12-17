<?php

declare(strict_types=1);

$string = ['type' => 'string'];
$taskId = ['type' => 'integer', 'minimum' => 1];
$requestKey = ['type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'pattern' => '^[A-Za-z0-9_.:-]+$'];
$catalogKey = ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_-]{0,63}$'];
$capability = ['type' => 'string', 'enum' => ['text', 'image', 'video']];
$list = ['type' => 'array', 'items' => ['type' => 'object']];
$object = static fn (array $properties, array $required = []): array => [
    'type' => 'object', 'properties' => $properties,
] + ($required === [] ? [] : ['required' => $required]);
$request = static fn (array $schema): array => [
    'required' => true, 'content' => ['application/json' => ['schema' => $schema]],
];
$response = static fn (string $description, array $schema): array => [
    'description' => $description,
    'content' => ['application/json' => ['schema' => [
        'type' => 'object',
        'required' => ['code', 'msg', 'data'],
        'properties' => ['code' => ['type' => 'integer'], 'msg' => ['type' => 'string'], 'data' => $schema],
    ]]],
];

$textRequest = $request($object([
    'capability' => ['type' => 'string', 'enum' => ['text']], 'prompt' => $string, 'request_key' => $requestKey,
    'provider' => $catalogKey, 'model' => $catalogKey, 'credential' => $catalogKey,
    'parameters' => $object(['max_output_tokens' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 128000]]),
], ['prompt', 'request_key']));
$textReceipt = $object([
    'task_id' => $taskId, 'request_key' => $requestKey,
    'capability' => ['type' => 'string', 'enum' => ['text']],
    'provider_key' => $catalogKey, 'model_key' => $catalogKey, 'credential_key' => $catalogKey,
    'status' => ['type' => 'string', 'enum' => ['succeeded']],
    'result' => $object(['text' => $string], ['text']), 'usage' => ['type' => 'object'],
], ['task_id', 'request_key', 'capability', 'provider_key', 'model_key', 'credential_key', 'status', 'result']);
$errorResponse = ['$ref' => '#/components/responses/ErrorResponse'];
$textConflict = $errorResponse + ['description' => '请求标识冲突或已受理，接入仅支持后台任务，没有可用接入项，或未获得完整结果'];
$aiStatus = ['type' => 'string', 'enum' => ['queued', 'running', 'succeeded', 'failed', 'unknown']];
$jobKey = $string + ['pattern' => '^job_[0-9a-f]{32}$'];

$paths = [
    '/adminapi/v1/ai/catalog/tasks' => ['get' => [
        'operationId' => 'peanutAiTasks',
        'tags' => ['PeanutAi'],
        'description' => '分页读取当前租户成员的 AI 任务及关联作业状态。列表省略生成内容及请求参数。',
        'x-peanut-permissions' => ['peanut.ai.use'],
        'parameters' => [['name' => 'page', 'in' => 'query', 'schema' => $taskId]],
        'responses' => ['200' => $response('AI 任务列表', $object([
            'total' => ['type' => 'integer'],
            'page_size' => $taskId,
            'items' => ['type' => 'array', 'items' => $object([
                'task_id' => $taskId, 'request_key' => $requestKey, 'capability' => $capability,
                'provider_key' => $catalogKey, 'model_key' => $catalogKey, 'credential_key' => $catalogKey,
                'status' => $aiStatus, 'error' => $string, 'reconciling' => ['type' => 'boolean'],
                'job_key' => $jobKey,
                'job_status' => ['type' => ['string', 'null'], 'enum' => ['queued', 'running', 'succeeded', 'dead', 'cancelled', null]],
                'attempt_count' => ['type' => ['integer', 'null']],
                'can_run' => ['type' => 'boolean'],
                'prompt_preview' => ['type' => ['string','null'], 'maxLength' => 67],
                'has_image' => ['type' => 'boolean'],
                'queue_expires_at' => ['type' => ['integer', 'null']],
            ], ['task_id', 'request_key', 'capability', 'provider_key', 'model_key', 'credential_key', 'status', 'job_status', 'attempt_count', 'can_run', 'prompt_preview', 'has_image', 'queue_expires_at'])],
        ], ['items', 'total', 'page_size']))],
    ]],
    '/adminapi/v1/ai/catalog/task-thumbnails' => ['get' => [
        'operationId' => 'peanutAiTaskThumbnails',
        'tags' => ['PeanutAi'],
        'description' => '读取当前成员已完成图片任务的 PNG 缩略图，每次最多四个任务。',
        'x-peanut-permissions' => ['peanut.ai.use'],
        'parameters' => [
            ['name' => 'task_ids', 'in' => 'query', 'required' => true,
                'schema' => $string + ['pattern' => '^[1-9][0-9]*(,[1-9][0-9]*){0,3}$', 'maxLength' => 79]],
        ],
        'responses' => ['200' => $response('PNG 缩略图', $object([
            'items' => ['type' => 'array', 'items' => $object([
                'task_id' => $taskId, 'image' => $string + ['format' => 'byte'],
            ], ['task_id', 'image'])],
        ], ['items']))],
    ]],
    '/adminapi/v1/ai/catalog/run-task' => ['post' => [
        'operationId' => 'peanutAiRunTask',
        'tags' => ['PeanutAi'],
        'description' => '请求执行当前成员已有、尚未尝试的 AI 作业。受理后由原生 Worker 领取原作业，执行结果请查询原任务。',
        'x-peanut-permissions' => ['peanut.ai.use'],
        'requestBody' => $request($object(['task_id' => $taskId], ['task_id'])),
        'responses' => [
            '200' => $response('手动执行请求回执', $object(['accepted' => ['type' => 'boolean']], ['accepted'])),
            '404' => $errorResponse + ['description' => '当前成员没有匹配任务'],
        ],
    ]],
    '/adminapi/v1/ai/catalog/catalog' => ['get' => [
        'operationId' => 'peanutAiCatalog',
        'tags' => ['PeanutAi'],
        'description' => '读取租户 AI 目录。令牌内容始终省略。维护人员可查看自己的可用订阅账户。',
        'x-peanut-permissions' => ['peanut.ai.view'],
        'responses' => ['200' => $response('AI 接入目录', $object([
            'providers' => $list, 'credentials' => $list, 'models' => ['type' => 'array', 'items' => $object(['supports_streaming' => ['type' => 'boolean']])],
            'authors' => $list, 'definitions' => $list, 'defaults' => $list,
            'can_configure' => ['type' => 'boolean'], 'subscription_accounts' => $list,
        ], ['providers', 'credentials', 'models', 'authors', 'definitions', 'defaults', 'can_configure']))],
    ]],
    '/adminapi/v1/ai/catalog/save' => ['post' => [
        'operationId' => 'peanutAiSave',
        'tags' => ['PeanutAi'],
        'description' => '新增或更新租户服务商、凭据、模型厂商、模型定义、接入项和默认模型。凭据的令牌字段只写。',
        'x-peanut-permissions' => ['peanut.ai.configure'],
        'requestBody' => $request($object([
            'kind' => ['type' => 'string', 'enum' => ['provider', 'credential', 'author', 'definition', 'model', 'default']],
            'key' => $catalogKey, 'name' => $string, 'enabled' => ['type' => 'boolean'],
            'provider' => $catalogKey, 'offering' => $catalogKey, 'definition' => $catalogKey,
            'author' => $catalogKey, 'capabilities' => ['type' => 'array', 'items' => $capability],
            'origin' => $string, 'api_prefix' => $string, 'priority' => ['type' => 'integer'],
            'models' => ['type' => 'array', 'items' => $string], 'secret' => $string + ['writeOnly' => true],
            'subscription_account' => $string, 'remote_model' => $string,
            'first_credential' => $object([
                'secret' => $string + ['writeOnly' => true],
                'subscription_account' => $string,
            ]) + ['writeOnly' => true, 'description' => '创建服务商时一并登记首个凭据'],
            'first_credential' => $object([
                'secret' => $string + ['writeOnly' => true], 'subscription_account' => $string,
            ]),
            'protocols' => ['type' => 'object', 'additionalProperties' => $string],
            'input_limit_chars' => ['type' => 'integer'], 'max_output_tokens' => ['type' => 'integer'],
        ], ['kind', 'key', 'name', 'enabled'])),
        'responses' => ['200' => $response('已保存的配置', ['type' => 'object'])],
    ]],
    '/adminapi/v1/ai/catalog/discover' => ['post' => [
        'operationId' => 'peanutAiDiscover',
        'tags' => ['PeanutAi'],
        'description' => '使用已启用的 API Key 或已授权订阅账户发现服务商模型。',
        'x-peanut-permissions' => ['peanut.ai.configure'],
        'requestBody' => $request($object(['provider' => $catalogKey, 'credential' => $catalogKey], ['provider', 'credential'])),
        'responses' => ['200' => $response('远端模型候选', $object([
            'items' => ['type' => 'array', 'items' => $object(['id' => $string, 'owner' => $string], ['id', 'owner'])],
        ], ['items']))],
    ]],
    '/adminapi/v1/ai/catalog/generate' => ['post' => [
        'operationId' => 'peanutAiGenerate',
        'tags' => ['PeanutAi'],
        'description' => '异步提交文字、PNG 或 Wan 视频任务。租户和成员内相同请求标识与参数返回同一任务。',
        'x-peanut-permissions' => ['peanut.ai.use'],
        'requestBody' => $request($object([
            'capability' => $capability, 'prompt' => $string, 'request_key' => $requestKey,
            'provider' => $catalogKey, 'model' => $catalogKey, 'credential' => $catalogKey,
            'parameters' => $object([
                'max_output_tokens' => ['type' => 'integer'], 'size' => $string,
                'image_url' => $string + ['format' => 'uri'], 'resolution' => ['type' => 'string', 'enum' => ['720P', '1080P']],
                'duration' => ['type' => 'integer', 'minimum' => 2, 'maximum' => 15],
                'prompt_extend' => ['type' => 'boolean'], 'watermark' => ['type' => 'boolean'],
            ]),
        ], ['capability', 'prompt', 'request_key'])),
        'responses' => [
            '200' => $response('异步任务句柄', $object(['task_id' => $taskId], ['task_id'])),
            '409' => $errorResponse + ['description' => '请求标识已用于不同参数或当前没有可用接入项'],
        ],
    ]],
    '/adminapi/v1/ai/catalog/generate-text' => ['post' => [
        'operationId' => 'peanutAiGenerateText',
        'tags' => ['PeanutAi'],
        'description' => '等待并返回完整文字。同一租户成员使用相同请求标识及参数，可读取已保存的完整结果。',
        'x-peanut-permissions' => ['peanut.ai.use'],
        'requestBody' => $textRequest,
        'responses' => [
            '200' => $response('完整文字和生成回执', $textReceipt),
            '409' => $textConflict,
        ],
    ]],
    '/adminapi/v1/ai/catalog/stream-text' => ['post' => [
        'operationId' => 'peanutAiStreamText',
        'tags' => ['PeanutAi'],
        'description' => 'POST SSE。delta 携带 JSON {text}，done 携带除 result 外的完整回执，error 携带 JSON {message}。重复请求返回 409，可使用原 request_key 查询结果。',
        'x-peanut-permissions' => ['peanut.ai.use'],
        'requestBody' => $textRequest,
        'responses' => [
            '200' => [
                'description' => '增量文字 SSE 流',
                'content' => ['text/event-stream' => ['schema' => $string]],
            ],
            '409' => $textConflict,
        ],
    ]],
    '/adminapi/v1/ai/catalog/request-status' => ['get' => [
        'operationId' => 'peanutAiRequestStatus',
        'tags' => ['PeanutAi'],
        'description' => '按 task_id 或 request_key 查询当前成员的任务。两个标识都提供时须匹配同一任务。',
        'x-peanut-permissions' => ['peanut.ai.use'],
        'parameters' => [
            ['name' => 'task_id', 'in' => 'query', 'schema' => $taskId],
            ['name' => 'request_key', 'in' => 'query', 'schema' => $requestKey],
            ['name' => 'view', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['prompt']],
                'description' => '仅核对原始提示词时省略生成结果。'],
        ],
        'responses' => ['200' => $response('当前任务回执', $object([
            'task_id' => $taskId, 'request_key' => $requestKey, 'capability' => $capability,
            'provider_key' => $catalogKey, 'model_key' => $catalogKey, 'credential_key' => $catalogKey,
            'status' => $aiStatus,
            'result' => $object([
                'text' => $string, 'image' => $string + ['format' => 'byte'],
                'video' => $string + ['format' => 'uri', 'description' => '服务商临时视频地址，Wan 链接有效期为 24 小时'],
                'mime_type' => $string,
            ]),
            'error' => $string, 'usage' => ['type' => 'object'], 'reconciling' => ['type' => 'boolean'],
            'original_prompt' => $string + ['description' => '持久保留的原始提示词；未能恢复原文的历史任务省略此字段。'],
            'job_key' => $jobKey,
        ], ['task_id', 'request_key', 'capability', 'provider_key', 'model_key', 'credential_key', 'status'])),
            '404' => $errorResponse + ['description' => '当前成员没有匹配任务'],
        ],
    ]],
];

foreach ($paths as &$methods) {
    foreach ($methods as &$method) {
        $method['responses']['403'] = $errorResponse;
    }
    unset($method);
}
unset($methods);

return ['paths' => $paths];
