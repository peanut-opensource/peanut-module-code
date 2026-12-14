<?php

declare(strict_types=1);

use app\api\middleware\CheckTokenMiddleware;
use app\api\middleware\PublicTenantModuleMiddleware;
use app\common\contract\authorization\ConsumerMemberAccessPolicy;
use app\common\contract\authorization\ConsumerTenantAccessPolicy;
use app\common\execution\CurrentExecutionContext;
use app\common\execution\ExecutionContextStore;
use app\common\http\ApiProblem;
use app\common\infrastructure\member\MemberApiTenantContextResolver;
use app\common\infrastructure\module\ModuleExecutionBoundary;
use app\common\services\authorization\AllowActiveTenantConsumerPolicy;
use app\common\services\authorization\AllowAuthenticatedMemberPolicy;
use PeanutAdmin\Kernel\Context\AuthenticatedMemberContext;
use PeanutAdmin\Kernel\Context\TenantSystemContext;
use PeanutAdmin\Kernel\Module\ModuleInstallationRecord;
use PeanutAdmin\Kernel\Module\ModuleRuntimeRepository;
use PeanutAdmin\Kernel\Tenancy\TenantEntryBindingResolver;
use PeanutAdmin\Modules\Identity\Contract\AdminDirectoryQuery;
use PeanutAdmin\Modules\Member\Contract\Dto\MemberIdentitySnapshot;
use PeanutAdmin\Modules\Member\Contract\MemberAccessTokens;
use PeanutAdmin\Modules\Member\Contract\MemberQueries;
use PeanutAdmin\Modules\Member\Contract\MemberSubjectLookup;
use PeanutAdmin\Modules\File\Contract\FileReferences;
use PeanutAdmin\Modules\Integration\Contract\ExternalTenantBinding;
use PeanutAdmin\Modules\Integration\Contract\ExternalTenantResolution;
use PeanutAdmin\Modules\Integration\Contract\ExternalTenantResolutionService;
use PeanutAdmin\Modules\OAuth\Contract\OAuthCallbackLocator;
use PeanutAdmin\Modules\OAuth\Contract\OAuthCommands;
use PeanutAdmin\Modules\OAuth\Service\OAuthEntryService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Support/ThinkPhpTestConnection.php';

final class ConsumerAccessPolicyTest extends TestCase
{
    private ExecutionContextStore $store;
    private CurrentExecutionContext $current;
    private AdminDirectoryQuery $tenants;

    protected function setUp(): void
    {
        new think\App(sys_get_temp_dir());
        $pdo = new PDO('sqlite::memory:');
        ThinkPhpTestConnection::fromPdo($pdo);
        $pdo->exec("CREATE TABLE pa_tenant (id INTEGER PRIMARY KEY, status TEXT)");
        $pdo->exec("INSERT INTO pa_tenant VALUES (7,'active')");
        $this->store = new ExecutionContextStore();
        $this->current = new CurrentExecutionContext($this->store);
        $this->tenants = new AdminDirectoryQuery($this->current);
    }

    public static function publicCases(): array
    {
        return [['peanut.article', true], ['peanut.article', false], ['', false]];
    }

    #[DataProvider('publicCases')]
    public function testPublicOperationAdmitsOrRejectsBoundTenant(string $key, bool $allowed): void
    {
        $modules = $this->createMock(ModuleRuntimeRepository::class);
        $modules->expects($key === '' ? self::never() : self::once())->method('installation')
            ->with($key)->willReturn(new ModuleInstallationRecord($key, '1', 'active', 1, 'fixture'));
        $policy = new AllowActiveTenantConsumerPolicy();
        if (!$allowed) {
            $policy = $this->createMock(ConsumerTenantAccessPolicy::class);
            $policy->expects(self::once())->method('allows')->with(7, $key, 'fixture.read')->willReturn(false);
        }
        $entry = new PublicTenantModuleMiddleware(
            $this->store, $this->current,
            new TenantEntryBindingResolver(static fn($actor, $op, $id) => new TenantSystemContext(7, $actor, $op, $id), false),
            new ModuleExecutionBoundary($this->current, $modules, $this->tenants, $policy, new AllowAuthenticatedMemberPolicy()),
        );
        $request = new class {
            public function host(): string { return 'fixture.local'; }
        };
        try {
            self::assertSame(7, $entry->handle($request, fn() => $this->current->tenantId(), 'fixture', $key, 'fixture.read'));
            self::assertTrue($allowed);
        } catch (ApiProblem $error) {
            self::assertFalse($allowed);
            self::assertSame(403, $error->httpStatus);
            self::assertSame(40300, $error->apiCode());
        }
        self::assertNull($this->current->current());
    }

