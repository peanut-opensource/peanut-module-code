<?php

declare(strict_types=1);

use Phinx\Migration\IrreversibleMigrationException;
use think\migration\Migrator;

final class RetainAiTaskOriginalPrompt extends Migrator
{
    public function up(): void
    {
        $tasks = $this->table('ai_task');
        if (!$tasks->hasColumn('original_prompt')) {
            $this->execute('ALTER TABLE pa_ai_task ADD COLUMN original_prompt MEDIUMTEXT DEFAULT NULL');
        }

        $this->execute(<<<'SQL'
            UPDATE pa_ai_task
               SET original_prompt = JSON_UNQUOTE(JSON_EXTRACT(request_payload, '$.prompt'))
             WHERE status = 'queued'
               AND original_prompt IS NULL
               AND JSON_TYPE(JSON_EXTRACT(request_payload, '$.prompt')) = 'STRING'
            SQL);
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Retain original AI task prompts.');
    }
}
