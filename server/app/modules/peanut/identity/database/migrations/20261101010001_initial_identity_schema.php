<?php

declare(strict_types=1);

use Phinx\Db\Adapter\PdoAdapter;
use Phinx\Db\Adapter\WrapperInterface;
use Phinx\Migration\IrreversibleMigrationException;
use think\migration\Migrator;

/** Installs the Identity schema and its platform authorization bootstrap state. */
final class InitialIdentitySchema extends Migrator
{
    /** @var array<string, string> */
    private const CREATE_SQL = [
        'pa_account' => <<<'SQL'
CREATE TABLE `pa_account` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `display_name` varchar(120) NOT NULL,
  `avatar_uri` varchar(512) DEFAULT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `security_revision` bigint unsigned NOT NULL DEFAULT '1',
  `locked_until` datetime(3) DEFAULT NULL,
  `last_login_at` datetime(3) DEFAULT NULL,
  `closed_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_account_status` (`status`,`id`),
  CONSTRAINT `chk_account_closed` CHECK ((((`status` = _utf8mb4'closed') and (`closed_at` is not null)) or (`status` <> _utf8mb4'closed'))),
  CONSTRAINT `chk_account_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'locked',_utf8mb4'disabled',_utf8mb4'closed')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_auth_security_event' => <<<'SQL'
CREATE TABLE `pa_auth_security_event` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `audience` varchar(16) NOT NULL,
  `event_type` varchar(64) NOT NULL,
  `outcome` varchar(16) NOT NULL,
  `reason_code` varchar(96) DEFAULT NULL,
  `account_id` bigint unsigned DEFAULT NULL,
  `credential_id` bigint unsigned DEFAULT NULL,
  `session_key` char(26) DEFAULT NULL,
  `identifier_hmac` char(64) DEFAULT NULL,
  `request_id` varchar(64) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent_hash` char(64) DEFAULT NULL,
  `metadata_json` json DEFAULT NULL,
  `occurred_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_auth_event_account` (`account_id`,`occurred_at`),
  KEY `idx_auth_event_identifier` (`identifier_hmac`,`occurred_at`),
  KEY `idx_auth_event_request` (`request_id`),
  KEY `idx_auth_event_time` (`occurred_at`,`id`),
  KEY `idx_auth_event_ip` (`ip_address`,`occurred_at`),
  CONSTRAINT `chk_auth_event_audience` CHECK ((`audience` in (_utf8mb4'tenant',_utf8mb4'platform'))),
  CONSTRAINT `chk_auth_event_outcome` CHECK ((`outcome` in (_utf8mb4'success',_utf8mb4'denied',_utf8mb4'error')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_module_installation' => <<<'SQL'
CREATE TABLE `pa_module_installation` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `module_key` varchar(96) NOT NULL,
  `installed_version` varchar(32) NOT NULL,
  `manifest_schema_version` int unsigned DEFAULT NULL,
  `manifest_digest` char(64) DEFAULT NULL,
  `status` varchar(24) NOT NULL,
  `revision` bigint unsigned NOT NULL DEFAULT '1',
  `installed_at` datetime(3) DEFAULT NULL,
  `activated_at` datetime(3) DEFAULT NULL,
  `upgraded_at` datetime(3) DEFAULT NULL,
  `last_error_code` varchar(96) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  `source` varchar(255) DEFAULT NULL,
  `artifact_sha256` char(64) DEFAULT NULL,
  `lock_digest` char(64) DEFAULT NULL,
  `composer_identity_json` json DEFAULT NULL,
  `npm_identity_json` json DEFAULT NULL,
  `frontend_identity_json` json DEFAULT NULL,
  `uninstalled_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_module_installation_key` (`module_key`),
  KEY `idx_module_installation_status` (`status`,`module_key`),
  CONSTRAINT `chk_module_installation_status` CHECK ((`status` in (_utf8mb4'installing',_utf8mb4'active',_utf8mb4'upgrading',_utf8mb4'maintenance',_utf8mb4'failed',_utf8mb4'uninstalled')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_permission' => <<<'SQL'
CREATE TABLE `pa_permission` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `key` varchar(160) NOT NULL,
  `module_key` varchar(96) NOT NULL,
  `type` varchar(32) NOT NULL,
  `name` varchar(160) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `risk_level` varchar(16) NOT NULL DEFAULT 'normal',
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `manifest_version` varchar(32) NOT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  `retired_at` datetime(3) DEFAULT NULL,
  `revision` bigint unsigned NOT NULL DEFAULT '1',
  `api_configured` tinyint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_permission_key` (`key`),
  KEY `idx_permission_module` (`module_key`,`status`,`type`),
  CONSTRAINT `chk_permission_retired` CHECK ((((`status` = _utf8mb4'retired') and (`retired_at` is not null)) or (`status` <> _utf8mb4'retired'))),
  CONSTRAINT `chk_permission_risk` CHECK ((`risk_level` in (_utf8mb4'normal',_utf8mb4'sensitive',_utf8mb4'critical'))),
  CONSTRAINT `chk_permission_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'retired'))),
  CONSTRAINT `chk_permission_type` CHECK ((`type` in (_utf8mb4'menu',_utf8mb4'action',_utf8mb4'api')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_platform_audit_event' => <<<'SQL'
CREATE TABLE `pa_platform_audit_event` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `event_type` varchar(96) NOT NULL,
  `action` varchar(160) NOT NULL,
  `outcome` varchar(16) NOT NULL,
  `reason_code` varchar(96) DEFAULT NULL,
  `operator_id` bigint unsigned DEFAULT NULL,
  `account_id` bigint unsigned DEFAULT NULL,
  `target_type` varchar(96) DEFAULT NULL,
  `target_id` varchar(128) DEFAULT NULL,
  `request_id` varchar(64) NOT NULL,
  `operation_id` varchar(64) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent_hash` char(64) DEFAULT NULL,
  `before_json` json DEFAULT NULL,
  `after_json` json DEFAULT NULL,
  `metadata_json` json DEFAULT NULL,
  `occurred_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_platform_audit_time` (`occurred_at`,`id`),
  KEY `idx_platform_audit_operator` (`operator_id`,`occurred_at`),
  KEY `idx_platform_audit_target` (`target_type`,`target_id`,`occurred_at`),
  KEY `idx_platform_audit_request` (`request_id`),
  CONSTRAINT `chk_platform_audit_outcome` CHECK ((`outcome` in (_utf8mb4'success',_utf8mb4'denied',_utf8mb4'error')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_platform_role' => <<<'SQL'
CREATE TABLE `pa_platform_role` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `key` varchar(96) NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `is_builtin` tinyint unsigned NOT NULL DEFAULT '0',
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `revision` bigint unsigned NOT NULL DEFAULT '1',
  `archived_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_platform_role_key` (`key`),
  KEY `idx_platform_role_status` (`status`,`id`),
  CONSTRAINT `chk_platform_role_builtin` CHECK ((`is_builtin` in (0,1))),
  CONSTRAINT `chk_platform_role_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'disabled',_utf8mb4'archived')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant' => <<<'SQL'
CREATE TABLE `pa_tenant` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) NOT NULL,
  `name` varchar(160) NOT NULL,
  `display_name` varchar(160) NOT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'provisioning',
  `locale` varchar(16) NOT NULL DEFAULT 'zh-CN',
  `timezone` varchar(64) NOT NULL DEFAULT 'Asia/Shanghai',
  `security_revision` bigint unsigned NOT NULL DEFAULT '1',
  `authorization_revision` bigint unsigned NOT NULL DEFAULT '1',
  `revision` bigint unsigned NOT NULL DEFAULT '1',
  `activated_at` datetime(3) DEFAULT NULL,
  `suspended_at` datetime(3) DEFAULT NULL,
  `closed_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  `role_authorization_source` varchar(16) NOT NULL DEFAULT 'legacy',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant_code` (`code`),
  KEY `idx_tenant_status` (`status`,`id`),
  CONSTRAINT `chk_tenant_closed` CHECK ((((`status` = _utf8mb4'closed') and (`closed_at` is not null)) or (`status` <> _utf8mb4'closed'))),
  CONSTRAINT `chk_tenant_role_auth_source` CHECK ((`role_authorization_source` in (_utf8mb4'legacy',_utf8mb4'direct'))),
  CONSTRAINT `chk_tenant_status` CHECK ((`status` in (_utf8mb4'provisioning',_utf8mb4'active',_utf8mb4'suspended',_utf8mb4'closed')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_audit_event' => <<<'SQL'
CREATE TABLE `pa_tenant_audit_event` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` bigint unsigned NOT NULL,
  `event_type` varchar(96) NOT NULL,
  `action` varchar(160) NOT NULL,
  `outcome` varchar(16) NOT NULL,
  `reason_code` varchar(96) DEFAULT NULL,
  `actor_tenant_id` bigint unsigned DEFAULT NULL,
  `actor_tenant_member_id` bigint unsigned DEFAULT NULL,
  `actor_account_id` bigint unsigned DEFAULT NULL,
  `actor_platform_operator_id` bigint unsigned DEFAULT NULL,
  `actor_type` varchar(32) NOT NULL,
  `target_resource_type` varchar(160) DEFAULT NULL,
  `target_resource_id` varchar(128) DEFAULT NULL,
  `boundary_target_type` varchar(160) DEFAULT NULL,
  `boundary_target_id` varchar(128) DEFAULT NULL,
  `target_count` int unsigned NOT NULL DEFAULT '0',
  `target_set_digest` char(64) DEFAULT NULL,
  `authorization_basis_json` json DEFAULT NULL,
  `request_id` varchar(64) NOT NULL,
  `operation_id` varchar(64) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent_hash` char(64) DEFAULT NULL,
  `before_json` json DEFAULT NULL,
  `after_json` json DEFAULT NULL,
  `metadata_json` json DEFAULT NULL,
  `occurred_at` datetime(3) NOT NULL,
  `revocation_fact_key` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `revocation_fact_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_identity_revocation_fact` (`revocation_fact_key`),
  KEY `idx_tenant_audit_time` (`tenant_id`,`occurred_at`,`id`),
  KEY `idx_tenant_audit_member` (`tenant_id`,`actor_tenant_member_id`,`occurred_at`),
  KEY `idx_tenant_audit_actor_tenant` (`actor_tenant_id`,`occurred_at`,`id`),
  KEY `idx_tenant_audit_target` (`tenant_id`,`target_resource_type`,`target_resource_id`,`occurred_at`),
  KEY `idx_tenant_audit_boundary_target` (`tenant_id`,`boundary_target_type`,`boundary_target_id`,`occurred_at`),
  KEY `idx_tenant_audit_request` (`request_id`),
  KEY `idx_identity_revocation_scan` (`tenant_id`,`event_type`,`id`),
  CONSTRAINT `chk_tenant_audit_actor` CHECK ((((`actor_type` = _utf8mb4'member') and (`actor_tenant_id` = `tenant_id`) and (`actor_tenant_member_id` is not null) and (`actor_account_id` is not null) and (`actor_platform_operator_id` is null)) or ((`actor_type` = _utf8mb4'tenant_system') and (`actor_tenant_id` = `tenant_id`) and (`actor_tenant_member_id` is null) and (`actor_account_id` is null) and (`actor_platform_operator_id` is null)) or ((`actor_type` = _utf8mb4'platform_operator') and (`actor_tenant_id` is null) and (`actor_tenant_member_id` is null) and (`actor_account_id` is not null) and (`actor_platform_operator_id` is not null)))),
  CONSTRAINT `chk_tenant_audit_actor_type` CHECK ((`actor_type` in (_utf8mb4'member',_utf8mb4'tenant_system',_utf8mb4'platform_operator'))),
  CONSTRAINT `chk_tenant_audit_outcome` CHECK ((`outcome` in (_utf8mb4'success',_utf8mb4'denied',_utf8mb4'error')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_credential' => <<<'SQL'
CREATE TABLE `pa_credential` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `account_id` bigint unsigned NOT NULL,
  `kind` varchar(32) NOT NULL,
  `identifier_type` varchar(32) NOT NULL,
  `identifier_normalized` varchar(255) NOT NULL,
  `secret_hash` varchar(255) NOT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `failed_attempts` int unsigned NOT NULL DEFAULT '0',
  `locked_until` datetime(3) DEFAULT NULL,
  `verified_at` datetime(3) NOT NULL,
  `last_used_at` datetime(3) DEFAULT NULL,
  `secret_changed_at` datetime(3) NOT NULL,
  `expires_at` datetime(3) DEFAULT NULL,
  `revision` bigint unsigned NOT NULL DEFAULT '1',
  `revoked_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_credential_identifier` (`identifier_type`,`identifier_normalized`),
  KEY `idx_credential_account` (`account_id`,`status`),
  CONSTRAINT `fk_credential_account` FOREIGN KEY (`account_id`) REFERENCES `pa_account` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_credential_identifier_type` CHECK ((`identifier_type` = _utf8mb4'email')),
  CONSTRAINT `chk_credential_kind` CHECK ((`kind` = _utf8mb4'email_password')),
  CONSTRAINT `chk_credential_revoked` CHECK ((((`status` = _utf8mb4'revoked') and (`revoked_at` is not null)) or (`status` <> _utf8mb4'revoked'))),
  CONSTRAINT `chk_credential_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'locked',_utf8mb4'revoked')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_department' => <<<'SQL'
CREATE TABLE `pa_department` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` bigint unsigned NOT NULL,
  `parent_id` bigint unsigned DEFAULT NULL,
  `code` varchar(64) NOT NULL,
  `name` varchar(120) NOT NULL,
  `leader_member_id` bigint unsigned DEFAULT NULL,
  `mobile` varchar(20) NOT NULL DEFAULT '',
  `sort_order` int NOT NULL DEFAULT '0',
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `revision` bigint unsigned NOT NULL DEFAULT '1',
  `archived_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_department_tenant_id` (`tenant_id`,`id`),
  UNIQUE KEY `uk_department_code` (`tenant_id`,`code`),
  KEY `idx_department_parent` (`tenant_id`,`parent_id`,`status`,`sort_order`),
  KEY `idx_department_leader_member` (`tenant_id`,`leader_member_id`),
  CONSTRAINT `fk_department_parent` FOREIGN KEY (`tenant_id`, `parent_id`) REFERENCES `pa_department` (`tenant_id`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_department_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `pa_tenant` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_department_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'disabled',_utf8mb4'archived')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_job' => <<<'SQL'
CREATE TABLE `pa_job` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL DEFAULT '' COMMENT '岗位名称',
  `active_name` varchar(50) GENERATED ALWAYS AS (if((`delete_time` is null),`name`,NULL)) STORED,
  `code` varchar(64) NOT NULL DEFAULT '' COMMENT '岗位编码',
  `active_code` varchar(64) GENERATED ALWAYS AS (if((`delete_time` is null),`code`,NULL)) STORED,
  `sort` smallint NOT NULL DEFAULT '0' COMMENT '排序',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '状态：0停用 1正常',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  `update_time` int unsigned NOT NULL DEFAULT '0',
  `delete_time` int unsigned DEFAULT NULL,
  `remark` varchar(200) NOT NULL DEFAULT '' COMMENT '备注',
  `tenant_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_job_tenant_id` (`tenant_id`,`id`),
  UNIQUE KEY `uk_job_tenant_active_name` (`tenant_id`,`active_name`),
  UNIQUE KEY `uk_job_tenant_active_code` (`tenant_id`,`active_code`),
  KEY `idx_code` (`code`),
  KEY `idx_job_tenant_code` (`tenant_id`,`code`),
  CONSTRAINT `fk_job_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `pa_tenant` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='岗位';
SQL,
        'pa_login_challenge' => <<<'SQL'
CREATE TABLE `pa_login_challenge` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `challenge_key` char(26) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `account_id` bigint unsigned NOT NULL,
  `purpose` varchar(32) NOT NULL,
  `client_key` varchar(64) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `source_session_key` char(26) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent_hash` char(64) DEFAULT NULL,
  `expires_at` datetime(3) NOT NULL,
  `used_at` datetime(3) DEFAULT NULL,
  `revoked_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_login_challenge_key` (`challenge_key`),
  UNIQUE KEY `uk_login_challenge_token` (`token_hash`),
  KEY `idx_login_challenge_account` (`account_id`,`status`,`expires_at`),
  CONSTRAINT `fk_login_challenge_account` FOREIGN KEY (`account_id`) REFERENCES `pa_account` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_login_challenge_client` CHECK (regexp_like(`client_key`,_utf8mb4'^[a-z][a-z0-9-]{0,63}$',_utf8mb4'c')),
  CONSTRAINT `chk_login_challenge_purpose` CHECK ((`purpose` in (_utf8mb4'tenant_login',_utf8mb4'tenant_switch'))),
  CONSTRAINT `chk_login_challenge_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'used',_utf8mb4'revoked',_utf8mb4'expired')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_system_menu' => <<<'SQL'
CREATE TABLE `pa_system_menu` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `key` varchar(160) NOT NULL,
  `module_key` varchar(96) NOT NULL,
  `source` varchar(16) NOT NULL DEFAULT 'module',
  `scope` varchar(16) NOT NULL,
  `parent_key` varchar(160) DEFAULT NULL,
  `type` varchar(16) NOT NULL,
  `name` varchar(160) NOT NULL,
  `route_name` varchar(160) DEFAULT NULL,
  `route_path` varchar(255) DEFAULT NULL,
  `component_key` varchar(160) DEFAULT NULL,
  `icon` varchar(64) DEFAULT NULL,
  `sort_order` int NOT NULL DEFAULT '0',
  `required_permission_id` bigint unsigned DEFAULT NULL,
  `client_keys_json` json NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `manifest_digest` char(64) NOT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  `upstream_defaults_json` json DEFAULT NULL,
  `menu_conflict_json` json DEFAULT NULL,
  `is_show` tinyint NOT NULL DEFAULT '1',
  `is_cache` tinyint NOT NULL DEFAULT '0',
  `is_disable` tinyint NOT NULL DEFAULT '0',
  `instance_permission_id` bigint unsigned DEFAULT NULL,
  `navigation_mode` varchar(24) NOT NULL DEFAULT 'route',
  `default_member` tinyint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_system_menu_key` (`key`),
  UNIQUE KEY `uk_menu_route_name` (`scope`,`route_name`),
  KEY `idx_menu_module` (`module_key`,`scope`,`status`,`sort_order`),
  KEY `fk_menu_permission` (`required_permission_id`),
  KEY `fk_menu_instance_permission` (`instance_permission_id`),
  CONSTRAINT `fk_menu_instance_permission` FOREIGN KEY (`instance_permission_id`) REFERENCES `pa_permission` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_menu_permission` FOREIGN KEY (`required_permission_id`) REFERENCES `pa_permission` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_menu_page` CHECK (((`type` <> _utf8mb4'page') or ((`route_name` is not null) and (`component_key` is not null) and ((`required_permission_id` is not null) or ((`scope` = _utf8mb4'tenant') and (`source` = _utf8mb4'custom')))))),
  CONSTRAINT `chk_menu_scope` CHECK ((`scope` in (_utf8mb4'platform',_utf8mb4'tenant'))),
  CONSTRAINT `chk_menu_source` CHECK ((`source` in (_utf8mb4'system',_utf8mb4'module',_utf8mb4'custom'))),
  CONSTRAINT `chk_menu_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'retired'))),
  CONSTRAINT `chk_system_menu_type` CHECK ((`type` in (_utf8mb4'group',_utf8mb4'page',_utf8mb4'link',_utf8mb4'action',_utf8mb4'operation')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_platform_operator' => <<<'SQL'
CREATE TABLE `pa_platform_operator` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `account_id` bigint unsigned NOT NULL,
  `display_name` varchar(120) DEFAULT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `security_revision` bigint unsigned NOT NULL DEFAULT '1',
  `suspended_at` datetime(3) DEFAULT NULL,
  `closed_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_platform_operator_account` (`account_id`),
  KEY `idx_platform_operator_status` (`status`,`id`),
  CONSTRAINT `fk_platform_operator_account` FOREIGN KEY (`account_id`) REFERENCES `pa_account` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_platform_operator_closed` CHECK ((((`status` = _utf8mb4'closed') and (`closed_at` is not null)) or (`status` <> _utf8mb4'closed'))),
  CONSTRAINT `chk_platform_operator_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'suspended',_utf8mb4'closed')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_platform_role_permission' => <<<'SQL'
CREATE TABLE `pa_platform_role_permission` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `platform_role_id` bigint unsigned NOT NULL,
  `permission_id` bigint unsigned NOT NULL,
  `granted_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_platform_role_permission` (`platform_role_id`,`permission_id`),
  KEY `fk_platform_role_permission_permission` (`permission_id`),
  CONSTRAINT `fk_platform_role_permission_permission` FOREIGN KEY (`permission_id`) REFERENCES `pa_permission` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_platform_role_permission_role` FOREIGN KEY (`platform_role_id`) REFERENCES `pa_platform_role` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_role' => <<<'SQL'
CREATE TABLE `pa_role` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` bigint unsigned NOT NULL,
  `key` varchar(96) NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `is_builtin` tinyint unsigned NOT NULL DEFAULT '0',
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `authorization_revision` bigint unsigned NOT NULL DEFAULT '1',
  `archived_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_role_tenant_id` (`tenant_id`,`id`),
  UNIQUE KEY `uk_role_key` (`tenant_id`,`key`),
  KEY `idx_role_status` (`tenant_id`,`status`,`id`),
  CONSTRAINT `fk_role_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `pa_tenant` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_role_builtin` CHECK ((`is_builtin` in (0,1))),
  CONSTRAINT `chk_role_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'disabled',_utf8mb4'archived')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_entry_binding' => <<<'SQL'
CREATE TABLE `pa_tenant_entry_binding` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` bigint unsigned NOT NULL,
  `host` varchar(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `client_key` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `status` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'active',
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant_entry_binding` (`host`,`client_key`),
  KEY `idx_tenant_entry_lookup` (`host`,`client_key`,`status`,`tenant_id`),
  KEY `fk_tenant_entry_binding_tenant` (`tenant_id`),
  CONSTRAINT `fk_tenant_entry_binding_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `pa_tenant` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_tenant_entry_binding_client` CHECK (regexp_like(`client_key`,_utf8mb4'^[a-z][a-z0-9-]{0,63}$',_utf8mb4'c')),
  CONSTRAINT `chk_tenant_entry_binding_host` CHECK (((`host` = lower(`host`)) and (char_length(`host`) between 1 and 253))),
  CONSTRAINT `chk_tenant_entry_binding_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'disabled')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_platform_operator_role' => <<<'SQL'
CREATE TABLE `pa_platform_operator_role` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `platform_operator_id` bigint unsigned NOT NULL,
  `platform_role_id` bigint unsigned NOT NULL,
  `assigned_by_operator_id` bigint unsigned DEFAULT NULL,
  `assigned_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_platform_operator_role` (`platform_operator_id`,`platform_role_id`),
  KEY `fk_platform_operator_role_role` (`platform_role_id`),
  KEY `fk_platform_operator_role_assigner` (`assigned_by_operator_id`),
  CONSTRAINT `fk_platform_operator_role_assigner` FOREIGN KEY (`assigned_by_operator_id`) REFERENCES `pa_platform_operator` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_platform_operator_role_operator` FOREIGN KEY (`platform_operator_id`) REFERENCES `pa_platform_operator` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_platform_operator_role_role` FOREIGN KEY (`platform_role_id`) REFERENCES `pa_platform_role` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_platform_session' => <<<'SQL'
CREATE TABLE `pa_platform_session` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `session_key` char(26) NOT NULL,
  `account_id` bigint unsigned NOT NULL,
  `platform_operator_id` bigint unsigned NOT NULL,
  `client_key` varchar(64) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `account_security_revision` bigint unsigned NOT NULL,
  `operator_security_revision` bigint unsigned NOT NULL,
  `issued_at` datetime(3) NOT NULL,
  `last_seen_at` datetime(3) NOT NULL,
  `idle_expires_at` datetime(3) NOT NULL,
  `absolute_expires_at` datetime(3) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent_hash` char(64) DEFAULT NULL,
  `revoked_at` datetime(3) DEFAULT NULL,
  `revoke_reason` varchar(64) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_platform_session_key` (`session_key`),
  KEY `idx_platform_session_operator` (`platform_operator_id`,`status`,`absolute_expires_at`),
  KEY `idx_platform_session_account` (`account_id`,`status`,`absolute_expires_at`),
  CONSTRAINT `fk_platform_session_account` FOREIGN KEY (`account_id`) REFERENCES `pa_account` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_platform_session_operator` FOREIGN KEY (`platform_operator_id`) REFERENCES `pa_platform_operator` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_platform_session_client` CHECK ((`client_key` = _utf8mb4'platform-web')),
  CONSTRAINT `chk_platform_session_expiry` CHECK ((`idle_expires_at` <= `absolute_expires_at`)),
  CONSTRAINT `chk_platform_session_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'revoked',_utf8mb4'expired')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_member' => <<<'SQL'
CREATE TABLE `pa_tenant_member` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` bigint unsigned NOT NULL,
  `account_id` bigint unsigned NOT NULL,
  `member_no` varchar(64) DEFAULT NULL,
  `display_name` varchar(120) DEFAULT NULL,
  `member_type` varchar(32) NOT NULL DEFAULT 'internal',
  `primary_department_id` bigint unsigned DEFAULT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'pending',
  `security_revision` bigint unsigned NOT NULL DEFAULT '1',
  `authorization_revision` bigint unsigned NOT NULL DEFAULT '1',
  `joined_at` datetime(3) DEFAULT NULL,
  `suspended_at` datetime(3) DEFAULT NULL,
  `left_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant_member_tenant_id` (`tenant_id`,`id`),
  UNIQUE KEY `uk_tenant_member_account` (`tenant_id`,`account_id`),
  UNIQUE KEY `uk_tenant_member_no` (`tenant_id`,`member_no`),
  KEY `idx_member_department` (`tenant_id`,`primary_department_id`,`status`),
  KEY `fk_tenant_member_account` (`account_id`),
  CONSTRAINT `fk_tenant_member_account` FOREIGN KEY (`account_id`) REFERENCES `pa_account` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_tenant_member_department` FOREIGN KEY (`tenant_id`, `primary_department_id`) REFERENCES `pa_department` (`tenant_id`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_tenant_member_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `pa_tenant` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_tenant_member_status` CHECK ((`status` in (_utf8mb4'pending',_utf8mb4'active',_utf8mb4'suspended',_utf8mb4'left'))),
  CONSTRAINT `chk_tenant_member_type` CHECK ((`member_type` in (_utf8mb4'internal',_utf8mb4'external')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_data_permission' => <<<'SQL'
CREATE TABLE `pa_data_permission` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `resource_key` varchar(160) NOT NULL DEFAULT 'default',
  `scope_type` varchar(32) NOT NULL DEFAULT 'self',
  `custom_targets_json` json DEFAULT NULL,
  `condition_groups_json` json DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `valid_from` datetime(3) DEFAULT NULL,
  `valid_until` datetime(3) DEFAULT NULL,
  `revision` bigint unsigned NOT NULL DEFAULT '1',
  `reason` varchar(300) DEFAULT NULL,
  `created_by_member_id` bigint unsigned NOT NULL,
  `updated_by_member_id` bigint unsigned NOT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  `archived_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_data_policy_tenant_id` (`tenant_id`,`id`),
  UNIQUE KEY `uk_data_policy` (`tenant_id`,`role_id`,`resource_key`),
  KEY `idx_data_policy_active` (`tenant_id`,`role_id`,`status`),
  KEY `fk_data_policy_creator` (`tenant_id`,`created_by_member_id`),
  KEY `fk_data_policy_updater` (`tenant_id`,`updated_by_member_id`),
  CONSTRAINT `fk_data_policy_creator` FOREIGN KEY (`tenant_id`, `created_by_member_id`) REFERENCES `pa_tenant_member` (`tenant_id`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_data_policy_role` FOREIGN KEY (`tenant_id`, `role_id`) REFERENCES `pa_role` (`tenant_id`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_data_policy_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `pa_tenant` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_data_policy_updater` FOREIGN KEY (`tenant_id`, `updated_by_member_id`) REFERENCES `pa_tenant_member` (`tenant_id`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_data_permission_scope` CHECK ((`scope_type` in (_utf8mb4'all',_utf8mb4'dept_and_sub',_utf8mb4'dept',_utf8mb4'custom_dept',_utf8mb4'self',_utf8mb4'rules'))),
  CONSTRAINT `chk_data_permission_validity` CHECK (((`valid_from` is null) or (`valid_until` is null) or (`valid_from` < `valid_until`))),
  CONSTRAINT `chk_data_policy_archived` CHECK ((((`status` = _utf8mb4'archived') and (`archived_at` is not null)) or (`status` <> _utf8mb4'archived'))),
  CONSTRAINT `chk_data_policy_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'disabled',_utf8mb4'archived')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_member_role' => <<<'SQL'
CREATE TABLE `pa_member_role` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` bigint unsigned NOT NULL,
  `tenant_member_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `assigned_by_member_id` bigint unsigned DEFAULT NULL,
  `assigned_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_member_role` (`tenant_id`,`tenant_member_id`,`role_id`),
  KEY `fk_member_role_role` (`tenant_id`,`role_id`),
  KEY `fk_member_role_assigner` (`tenant_id`,`assigned_by_member_id`),
  CONSTRAINT `fk_member_role_assigner` FOREIGN KEY (`tenant_id`, `assigned_by_member_id`) REFERENCES `pa_tenant_member` (`tenant_id`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_member_role_member` FOREIGN KEY (`tenant_id`, `tenant_member_id`) REFERENCES `pa_tenant_member` (`tenant_id`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_member_role_role` FOREIGN KEY (`tenant_id`, `role_id`) REFERENCES `pa_role` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_member_job' => <<<'SQL'
CREATE TABLE `pa_member_job` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` bigint unsigned NOT NULL,
  `tenant_member_id` bigint unsigned NOT NULL,
  `job_id` int unsigned NOT NULL,
  `assigned_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_member_job` (`tenant_id`,`tenant_member_id`,`job_id`),
  KEY `idx_member_job_job` (`tenant_id`,`job_id`),
  CONSTRAINT `fk_member_job_job` FOREIGN KEY (`tenant_id`, `job_id`) REFERENCES `pa_job` (`tenant_id`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_member_job_member` FOREIGN KEY (`tenant_id`, `tenant_member_id`) REFERENCES `pa_tenant_member` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_platform_session_token' => <<<'SQL'
CREATE TABLE `pa_platform_session_token` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `session_id` bigint unsigned NOT NULL,
  `token_type` varchar(16) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `parent_token_id` bigint unsigned DEFAULT NULL,
  `replaced_by_token_id` bigint unsigned DEFAULT NULL,
  `expires_at` datetime(3) NOT NULL,
  `used_at` datetime(3) DEFAULT NULL,
  `revoked_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_platform_session_token_hash` (`token_hash`),
  KEY `idx_platform_session_token_active` (`session_id`,`token_type`,`status`,`expires_at`),
  KEY `fk_platform_token_parent` (`parent_token_id`),
  KEY `fk_platform_token_replacement` (`replaced_by_token_id`),
  CONSTRAINT `fk_platform_token_parent` FOREIGN KEY (`parent_token_id`) REFERENCES `pa_platform_session_token` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_platform_token_replacement` FOREIGN KEY (`replaced_by_token_id`) REFERENCES `pa_platform_session_token` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_platform_token_session` FOREIGN KEY (`session_id`) REFERENCES `pa_platform_session` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_platform_token_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'used',_utf8mb4'revoked',_utf8mb4'expired'))),
  CONSTRAINT `chk_platform_token_type` CHECK ((`token_type` in (_utf8mb4'access',_utf8mb4'refresh')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_role_permission' => <<<'SQL'
CREATE TABLE `pa_role_permission` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `permission_id` bigint unsigned NOT NULL,
  `granted_by_member_id` bigint unsigned DEFAULT NULL,
  `granted_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_role_permission` (`tenant_id`,`role_id`,`permission_id`),
  KEY `fk_role_permission_permission` (`permission_id`),
  KEY `fk_role_permission_granter` (`tenant_id`,`granted_by_member_id`),
  CONSTRAINT `fk_role_permission_granter` FOREIGN KEY (`tenant_id`, `granted_by_member_id`) REFERENCES `pa_tenant_member` (`tenant_id`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_role_permission_permission` FOREIGN KEY (`permission_id`) REFERENCES `pa_permission` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_role_permission_role` FOREIGN KEY (`tenant_id`, `role_id`) REFERENCES `pa_role` (`tenant_id`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_owner_invitation' => <<<'SQL'
CREATE TABLE `pa_tenant_owner_invitation` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` bigint unsigned NOT NULL,
  `email_normalized` varchar(255) NOT NULL,
  `display_name` varchar(120) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `delivery_status` varchar(32) NOT NULL DEFAULT 'pending_delivery',
  `delivery_provider` varchar(64) DEFAULT NULL,
  `delivery_message_id` varchar(190) DEFAULT NULL,
  `delivery_attempts` int unsigned NOT NULL DEFAULT '0',
  `delivery_error_code` varchar(96) DEFAULT NULL,
  `last_delivery_at` datetime(3) DEFAULT NULL,
  `generation` int unsigned NOT NULL DEFAULT '1',
  `expires_at` datetime(3) NOT NULL,
  `accepted_at` datetime(3) DEFAULT NULL,
  `revoked_at` datetime(3) DEFAULT NULL,
  `accepted_account_id` bigint unsigned DEFAULT NULL,
  `accepted_member_id` bigint unsigned DEFAULT NULL,
  `invited_by_operator_id` bigint unsigned NOT NULL,
  `revoked_by_operator_id` bigint unsigned DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  `pending_tenant_id` bigint unsigned GENERATED ALWAYS AS ((case when (`status` = _utf8mb4'pending') then `tenant_id` else NULL end)) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_owner_invitation_token_hash` (`token_hash`),
  UNIQUE KEY `uk_owner_invitation_pending_tenant` (`pending_tenant_id`),
  KEY `idx_owner_invitation_tenant_time` (`tenant_id`,`created_at`,`id`),
  KEY `idx_owner_invitation_status_expiry` (`status`,`expires_at`,`id`),
  KEY `fk_owner_invitation_account` (`accepted_account_id`),
  KEY `fk_owner_invitation_member` (`tenant_id`,`accepted_member_id`),
  KEY `fk_owner_invitation_inviter` (`invited_by_operator_id`),
  KEY `fk_owner_invitation_revoker` (`revoked_by_operator_id`),
  CONSTRAINT `fk_owner_invitation_account` FOREIGN KEY (`accepted_account_id`) REFERENCES `pa_account` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_owner_invitation_inviter` FOREIGN KEY (`invited_by_operator_id`) REFERENCES `pa_platform_operator` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_owner_invitation_member` FOREIGN KEY (`tenant_id`, `accepted_member_id`) REFERENCES `pa_tenant_member` (`tenant_id`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_owner_invitation_revoker` FOREIGN KEY (`revoked_by_operator_id`) REFERENCES `pa_platform_operator` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_owner_invitation_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `pa_tenant` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_owner_invitation_accepted` CHECK ((((`status` = _utf8mb4'accepted') and (`accepted_at` is not null) and (`accepted_account_id` is not null) and (`accepted_member_id` is not null)) or ((`status` <> _utf8mb4'accepted') and (`accepted_at` is null) and (`accepted_account_id` is null) and (`accepted_member_id` is null)))),
  CONSTRAINT `chk_owner_invitation_delivery_status` CHECK ((`delivery_status` in (_utf8mb4'pending_delivery',_utf8mb4'sent',_utf8mb4'failed'))),
  CONSTRAINT `chk_owner_invitation_revoked` CHECK ((((`status` = _utf8mb4'revoked') and (`revoked_at` is not null) and (`revoked_by_operator_id` is not null)) or ((`status` <> _utf8mb4'revoked') and (`revoked_at` is null) and (`revoked_by_operator_id` is null)))),
  CONSTRAINT `chk_owner_invitation_status` CHECK ((`status` in (_utf8mb4'pending',_utf8mb4'accepted',_utf8mb4'revoked',_utf8mb4'expired')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_session' => <<<'SQL'
CREATE TABLE `pa_tenant_session` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `session_key` char(26) NOT NULL,
  `tenant_id` bigint unsigned NOT NULL,
  `account_id` bigint unsigned NOT NULL,
  `tenant_member_id` bigint unsigned NOT NULL,
  `client_key` varchar(64) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `account_security_revision` bigint unsigned NOT NULL,
  `tenant_security_revision` bigint unsigned NOT NULL,
  `member_security_revision` bigint unsigned NOT NULL,
  `issued_at` datetime(3) NOT NULL,
  `last_seen_at` datetime(3) NOT NULL,
  `idle_expires_at` datetime(3) NOT NULL,
  `absolute_expires_at` datetime(3) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent_hash` char(64) DEFAULT NULL,
  `revoked_at` datetime(3) DEFAULT NULL,
  `revoke_reason` varchar(64) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant_session_key` (`session_key`),
  KEY `idx_tenant_session_member` (`tenant_id`,`tenant_member_id`,`status`,`absolute_expires_at`),
  KEY `idx_tenant_session_account` (`account_id`,`status`,`absolute_expires_at`),
  CONSTRAINT `fk_tenant_session_account` FOREIGN KEY (`account_id`) REFERENCES `pa_account` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_tenant_session_member` FOREIGN KEY (`tenant_id`, `tenant_member_id`) REFERENCES `pa_tenant_member` (`tenant_id`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_tenant_session_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `pa_tenant` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_tenant_session_client` CHECK (((char_length(`client_key`) between 1 and 64) and regexp_like(`client_key`,_utf8mb4'^[a-z]',_utf8mb4'c') and (not(regexp_like(`client_key`,_utf8mb4'[^a-z0-9-]',_utf8mb4'c'))))),
  CONSTRAINT `chk_tenant_session_expiry` CHECK ((`idle_expires_at` <= `absolute_expires_at`)),
  CONSTRAINT `chk_tenant_session_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'revoked',_utf8mb4'expired')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_session_token' => <<<'SQL'
CREATE TABLE `pa_tenant_session_token` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `session_id` bigint unsigned NOT NULL,
  `token_type` varchar(16) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `parent_token_id` bigint unsigned DEFAULT NULL,
  `replaced_by_token_id` bigint unsigned DEFAULT NULL,
  `expires_at` datetime(3) NOT NULL,
  `used_at` datetime(3) DEFAULT NULL,
  `revoked_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant_session_token_hash` (`token_hash`),
  KEY `idx_tenant_session_token_active` (`session_id`,`token_type`,`status`,`expires_at`),
  KEY `fk_tenant_token_parent` (`parent_token_id`),
  KEY `fk_tenant_token_replacement` (`replaced_by_token_id`),
  CONSTRAINT `fk_tenant_token_parent` FOREIGN KEY (`parent_token_id`) REFERENCES `pa_tenant_session_token` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_tenant_token_replacement` FOREIGN KEY (`replaced_by_token_id`) REFERENCES `pa_tenant_session_token` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_tenant_token_session` FOREIGN KEY (`session_id`) REFERENCES `pa_tenant_session` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_tenant_token_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'used',_utf8mb4'revoked',_utf8mb4'expired'))),
  CONSTRAINT `chk_tenant_token_type` CHECK ((`token_type` in (_utf8mb4'access',_utf8mb4'refresh')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_system_api' => <<<'SQL'
CREATE TABLE `pa_system_api` (
  `id` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `method` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `path` varchar(512) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `audience` varchar(32) NOT NULL,
  `module_key` varchar(96) NOT NULL,
  `access_mode` varchar(64) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `default_permission_keys` json NOT NULL,
  `prerequisite_permission_keys` json NOT NULL,
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  `retired_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_api_endpoint` (`method`,`path`,`audience`),
  KEY `idx_api_owner` (`module_key`,`status`),
  CONSTRAINT `chk_api_endpoint_audience` CHECK ((`audience` in (_utf8mb4'tenant',_utf8mb4'platform',_utf8mb4'member',_utf8mb4'installation'))),
  CONSTRAINT `chk_api_endpoint_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'retired')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_device_credential' => <<<'SQL'
CREATE TABLE `pa_device_credential` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` bigint unsigned NOT NULL,
  `credential_key` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `revision` bigint unsigned NOT NULL DEFAULT '1',
  `client_key` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `device_fingerprint_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `credential_public_key` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `key_fingerprint` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `credential_signature` char(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `status` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'enrolled',
  `bound_installation_key` char(36) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `bound_at` datetime(3) DEFAULT NULL,
  `bound_by_member_id` bigint unsigned DEFAULT NULL,
  `revocation_epoch` bigint unsigned NOT NULL DEFAULT '0',
  `revoked_at` datetime(3) DEFAULT NULL,
  `revoked_by_member_id` bigint unsigned DEFAULT NULL,
  `revoke_reason` varchar(1000) COLLATE utf8mb4_bin DEFAULT NULL,
  `revoke_source_command_key` char(36) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `revoke_input_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `revoke_source_result_json` json DEFAULT NULL,
  `revoke_basis_json` json DEFAULT NULL,
  `enroll_source_command_key` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `enroll_input_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `enroll_source_result_json` json NOT NULL,
  `enroll_basis_json` json NOT NULL,
  `created_at` datetime(3) NOT NULL,
  `created_by_member_id` bigint unsigned NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  `updated_by_member_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_device_credential_key` (`tenant_id`,`credential_key`),
  UNIQUE KEY `uq_device_credential_tenant_id` (`tenant_id`,`id`),
  UNIQUE KEY `uq_device_credential_public_key` (`tenant_id`,`key_fingerprint`),
  UNIQUE KEY `uq_device_credential_enroll_command` (`tenant_id`,`enroll_source_command_key`),
  UNIQUE KEY `uq_device_credential_revoke_command` (`tenant_id`,`revoke_source_command_key`),
  KEY `ix_device_credential_installation` (`tenant_id`,`bound_installation_key`),
  KEY `ix_device_credential_status` (`tenant_id`,`status`,`credential_key`),
  KEY `fk_device_credential_creator` (`tenant_id`,`created_by_member_id`),
  KEY `fk_device_credential_updater` (`tenant_id`,`updated_by_member_id`),
  KEY `fk_device_credential_binder` (`tenant_id`,`bound_by_member_id`),
  KEY `fk_device_credential_revoker` (`tenant_id`,`revoked_by_member_id`),
  CONSTRAINT `fk_device_credential_binder` FOREIGN KEY (`tenant_id`, `bound_by_member_id`) REFERENCES `pa_tenant_member` (`tenant_id`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_device_credential_creator` FOREIGN KEY (`tenant_id`, `created_by_member_id`) REFERENCES `pa_tenant_member` (`tenant_id`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_device_credential_revoker` FOREIGN KEY (`tenant_id`, `revoked_by_member_id`) REFERENCES `pa_tenant_member` (`tenant_id`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_device_credential_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `pa_tenant` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_device_credential_updater` FOREIGN KEY (`tenant_id`, `updated_by_member_id`) REFERENCES `pa_tenant_member` (`tenant_id`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `ck_device_credential_binding_group` CHECK ((((`bound_installation_key` is null) and (`bound_at` is null) and (`bound_by_member_id` is null) and (`status` in (_ascii'enrolled',_ascii'revoked'))) or ((`bound_installation_key` is not null) and (`bound_at` is not null) and (`bound_by_member_id` is not null) and (`status` in (_ascii'bound',_ascii'revoked'))))),
  CONSTRAINT `ck_device_credential_revision` CHECK ((`revision` >= 1)),
  CONSTRAINT `ck_device_credential_revocation_group` CHECK ((((`status` in (_ascii'enrolled',_ascii'bound')) and (`revocation_epoch` = 0) and (`revoked_at` is null) and (`revoked_by_member_id` is null) and (`revoke_reason` is null)) or ((`status` = _ascii'revoked') and (`revocation_epoch` >= 1) and (`revoked_at` is not null) and (`revoked_by_member_id` is not null) and (`revoke_reason` is not null)))),
  CONSTRAINT `ck_device_credential_revoke_source_group` CHECK ((((`revoke_source_command_key` is null) and (`revoke_input_hash` is null) and (`revoke_source_result_json` is null) and (`revoke_basis_json` is null)) or ((`revoke_source_command_key` is not null) and (`revoke_input_hash` is not null) and (`revoke_source_result_json` is not null) and (`revoke_basis_json` is not null) and (`status` = _utf8mb4'revoked')))),
  CONSTRAINT `ck_device_credential_status` CHECK ((`status` in (_ascii'enrolled',_ascii'bound',_ascii'revoked')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
SQL,
        'pa_menu_api_binding_state' => <<<'SQL'
CREATE TABLE `pa_menu_api_binding_state` (
  `menu_id` bigint unsigned NOT NULL,
  `tenant_id` bigint unsigned NOT NULL DEFAULT '0',
  `revision` bigint unsigned NOT NULL,
  `platform_override` tinyint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`menu_id`,`tenant_id`),
  CONSTRAINT `fk_menu_api_bound_menu` FOREIGN KEY (`menu_id`) REFERENCES `pa_system_menu` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_menu_api_binding' => <<<'SQL'
CREATE TABLE `pa_menu_api_binding` (
  `menu_id` bigint unsigned NOT NULL,
  `tenant_id` bigint unsigned NOT NULL DEFAULT '0',
  `api_id` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`menu_id`,`tenant_id`,`api_id`),
  KEY `idx_menu_api_by_endpoint` (`tenant_id`,`api_id`,`menu_id`),
  KEY `fk_menu_api_bound_endpoint` (`api_id`),
  CONSTRAINT `fk_menu_api_binding_state` FOREIGN KEY (`menu_id`, `tenant_id`) REFERENCES `pa_menu_api_binding_state` (`menu_id`, `tenant_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_menu_api_bound_endpoint` FOREIGN KEY (`api_id`) REFERENCES `pa_system_api` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_permission_api' => <<<'SQL'
CREATE TABLE `pa_permission_api` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `permission_id` bigint unsigned NOT NULL,
  `api_id` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `created_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_permission_api` (`permission_id`,`api_id`),
  KEY `idx_permission_api_endpoint` (`api_id`),
  CONSTRAINT `fk_permission_api_endpoint` FOREIGN KEY (`api_id`) REFERENCES `pa_system_api` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_permission_api_permission` FOREIGN KEY (`permission_id`) REFERENCES `pa_permission` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_platform_role_authorization_source' => <<<'SQL'
CREATE TABLE `pa_platform_role_authorization_source` (
  `id` tinyint unsigned NOT NULL,
  `mode` varchar(16) NOT NULL DEFAULT 'legacy',
  `changed_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `chk_platform_role_source` CHECK ((`mode` in (_utf8mb4'legacy',_utf8mb4'direct')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_role_node_state' => <<<'SQL'
CREATE TABLE `pa_tenant_role_node_state` (
  `tenant_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`tenant_id`,`role_id`),
  CONSTRAINT `fk_tenant_role_node_role` FOREIGN KEY (`tenant_id`, `role_id`) REFERENCES `pa_role` (`tenant_id`, `id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_role_node' => <<<'SQL'
CREATE TABLE `pa_tenant_role_node` (
  `tenant_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `menu_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`tenant_id`,`role_id`,`menu_id`),
  KEY `idx_tenant_role_node_by_menu` (`tenant_id`,`menu_id`,`role_id`),
  KEY `fk_tenant_role_node_menu` (`menu_id`),
  CONSTRAINT `fk_tenant_role_node_menu` FOREIGN KEY (`menu_id`) REFERENCES `pa_system_menu` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_tenant_role_node_state` FOREIGN KEY (`tenant_id`, `role_id`) REFERENCES `pa_tenant_role_node_state` (`tenant_id`, `role_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_standalone_api' => <<<'SQL'
CREATE TABLE `pa_tenant_standalone_api` (
  `api_id` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `required_module_key` varchar(96) DEFAULT NULL,
  PRIMARY KEY (`api_id`),
  CONSTRAINT `fk_tenant_standalone_endpoint` FOREIGN KEY (`api_id`) REFERENCES `pa_system_api` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_role_api' => <<<'SQL'
CREATE TABLE `pa_tenant_role_api` (
  `tenant_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `api_id` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`tenant_id`,`role_id`,`api_id`),
  KEY `fk_tenant_role_api_endpoint` (`api_id`),
  CONSTRAINT `fk_tenant_role_api_endpoint` FOREIGN KEY (`api_id`) REFERENCES `pa_tenant_standalone_api` (`api_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_tenant_role_api_state` FOREIGN KEY (`tenant_id`, `role_id`) REFERENCES `pa_tenant_role_node_state` (`tenant_id`, `role_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_direct_operation' => <<<'SQL'
CREATE TABLE `pa_tenant_direct_operation` (
  `capability_key` varchar(160) NOT NULL,
  `module_key` varchar(96) NOT NULL,
  `is_core` tinyint unsigned NOT NULL,
  PRIMARY KEY (`capability_key`),
  CONSTRAINT `chk_tenant_direct_operation_core` CHECK ((`is_core` in (0,1)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_role_operation' => <<<'SQL'
CREATE TABLE `pa_tenant_role_operation` (
  `tenant_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `capability_key` varchar(160) NOT NULL,
  PRIMARY KEY (`tenant_id`,`role_id`,`capability_key`),
  KEY `fk_tenant_role_operation_capability` (`capability_key`),
  CONSTRAINT `fk_tenant_role_operation_capability` FOREIGN KEY (`capability_key`) REFERENCES `pa_tenant_direct_operation` (`capability_key`) ON DELETE RESTRICT,
  CONSTRAINT `fk_tenant_role_operation_state` FOREIGN KEY (`tenant_id`, `role_id`) REFERENCES `pa_tenant_role_node_state` (`tenant_id`, `role_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_node_capability' => <<<'SQL'
CREATE TABLE `pa_tenant_node_capability` (
  `menu_id` bigint unsigned NOT NULL,
  `capability_key` varchar(160) NOT NULL,
  `module_key` varchar(96) NOT NULL,
  `is_core` tinyint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`menu_id`,`capability_key`),
  KEY `idx_tenant_node_capability_key` (`capability_key`,`menu_id`),
  CONSTRAINT `fk_tenant_node_capability_menu` FOREIGN KEY (`menu_id`) REFERENCES `pa_system_menu` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_tenant_node_capability_core` CHECK ((`is_core` in (0,1)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_core_api' => <<<'SQL'
CREATE TABLE `pa_tenant_core_api` (
  `api_id` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`api_id`),
  CONSTRAINT `fk_tenant_core_api` FOREIGN KEY (`api_id`) REFERENCES `pa_system_api` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_default_member_api' => <<<'SQL'
CREATE TABLE `pa_tenant_default_member_api` (
  `menu_id` bigint unsigned NOT NULL,
  `api_id` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`menu_id`,`api_id`),
  KEY `idx_tenant_default_member_api` (`api_id`),
  CONSTRAINT `fk_tenant_default_member_api_endpoint` FOREIGN KEY (`api_id`) REFERENCES `pa_system_api` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_tenant_default_member_api_menu` FOREIGN KEY (`menu_id`) REFERENCES `pa_system_menu` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_platform_role_direct_state' => <<<'SQL'
CREATE TABLE `pa_platform_role_direct_state` (
  `platform_role_id` bigint unsigned NOT NULL,
  `role_revision` bigint unsigned NOT NULL,
  `explicit_empty` tinyint unsigned NOT NULL,
  `catalog_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `approved_permission_keys_json` json NOT NULL,
  `auxiliary_permission_keys_json` json NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`platform_role_id`),
  CONSTRAINT `fk_platform_direct_role` FOREIGN KEY (`platform_role_id`) REFERENCES `pa_platform_role` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_platform_direct_empty` CHECK ((`explicit_empty` in (0,1)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_platform_role_node' => <<<'SQL'
CREATE TABLE `pa_platform_role_node` (
  `platform_role_id` bigint unsigned NOT NULL,
  `node_key` varchar(160) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  PRIMARY KEY (`platform_role_id`,`node_key`),
  CONSTRAINT `fk_platform_node_role` FOREIGN KEY (`platform_role_id`) REFERENCES `pa_platform_role_direct_state` (`platform_role_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_platform_role_node_api' => <<<'SQL'
CREATE TABLE `pa_platform_role_node_api` (
  `platform_role_id` bigint unsigned NOT NULL,
  `node_key` varchar(160) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `api_id` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`platform_role_id`,`node_key`,`api_id`),
  KEY `idx_platform_direct_api` (`api_id`),
  CONSTRAINT `fk_platform_node_api_endpoint` FOREIGN KEY (`api_id`) REFERENCES `pa_system_api` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_platform_node_api_node` FOREIGN KEY (`platform_role_id`, `node_key`) REFERENCES `pa_platform_role_node` (`platform_role_id`, `node_key`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_plan' => <<<'SQL'
CREATE TABLE `pa_plan` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) NOT NULL,
  `name` varchar(160) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `revision` bigint unsigned NOT NULL DEFAULT '1',
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  `direct_entitlements_ready` tinyint unsigned NOT NULL DEFAULT '0',
  `menu_selection_configured` tinyint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_plan_code` (`code`),
  CONSTRAINT `chk_plan_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'inactive')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_plan_node_capability' => <<<'SQL'
CREATE TABLE `pa_plan_node_capability` (
  `plan_id` bigint unsigned NOT NULL,
  `capability_key` varchar(160) NOT NULL,
  PRIMARY KEY (`plan_id`,`capability_key`),
  CONSTRAINT `fk_plan_node_capability_plan` FOREIGN KEY (`plan_id`) REFERENCES `pa_plan` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_plan_api_entitlement' => <<<'SQL'
CREATE TABLE `pa_plan_api_entitlement` (
  `plan_id` bigint unsigned NOT NULL,
  `api_id` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`plan_id`,`api_id`),
  KEY `fk_plan_api_entitlement_api` (`api_id`),
  CONSTRAINT `fk_plan_api_entitlement_api` FOREIGN KEY (`api_id`) REFERENCES `pa_system_api` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_plan_api_entitlement_plan` FOREIGN KEY (`plan_id`) REFERENCES `pa_plan` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_plan_menu' => <<<'SQL'
CREATE TABLE `pa_plan_menu` (
  `plan_id` bigint unsigned NOT NULL,
  `menu_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`plan_id`,`menu_id`),
  KEY `fk_plan_menu_menu` (`menu_id`),
  CONSTRAINT `fk_plan_menu_menu` FOREIGN KEY (`menu_id`) REFERENCES `pa_system_menu` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_plan_menu_plan` FOREIGN KEY (`plan_id`) REFERENCES `pa_plan` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_plan_permission' => <<<'SQL'
CREATE TABLE `pa_plan_permission` (
  `plan_id` bigint unsigned NOT NULL,
  `permission_key` varchar(160) NOT NULL,
  PRIMARY KEY (`plan_id`,`permission_key`),
  KEY `idx_plan_permission` (`permission_key`),
  CONSTRAINT `fk_plan_permission_permission` FOREIGN KEY (`permission_key`) REFERENCES `pa_permission` (`key`) ON DELETE RESTRICT,
  CONSTRAINT `fk_plan_permission_plan` FOREIGN KEY (`plan_id`) REFERENCES `pa_plan` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_license' => <<<'SQL'
CREATE TABLE `pa_tenant_license` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` bigint unsigned NOT NULL,
  `plan_id` bigint unsigned NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `effective_at` datetime(3) NOT NULL,
  `expires_at` datetime(3) DEFAULT NULL,
  `revision` bigint unsigned NOT NULL DEFAULT '1',
  `created_at` datetime(3) NOT NULL,
  `updated_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_tenant_license_plan` (`plan_id`),
  KEY `idx_tenant_license_tenant` (`tenant_id`,`id`),
  CONSTRAINT `fk_tenant_license_plan` FOREIGN KEY (`plan_id`) REFERENCES `pa_plan` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_tenant_license_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `pa_tenant` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_tenant_license_dates` CHECK (((`expires_at` is null) or (`expires_at` > `effective_at`))),
  CONSTRAINT `chk_tenant_license_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'suspended')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_license_renewal' => <<<'SQL'
CREATE TABLE `pa_tenant_license_renewal` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` bigint unsigned NOT NULL,
  `requested_by_member_id` bigint unsigned NOT NULL,
  `kind` varchar(16) NOT NULL,
  `license_revision` bigint unsigned NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `message` varchar(500) NOT NULL,
  `requested_at` datetime(3) NOT NULL,
  `reviewed_by_operator_id` bigint unsigned DEFAULT NULL,
  `review_note` varchar(500) DEFAULT NULL,
  `resolved_at` datetime(3) DEFAULT NULL,
  `pending_tenant_id` bigint unsigned GENERATED ALWAYS AS ((case when (`status` = _utf8mb4'pending') then `tenant_id` else NULL end)) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant_license_renewal_pending` (`pending_tenant_id`),
  KEY `idx_tenant_license_renewal_latest` (`tenant_id`,`id`),
  CONSTRAINT `fk_tenant_license_renewal_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `pa_tenant` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `chk_tenant_license_renewal_kind` CHECK ((`kind` in (_utf8mb4'initial',_utf8mb4'renewal',_utf8mb4'contact'))),
  CONSTRAINT `chk_tenant_license_renewal_status` CHECK ((`status` in (_utf8mb4'pending',_utf8mb4'approved',_utf8mb4'rejected')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_menu_presentation' => <<<'SQL'
CREATE TABLE `pa_tenant_menu_presentation` (
  `tenant_id` bigint unsigned NOT NULL,
  `menu_id` bigint unsigned NOT NULL,
  `name` varchar(160) DEFAULT NULL,
  `icon` varchar(64) DEFAULT NULL,
  `sort_order` int DEFAULT NULL,
  `is_show` tinyint unsigned DEFAULT NULL,
  PRIMARY KEY (`tenant_id`,`menu_id`),
  KEY `fk_tenant_menu_presentation_menu` (`menu_id`),
  CONSTRAINT `fk_tenant_menu_presentation_menu` FOREIGN KEY (`menu_id`) REFERENCES `pa_system_menu` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_tenant_menu_presentation_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `pa_tenant` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_tenant_menu_presentation_show` CHECK ((`is_show` in (0,1)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
        'pa_tenant_public_role_node_config' => <<<'SQL'
CREATE TABLE `pa_tenant_public_role_node_config` (
  `role_key` varchar(100) NOT NULL,
  `revision` bigint unsigned NOT NULL DEFAULT '0',
  `menu_ids` json DEFAULT NULL,
  PRIMARY KEY (`role_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
SQL,
    ];

    public function up(): void
    {
        $adapter = $this->getAdapter();
        while ($adapter instanceof WrapperInterface) {
            $adapter = $adapter->getAdapter();
        }
        if (!$adapter instanceof PdoAdapter) {
            throw new RuntimeException('InitialIdentitySchema requires the native PDO adapter.');
        }
        foreach (self::CREATE_SQL as $table => $definition) {
            if (!$adapter->hasTable($table)) {
                $this->execute($definition);
            }
        }
        $this->execute(<<<'SQL'
INSERT INTO pa_platform_role_authorization_source (id, mode)
SELECT 1, 'legacy' WHERE NOT EXISTS (
    SELECT 1 FROM pa_platform_role_authorization_source WHERE id = 1
)
SQL);
        $this->execute(<<<'SQL'
INSERT INTO pa_tenant_public_role_node_config (role_key)
SELECT 'core.tenant-member' WHERE NOT EXISTS (
    SELECT 1 FROM pa_tenant_public_role_node_config WHERE role_key = 'core.tenant-member'
)
SQL);
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Module data is retained. This initial schema migration cannot be rolled back.');
    }
}
