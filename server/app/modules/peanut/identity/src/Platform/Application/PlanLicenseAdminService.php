<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Platform\Application;

use DateTimeImmutable;
use DateTimeZone;
use PeanutAdmin\Kernel\Authorization\Application\AdminAccessException;
use PeanutAdmin\Kernel\Context\PlatformContext;
use PeanutAdmin\Kernel\Module\CompiledModuleRegistry;
use PeanutAdmin\Modules\Identity\Audit\AuditService;
use PeanutAdmin\Modules\Identity\Authorization\CorePermissionCatalog;
use PeanutAdmin\Modules\Identity\Authorization\LegacyPlanMenuEntitlements;
use PeanutAdmin\Modules\Identity\Authorization\TenantRoleNodeGrantStore;
use PeanutAdmin\Modules\Identity\Authorization\TenantRoleNodeAuthorization;
use PeanutAdmin\Modules\Identity\Authorization\TenantBaseLicense;
use PeanutAdmin\Modules\Identity\Authorization\TenantSystemRoles;
use PeanutAdmin\Modules\Identity\Persistence\Model\MemberRole;
use PeanutAdmin\Modules\Identity\Persistence\Model\Role;
use PeanutAdmin\Modules\Identity\Persistence\Model\TenantMember;
use PeanutAdmin\Modules\Identity\Module\TenantEntitlementService;
use PeanutAdmin\Modules\Identity\Platform\InstanceControlPlanePolicy;
use PeanutAdmin\Modules\Identity\Platform\Authorization\PlatformRoleDirectGrantStore;
use think\db\Raw;
use think\facade\Db;