    public static function oauthLoginOperations(): array
    {
        return [['begin', 'oauth.begin'], ['callback', 'oauth.callback'],
            ['miniProgram', 'oauth.mini-program'], ['complete', 'oauth.complete']];
    }

    #[DataProvider('oauthLoginOperations')]
    public function testOAuthLoginChecksConsumerPolicyBeforeIssuingCredentials(string $method, string $operation): void
    {
        $modules = $this->createStub(ModuleRuntimeRepository::class);
        $modules->method('installation')->willReturn(new ModuleInstallationRecord('peanut.oauth', '1', 'active', 1, 'fixture'));
        $policy = $this->createMock(ConsumerTenantAccessPolicy::class);
        $policy->expects(self::once())->method('allows')->with(7, 'peanut.oauth', $operation)->willReturn(false);
        $resolution = new ExternalTenantResolution(
            new TenantSystemContext(7, ExternalTenantResolutionService::SYSTEM_ACTOR, $operation, 'fixture'),
            new ExternalTenantBinding(1, 7, 'oauth.wechat.oa', '', '', '', [], true, true),
        );
        $tenants = $this->createStub(ExternalTenantResolutionService::class);
        $tenants->method('onlyActiveBinding')->willReturn($resolution);
        $tenants->method('verifiedCandidates')->willReturn($resolution);
        $commands = $this->createMock(OAuthCommands::class);
        $commands->expects(self::never())->method($method === 'miniProgram' ? 'miniProgramLogin' : $method);
        $entry = new OAuthEntryService($commands, $this->createStub(OAuthCallbackLocator::class), $this->store,
            new ModuleExecutionBoundary($this->current, $modules, $this->tenants, $policy, new AllowAuthenticatedMemberPolicy()),
            $tenants, $this->createStub(MemberAccessTokens::class), $this->createStub(FileReferences::class));
        $params = ['scene' => 'oa', 'state' => 'state', 'ticket' => 'ticket'];
        try {
            $entry->{$method}($params, $method === 'begin' ? 'https://fixture.local' : '127.0.0.1', 'fixture');
            self::fail('OAuth login bypassed the tenant access policy.');
        } catch (ApiProblem $error) {
            self::assertSame(403, $error->httpStatus);
        }
        self::assertNull($this->current->current());
    }

    public static function memberCases(): array
    {
        return [
            'unconfigured route uses current path' => [false, null, false, 'http.member.get.v1/article/consumer-article/collect'],
            'registered route preserves the policy operation' => [true, null, true, 'http.member.get.v1/article/collect'],
            'registered operation can be denied' => [true, null, false, 'http.member.get.v1/article/collect'],
            'explicit operation takes precedence' => [true, 'article.collect', false, 'article.collect'],
        ];
    }

    #[DataProvider('memberCases')]
    public function testAuthenticatedMemberOperationUsesSelectedPolicy(
        bool $registered, ?string $operation, bool $allowed, string $expectedOperation,
    ): void {
        $tokens = $this->createStub(MemberAccessTokens::class);
        $tokens->method('parseSessionToken')->willReturn(['tenant_id' => 7, 'member_id' => 42]);
        $subjects = $this->createStub(MemberSubjectLookup::class);
        $subjects->method('tenantId')->willReturn(7);
        $members = $this->createStub(MemberQueries::class);
        $members->method('identity')->willReturn(new MemberIdentitySnapshot(42, '42', 'fixture', '', '', 1));
        $policy = new AllowAuthenticatedMemberPolicy();
        if (!$allowed) {
            $policy = $this->createMock(ConsumerMemberAccessPolicy::class);
            $policy->expects(self::once())->method('allows')->with(
                self::callback(fn(AuthenticatedMemberContext $member) => $member === $this->current->member()
                    && $member->memberId === 42 && $member->tenantId === 7),
                $expectedOperation,
            )->willReturn(false);
        }
        $entry = new CheckTokenMiddleware($this->current, $members, $this->store,
            new MemberApiTenantContextResolver($subjects, $this->tenants), $tokens, $policy);
        $path = 'v1/article/consumer-article/collect';
        $request = (new \think\Request())->setMethod('GET')->setPathinfo($path)
            ->withHeader(['Authorization' => 'Bearer aa.bb.cc']);
        if ($registered) {
            $peanutRouteApplication = 'api';
            $peanutRouteModules = ['peanut.member' => true];
            require dirname(__DIR__, 2) . '/app/modules/peanut/article/route/app.php';
            $rules = \think\facade\Route::getRule($path);
            self::assertCount(1, $rules);
            $request->setRule($rules[0]);
        }
        try {
            self::assertSame($expectedOperation, $entry->handle($request, fn() => $this->current->operation(), $operation));
            self::assertTrue($allowed);
        } catch (ApiProblem $error) {
            self::assertFalse($allowed);
            self::assertSame(403, $error->httpStatus);
            self::assertSame(40300, $error->apiCode());
            self::assertSame('暂无操作权限', $error->getMessage());
        }
        self::assertNull($this->current->current());
    }

