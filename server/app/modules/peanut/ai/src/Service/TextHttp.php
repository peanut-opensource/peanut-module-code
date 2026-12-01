<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai\Service;

use CurlHandle;
use RuntimeException;
use UnexpectedValueException;

/** One immediate HTTPS attempt. Guzzle's cURL handler can resend on a failed rewind. */
final class TextHttp
{
    private const MAX_RESPONSE_BYTES = 8388608;

    /** @return array{int,string} */
    public static function post(string $url, array $headers, array $body, string $key, ?callable $consume = null, ?callable $continue = null): array
    {
        $streaming = $consume !== null;
        $headers += [
            'Accept' => $streaming ? 'text/event-stream' : 'application/json',
            'Content-Type' => 'application/json',
            'X-Client-Request-Id' => $key,
        ];
        $contentType = '';
        $completed = false;
        $response = '';
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('AI_TEXT_TRANSPORT_UNAVAILABLE');
        }

        try {
            $configured = curl_setopt_array($handle, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => TaskStore::json($body),
                CURLOPT_HTTPHEADER => array_map(static fn (string $name, string $value): string => "$name: $value", array_keys($headers), $headers),
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => $streaming ? 90 : 45,
                CURLOPT_NOPROGRESS => $continue === null,
                CURLOPT_XFERINFOFUNCTION => static fn (): int => $continue === null || $continue() ? 0 : 1,
                CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use (&$contentType): int {
                    if (str_starts_with($line, 'HTTP/')) {
                        $contentType = '';
                    } elseif (strncasecmp($line, 'Content-Type:', 13) === 0) {
                        $contentType = strtolower(trim(explode(';', substr($line, 13), 2)[0]));
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $chunk) use ($consume, &$contentType, &$response, &$completed): int {
                    $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                    if ($consume !== null) {
                        if ($status !== 200 || $contentType !== 'text/event-stream') {
                            return 0;
                        }
                        $completed = !$consume($chunk);
                        return $completed ? 0 : strlen($chunk);
                    }
                    if ($status >= 200 && $status < 300) {
                        if (strlen($response) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                            return 0;
                        }
                        $response .= $chunk;
                    }
                    return strlen($chunk);
                },
            ]);
            if (!$configured) {
                throw new RuntimeException('AI_TEXT_TRANSPORT_CONFIGURATION_FAILED');
            }
            $success = curl_exec($handle);
            $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if ($streaming && ($status !== 200 || $contentType !== 'text/event-stream')) {
                throw new UnexpectedValueException('AI_STREAM_RESPONSE_INVALID');
            }
            if ($success === false && !$completed) {
                throw new RuntimeException('AI_TEXT_TRANSFER_FAILED');
            }
            return [$status, $response];
        } finally {
            curl_close($handle);
        }
    }
}
