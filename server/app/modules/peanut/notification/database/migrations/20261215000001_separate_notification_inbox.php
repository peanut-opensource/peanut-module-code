<?php

declare(strict_types=1);

use Phinx\Migration\IrreversibleMigrationException;
use think\migration\Migrator;

/** Only previously delivered inbox messages become visible; SMS and unfinished jobs stay private. */
final class SeparateNotificationInbox extends Migrator
{
    public function up(): void
    {
        if (!$this->fetchRow("SHOW COLUMNS FROM pa_notification_message WHERE Field = 'inbox_delivered_at'")) {
            $this->execute('ALTER TABLE pa_notification_message ADD inbox_delivered_at DATETIME(3) NULL');
        }
        $this->execute(<<<'SQL'
UPDATE pa_notification_message m
JOIN pa_notification_outbox o ON o.tenant_id = m.tenant_id AND o.message_id = m.id
SET m.inbox_delivered_at = COALESCE(o.delivered_at, o.updated_at)
WHERE o.channel = 'inbox' AND o.status = 'delivered' AND m.inbox_delivered_at IS NULL
SQL);
        $this->execute(<<<'SQL'
ALTER TABLE pa_notification_outbox
  DROP CHECK chk_notification_outbox_channel,
  ADD CONSTRAINT chk_notification_channel_key CHECK (channel REGEXP '^[a-z][a-z0-9_]{0,15}$')
SQL);
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Synchronous inbox deliveries have no outbox records.');
    }
}
