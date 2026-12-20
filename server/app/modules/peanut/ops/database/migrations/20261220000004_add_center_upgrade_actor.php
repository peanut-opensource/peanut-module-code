<?php
declare(strict_types=1);

use think\migration\Migrator;

final class AddCenterUpgradeActor extends Migrator
{
    public function up(): void
    {
        $table = ($this->getAdapter()->getOption('table_prefix') ?? 'pa_').'ops_task';
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $table)) throw new RuntimeException('Invalid ops table prefix');
        $this->execute("ALTER TABLE `$table` DROP CHECK chk_ops_submitter,
            ADD center_command_id CHAR(36) UNIQUE,
            ADD CONSTRAINT chk_ops_upgrade_submitter CHECK (
                (center_command_id IS NULL AND ((submitted_by_member_id IS NULL) <> (submitted_by_operator_id IS NULL)))
                OR (center_command_id IS NOT NULL AND task_type='ops.upgrade.execute'
                    AND submitted_by_member_id IS NULL AND submitted_by_operator_id IS NULL))");
    }

    public function down(): void
    {
        throw new Phinx\Migration\IrreversibleMigrationException();
    }
}
