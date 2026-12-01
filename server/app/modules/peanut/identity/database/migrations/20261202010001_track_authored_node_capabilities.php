<?php

declare(strict_types=1);

use Phinx\Db\Adapter\WrapperInterface;
use Phinx\Migration\IrreversibleMigrationException;
use think\migration\Migrator;

final class TrackAuthoredNodeCapabilities extends Migrator
{
    public function up(): void
    {
        $adapter = $this->getAdapter();
        while ($adapter instanceof WrapperInterface) {
            $adapter = $adapter->getAdapter();
        }
        $checks = array_column($this->fetchAll("SELECT CONSTRAINT_NAME AS name FROM information_schema.TABLE_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'pa_system_menu' AND CONSTRAINT_TYPE = 'CHECK'"), 'name');
        if (!in_array('chk_menu_page_node_access', $checks, true)) {
            $drop = in_array('chk_menu_page', $checks, true) ? 'DROP CHECK chk_menu_page, ' : '';
            $this->execute("ALTER TABLE pa_system_menu {$drop}ADD CONSTRAINT chk_menu_page_node_access CHECK (
                type <> 'page' OR (route_name IS NOT NULL AND component_key IS NOT NULL AND
                    (required_permission_id IS NOT NULL OR (scope = 'tenant' AND source IN ('module','custom')))))");
        }
        if (!$adapter->hasColumn('pa_tenant_node_capability', 'is_authored')) {
            $this->execute('ALTER TABLE pa_tenant_node_capability ADD COLUMN is_authored tinyint unsigned NOT NULL DEFAULT 0');
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Preserve the origin of tenant node capability grants.');
    }
}
