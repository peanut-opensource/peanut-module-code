<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Workflow\Tests\Unit\Http;

use PeanutAdmin\Modules\Workflow\Http\WorkflowJsonProjection;
use PHPUnit\Framework\TestCase;

final class WorkflowJsonProjectionTest extends TestCase
{
    public function testScenarioFieldsIncludeNullableWithTheRuntimeDefault(): void
    {
        $fields = [
            'net_minor' => ['type' => 'integer'],
            'currency' => ['type' => 'enum', 'nullable' => false, 'values' => ['CNY']],
            'note' => ['type' => 'string', 'nullable' => true],
        ];

        $projection = WorkflowJsonProjection::scenario(['fields' => $fields, 'actions' => []]);

        self::assertInstanceOf(\stdClass::class, $projection['fields']);
        self::assertSame([
            'net_minor' => ['type' => 'integer', 'nullable' => false],
            'currency' => $fields['currency'],
            'note' => $fields['note'],
        ], (array) $projection['fields']);
        self::assertSame(['type' => 'integer'], $fields['net_minor']);
    }
}
