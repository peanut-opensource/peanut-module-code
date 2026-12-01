<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Contract;

use think\facade\Db;
use PeanutAdmin\Modules\Identity\Module\Model\ModuleInstallation;
use PeanutAdmin\Kernel\Module\CompiledModuleRegistry;
use PeanutAdmin\Modules\Identity\Auth\TenantAuthService;
use think\facade\Cache;

/** 固定的租户模块状态投影，不返回配置正文或授权能力；安装清单与必需基础模块仍由原部署登记器决定。 */
final readonly class TenantModuleStateQueries
{
    /** Lock only the selected tenant dependency closure, before any tenant rows. @param list<string> $moduleKeys */
    public function lockTenantMutation(CompiledModuleRegistry $registry, array $moduleKeys): void
    {
        $selected = [];
        $visit = function (string $key) use (&$visit, &$selected, $registry): void {
            if (isset($selected[$key])) {
                return;
            }
            $selected[$key] = true;
            $manifest = $registry->requireManifest($key);
            foreach ($manifest->data['tenant']['requires'] ?? [] as $dependency) {
                $visit($dependency);
            }
        };
        foreach ($moduleKeys as $key) {
            $visit($key);
        }
        $this->lockLifecycleRows(array_keys($selected));
    }

    /**
     * Transaction-owned availability boundary: sorted package rows, then sorted installation rows.
     * Missing rows remain missing; the deployment identity check still rejects opening them.
     * @param list<string> $moduleKeys @param list<string> $packageKeys
     */
    public function lockLifecycleRows(array $moduleKeys, array $packageKeys = []): void
    {
        $moduleKeys = array_values(array_unique([...$moduleKeys, ...$packageKeys]));
        sort($moduleKeys, SORT_STRING);
        foreach ($moduleKeys as $key) {
            Db::name('module_installation')->where('module_key', $key)->lock(true)->find();
        }
    }

    /**
     * 已选模块的活动安装记录数；用于受信安装健康核对，不授予运行权限。
     * 保留数据库集合/计数语义，不把重复输入或重复记录静默判为完整安装。
     * @param list<string> $moduleKeys
     */
    public function activeInstallationCount(array $moduleKeys): int
    {
        if ($moduleKeys === []) {
            return 0;
        }
        return (int) Db::name('module_installation')->where('status', 'active')
            ->whereIn('module_key', $moduleKeys)->count();
    }

    /**
     * Package ownership is the installed fact; module_installation remains as history after retire.
     * Disabled, failed and in-progress packages still block removal of their required dependencies.
     * @param list<string> $moduleKeys
     */
    public function installedPackageModuleCount(array $moduleKeys): int
    {
        if ($moduleKeys === []) {
            return 0;
        }
        return (int) Db::name('module_installation')->whereIn('module_key', $moduleKeys)
            ->where('status', '<>', 'uninstalled')->count();
    }

    /**
     * 固定部署身份投影；宿主保留缺失、停用与清单不匹配的原错误顺序，不由此授予运行权限。
     * @return array{installed_version:mixed,manifest_schema_version:mixed,manifest_digest:mixed,status:mixed}|null
     */
    public function installationIdentity(string $moduleKey, bool $lock = false): ?array
    {
        $row = $this->installationRecord($moduleKey, $lock);
        return $row === null ? null : array_intersect_key($row, array_flip([
            'installed_version', 'manifest_schema_version', 'manifest_digest', 'status',
        ]));
    }

    /**
     * HTTP GET and authenticated Admin requests share nonlocking facts for this Request.
     * Only authenticated GETs use the cross-request map under the live tenant authorization revision.
     * Lifecycle writes clear request facts; transactions and locked reads remain live.
     * Each consumer still checks the fact against its compiled manifest and original error contract.
     * A consumer with a combined live JOIN can request only an already shared fact without adding a query.
     * @return array{module_key:mixed,installed_version:mixed,manifest_schema_version:mixed,manifest_digest:mixed,status:mixed,revision:mixed}|null
     */
    public function installationRecord(string $moduleKey, bool $lock = false, bool $readIfMissing = true): ?array
    {
        if (!$lock && ($read = TenantAuthorizationReadFence::activeRead()) !== null && array_key_exists($moduleKey, $read['installations'])) {
            return $read['installations'][$moduleKey];
        }
        $pdo = Db::connect()->getPdo();
        $request = null;
        if (!$lock && !app()->runningInConsole() && ($pdo === false || !$pdo->inTransaction())) {
            $current = app()->make(\app\common\execution\CurrentExecutionContext::class)->current();
            if (app()->request->isGet() || $current instanceof \app\common\execution\AdminExecutionContext) {
                $request = app()->request;
            }
        }
        $rows = $request?->middleware(self::class, []) ?? [];
        if ($request !== null && array_key_exists($moduleKey, $rows)) {
            return $rows[$moduleKey];
        }
        if (!$readIfMissing) {
            return null;
        }
        $admission = $request === null ? null : TenantAuthService::authenticatedRead();
        if ($admission !== null) {
            $context = $admission['context'];
            $rows = Cache::remember('rebuildable:tenant:' . $context->tenantId . ':identity:installed-modules:v1:'
                . $context->tenantAuthorizationRevision, static function (): array {
                    $all = ModuleInstallation::field('module_key,installed_version,manifest_schema_version,manifest_digest,status,revision')
                        ->select()->toArray();
                    return array_column($all, null, 'module_key');
                }, 300);
            $rows[$moduleKey] ??= null;
            $request->withMiddleware([self::class => $rows]);
            return $rows[$moduleKey];
        }
        $model = new ModuleInstallation();
        $query = Db::name('module_installation')->pk($model->getPk())
            ->schema($model->getOption('schema'))->where('module_key', $moduleKey);
        if ($lock) {
            $query->lock(true);
        }
        $row = $query->field('module_key,installed_version,manifest_schema_version,manifest_digest,status,revision')->find();
        if ($request !== null) {
            $rows[$moduleKey] = $row;
            $request->withMiddleware([self::class => $rows]);
        }
        return $row;
    }

    /** Drop request-local installation facts before a lifecycle write or a new live phase. */
    public static function invalidateRequestInstallations(): void
    {
        if (!app()->runningInConsole()) {
            app()->request->withMiddleware([self::class => []]);
        }
    }

    /**
     * Read current installation identities in module-key order for a deployment-wide qualification.
     * Missing keys remain absent so the registry can reject them in the caller's original order.
     * @param list<string> $moduleKeys
     * @return array<string,array{module_key:mixed,installed_version:mixed,manifest_schema_version:mixed,manifest_digest:mixed,status:mixed,revision:mixed}>
     */
    public function installationIdentities(array $moduleKeys, bool $lock = false): array
    {
        if ($moduleKeys === []) {
            return [];
        }
        $query = Db::name('module_installation')->whereIn('module_key', $moduleKeys)
            ->field('module_key,installed_version,manifest_schema_version,manifest_digest,status,revision')
            ->order('module_key');
        if ($lock) {
            $query->lock(true);
        }
        $identities = [];
        foreach ($query->select()->toArray() as $row) {
            $identities[(string) $row['module_key']] = $row;
        }
        return $identities;
    }

    /**
     * 固定部署状态投影；只返回生命周期判断所需状态，不公开安装身份、内部查询或可写ORM对象。
     * 缺失记录保持缺失，由宿主按原业务顺序决定拒绝、清理完成或回退到包状态。
     * @param list<string> $moduleKeys
     * @return array<string,array{status:mixed,last_error_code:mixed}>
     */
    public function installationStates(array $moduleKeys): array
    {
        if ($moduleKeys === []) {
            return [];
        }
        $rows = Db::name('module_installation')->whereIn('module_key', $moduleKeys)
            ->field('module_key,status,last_error_code')->order('module_key')->select()->toArray();
        $states = [];
        foreach ($rows as $row) {
            $moduleKey = (string) ($row['module_key'] ?? '');
            if ($moduleKey === '') {
                continue;
            }
            $states[$moduleKey] = [
                'status' => $row['status'] ?? null,
                'last_error_code' => $row['last_error_code'] ?? null,
            ];
        }
        return $states;
    }

    /** 包含停用但未卸载的安装，供生命周期依赖保护使用。 @return list<string> */
    public function installedModuleKeys(): array
    {
        return array_values(array_map('strval', Db::name('module_installation')->where('status', '<>', 'uninstalled')->order('module_key')->column('module_key')));
    }

    /**
     * Fixed read-only package receipt for an Ops postflight smoke.
     * Identity owns the installation table; this projection never grants
     * permission or returns a tenant's module configuration.
     * @return array{status:mixed,installed_version:mixed,artifact_sha256:mixed,lock_digest:mixed,last_error_code:mixed,manifest_digest:mixed}|null
     */
    public function operationInstallationReceipt(string $moduleKey): ?array
    {
        if ($moduleKey === '') {
            return null;
        }
        $row = Db::name('module_installation')->where('module_key', $moduleKey)
            ->field('status,installed_version,artifact_sha256,lock_digest,last_error_code,manifest_digest')->find();
        return is_array($row) ? $row : null;
    }

    /** 已安装活动目录，不表示当前调用者或某租户获准使用。 @return list<string> */
    public function activeInstallationKeys(bool $lock = false): array
    {
        return array_values(array_map('strval', Db::name('module_installation')->where('status', 'active')
            ->order('module_key')->lock($lock ? 'FOR SHARE' : false)->column('module_key')));
    }

    /** 实例活动安装的状态元数据；不携带配置或内部错误正文。
     * @return list<array{module_key:mixed,revision:mixed,activated_at:mixed,created_at:mixed,updated_at:mixed}>
     */
    public function activeInstallationMetadata(): array
    {
        return Db::name('module_installation')->where('status', 'active')
            ->field('module_key,revision,activated_at,created_at,updated_at')->order('module_key')->select()->toArray();
    }

    public function tenantIsActive(int $tenantId, bool $lock = false): bool
    {
        return $tenantId > 0
            && Db::name('tenant')->where('id', $tenantId)->lock($lock)->value('status') === 'active';
    }

    /** 每份套餐对同一模块只计一次，停售套餐仍阻止卸载。 @return array<string,int> */
    public function planReferenceCounts(): array
    {
        $rows = $this->planReferences()->field('module_key')->fieldRaw('COUNT(*) AS plan_count')
            ->group('module_key')->select()->toArray();
        return array_map('intval', array_column($rows, 'plan_count', 'module_key'));
    }

    /** @param list<string> $moduleKeys */
    public function hasPlanReferences(array $moduleKeys): bool
    {
        return $moduleKeys !== [] && $this->planReferences()->whereIn('module_key', $moduleKeys)->value('module_key') !== null;
    }

    /** @param list<string> $moduleKeys @return list<string> */
    public function referencedModuleKeys(array $moduleKeys, bool $lock = false): array
    {
        if ($moduleKeys === []) {
            return [];
        }
        if (!$lock) {
            return $this->planReferences()->whereIn('module_key', $moduleKeys)->distinct(true)
                ->order('module_key')->column('module_key');
        }
        // Lock the underlying references after the lifecycle has locked the installation rows.
        // An outer FOR UPDATE on a materialized UNION would not lock those source rows.
        $keys = [];
        foreach ($this->referenceSources() as [$query, $owner]) {
            foreach ($query->whereIn($owner, $moduleKeys)->order($owner)->order('edge.plan_id')->lock(true)
                ->field("$owner AS module_key")->select() as $row) {
                $keys[$row['module_key']] = true;
            }
        }
        ksort($keys, SORT_STRING);
        return array_keys($keys);
    }

    private function planReferences(): \think\db\Query
    {
        $sources = [];
        foreach ($this->referenceSources() as [$query, $owner]) {
            $sources[] = $query->field("edge.plan_id,$owner AS module_key")->buildSql(false);
        }
        return Db::table(['(' . implode(' UNION ', $sources) . ')' => 'plan_refs'])->pk('plan_id'); // @phpstan-ignore peanut.rawDbQuery (Only instance-wide plan reference pairs from the fixed queries below.)
    }

    /** @return list<array{\think\db\Query,string}> */
    private function referenceSources(): array
    {
        $menus = Db::name('plan_menu')->alias('edge');
        $apis = Db::name('plan_api_entitlement')->alias('edge');
        $legacy = Db::name('plan_permission')->alias('edge')
            ->join('plan plan', 'plan.id = edge.plan_id')->where('plan.menu_selection_configured', 0)
            ->join('permission perm', 'perm.key = edge.permission_key');
        return [
            [(clone $menus)->join('system_menu menu', 'menu.id = edge.menu_id'), 'menu.module_key'],
            [(clone $menus)->join('menu_api_binding binding', 'binding.menu_id = edge.menu_id')
                ->join('system_api endpoint', 'endpoint.id = binding.api_id')
                ->where(static function ($query): void {
                    $query->where('binding.tenant_id', 0)->whereExists(static function ($license): void {
                        $license->name('tenant_license')->alias('assigned')
                            ->whereColumn('assigned.plan_id', 'edge.plan_id')->whereColumn('assigned.tenant_id', 'binding.tenant_id');
                    }, 'OR');
                }), 'endpoint.module_key'],
            [(clone $menus)->join('tenant_node_capability op', 'op.menu_id = edge.menu_id'), 'op.module_key'],
            [(clone $apis)->join('system_api endpoint', 'endpoint.id = edge.api_id'), 'endpoint.module_key'],
            [(clone $apis)->join('tenant_standalone_api standalone', 'standalone.api_id = edge.api_id')
                ->whereNotNull('standalone.required_module_key'), 'standalone.required_module_key'],
            [Db::name('plan_node_capability')->alias('edge')
                ->join('tenant_direct_operation op', 'op.capability_key = edge.capability_key'), 'op.module_key'],
            [(clone $legacy)->join('permission_api binding', 'binding.permission_id = perm.id')
                ->join('system_api endpoint', 'endpoint.id = binding.api_id'), 'endpoint.module_key'],
            [$legacy, 'perm.module_key'],
        ];
    }
}