/** Instance-local shared plans and independently dated tenant licenses. */
final readonly class PlanLicenseAdminService
{
    private const HOST_MENU_OWNERS = ['core', 'application', 'peanut.admin', 'instance.tenant'];
    private const NON_COMMERCIAL_MENU_KEYS = [
        TenantBaseLicense::WORKBENCH_NODE,
        TenantRoleNodeAuthorization::SUPER_ADMIN_RECOVERY_NODE,
    ];

    public function __construct(
        private CompiledModuleRegistry $registry,
        private TenantEntitlementService $entitlements,
        private AuditService $audit,
        private PlanDirectEntitlements $direct,
    ) {}

    public function plans(int $page, int $pageSize): array
    {
        if ($page < 1 || $pageSize < 1 || $pageSize > 100) {
            throw AdminAccessException::invalid('PLAN_PAGE_INVALID', 'Invalid pagination.');
        }
        $rows = Db::name('plan')
            ->order('id')->limit(($page - 1) * $pageSize, $pageSize)->select()->toArray();
        $count = (int) Db::name('plan')->count();
        if ($rows === []) {
            return ['lists' => [], 'count' => $count];
        }
        $ids = array_column($rows, 'id');
        $menuCounts = array_column(Db::name('plan_menu')->whereIn('plan_id', $ids)
            ->field('plan_id,COUNT(*) AS menu_count')->group('plan_id')->select()->toArray(), 'menu_count', 'plan_id');
        $plans = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $plans[] = self::planProjection($row)
                + ['menu_count' => (int) ($menuCounts[$id] ?? 0)];
        }
        return ['lists' => $plans, 'count' => $count];
    }

    public function savePlan(PlatformContext $actor, array $input, bool $create): array
    {
        $baseFields = $create ? ['code','name','change_reason'] : ['id','expected_revision','name','status','change_reason'];
        $this->fields($input, $baseFields);
        $name = $this->text($input['name'] ?? null, 160);
        $reason = $this->text($input['change_reason'] ?? null, 500);
        $code = $create ? $this->text($input['code'] ?? null, 64) : null;
        if ($create && preg_match('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D', $code) !== 1) {
            throw AdminAccessException::invalid('PLAN_CODE_INVALID', 'Invalid plan code.');
        }
        $status = $create ? 'active' : ($input['status'] ?? null);
        if (!in_array($status, ['active','inactive'], true)) {
            throw AdminAccessException::invalid('PLAN_STATUS_INVALID', 'Invalid plan status.');
        }
        $id = $create ? 0 : $this->integer($input['id'] ?? null);
        $expected = $create ? 0 : $this->integer($input['expected_revision'] ?? null);
        return Db::transaction(function () use ($actor, $name, $reason, $code, $status, $id, $expected, $create): array {
            $before = null;
            $now = $this->now();
            if (!$create) {
                $current = Db::name('plan')->where('id', $id)->lock(true)->find();
                if ($current === null) { throw AdminAccessException::notFound(); }
                if ((int) $current['revision'] !== $expected) { throw AdminAccessException::revisionMismatch(); }
                $before = $this->plan($id);
            } elseif (Db::name('plan')->where('code', $code)->lock(true)->find() !== null) {
                throw AdminAccessException::conflict('PLAN_CODE_CONFLICT', 'The plan code is already in use.');
            } else {
                $mode = $this->planCreateMode(true);
            }
            if ($create) {
                $plan = ['code' => $code,'name' => $name,'status' => $status,'revision' => 1,'menu_selection_configured' => 1,'created_at' => $now,'updated_at' => $now];
                if ($mode === 'direct') {
                    $plan['direct_entitlements_ready'] = 1;
                }
                $id = (int) Db::name('plan')->insertGetId($plan);
            } else {
                Db::name('plan')->where('id', $id)->update(['name' => $name,'status' => $status,'revision' => new Raw('revision + 1'),'updated_at' => $now]);
            }
            if (!$create) {
                Db::name('tenant')->whereIn('id', static function ($query) use ($id): void {
                    $query->name('tenant_license')->field('tenant_id')->where('plan_id', $id);
                })->inc('authorization_revision')->update(['updated_at' => $now]);
            }
            $after = $this->plan($id);
            $this->audit->platform($actor->operatorId,$actor->accountId,$actor->requestId,'plan.saved','platform.plan.manage',
                ['change_reason' => $reason], 'plan', (string) $id, $before, $after);
            return self::planProjection($after);
        });
    }

    public function menuEntitlements(int $planId): array
    {
        $plan = Db::name('plan')->where('id', $planId)->find() ?? throw AdminAccessException::notFound();
        return $this->menuEntitlementSnapshot($plan);
    }

    /** Read/lock the explicitly selected, already configured, single-test-tenant plan.
     * The host must run a confirmed write inside the same transaction as this check.
     */
    public function developmentTestPlan(int $planId, int $tenantId, string $code, bool $lock = false): array
    {
        $plan = Db::name('plan')->where('id', $planId)->lock($lock)->find();
        if ($plan === null || $code === '' || $plan['code'] !== $code || $plan['status'] !== 'active'
            || (int) ($plan['menu_selection_configured'] ?? 0) !== 1) {
            throw new AdminAccessException('DEV_GRANT_TARGET_DENIED', 403, 'A configured active test plan is required.');
        }
        $tenants = array_values(array_unique(array_map('intval',
            Db::name('tenant_license')->where('plan_id', $planId)->lock($lock)->column('tenant_id'))));
        if ($tenants !== [$tenantId]) {
            throw new AdminAccessException('DEV_GRANT_TARGET_DENIED', 403, 'The plan must belong exclusively to the test tenant.');
        }
        return $this->menuEntitlementSnapshot($plan, $lock);
    }

    public function saveMenuEntitlements(PlatformContext $actor, array $input): array
    {
        $this->fields($input, ['id', 'expected_revision', 'menu_ids', 'change_reason']);
        $planId = $this->integer($input['id'] ?? null);
        $revision = $this->integer($input['expected_revision'] ?? null);
        $reason = $this->text($input['change_reason'] ?? null, 500);
        $inputIds = $input['menu_ids'] ?? null;
        if (!is_array($inputIds) || !array_is_list($inputIds) || count($inputIds) > 2000) {
            throw AdminAccessException::invalid('PLAN_MENU_SELECTION_INVALID', 'A list of menu identities is required.');
        }
        $ids = array_values(array_unique(array_map(fn(mixed $id): int => $this->integer($id), $inputIds)));
        sort($ids, SORT_NUMERIC);

        return Db::transaction(function () use ($actor, $planId, $revision, $reason, $ids): array {
            $plan = Db::name('plan')->where('id', $planId)->lock(true)->find() ?? throw AdminAccessException::notFound();
            if ((int) $plan['revision'] !== $revision) {
                throw AdminAccessException::revisionMismatch();
            }
            $snapshot = $this->menuEntitlementSnapshot($plan, lock: true);
            $availableIds = array_column(array_filter($snapshot['menus'], static fn(array $menu): bool => $menu['assignable']), 'id');
            // Keep previously saved foundation edges compatible while keeping
            // them outside every new commercial selection.
            $retainedIds = $snapshot['menu_ids'] === [] ? [] : array_map('intval', Db::name('system_menu')
                ->where('scope', 'tenant')->where('module_key', 'core')->whereIn('id', $snapshot['menu_ids'])
                ->whereIn('key', self::NON_COMMERCIAL_MENU_KEYS)->column('id'));
            if (array_diff($ids, $availableIds, $retainedIds) !== []) {
                throw AdminAccessException::invalid('PLAN_MENU_SELECTION_INVALID', 'Select active and available tenant menu nodes.');
            }
            $ids = array_values(array_unique([...$ids, ...$retainedIds]));
            sort($ids, SORT_NUMERIC);
            if ((int) ($plan['menu_selection_configured'] ?? 0) === 1
                && $ids === $snapshot['menu_ids']) {
                return $snapshot;
            }
            Db::name('plan_menu')->where('plan_id', $planId)->delete();
            foreach (array_chunk($ids, 200) as $chunk) {
                Db::name('plan_menu')->insertAll(array_map(static fn(int $id): array => ['plan_id' => $planId, 'menu_id' => $id], $chunk));
            }
            $now = $this->now();
            Db::name('plan')->where('id', $planId)->inc('revision')
                ->update(['menu_selection_configured' => 1, 'updated_at' => $now]);
            Db::name('tenant')->whereIn('id', static function ($query) use ($planId): void {
                $query->name('tenant_license')->field('tenant_id')->where('plan_id', $planId);
            })->inc('authorization_revision')->update(['updated_at' => $now]);
            $this->audit->platform($actor->operatorId, $actor->accountId, $actor->requestId, 'plan.menus.replaced',
                'platform.plan.manage', ['change_reason' => $reason], 'plan', (string) $planId,
                ['menu_ids' => $snapshot['menu_ids']], ['menu_ids' => $ids]);
            $snapshot['revision'] = $revision + 1;
            $snapshot['menu_ids'] = $ids;
            $snapshot['menus'] = array_values(array_filter($snapshot['menus'],
                static fn(array $menu): bool => $menu['assignable'] || ($menu['fixed'] ?? false)));
            return $snapshot;
        });
    }

    private function menuEntitlementSnapshot(array $plan, bool $lock = false): array
    {
        $planId = (int) $plan['id'];
        $ids = array_map('intval', Db::name('plan_menu')->where('plan_id', $planId)->order('menu_id')->column('menu_id'));
        $includedOwners = array_fill_keys([...self::HOST_MENU_OWNERS, ...$this->entitlements->deployedModuleKeys($lock)], true);
        $catalog = Db::name('system_menu')->where('scope', 'tenant')->field('id,key,parent_key,name,type,module_key,status,is_disable,route_path')
            ->order('sort_order,id')->select();
        $menus = [];
        foreach ($catalog as $row) {
            $id = (int) $row['id'];
            $owner = $row['module_key'];
            $nonCommercial = $owner === 'core' && in_array($row['key'], self::NON_COMMERCIAL_MENU_KEYS, true);
            $fixed = $nonCommercial && $row['key'] === TenantBaseLicense::WORKBENCH_NODE;
            if ($nonCommercial && !$fixed) {
                continue;
            }
            $assignable = !$fixed && $row['status'] === 'active' && (int) $row['is_disable'] === 0
                && in_array($row['type'], ['group', 'page', 'action', 'operation', 'link'], true)
                && !in_array($row['route_path'], InstanceControlPlanePolicy::tenantAdminPaths(), true)
                && ($includedOwners[$owner] ?? false);
            if ($fixed || $assignable || in_array($id, $ids, true)) {
                $menus[] = [
                    'id' => $id, 'key' => $row['key'], 'parent_key' => $row['parent_key'], 'name' => $row['name'], 'type' => $row['type'],
                    'module_key' => $owner, 'assignable' => $assignable,
                ] + ($fixed ? ['fixed' => true] : []);
            }
        }
        return ['id' => $planId, 'revision' => (int) $plan['revision'], 'menu_ids' => $ids, 'menus' => $menus];
    }

    /** Paginate tenants first so overlapping terms never duplicate or displace tenants. */
    public function tenantLicenses(int $page, int $pageSize): array
    {
        if ($page < 1 || $pageSize < 1 || $pageSize > 100 || $page > intdiv(PHP_INT_MAX, $pageSize)) {
            throw AdminAccessException::invalid('PLAN_PAGE_INVALID', 'Invalid pagination.');
        }
        $tenants = Db::name('tenant')->field('id,display_name,code')
            ->order('id')->limit(($page - 1) * $pageSize, $pageSize)->select()->toArray();
        $rows = $tenants === [] ? [] : Db::name('tenant_license')->alias('license')
            ->join('plan plan', 'plan.id = license.plan_id')->whereIn('license.tenant_id', array_column($tenants, 'id'))
            ->field('license.*,plan.code AS plan_code,plan.name AS plan_name')->order('license.id', 'desc')->select()->toArray();
        $licenses = [];
        $openedAt = [];
        foreach ($rows as $row) {
            $tenantId = (int) $row['tenant_id'];
            $licenses[$tenantId][] = TenantEntitlementService::projectLicense($row);
            $openedAt[$tenantId] = min($openedAt[$tenantId] ?? $row['created_at'], $row['created_at']);
        }
        $items = [];
        foreach ($tenants as $tenant) {
            $id = (int) $tenant['id'];
            $items[] = [
                'tenant_id' => $id, 'tenant_name' => $tenant['display_name'], 'tenant_code' => $tenant['code'],
                'license_count' => count($licenses[$id] ?? []), 'license' => $this->displayLicense($licenses[$id] ?? []),
                'opened_at' => isset($openedAt[$id]) ? (new DateTimeImmutable($openedAt[$id], new DateTimeZone('UTC')))
                    ->format('Y-m-d\TH:i:s.v\Z') : null,
            ];
        }
        return ['lists' => $items, 'count' => (int) Db::name('tenant')->count()];
    }

    private function displayLicense(array $licenses): ?array
    {
        foreach ($licenses as $license) {
            if ($license['effective']) { return $license; }
        }
        return $licenses[0] ?? null;
    }

    public function tenantLicense(int $tenantId, bool $includeMenus = true): array
    {
        $source = Db::name('tenant')->where('id', $tenantId)->value('role_authorization_source');
        if ($source === null) {
            throw AdminAccessException::notFound();
        }
        $records = $this->entitlements->licenses($tenantId, fresh: true);
        $licenses = array_map(static function (array $license): array {
            unset($license['plan_revision'], $license['menu_selection_configured']);
            return $license;
        }, array_reverse($records));
        $data = [
            'tenant_id' => $tenantId, 'licenses' => $licenses, 'license' => $this->displayLicense($licenses),
        ];
        if (!$includeMenus) { return $data; }

        $planIds = array_unique(array_column($licenses, 'plan_id'));
        $byPlan = array_fill_keys($planIds, []);
        $granted = [];
        $oldPlans = $source === 'legacy' ? array_unique(array_column(array_filter($records,
            static fn(array $record): bool => !$record['menu_selection_configured']), 'plan_id')) : [];
        $explicitPlans = array_diff($planIds, $oldPlans);
        if ($explicitPlans !== []) {
            $edges = Db::name('plan_menu')->alias('edge')->join('system_menu menu', 'menu.id=edge.menu_id')
                ->where('menu.scope', 'tenant')->whereIn('edge.plan_id', $explicitPlans)
                ->field('edge.plan_id,edge.menu_id,menu.key')->order('edge.plan_id,edge.menu_id')->select();
            foreach ($edges as $edge) {
                $byPlan[(int) $edge['plan_id']][] = (int) $edge['menu_id'];
                $granted[$edge['key']] = true;
            }
        }
        if ($oldPlans !== []) {
            $legacy = new LegacyPlanMenuEntitlements($this->registry);
            $modules = $this->entitlements->deployedModuleKeys();
            foreach ($oldPlans as $id) {
                $rows = $legacy->unconfiguredPlanMenus($id, $modules);
                $byPlan[$id] = array_map('intval', array_column($rows, 'id'));
                foreach ($rows as $row) { $granted[$row['key']] = true; }
            }
        }
        $menus = [];
        if ($granted !== []) {
            $catalog = Db::name('system_menu')->where('scope', 'tenant')->field('id,key,parent_key,name')
                ->order('sort_order,id')->select()->toArray();
            $byKey = array_column($catalog, null, 'key');
            $included = [];
            foreach (array_keys($granted) as $key) {
                while (isset($byKey[$key]) && !isset($included[$key])) {
                    $included[$key] = true;
                    $key = $byKey[$key]['parent_key'];
                }
            }
            foreach ($catalog as $row) {
                if (isset($included[$row['key']])) { $menus[] = ['id' => (int) $row['id']] + $row; }
            }
        }
        $selections = [];
        foreach ($byPlan as $id => $ids) { $selections[] = ['plan_id' => $id, 'menu_ids' => $ids]; }
        return $data + ['menus' => $menus, 'plan_menu_ids' => $selections];
    }

    public function saveLicense(PlatformContext $actor, array $input): array
    {
        $this->fields($input, ['tenant_id','license_id','after_license_id','plan_id','status','effective_at','expires_at','expected_revision','change_reason']);
        $tenantId = $this->integer($input['tenant_id'] ?? null);
        $planId = $this->integer($input['plan_id'] ?? null);
        $expected = $this->integer($input['expected_revision'] ?? null, 0);
        $licenseId = isset($input['license_id']) ? $this->integer($input['license_id']) : null;
        $afterId = isset($input['after_license_id']) ? $this->integer($input['after_license_id'], 0) : 0;
        $status = $input['status'] ?? null;
        $reason = $this->text($input['change_reason'] ?? null, 500);
        if (!in_array($status, ['active','suspended'], true) || !array_key_exists('expires_at', $input)) {
            throw AdminAccessException::invalid('LICENSE_INPUT_INVALID', 'A valid status and expiry are required.');
        }
        $effective = $this->date($input['effective_at'] ?? null);
        $expires = $input['expires_at'] === null ? null : $this->date($input['expires_at']);
        if ($expires !== null && $expires <= $effective) { throw AdminAccessException::invalid('LICENSE_DATES_INVALID', 'Expiry must follow the effective time.'); }
        return Db::transaction(function () use ($actor,$tenantId,$planId,$expected,$licenseId,$afterId,$status,$reason,$effective,$expires): array {
            $plan = Db::name('plan')->where('id', $planId)->lock(true)->find();
            if ($plan === null) { throw AdminAccessException::notFound(); }
            $tenant = Db::name('tenant')->where('id', $tenantId)->lock(true)->find();
            if ($tenant === null) { throw AdminAccessException::notFound(); }
            $records = Db::name('tenant_license')->where('tenant_id', $tenantId);
            if ($licenseId !== null) {
                $current = $records->where('id', $licenseId)->lock(true)->find() ?? throw AdminAccessException::notFound();
            } elseif ($expected === 0) {
                $latestId = (int) $records->order('id', 'desc')->lock(true)->value('id');
                if ($latestId !== $afterId) { throw AdminAccessException::revisionMismatch(); }
                $current = null;
            } else {
                // Older clients can identify the target unambiguously only with one license.
                $existing = $records->limit(2)->lock(true)->select()->toArray();
                if (count($existing) !== 1) { throw AdminAccessException::revisionMismatch(); }
                $current = $existing[0];
            }
            if ((int) ($current['revision'] ?? 0) !== $expected) { throw AdminAccessException::revisionMismatch(); }
            if ($plan['status'] !== 'active' && ($current === null || (int) $current['plan_id'] !== $planId)) {
                throw AdminAccessException::conflict('PLAN_INACTIVE', 'The plan is closed to new assignments.');
            }
            $mode = $tenant['role_authorization_source'] ?? 'legacy';
            if ($mode === 'direct' && !PlanDirectEntitlements::ready($plan)) {
                throw AdminAccessException::conflict('PLAN_DIRECT_ENTITLEMENTS_NOT_READY', 'The selected plan has not been migrated to direct entitlements.');
            }
            if ($mode === 'legacy' && PlanDirectEntitlements::ready($plan)
                && ($current === null || (int) $current['plan_id'] !== $planId)) {
                throw AdminAccessException::conflict('LICENSE_TENANT_AUTHORIZATION_SOURCE_MISMATCH', 'Select a legacy plan for a legacy tenant.');
            }
            if ($mode === 'direct') {
                $selection = $this->direct->selections([$planId])[$planId];
                $this->direct->assertSelection($plan, $selection['api_ids'], $selection['capability_keys']);
            } else {
                $permissions = Db::name('plan_permission')->where('plan_id', $planId)->column('permission_key');
                $this->assertLegacySelection($permissions);
            }
            $before = $current === null ? null : $this->licenseProjection($tenantId, (int) $current['id']);
            $now = $this->now();
            $values = ['plan_id' => $planId,'status' => $status,'effective_at' => $effective,'expires_at' => $expires,'revision' => $expected + 1,'updated_at' => $now];
            if ($current === null) {
                $id = (int) Db::name('tenant_license')->insertGetId($values + ['tenant_id' => $tenantId, 'created_at' => $now]);
            } else {
                $id = (int) $current['id'];
                Db::name('tenant_license')->where('tenant_id', $tenantId)->where('id', $id)->update($values);
            }
            Db::name('tenant')->where('id', $tenantId)->update(['authorization_revision' => new Raw('authorization_revision + 1'),'updated_at' => $now]);
            $after = $this->licenseProjection($tenantId, $id);
            $this->audit->platform($actor->operatorId,$actor->accountId,$actor->requestId,'tenant.license.saved','platform.tenant.license.manage',
                ['tenant_id' => (string) $tenantId,'change_reason' => $reason], 'tenant-license', (string) $after['id'], $before, $after);
            return $this->tenantLicense($tenantId);
        });
    }

    private function licenseProjection(int $tenantId, int $id): array
    {
        $row = Db::name('tenant_license')->alias('license')->join('plan plan', 'plan.id=license.plan_id')
            ->where('license.tenant_id', $tenantId)->where('license.id', $id)
            ->field('license.*,plan.code AS plan_code,plan.name AS plan_name')->find() ?? throw AdminAccessException::notFound();
        return TenantEntitlementService::projectLicense($row);
    }

    /** Deployment-owner CLI maintenance; preserves the current license's state and term. */
    public function saveStandaloneEntitlements(array $input): array
    {
        $execution = app(\app\common\execution\CurrentExecutionContext::class);
        if (PHP_SAPI !== 'cli' || !$execution->current() instanceof \app\common\execution\InstanceExecutionContext
            || $execution->operation() !== 'console.identity:standalone-entitlements') {
            throw new \DomainException('STANDALONE_ENTITLEMENTS_ROOT_REQUIRED');
        }
        $this->fields($input, ['expected_plan_revision','expected_license_revision','api_ids','capability_keys','change_reason']);
        $apiIds = $this->keys($input['api_ids'] ?? null);
        $capabilityKeys = $this->keys($input['capability_keys'] ?? null);
        $expectedPlan = $this->integer($input['expected_plan_revision'] ?? null);
        $expectedLicense = $this->integer($input['expected_license_revision'] ?? null);
        $reason = $this->text($input['change_reason'] ?? null, 500);
        return Db::transaction(function () use ($execution,$expectedPlan,$expectedLicense,$apiIds,$capabilityKeys,$reason): array {
            $plan = Db::name('plan')->where('code','application-default')->lock(true)->find();
            $tenant = Db::name('tenant')->where('code','default')->lock(true)->find();
            if ($plan === null || $tenant === null || $plan['status'] !== 'active' || $tenant['status'] !== 'active') {
                throw AdminAccessException::conflict('STANDALONE_ENTITLEMENTS_DEFAULT_REQUIRED','The active default tenant and application-default plan are required.');
            }
            $planId = (int) $plan['id'];
            $tenantId = (int) $tenant['id'];
            $licenses = Db::name('tenant_license')->where('tenant_id',$tenantId)->where('plan_id',$planId)->limit(2)->lock(true)->select()->toArray(); // @phpstan-ignore peanut.rawDbQuery (Standalone changes lock the default tenant's license.)
            $license = count($licenses) === 1 ? $licenses[0] : null;
            if ($license === null || (int) $license['plan_id'] !== $planId
                || Db::name('tenant_license')->where('plan_id',$planId)->where('tenant_id','<>',$tenantId)->lock(true)->find() !== null) { // @phpstan-ignore peanut.rawDbQuery (The platform-side exclusivity check intentionally searches for another tenant on the same plan and blocks changes.)
                throw AdminAccessException::conflict('STANDALONE_ENTITLEMENTS_LICENSE_REQUIRED','The default plan must belong only to the existing default tenant license.');
            }
            if ((int) $plan['revision'] !== $expectedPlan || (int) $license['revision'] !== $expectedLicense) {
                throw AdminAccessException::revisionMismatch();
            }
            if ($tenant['role_authorization_source'] !== 'direct' || !PlanDirectEntitlements::ready($plan)) {
                throw AdminAccessException::conflict('PLAN_DIRECT_ENTITLEMENTS_NOT_READY', 'The default plan has not been migrated to direct entitlements.');
            }
            $this->direct->assertSelection($plan, $apiIds, $capabilityKeys, lock: true);
            $before = ['plan'=>$this->plan($planId),'license'=>$this->licenseProjection($tenantId, (int) $license['id'])];
            $now = $this->now();
            $this->direct->replace($planId, $apiIds, $capabilityKeys);
            Db::name('plan')->where('id',$planId)->update(['revision'=>new Raw('revision + 1'),'updated_at'=>$now]);
            Db::name('tenant_license')->where('tenant_id',$tenantId)->where('id',$license['id'])->update(['revision'=>new Raw('revision + 1'),'updated_at'=>$now]); // @phpstan-ignore peanut.rawDbQuery (Standalone license revision increments only for the locked default tenant.)
            Db::name('tenant')->where('id',$tenantId)->update(['authorization_revision'=>new Raw('authorization_revision + 1'),'updated_at'=>$now]);
            $after = ['plan'=>$this->plan($planId),'license'=>$this->licenseProjection($tenantId, (int) $license['id'])];
            $uid = posix_geteuid();
            $this->audit->appendPlatformEvent(
                eventType: 'standalone.entitlements.saved', action: 'identity.standalone.entitlements.manage', outcome: 'success',
                reasonCode: null, operatorId: null, accountId: null, targetType: 'tenant-license', targetId: (string) $license['id'],
                requestId: $execution->requestId(), operationId: null, ipAddress: null, userAgentHash: null,
                beforeJson: json_encode($before,JSON_THROW_ON_ERROR), afterJson: json_encode($after,JSON_THROW_ON_ERROR),
                metadataJson: json_encode(['tenant_id'=>$tenantId,'change_reason'=>$reason,'actor'=>[
                    'kind'=>'local-cli','uid'=>$uid,'username'=>posix_getpwuid($uid)['name'],
                    'actor_key'=>$execution->instance()->actorKey,'host'=>$execution->instance()->host,
                ]],JSON_THROW_ON_ERROR),
            );
            return ['tenant_id'=>$tenantId] + $after;
        });
    }

    /** Trusted fresh installation. New plans start with no commercial menu or API grants. */
    public function initializeInstallation(string $tenantCode): array
    {
        $tenantId = (int) Db::name('tenant')->where('code', $tenantCode)->value('id');
        if ($tenantId < 1) { throw new \RuntimeException('INSTALL_TENANT_MISSING'); }
        return $this->initializeTenant($tenantId);
    }

    private function initializeTenant(int $tenantId): array
    {
        return Db::transaction(function () use ($tenantId): array {
            $this->assertDirectPlanSchema();
            $plan = Db::name('plan')->where('code','application-default')->lock(true)->find();
            $now = $this->now();
            if ($plan === null) {
                $planId = (int) Db::name('plan')->insertGetId([
                    'code' => 'application-default', 'name' => 'Application default', 'status' => 'active',
                    'revision' => 1, 'menu_selection_configured' => 1, 'direct_entitlements_ready' => 1, 'created_at' => $now, 'updated_at' => $now,
                ]);
            } elseif (PlanDirectEntitlements::ready($plan)) {
                $planId = (int) $plan['id'];
            } else {
                throw AdminAccessException::conflict('PLAN_DIRECT_ENTITLEMENTS_NOT_READY', 'An existing default plan requires explicit adoption.');
            }

            $tenant = Db::name('tenant')->where('id', $tenantId)->lock(true)->find() ?? throw AdminAccessException::notFound();
            if (!array_key_exists('role_authorization_source', $tenant)) {
                throw AdminAccessException::conflict('TENANT_DIRECT_SCHEMA_NOT_READY', 'Install direct tenant authorization before tenant initialization.');
            }
            $license = Db::name('tenant_license')->where('tenant_id', $tenantId)->lock(true)->find(); // @phpstan-ignore peanut.rawDbQuery (Fresh installation locks this tenant's license slot.)
            if ($license === null) {
                Db::name('tenant_license')->insert(['tenant_id'=>$tenantId,'plan_id'=>$planId,'status'=>'active','effective_at'=>$now,'expires_at'=>null,'revision'=>1,'created_at'=>$now,'updated_at'=>$now]); // @phpstan-ignore peanut.rawDbQuery (Provisioning inserts the license with the newly created tenant ID.)
            } elseif ((int) $license['plan_id'] !== $planId) {
                throw AdminAccessException::conflict('INSTALL_TENANT_LICENSE_CONFLICT', 'The fresh tenant already has a different plan.');
            }
            if ($tenant['role_authorization_source'] === 'legacy') {
                $roles = Role::withoutGlobalScope()->where('tenant_id', $tenantId)->lock(true)->select()->toArray();
                $permittedRoles = [TenantSystemRoles::OWNER, ...array_keys(TenantSystemRoles::DEFINITIONS)];
                foreach ($roles as $role) {
                    if (!in_array($role['key'], $permittedRoles, true) || (int) $role['is_builtin'] !== 1) {
                        throw AdminAccessException::conflict('INSTALL_TENANT_OWNER_UNAVAILABLE', 'Fresh installation can only initialize built-in roles.');
                    }
                }
                $ownerRoleId = TenantSystemRoles::id($tenantId, TenantSystemRoles::OWNER);
                $ownerMembers = MemberRole::alias('assignment')
                    ->join('tenant_member member', 'member.id = assignment.tenant_member_id AND member.tenant_id = assignment.tenant_id')
                    ->where('assignment.tenant_id', $tenantId)->where('member.status', 'active')
                    ->where('assignment.role_id', $ownerRoleId)->lock(true)->column('member.id');
                if (count($ownerMembers) !== 1) {
                    throw AdminAccessException::conflict('INSTALL_TENANT_OWNER_UNAVAILABLE', 'Fresh installation requires exactly one initialized tenant owner.');
                }
                app(TenantRoleNodeGrantStore::class)->initialize($tenantId, $ownerRoleId);
                $systemRoles = TenantSystemRoles::createForNewTenant($tenantId, $now);
                $ownerMemberId = (int) $ownerMembers[0];
                TenantSystemRoles::assign($tenantId, $ownerMemberId, $systemRoles[TenantSystemRoles::SUPER_ADMIN], $now);
                TenantMember::withoutGlobalScope()->where('tenant_id', $tenantId)->where('id', $ownerMemberId)
                    ->update(['authorization_revision' => new Raw('authorization_revision + 1'), 'updated_at' => $now]);
                Db::name('tenant')->where('id', $tenantId)->inc('authorization_revision')
                    ->update(['role_authorization_source' => 'direct', 'updated_at' => $now]);
            }
            return $this->tenantLicense($tenantId);
        });
    }

    private function planCreateMode(bool $lock = false): string
    {
        $mode = app(PlatformRoleDirectGrantStore::class)->source($lock);
        if ($mode === 'direct') {
            $this->assertDirectPlanSchema();
        }
        return $mode;
    }

    private function assertDirectPlanSchema(): void
    {
        if (!in_array('direct_entitlements_ready', Db::name('plan')->getTableFields(), true)) {
            throw AdminAccessException::conflict('PLAN_DIRECT_ENTITLEMENTS_NOT_READY', 'The instance has not installed direct plan entitlements.');
        }
    }

    private function assertLegacySelection(array $permissions): void
    {
        $owners = [...self::HOST_MENU_OWNERS, ...$this->entitlements->deployedModuleKeys()];
        $rows = Db::name('permission')->whereIn('key',$permissions)->where('status','active')->whereNotLike('key','platform.%')->select()->toArray();
        if (count($rows) !== count($permissions)) { throw AdminAccessException::invalid('PLAN_PERMISSION_INVALID','Select active tenant permissions.'); }
        if (array_diff(array_column($rows, 'module_key'), $owners) !== []) {
            throw AdminAccessException::invalid('PLAN_PERMISSION_INVALID', 'Select permissions from deployed tenant modules.');
        }
        $apiRows = Db::name('permission_api')->alias('binding')->join('permission permission','permission.id=binding.permission_id')
            ->join('system_api api','api.id=binding.api_id')->whereIn('permission.key',$permissions)->where('api.status','active')
            ->field('api.module_key,api.audience,api.prerequisite_permission_keys')->select()->toArray();
        foreach ($apiRows as $api) {
            if ($api['audience'] !== 'tenant' || !in_array($api['module_key'], $owners, true)) {
                throw AdminAccessException::invalid('PLAN_API_MODULE_REQUIRED','The bound API must belong to a deployed tenant module.');
            }
            if (array_diff(json_decode($api['prerequisite_permission_keys'],true,32,JSON_THROW_ON_ERROR), [...$permissions,...CorePermissionCatalog::TENANT]) !== []) {
                throw AdminAccessException::invalid('PLAN_PREREQUISITE_REQUIRED','Include all API prerequisite permissions.');
            }
        }
    }

    private function plan(int $id): array
    {
        $row = Db::name('plan')->where('id',$id)->find() ?? throw AdminAccessException::notFound();
        $projection = self::planProjection($row);
        if (PlanDirectEntitlements::ready($row)) {
            return $projection + ['entitlement_mode' => 'direct'] + $this->direct->selections([$id])[$id];
        }
        return $projection + ['entitlement_mode' => 'legacy',
            'permission_keys' => Db::name('plan_permission')->where('plan_id', $id)->order('permission_key')->column('permission_key')];
    }

    private static function planProjection(array $row): array
    {
        return ['id' => (int) $row['id'], 'code' => $row['code'], 'name' => $row['name'],
            'status' => $row['status'], 'revision' => (int) $row['revision']];
    }

    private function fields(array $input,array $allowed): void
    {
        if (array_diff(array_keys($input),$allowed) !== []) { throw AdminAccessException::invalid('PLAN_INPUT_INVALID','Unknown input fields.'); }
    }
    private function integer(mixed $value,int $minimum=1): int
    {
        if ((!is_int($value) && !is_string($value)) || filter_var($value,FILTER_VALIDATE_INT) === false || (int)$value < $minimum) { throw AdminAccessException::invalid('PLAN_INPUT_INVALID','An integer identity or revision is required.'); }
        return (int)$value;
    }
    private function text(mixed $value,int $maximum): string
    {
        if (!is_string($value) || trim($value)==='' || mb_strlen(trim($value))>$maximum) { throw AdminAccessException::invalid('PLAN_INPUT_INVALID','A valid text value is required.'); }
        return trim($value);
    }
    private function keys(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value)>2000) { throw AdminAccessException::invalid('PLAN_INPUT_INVALID','A list of explicit keys is required.'); }
        foreach ($value as $key) { if (!is_string($key) || $key==='' || strlen($key)>160 || trim($key)!==$key) { throw AdminAccessException::invalid('PLAN_INPUT_INVALID','Invalid selection key.'); } }
        $keys=array_values(array_unique($value)); sort($keys,SORT_STRING); return $keys;
    }
    private function date(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?Z$/D',$value)!==1) { throw AdminAccessException::invalid('LICENSE_DATES_INVALID','A UTC timestamp ending in Z is required.'); }
        try { $date=new DateTimeImmutable($value); } catch (\Exception) { throw AdminAccessException::invalid('LICENSE_DATES_INVALID','Invalid timestamp.'); }
        if (DateTimeImmutable::getLastErrors() !== false) { throw AdminAccessException::invalid('LICENSE_DATES_INVALID','Invalid timestamp.'); }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
    private function now(): string { return (new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v'); }
}
