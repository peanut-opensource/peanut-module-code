<?php
declare(strict_types=1);

// Process-local transport for the real worker, without a network or deployment.
namespace PeanutAdmin\Modules\Ops\Service;

final class DeliveryTransport
{
    public static bool $download;
    public static ?string $digest = null;
    public static array $receipt;
}

function curl_setopt(\CurlHandle $curl, int $option, mixed $value): bool
{
    if ($option === CURLOPT_POSTFIELDS) DeliveryTransport::$receipt = json_decode($value, true, 16, JSON_THROW_ON_ERROR);
    return true;
}

function curl_exec(\CurlHandle $curl): string
{
    return json_encode(['data'=>['version'=>'3.0.0','sha256'=>DeliveryTransport::$digest ?? str_repeat('a',64),
        'url'=>'https://fixture.invalid/package','migrations'=>1]], JSON_THROW_ON_ERROR);
}

function curl_getinfo(\CurlHandle $curl, int $option): int { return 200; }

namespace PeanutAdmin\Modules\Ops\Infrastructure;

function curl_exec(\CurlHandle $curl): bool { return \PeanutAdmin\Modules\Ops\Service\DeliveryTransport::$download; }
function curl_getinfo(\CurlHandle $curl, int $option): int { return 200; }
