<?php
declare(strict_types=1);

use Phinx\Migration\IrreversibleMigrationException;
use think\migration\Migrator;

/** The original migration could be recorded after checking a double-prefixed table. */
final class RepairStandaloneUpgradeActor extends Migrator
{
    public function up(): void
    {
        $table = ($this->getAdapter()->getOption('table_prefix') ?? 'pa_').'ops_task';
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $table)) {
            throw new RuntimeException('Invalid ops table prefix');
        }
        if ($this->fetchRow("SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND COLUMN_NAME = 'submitted_by_member_id'")) {
            return;
        }
        $this->execute("ALTER TABLE `$table` MODIFY submitted_by_operator_id BIGINT UNSIGNED NULL,
            ADD submitted_by_member_id BIGINT UNSIGNED NULL,
            ADD UNIQUE KEY uk_ops_member_request (submitted_by_member_id,idempotency_digest),
            ADD CONSTRAINT chk_ops_submitter CHECK ((submitted_by_member_id IS NULL) <> (submitted_by_operator_id IS NULL))");
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException();
    }
}
