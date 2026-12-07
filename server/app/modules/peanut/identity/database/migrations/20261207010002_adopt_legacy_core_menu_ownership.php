<?php

declare(strict_types=1);

use Phinx\Migration\IrreversibleMigrationException;
use think\migration\Migrator;

final class AdoptLegacyCoreMenuOwnership extends Migrator
{
    public function up(): void
    {
        // Legacy catalogs used "system" for these same built-in definitions.
        $this->execute("UPDATE pa_system_menu
            SET source = 'module'
            WHERE source = 'system' AND (
                (module_key = 'core' AND scope = 'tenant' AND `key` LIKE 'core.%')
                OR (module_key = 'platform' AND scope = 'platform' AND `key` LIKE 'platform.%')
            )");
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Preserve the migrated built-in menu ownership.');
    }
}
