<?php

declare(strict_types=1);

use Phinx\Migration\IrreversibleMigrationException;
use think\migration\Migrator;

/** Shared tenant numbering rules keep their counters across module upgrades. */
final class CreateBusinessSequence extends Migrator
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE pa_business_sequence (
    tenant_id BIGINT UNSIGNED NOT NULL,
    sequence_key VARBINARY(128) NOT NULL,
    current_value BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (tenant_id, sequence_key),
    CONSTRAINT fk_business_sequence_tenant FOREIGN KEY (tenant_id) REFERENCES pa_tenant(id) ON DELETE RESTRICT
) ENGINE=InnoDB
SQL);
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Removing counters would allow issued numbers to be reused.');
    }
}
