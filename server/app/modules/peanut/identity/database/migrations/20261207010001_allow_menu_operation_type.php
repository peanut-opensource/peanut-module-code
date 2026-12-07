<?php

declare(strict_types=1);

use Phinx\Migration\IrreversibleMigrationException;
use think\migration\Migrator;

final class AllowMenuOperationType extends Migrator
{
    public function up(): void
    {
        $constraint = $this->fetchRow(
            "SELECT checks.CHECK_CLAUSE AS clause
             FROM information_schema.TABLE_CONSTRAINTS AS constraints
             JOIN information_schema.CHECK_CONSTRAINTS AS checks
               ON checks.CONSTRAINT_SCHEMA = constraints.CONSTRAINT_SCHEMA
              AND checks.CONSTRAINT_NAME = constraints.CONSTRAINT_NAME
             WHERE constraints.TABLE_SCHEMA = DATABASE()
               AND constraints.TABLE_NAME = 'pa_system_menu'
               AND constraints.CONSTRAINT_NAME = 'chk_system_menu_type'",
        );
        if (str_contains((string) ($constraint['clause'] ?? ''), "'operation'")) {
            return;
        }

        $drop = $constraint ? 'DROP CHECK chk_system_menu_type, ' : '';
        $this->execute("ALTER TABLE pa_system_menu {$drop}ADD CONSTRAINT chk_system_menu_type
            CHECK (type IN ('group', 'page', 'link', 'action', 'operation'))");
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Preserve registered operation menu nodes.');
    }
}
