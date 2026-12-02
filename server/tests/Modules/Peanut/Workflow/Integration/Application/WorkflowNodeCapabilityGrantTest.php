<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Workflow\Tests\Integration\Application;

use app\common\module\ModuleMigrationRun;
use app\platform\infrastructure\module\ModuleCatalogApplier;
use PeanutAdmin\DataPermission\Exception\DataAuthorizationException;
use PeanutAdmin\Kernel\Auth\{TenantContext, ValidatedTenantSession};
use PeanutAdmin\Kernel\Authorization\TenantAuthorizationEvaluator;
use PeanutAdmin\Kernel\Context\{AuthorizationDecision, AuthorizedOperationContext, RequestedTargetSet};
use PeanutAdmin\Kernel\Idempotency\IdempotencyService;
use PeanutAdmin\Kernel\Module\{CompiledModuleRegistry, ModuleAvailability};
use PeanutAdmin\Modules\Identity\Audit\AuditService;
use PeanutAdmin\Modules\Identity\Authorization\{CatalogLifecycleService, TenantRoleNodeAuthorization, TenantRoleNodeGrantStore};
use PeanutAdmin\Modules\Identity\Contract\WorkflowOrganizationQuery;
use PeanutAdmin\Modules\Workflow\Adapter\WorkflowScenarioProvider;
use PeanutAdmin\Modules\Workflow\Application\{WorkflowCommandTransaction, WorkflowDefinitionService, WorkflowDefinitionValidator, WorkflowException, WorkflowLifecycleQueries, WorkflowQueries};
use PeanutAdmin\Modules\Workflow\Integration\{IdentityWorkflowAssignmentResolver, ScenarioWorkflowAuthorizationResolver, WorkflowScenarioAccess, WorkflowScenarioRegistry};
use PeanutAdmin\Modules\Workflow\Tests\Unit\Definition\WorkflowGraphTest;
use PHPUnit\Framework\TestCase;
use think\facade\Db;

require_once __DIR__ . '/WorkflowRuntimeTest.php';

final class WorkflowNodeCapabilityGrantTest extends TestCase
{
    use WorkflowMysqlFixture;

    private const TENANT = 4101;
    private const OWNER = 4111;
    private const REVIEWER = 4112;
    private const OTHER = 4113;
    private const CAPABILITIES = [
        'runtime.start' => 'instance.start', 'runtime' => 'instance.read',
        'runtime.decision' => 'task.decide', 'runtime.withdraw' => 'instance.withdraw',
    ];
    private array $nodeIds = [];
    private array $roleIds = [];
    private int $plan;

    protected function setUp(): void
    {
        $server = dirname(__DIR__, 6);
        self::assertSame('true', getenv('GITHUB_ACTIONS'), 'Requires the isolated GitHub Actions job.');
        self::assertSame('ci-fresh', getenv('PHP_ENV_NAME'));
        self::assertSame($server . '/.env.ci-fresh', getenv('PEANUT_SERVER_ENV_FILE'));
        require_once $server . '/database/install.php';
        $app = \ensureThinkPhpApplication($server);
        // ThinkPHP initialization installs console handlers. Keep PHPUnit's handlers for this test.
        restore_error_handler();
        restore_exception_handler();
        $connection = Db::connect();
        self::assertSame('pa_', $connection->getConfig('prefix'));
        self::assertSame('mysql', $connection->getConfig('type'));
        self::assertSame('127.0.0.1', $connection->getConfig('hostname'));
        self::assertSame('peanut_identity_migration_fresh', $connection->getConfig('database'));
        $database = $connection->query('SELECT DATABASE() AS db, VERSION() AS version', [], true)[0];
        self::assertSame('peanut_identity_migration_fresh', $database['db']);
        self::assertStringStartsWith('8.4.', $database['version']);
        $this->registry = $app->make(CompiledModuleRegistry::class);
        $workflow = ['peanut.workflow' => $this->registry->requireManifest('peanut.workflow')];
        $migration = new ModuleMigrationRun(ModuleMigrationRun::sources($workflow, $server));
        $migration->setApp($app);
        self::assertSame(0, $migration->run(new \think\console\Input([]), new \think\console\Output('buffer')));
        $lifecycle = $app->make(CatalogLifecycleService::class);
        $now = gmdate('Y-m-d H:i:s');
        $lifecycle->beginPackageDeployment($workflow, false, $now);
        $app->make(ModuleCatalogApplier::class)->apply($this->registry, ['peanut.workflow'], false);
        $lifecycle->activatePackageDeployment($workflow, false, $now, false);
        $this->seedActors($now);
        $this->configureWorkflow();
    }

