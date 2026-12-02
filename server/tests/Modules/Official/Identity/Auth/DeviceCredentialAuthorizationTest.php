<?php

declare(strict_types=1);

use app\adminapi\http\middleware\AuthMiddleware;
use app\common\exception\BusinessException;
use app\common\execution\{AdminExecutionContext, ExecutionContextStore};
use app\common\http\ApiProblem;
use app\common\services\authorization\{AdminAuthorizationService, EndpointPermissionGrant};
use app\platform\infrastructure\module\ModuleCatalogApplier;
use PeanutAdmin\Kernel\Auth\{TenantContext, ValidatedTenantSession};
use PeanutAdmin\Kernel\Module\CompiledModuleRegistry;
use PeanutAdmin\Modules\Identity\Authorization\{CatalogLifecycleService, TenantRoleNodeGrantStore, TenantSystemRoles};
use PeanutAdmin\Modules\Identity\Contract\{DeviceCredentialBindings, DeviceCredentialEnrollment, DeviceCredentialRevocations};
use PeanutAdmin\Modules\Identity\Contract\Dto\EnrollDeviceCredentialInput;
use PeanutAdmin\Modules\Identity\Controller\DeviceCredentialController;
use PeanutAdmin\Modules\Identity\Device\{DeviceCredentialAccess, DeviceCredentialInput, DeviceCredentialProof, DeviceCredentialRevocationInput};
use think\facade\Db;

function deviceFact(bool $value, string $message): void
{
    if (!$value) {
        throw new UnexpectedValueException($message);
    }
}

/** An ordinary member and a non-built-in role, sharing the fresh install's verified account across two tenants. */
function deviceTenant(string $code, int $account, int $plan): array
{
    $now = gmdate('Y-m-d H:i:s');
    $dates = ['created_at' => $now, 'updated_at' => $now];
    $tenant = (int) Db::name('tenant')->insertGetId(['code' => $code, 'name' => $code, 'display_name' => $code,
        'status' => 'active', 'role_authorization_source' => 'direct'] + $dates);
    $member = (int) Db::name('tenant_member')->insertGetId(['tenant_id' => $tenant, 'account_id' => $account,
        'display_name' => $code, 'status' => 'active', 'joined_at' => $now] + $dates);
    $system = TenantSystemRoles::createForNewTenant($tenant, $now);
    TenantSystemRoles::assign($tenant, $member, $system[TenantSystemRoles::MEMBER], $now);
    $role = (int) Db::name('role')->insertGetId(['tenant_id' => $tenant, 'key' => 'device.operator', 'name' => 'Device operator'] + $dates);
    (new TenantRoleNodeGrantStore())->initialize($tenant, $role);
    TenantSystemRoles::assign($tenant, $member, $role, $now);
    Db::name('tenant_license')->insert(['tenant_id' => $tenant, 'plan_id' => $plan, 'effective_at' => $now] + $dates);
    $actor = TenantContext::fromValidatedSession(new ValidatedTenantSession(1, 'device-test-' . $code, $tenant,
        $account, $member, 'admin-web', new DateTimeImmutable(), 1, 1), 'device-test-' . $code);
    return [$actor, $role];
}

function signedEnrollment(TenantContext $actor): array
{
    $keypair = sodium_crypto_sign_keypair();
    $input = new EnrollDeviceCredentialInput('device-test', hash('sha256', 'fixture-device'),
        bin2hex(sodium_crypto_sign_publickey($keypair)), '', '00000000-0000-4000-8000-000000000001');
    $message = DeviceCredentialProof::message((string) $actor->tenantId, (string) $actor->accountId,
        (string) $actor->memberId, $actor->clientKey, $input);
    return ['client_key' => $input->clientKey, 'device_fingerprint_hash' => $input->deviceFingerprintHash,
        'credential_public_key' => $input->credentialPublicKey, 'command_key' => $input->commandKey,
        'credential_signature' => bin2hex(sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($keypair)))];
}

