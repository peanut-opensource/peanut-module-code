<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\ImportExport\Controller;

use app\common\http\ApiProblem;
use PeanutAdmin\Modules\ImportExport\Engine\Application\ImportExportException;

final class ImportExportApiProblem
{
    public static function fromException(ImportExportException $exception): ApiProblem
    {
        $status = match ($exception->problemCode) {
            'IMPORT_EXPORT_PERMISSION_DENIED' => 403,
            'IMPORT_EXPORT_NOT_FOUND', 'IMPORT_EXPORT_FILE_UNAVAILABLE' => 404,
            'IMPORT_EXPORT_IDEMPOTENCY_CONFLICT', 'IMPORT_EXPORT_STATE_CONFLICT' => 409,
            'IMPORT_EXPORT_PROVIDER_UNAVAILABLE' => 503,
            default => 422,
        };
        return new ApiProblem($exception->problemCode, $status, 'Import/export request was rejected.');
    }
}