    /** This job owns the already installed schema and its lifecycle. */
    protected function tearDown(): void {}

    protected function context(string $operation = 'read', int $tenant = self::TENANT, int $member = self::OWNER): AuthorizedOperationContext
    {
        $session = new ValidatedTenantSession($member, self::sessionKey($member), $tenant, $member + 100, $member,
            'admin-web', new \DateTimeImmutable(), 1, 1);
        $actor = TenantContext::fromValidatedSession($session, 'workflow-grant-test');
        return AuthorizedOperationContext::fromDecision(AuthorizationDecision::allow($actor, 'peanut.workflow.definition',
            $operation, [], hash('sha256', 'workflow-grant-' . $operation)));
    }

    private static function sessionKey(int $member): string
    {
        return sprintf('01J%023d', $member);
    }

    private function seedActors(string $now): void
    {
        $dates = ['created_at' => $now, 'updated_at' => $now];
        foreach ([self::TENANT, self::TENANT + 1] as $id) {
            Db::name('tenant')->insert(['id' => $id, 'code' => "workflow-$id", 'name' => 'Workflow', 'display_name' => 'Workflow',
                'status' => 'active', 'role_authorization_source' => 'direct'] + $dates);
        }
        $this->plan = (int) Db::name('plan')->insertGetId(['code' => 'workflow-evidence', 'name' => 'Workflow', 'menu_selection_configured' => 1,
            'direct_entitlements_ready' => 1] + $dates);
        Db::name('tenant_license')->insert(['tenant_id' => self::TENANT, 'plan_id' => $this->plan, 'effective_at' => $now] + $dates);
        foreach ([self::OWNER => 'initiating-member', self::REVIEWER => 'reviewer', self::OTHER => 'other-member'] as $member => $key) {
            Db::name('account')->insert(['id' => 100 + $member, 'display_name' => $key] + $dates);
            Db::name('tenant_member')->insert(['id' => $member, 'account_id' => 100 + $member,
                'tenant_id' => self::TENANT, 'display_name' => $key, 'status' => 'active'] + $dates);
            $expiry = gmdate('Y-m-d H:i:s', time() + 86400);
            Db::name('tenant_session')->insert(['id' => $member, 'session_key' => self::sessionKey($member),
                'tenant_id' => self::TENANT, 'account_id' => $member + 100, 'tenant_member_id' => $member,
                'client_key' => 'admin-web', 'account_security_revision' => 1, 'tenant_security_revision' => 1,
                'member_security_revision' => 1, 'issued_at' => $now, 'last_seen_at' => $now,
                'idle_expires_at' => $expiry, 'absolute_expires_at' => $expiry] + $dates);
            $role = (int) Db::name('role')->insertGetId(['tenant_id' => self::TENANT, 'key' => $key, 'name' => $key] + $dates);
            (new TenantRoleNodeGrantStore())->initialize(self::TENANT, $role);
            Db::name('member_role')->insert(['tenant_id' => self::TENANT, 'tenant_member_id' => $member, 'role_id' => $role, 'assigned_at' => $now]);
            $this->roleIds[$member] = $role;
        }
        // The synthetic business owner supplies its graph-edge grants independently of the Workflow module.
        foreach (['subject.item.submit', 'subject.item.approve'] as $key) {
            Db::name('tenant_direct_operation')->insert(['capability_key' => $key, 'module_key' => 'application', 'is_core' => 0]);
            Db::name('plan_node_capability')->insert(['plan_id' => $this->plan, 'capability_key' => $key]);
        }
        Db::name('tenant_role_operation')->insert(['tenant_id' => self::TENANT, 'role_id' => $this->roleIds[self::OWNER], 'capability_key' => 'subject.item.submit']);
        Db::execute('CREATE TEMPORARY TABLE fixture_workflow_subject (tenant_id BIGINT, subject_key VARCHAR(128), PRIMARY KEY (tenant_id,subject_key))');
        foreach (['subject-1', 'withdrawal'] as $subject) {
            Db::table('fixture_workflow_subject')->insert(['tenant_id' => self::TENANT, 'subject_key' => $subject]);
        }
        foreach (self::CAPABILITIES as $node => $capability) {
            $row = Db::name('system_menu')->where(['module_key' => 'peanut.workflow', 'key' => 'peanut.workflow.' . $node, 'scope' => 'tenant'])->find();
            self::assertNotNull($row, $node);
            self::assertSame(0, (int) $row['default_member']);
            self::assertSame(['peanut.workflow.' . $capability], Db::name('tenant_node_capability')->where('menu_id', $row['id'])->column('capability_key'));
            $this->nodeIds[$capability] = (int) $row['id'];
        }
    }