    public function testStandaloneCheckTokenMiddlewareEnforcesTenantPolicyFallback(): void
    {
        $tokens = $this->createStub(MemberAccessTokens::class);
        $tokens->method('parseSessionToken')->willReturn(['tenant_id' => 7, 'member_id' => 42]);
        $subjects = $this->createStub(MemberSubjectLookup::class);
        $subjects->method('tenantId')->willReturn(7);
        $members = $this->createStub(MemberQueries::class);
        $members->method('identity')->willReturn(new MemberIdentitySnapshot(42, '42', 'fixture', '', '', 1));
        $tenantPolicy = $this->createMock(ConsumerTenantAccessPolicy::class);
        $tenantPolicy->expects(self::once())->method('allows')
            ->with(7, '', 'http.member.get.v1/host/member-only')->willReturn(false);
        $memberPolicy = $this->createMock(ConsumerMemberAccessPolicy::class);
        $memberPolicy->expects(self::never())->method('allows');

        $entry = new CheckTokenMiddleware(
            $this->current,
            $members,
            $this->store,
            new MemberApiTenantContextResolver($subjects, $this->tenants),
            $tokens,
            $memberPolicy,
            $tenantPolicy,
        );
        $request = (new \think\Request())->setMethod('GET')->setPathinfo('v1/host/member-only')
            ->withHeader(['Authorization' => 'Bearer aa.bb.cc']);

        try {
            $entry->handle($request, static fn() => 'unexpected');
            self::fail('Standalone member route bypassed ConsumerTenantAccessPolicy.');
        } catch (ApiProblem $error) {
            self::assertSame(403, $error->httpStatus);
            self::assertSame(40300, $error->apiCode());
            self::assertSame('租户未开放此操作', $error->getMessage());
        }
        self::assertNull($this->current->current());
    }

    public function testCheckTokenMiddlewareDefersTenantPolicyWhenOfficialModuleMiddlewarePresent(): void
    {
        $tokens = $this->createStub(MemberAccessTokens::class);
        $tokens->method('parseSessionToken')->willReturn(['tenant_id' => 7, 'member_id' => 42]);
        $subjects = $this->createStub(MemberSubjectLookup::class);
        $subjects->method('tenantId')->willReturn(7);
        $members = $this->createStub(MemberQueries::class);
        $members->method('identity')->willReturn(new MemberIdentitySnapshot(42, '42', 'fixture', '', '', 1));
        $tenantPolicy = $this->createMock(ConsumerTenantAccessPolicy::class);
        $tenantPolicy->expects(self::never())->method('allows');

        $entry = new CheckTokenMiddleware(
            $this->current,
            $members,
            $this->store,
            new MemberApiTenantContextResolver($subjects, $this->tenants),
            $tokens,
            new AllowAuthenticatedMemberPolicy(),
            $tenantPolicy,
        );
        $path = 'v1/article/consumer-article/collect';
        $peanutRouteApplication = 'api';
        $peanutRouteModules = ['peanut.member' => true];
        require dirname(__DIR__, 2) . '/app/modules/peanut/article/route/app.php';
        $rules = \think\facade\Route::getRule($path);
        self::assertNotEmpty($rules);
        $request = (new \think\Request())->setMethod('GET')->setPathinfo($path)
            ->withHeader(['Authorization' => 'Bearer aa.bb.cc']);
        $request->setRule($rules[0]);

        self::assertSame('ok', $entry->handle($request, static fn() => 'ok'));
        self::assertNull($this->current->current());
    }
}