/** Begin after Login, with the matched author's rule, a fresh Request, and the real Auth middleware and controller. */
function deviceRequest(think\App $app, TenantContext $actor, string $action, array $body, ?string $key = null): array
{
    $template = 'v1/identity/device-credential/' . $action . ($key === null ? '' : '/<key>');
    $rules = array_values($app->route->getRule($template));
    deviceFact(count($rules) === 1 && $rules[0]->getMethod() === 'post'
        && $rules[0]->getRoute() === [DeviceCredentialController::class, $action], "Missing authored POST rule for $action");
    $request = (new app\Request())->withHeader(['Content-Type' => 'application/json'])
        ->withInput(json_encode($body, JSON_THROW_ON_ERROR))->setPathinfo(str_replace('<key>', (string) $key, $template));
    $request->setMethod('POST');
    $request->setRule($rules[0]);
    $app->instance('request', $request);
    // A PHPUnit-style sequence of Requests in one CLI process needs fresh request-scoped consumers.
    foreach ([AuthMiddleware::class, EndpointPermissionGrant::class, AdminAuthorizationService::class,
        DeviceCredentialAccess::class, DeviceCredentialEnrollment::class, DeviceCredentialRevocations::class] as $service) {
        $app->delete($service);
    }
    $access = $app->make(AdminAuthorizationService::class);
    $principal = $access->principal($actor);
    $context = new AdminExecutionContext($actor, $template, $principal->toArray());
    return $app->make(ExecutionContextStore::class)->run($context, static function () use ($app, $request, $action, $key): array {
        try {
            $response = $app->make(AuthMiddleware::class)->handle($request, static function () use ($app, $action, $key) {
                $controller = new DeviceCredentialController($app);
                return $action === 'enroll'
                    ? $controller->enroll($app->make(DeviceCredentialEnrollment::class), new DeviceCredentialInput())
                    : $controller->revoke($app->make(DeviceCredentialRevocations::class), new DeviceCredentialRevocationInput(), $key);
            });
            return [$response->getCode(), $response->getData()];
        } catch (ApiProblem $error) {
            return [$error->httpStatus, ['middleware_code' => $error->apiCode()]];
        }
    });
}