    private function configureWorkflow(): void
    {
        $this->availability = app(ModuleAvailability::class);
        $this->lifecycle = new WorkflowLifecycleQueries($this->availability);
        $this->scenarios = $this->createStub(WorkflowScenarioProvider::class);
        $this->scenarios->method('scenario')->willReturn(WorkflowCapabilityCompositionTest::metadata());
        $this->scenarios->method('prepareSubjectSnapshot')->willReturn(new \stdClass());
        $this->scenarios->method('snapshot')->willReturnCallback(static fn($context, $type, $subject, $revision) =>
            ['revision_key' => $revision, 'sha256' => hash('sha256', $revision), 'fields' => [], 'reference' => []]);
        $this->scenarios->method('validateCompletion')->willReturn([]);
        $permissions = app(TenantAuthorizationEvaluator::class);
        $access = $this->createStub(WorkflowScenarioAccess::class);
        $access->method('authorize')->willReturnCallback(static function ($basis, $resource, $operation, $keys, $subject) use ($permissions) {
            $actor = $basis->tenantContext;
            if (in_array(false, $permissions->allowsMany($actor, $keys), true)) {
                throw new DataAuthorizationException('AUTHZ_PERMISSION_DENIED', 'Missing a current graph or workflow grant.');
            }
            if (Db::table('fixture_workflow_subject')->where(['tenant_id' => $actor->tenantId, 'subject_key' => $subject])->find() === null) {
                throw WorkflowException::subjectNotFound();
            }
            return AuthorizedOperationContext::fromDecision(AuthorizationDecision::allow($actor, $resource, $operation,
                [new RequestedTargetSet($resource, [$subject])], $basis->authorizationBasisDigest));
        });
        $scenes = new WorkflowScenarioRegistry();
        $scenes->register('module.sample', 'approval', 'subject.item', $this->scenarios, $access);
        $this->authorization = new ScenarioWorkflowAuthorizationResolver($scenes);
        $this->assignments = new IdentityWorkflowAssignmentResolver(app(WorkflowOrganizationQuery::class), $this->scenarios);
        $this->transactions = new WorkflowCommandTransaction(new IdempotencyService(), $this->lifecycle);
        $this->queries = new WorkflowQueries($this->authorization, $this->assignments, $this->lifecycle, $this->scenarios);
        $this->definitions = new WorkflowDefinitionService($this->transactions, $this->scenarios, $this->assignments,
            new AuditService(), $this->lifecycle, new WorkflowDefinitionValidator($this->scenarios, null, $this->availability), $this->authorization);
        $this->commands = $this->makeCommands();
    }

    private function selectFor(int $member, string ...$capabilities): void
    {
        (new TenantRoleNodeGrantStore())->replace(self::TENANT, $this->roleIds[$member], array_map(fn($key) => $this->nodeIds[$key], $capabilities));
    }

