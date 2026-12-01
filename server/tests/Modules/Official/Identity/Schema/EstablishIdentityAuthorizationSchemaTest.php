<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Db\Adapter\TablePrefixAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EstablishIdentityAuthorizationSchemaTest extends TestCase
{
    public static function existingLicenseIndexes(): array
    {
        $add = 'ADD INDEX idx_tenant_license_tenant (tenant_id, id)';
        $drop = 'DROP INDEX uk_tenant_license';
        return [
            'legacy unique index' => [['uk_tenant_license'], [$add . ', ' . $drop]],
            'both indexes present' => [['idx_tenant_license_tenant', 'uk_tenant_license'], [$drop]],
            'missing secondary index' => [[], [$add]],
            'current schema' => [['idx_tenant_license_tenant'], []],
        ];
    }

    #[DataProvider('existingLicenseIndexes')]
    public function testLicenseIndexMigrationUsesPhysicalNamesUnderTheNativePrefix(array $indexes, array $changes): void
    {
        require_once dirname(__DIR__, 5) . '/app/modules/peanut/identity/database/migrations/20261201010001_establish_identity_authorization_schema.php';
        $adapter = $this->getMockBuilder(MysqlAdapter::class)
            ->setConstructorArgs([['table_prefix' => 'pa_']])
            ->onlyMethods(['hasTable', 'hasColumn', 'fetchAll', 'execute'])->getMock();
        $adapter->method('hasTable')->willReturn(true);
        $adapter->method('hasColumn')->willReturn(true);
        $adapter->expects(self::exactly(2))->method('fetchAll')
            ->with('SHOW INDEXES FROM `pa_tenant_license`')
            ->willReturn(array_map(static fn(string $index): array =>
                ['Key_name' => $index, 'Column_name' => 'tenant_id'], $indexes));
        $alters = [];
        $adapter->method('execute')->willReturnCallback(static function (string $sql) use (&$alters): int {
            if (str_starts_with($sql, 'ALTER TABLE')) {
                $alters[] = $sql;
            }
            return 0;
        });

        $migration = new EstablishIdentityAuthorizationSchema('test', 20261201010001);
        $migration->setAdapter(new TablePrefixAdapter($adapter));
        $migration->up();

        self::assertSame(array_map(static fn(string $change): string =>
            'ALTER TABLE pa_tenant_license ' . $change, $changes), $alters);
    }
}
