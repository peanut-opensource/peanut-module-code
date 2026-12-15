<?php

declare(strict_types=1);

use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Auth\ValidatedTenantSession;
use PeanutAdmin\Kernel\Sequence\BusinessNumberRule;
use PeanutAdmin\Modules\Member\Model\MemberBalanceLog;
use PeanutAdmin\Modules\Payment\Model\RefundLog;
use PeanutAdmin\Modules\Settings\Contract\TenantBusinessNumbers;
use think\facade\Db;

// Explicit development-only run. Two synthetic counters are retained; business calls roll back.
if (PHP_SAPI !== 'cli' || getenv('PEANUT_NUMBER_TEST_DB') === false) {
    exit("Set PEANUT_NUMBER_TEST_DB and PEANUT_NUMBER_TEST_TENANTS to opt in.\n");
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
(new think\App())->initialize();
if (Db::query('SELECT DATABASE() db')[0]['db'] !== getenv('PEANUT_NUMBER_TEST_DB')) {
    throw new RuntimeException('Unexpected database');
}
[$a, $b] = array_map('intval', explode(',', (string) getenv('PEANUT_NUMBER_TEST_TENANTS')));
if ($a < 1 || $b < 1 || $a === $b) {
    throw new RuntimeException('Specify two distinct existing tenant IDs');
}
$context = static fn(int $id) => TenantContext::fromValidatedSession(
    new ValidatedTenantSession(1, 'test', $id, 1, 1, 'test', new DateTimeImmutable(), 1, 1), 'test',
);
$rule = new BusinessNumberRule('T', '', 4, 'never');
if (isset($argv[1])) {
    $result = [];
    for ($i = 0; $i < 12; ++$i) {
        $result[] = TenantBusinessNumbers::next($context($a), $argv[1], $rule);
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit;
}
$key = 'test.sequence.' . bin2hex(random_bytes(8));
$workers = [];
for ($i = 0; $i < 4; ++$i) {
    $process = proc_open([PHP_BINARY, __FILE__, $key], [1 => ['pipe', 'w']], $pipes);
    $workers[] = [$process, $pipes[1]];
}
$numbers = [];
foreach ($workers as [$process, $pipe]) {
    $output = stream_get_contents($pipe);
    fclose($pipe);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('Number worker failed');
    }
    array_push($numbers, ...json_decode($output, true, flags: JSON_THROW_ON_ERROR));
}
sort($numbers);
if ($numbers !== array_map(static fn(int $i) => sprintf('T%04d', $i), range(1, 48))
    || TenantBusinessNumbers::next($context($b), $key, $rule) !== 'T0001') {
    throw new RuntimeException('Sequence gap, collision or cross-tenant interference');
}
for ($i = 0; $i < 2; ++$i) {
    Db::startTrans();
    try {
        $pair = [MemberBalanceLog::generateSn($context($a)), RefundLog::generateSn($context($a))];
        if (!preg_match('/^B[0-9]{19}$/D', $pair[0]) || !preg_match('/^R' . $a . '-[0-9]{11}$/D', $pair[1])
            || (isset($previous) && $pair !== $previous) || $pair[1] === RefundLog::generateSn($context($b))) {
            throw new RuntimeException('Module format, global uniqueness or rollback failed');
        }
        $previous = $pair;
    } finally {
        Db::rollback();
    }
}
echo "48 concurrent values, tenant isolation, module formats and rollback passed\n";