    private function deny(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail("Expected $code");
        } catch (WorkflowException|DataAuthorizationException $error) {
            self::assertSame($code, $error->errorCode);
        }
    }

    public function testRolePlanSubjectAndAssigneeConstrainFourIndependentOperations(): void
    {
        $iam = app(TenantRoleNodeAuthorization::class);
        $keys = array_map(static fn($key) => 'peanut.workflow.' . $key, array_values(self::CAPABILITIES));
        $actor = $this->context()->tenantContext;
        self::assertSame([], $iam->grantedOperations($actor, $keys));
        $this->selectFor(self::OWNER, ...array_values(self::CAPABILITIES));
        self::assertSame([], $iam->grantedOperations($actor, $keys));
        $this->selectFor(self::OWNER);
        foreach ($this->nodeIds as $node) {
            Db::name('plan_menu')->insert(['plan_id' => $this->plan, 'menu_id' => $node]);
        }
        self::assertSame([], $iam->grantedOperations($actor, $keys));
        $graph = WorkflowGraphTest::validGraph(true);
        $graph['nodes'] = array_values(array_filter($graph['nodes'], static fn($node) => $node['key'] !== 'action'));
        $graph['transitions'] = array_values(array_filter($graph['transitions'], static fn($edge) => $edge['key'] !== 'finish'));
        $graph['transitions'][1]['to'] = 'done';
        $graph['nodes'][1]['config']['opinion_required'] = true;
        $this->publish($graph);

        $this->deny(fn() => $this->start(), 'AUTHZ_PERMISSION_DENIED');
        $this->selectFor(self::OWNER, 'instance.start');
        self::assertSame(['peanut.workflow.instance.start'], $iam->grantedOperations($actor, $keys));
        // The write returns the same subject-scoped instance detail inside its transaction.
        $this->deny(fn() => $this->start(), 'WORKFLOW_SUBJECT_NOT_FOUND');
        self::assertSame(0, Db::name('workflow_instance')->where('tenant_id', self::TENANT)->count());
        $this->selectFor(self::OWNER, 'instance.start', 'instance.read');
        $instance = $this->start();
        $id = $instance['instance_key'];
        $reviewer = $this->context(member: self::REVIEWER);
        $this->selectFor(self::REVIEWER, 'instance.read', 'task.decide');
        self::assertSame($id, $this->queries->instance($reviewer, $id)['instance_key']);
        [$item, $request] = $this->request($instance, 'approve', self::REVIEWER);
        $request['comment'] = 'Independently reviewed';
        $decide = fn($basis) => $this->commands->decide($basis, $item, $request, 'fixture-native-decision');
        $this->deny(fn() => $decide($reviewer), 'AUTHZ_PERMISSION_DENIED');
        foreach ([self::OWNER, self::REVIEWER, self::OTHER] as $member) {
            Db::name('tenant_role_operation')->insert(['tenant_id' => self::TENANT, 'role_id' => $this->roleIds[$member], 'capability_key' => 'subject.item.approve']);
        }
        $this->selectFor(self::OWNER, 'instance.start', 'instance.read', 'task.decide');
        $this->selectFor(self::OTHER, 'task.decide');
        $this->deny(fn() => $decide($this->context()), 'WORKFLOW_ASSIGNMENT_DENIED');
        $this->deny(fn() => $decide($this->context(member: self::OTHER)), 'WORKFLOW_ASSIGNMENT_DENIED');
        $this->selectFor(self::REVIEWER, 'instance.read');
        $this->deny(fn() => $decide($reviewer), 'AUTHZ_PERMISSION_DENIED');
        $this->selectFor(self::REVIEWER, 'instance.read', 'task.decide');
        $stale = ['expected_task_revision' => $request['expected_task_revision'] + 1] + $request;
        $this->deny(fn() => $this->commands->decide($reviewer, $item, $stale, 'fixture-stale-decision'), 'WORKFLOW_INSTANCE_CONFLICT');
        self::assertSame('completed', $decide($reviewer)['status']);

        $pending = $this->start('withdrawal', 'fixture-second-instance');
        $withdraw = fn($basis, $revision) => $this->commands->withdraw($basis, $pending['instance_key'],
            ['expected_revision' => $revision, 'comment' => 'Withdraw draft'], 'fixture-withdraw');
        $revision = $pending['revision'];
        $this->deny(fn() => $withdraw($this->context(), $revision), 'AUTHZ_PERMISSION_DENIED');
        $this->selectFor(self::REVIEWER, 'instance.withdraw');
        $this->deny(fn() => $withdraw($reviewer, $revision), 'WORKFLOW_ASSIGNMENT_DENIED');
        $this->selectFor(self::OWNER, 'instance.read', 'instance.withdraw');
        $this->deny(fn() => $withdraw($this->context(), $revision + 1), 'WORKFLOW_INSTANCE_CONFLICT');
        Db::table('fixture_workflow_subject')->where('subject_key', 'withdrawal')->update(['tenant_id' => self::TENANT + 1]);
        $this->deny(fn() => $withdraw($this->context(), $revision), 'WORKFLOW_SUBJECT_NOT_FOUND');
        Db::table('fixture_workflow_subject')->where('subject_key', 'withdrawal')->update(['tenant_id' => self::TENANT]);
        Db::name('plan_menu')->where(['plan_id' => $this->plan, 'menu_id' => $this->nodeIds['instance.withdraw']])->delete();
        $this->deny(fn() => $withdraw($this->context(), $revision), 'AUTHZ_PERMISSION_DENIED');
        Db::name('plan_menu')->insert(['plan_id' => $this->plan, 'menu_id' => $this->nodeIds['instance.withdraw']]);
        self::assertSame('cancelled', $withdraw($this->context(), $revision)['status']);
    }
}