try {
    $server = dirname(__DIR__, 5);
    deviceFact(getenv('GITHUB_ACTIONS') === 'true' && getenv('PHP_ENV_NAME') === 'ci-fresh'
        && getenv('PEANUT_SERVER_ENV_FILE') === $server . '/.env.ci-fresh', 'Requires the dedicated fresh GitHub Actions schema.');
    require_once $server . '/database/install.php';
    $app = ensureThinkPhpApplication($server);
    $connection = Db::connect();
    $schema = 'peanut_identity_migration_fresh';
    deviceFact($connection->getConfig('type') === 'mysql' && $connection->getConfig('hostname') === '127.0.0.1'
        && $connection->getConfig('database') === $schema && $connection->getConfig('prefix') === 'pa_', 'Unexpected database configuration.');
    [$database, $version] = array_values($connection->query('SELECT DATABASE(), VERSION()', [], true)[0]);
    deviceFact($database === $schema && str_starts_with($version, '8.4.'), 'Expected job-local MySQL 8.4.');
    $account = (int) Db::name('tenant_member')->alias('m')->join('member_role mr', 'mr.tenant_id=m.tenant_id AND mr.tenant_member_id=m.id')
        ->join('role r', 'r.tenant_id=m.tenant_id AND r.id=mr.role_id')->where('r.key', TenantSystemRoles::OWNER)
        ->where('r.is_builtin', 1)->value('m.account_id');
    deviceFact($account > 0, 'Expected the seeded first-install owner account.');

    $registry = $app->make(CompiledModuleRegistry::class);
    $identity = ['peanut.identity' => $registry->requireManifest('peanut.identity')];
    $lifecycle = $app->make(CatalogLifecycleService::class);
    $now = gmdate('Y-m-d H:i:s');
    $lifecycle->beginPackageDeployment($identity, false, $now);
    $app->make(ModuleCatalogApplier::class)->apply($registry, ['peanut.identity'], false);
    $lifecycle->activatePackageDeployment($identity, false, $now, false);
    $peanutRouteApplication = 'adminapi';
    require $server . '/app/modules/peanut/identity/route/app.php';

    $plan = (int) Db::name('plan')->insertGetId(['code' => 'fixture-device', 'name' => 'Fixture device actions',
        'direct_entitlements_ready' => 1, 'menu_selection_configured' => 1, 'created_at' => $now, 'updated_at' => $now]);
    [$actor, $role] = deviceTenant('fixture-device-a', $account, $plan);
    [$other, $otherRole] = deviceTenant('fixture-device-b', $account, $plan);
    $enrollBody = signedEnrollment($actor);
    $placeholder = '00000000-0000-4000-8000-000000000010';
    $revokeBody = ['reason_note' => 'Fixture revocation', 'command_key' => '00000000-0000-4000-8000-000000000002', 'expected_revision' => '1'];
    $store = new TenantRoleNodeGrantStore();
    $nodes = [];
    foreach (['enroll', 'revoke'] as $action) {
        $key = 'peanut.identity.device-credential.' . $action;
        $menu = Db::name('system_menu')->where(['key' => $key, 'module_key' => 'peanut.identity', 'scope' => 'tenant', 'type' => 'action'])->find();
        deviceFact($menu !== null && (int) $menu['default_member'] === 0, "Expected explicit non-default $action action");
        $node = $nodes[$action] = (int) $menu['id'];
        deviceFact(Db::name('tenant_node_capability')->where('menu_id', $node)->column('capability_key') === [$key], "Unexpected named capability for $action");
        $edge = ['plan_id' => $plan, 'menu_id' => $node];
        $withoutGrant = static fn() => deviceRequest($app, $actor, $action, $action === 'enroll' ? $enrollBody : $revokeBody, $action === 'enroll' ? null : $placeholder);
        foreach (['basic', 'plan only', 'role only'] as $scenario) {
            if ($scenario === 'plan only') {
                Db::name('plan_menu')->insert($edge);
            } elseif ($scenario === 'role only') {
                Db::name('plan_menu')->where($edge)->delete();
                $store->replace($actor->tenantId, $role, [$node]);
            }
            [$status, $result] = $withoutGrant();
            deviceFact($status === 403 && ($result['middleware_code'] ?? null) === 40300, "$action must be denied with $scenario");
        }
        $store->replace($actor->tenantId, $role, []);
    }
    deviceFact(Db::name('device_credential')->where('tenant_id', $actor->tenantId)->count() === 0, 'Denied enrollment wrote data.');

    foreach ($nodes as $node) {
        Db::name('plan_menu')->insert(['plan_id' => $plan, 'menu_id' => $node]);
    }
    $store->replace($actor->tenantId, $role, [$nodes['enroll']]);
    [$status, $result] = deviceRequest($app, $actor, 'enroll', $enrollBody);
    deviceFact($status === 201 && ($result['outcome'] ?? '') === 'accepted' && $result['resource_revision'] === '1', 'Signed enrollment must return 201 and revision 1.');
    $credential = $result['resource_key'];
    deviceFact(deviceRequest($app, $actor, 'revoke', $revokeBody, $credential)[0] === 403, 'Enrollment cannot grant revocation.');

    $store->replace($other->tenantId, $otherRole, [$nodes['revoke']]);
    [$status, $result] = deviceRequest($app, $other, 'revoke', $revokeBody, $credential);
    deviceFact($status === 404 && ($result['problem']['code'] ?? '') === 'IDENTITY_DEVICE_NOT_FOUND', 'An authorized foreign tenant must not see this credential.');
    $store->replace($actor->tenantId, $role, [$nodes['revoke']]);
    deviceFact(deviceRequest($app, $actor, 'enroll', $enrollBody)[0] === 403, 'Removed enrollment permission must deny even an original command.');
    [$status, $result] = deviceRequest($app, $actor, 'revoke', ['expected_revision' => '2'] + $revokeBody, $credential);
    deviceFact($status === 409 && ($result['problem']['code'] ?? '') === 'IDENTITY_DEVICE_REVISION_CONFLICT', 'A stale revision must not revoke the credential.');
    [$status, $result] = deviceRequest($app, $actor, 'revoke', $revokeBody, $credential);
    deviceFact($status === 200 && ($result['outcome'] ?? '') === 'accepted' && $result['resource_revision'] === '2', 'Expected successful revocation and revision 2.');

    $store->replace($actor->tenantId, $role, array_values($nodes));
    $context = new AdminExecutionContext($actor, 'device.binding-scope', $app->make(AdminAuthorizationService::class)->principal($actor)->toArray());
    $app->make(ExecutionContextStore::class)->run($context, static function () use ($app, $actor, $credential) {
        try {
            $app->make(DeviceCredentialBindings::class)->assertRegistrationAccess($actor, $credential);
        } catch (BusinessException $error) {
            deviceFact($error->httpStatus === 403 && $error->errorCode === 'IDENTITY_DEVICE_SCOPE_DENIED', 'Unexpected bind-installation denial.');
            return;
        }
        throw new UnexpectedValueException('Enrollment and revocation must not grant installation binding.');
    });
    Db::name('plan_menu')->where(['plan_id' => $plan, 'menu_id' => $nodes['revoke']])->delete();
    deviceFact(deviceRequest($app, $actor, 'revoke', $revokeBody, $credential)[0] === 403, 'Removed plan permission must deny even an original command.');
    $persisted = Db::name('device_credential')->where(['tenant_id' => $actor->tenantId, 'credential_key' => $credential])->find();
    deviceFact($persisted['status'] === 'revoked' && (int) $persisted['revision'] === 2 && (int) $persisted['revocation_epoch'] === 1,
        'Persisted credential must have exactly one revocation.');
    $audit = Db::name('tenant_audit_event')->where('tenant_id', $actor->tenantId)->where('target_resource_id', $credential)->order('id')->column('event_type');
    deviceFact($audit === ['identity.device-credential.enrolled', 'identity.device-credential.revoked'], 'Expected one audit event per accepted command.');
    echo "Identity device credential authorization PASS on isolated MySQL 8.4\n";
} catch (Throwable $error) {
    // Request payloads and connection details must not appear in CI receipts.
    $detail = $error instanceof UnexpectedValueException ? $error->getMessage() : $error::class;
    fwrite(STDERR, "Device credential authorization failed: $detail (" . basename($error->getFile()) . ':' . $error->getLine() . ")\n");
    exit(1);
}
