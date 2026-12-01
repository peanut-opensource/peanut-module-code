<?php

declare(strict_types=1);

use Phinx\Db\Adapter\WrapperInterface;
use Phinx\Migration\IrreversibleMigrationException;
use think\migration\Migrator;

final class EstablishIdentityAuthorizationSchema extends Migrator
{
    public function up(): void
    {
        // Older instances already recorded this baseline version. Reuse its
        // missing-table definitions and idempotent bootstrap rows without
        // changing that migration or its ledger entry.
        require_once __DIR__ . '/20261101010001_initial_identity_schema.php';
        $baseline = new InitialIdentitySchema($this->getEnvironment(), $this->getVersion(), $this->getInput(), $this->getOutput());
        $baseline->setAdapter($this->getAdapter());
        $baseline->up();

        $adapter = $this->getAdapter();
        while ($adapter instanceof WrapperInterface) {
            $adapter = $adapter->getAdapter();
        }
        if (!$adapter->hasColumn('pa_tenant', 'role_authorization_source')) {
            $this->execute("ALTER TABLE pa_tenant ADD COLUMN role_authorization_source varchar(16) NOT NULL DEFAULT 'legacy',
                ADD CONSTRAINT chk_tenant_role_auth_source CHECK (role_authorization_source IN ('legacy','direct'))");
        }
        if (!$adapter->hasColumn('pa_system_menu', 'navigation_mode')) {
            $this->execute("ALTER TABLE pa_system_menu ADD COLUMN navigation_mode varchar(24) NOT NULL DEFAULT 'route'");
        }
        if (!$adapter->hasColumn('pa_system_menu', 'default_member')) {
            $this->execute('ALTER TABLE pa_system_menu ADD COLUMN default_member tinyint unsigned NOT NULL DEFAULT 0');
        }
        if (!$adapter->hasColumn('pa_plan', 'direct_entitlements_ready')) {
            $this->execute('ALTER TABLE pa_plan ADD COLUMN direct_entitlements_ready tinyint unsigned NOT NULL DEFAULT 0');
        }
        if (!$adapter->hasColumn('pa_plan', 'menu_selection_configured')) {
            $this->execute('ALTER TABLE pa_plan ADD COLUMN menu_selection_configured tinyint unsigned NOT NULL DEFAULT 0');
        }

        $licenses = $this->table('pa_tenant_license');
        $changes = [];
        if (!$licenses->hasIndexByName('idx_tenant_license_tenant')) {
            $changes[] = 'ADD INDEX idx_tenant_license_tenant (tenant_id, id)';
        }
        if ($licenses->hasIndexByName('uk_tenant_license')) {
            $changes[] = 'DROP INDEX uk_tenant_license';
        }
        if ($changes !== []) {
            $this->execute('ALTER TABLE pa_tenant_license ' . implode(', ', $changes));
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Authorization and license records must be retained.');
    }
}
