<?php
declare(strict_types=1);

use think\migration\Migrator;

final class StandaloneUpgradeActor extends Migrator
{
    public function up(): void
    {
        $column = $this->fetchRow("SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pa_ops_task' AND COLUMN_NAME = 'submitted_by_member_id'");
        if (!is_array($column)) {
            $this->execute('ALTER TABLE pa_ops_task MODIFY submitted_by_operator_id BIGINT UNSIGNED NULL,
                ADD submitted_by_member_id BIGINT UNSIGNED NULL,
                ADD UNIQUE KEY uk_ops_member_request (submitted_by_member_id,idempotency_digest),
                ADD CONSTRAINT chk_ops_submitter CHECK ((submitted_by_member_id IS NULL) <> (submitted_by_operator_id IS NULL))');
        }
    }

    public function down(): void
    {
        throw new \Phinx\Migration\IrreversibleMigrationException();
    }
}
