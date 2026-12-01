<?php

declare(strict_types=1);

use Phinx\Migration\IrreversibleMigrationException;
use think\migration\Migrator;

final class CreatePeanutAiSchema extends Migrator
{
    public function up(): void
    {
        $this->execute("CREATE TABLE IF NOT EXISTS pa_ai_catalog (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            tenant_id BIGINT UNSIGNED NOT NULL,
            kind VARCHAR(16) NOT NULL,
            provider VARCHAR(64) NOT NULL,
            entry_key VARCHAR(64) NOT NULL,
            name VARCHAR(120) NOT NULL,
            enabled TINYINT UNSIGNED NOT NULL,
            priority INT UNSIGNED NOT NULL DEFAULT 0,
            details JSON NOT NULL,
            secret_payload JSON DEFAULT NULL,
            selection_order BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY catalog_identity (tenant_id, kind, provider, entry_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->execute("CREATE TABLE IF NOT EXISTS pa_ai_task (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            tenant_id BIGINT UNSIGNED NOT NULL,
            member_id BIGINT UNSIGNED NOT NULL,
            request_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            provider_key VARCHAR(64) NOT NULL,
            model_key VARCHAR(64) NOT NULL,
            credential_key VARCHAR(64) NOT NULL,
            capability VARCHAR(16) NOT NULL,
            status VARCHAR(16) NOT NULL,
            job_key VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
            request_payload JSON DEFAULT NULL,
            remote_id VARCHAR(200) DEFAULT NULL,
            result JSON DEFAULT NULL,
            usage_json JSON DEFAULT NULL,
            error VARCHAR(255) DEFAULT NULL,
            next_check_at BIGINT UNSIGNED DEFAULT NULL,
            expires_at BIGINT UNSIGNED DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY ai_member_request (tenant_id, member_id, request_key),
            KEY ai_due (tenant_id, status, next_check_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Retain AI credentials and task history.');
    }
}
