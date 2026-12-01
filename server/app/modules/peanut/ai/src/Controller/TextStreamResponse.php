<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai\Controller;

use app\common\exception\BusinessException;
use Closure;
use think\Response;
use Throwable;

final class TextStreamResponse extends Response
{
    public function __construct(private readonly Closure $produce)
    {
        $this->header([
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-store, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    protected function sendData(string $data): void
    {
        $previous = ignore_user_abort(true);
        try {
            while (ob_get_level() > 0 && (ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE) !== 0) {
                if (!ob_end_clean()) {
                    break;
                }
            }
            $heartbeat = microtime(true);
            $this->write(": connected\n\n");
            $continue = function () use (&$heartbeat): bool {
                if (microtime(true) - $heartbeat >= 10 && !connection_aborted()) {
                    $this->write(": keep-alive\n\n");
                    $heartbeat = microtime(true);
                }
                return !connection_aborted();
            };
            $done = ($this->produce)(function (string $text) use ($continue): void {
                if (!$continue()) {
                    throw new \RuntimeException('AI_STREAM_DISCONNECTED');
                }
                $this->event('delta', ['text' => $text]);
            }, $continue);
            if (!connection_aborted()) {
                unset($done['result']);
                $this->event('done', $done);
            }
        } catch (Throwable $exception) {
            if (!connection_aborted()) {
                $this->event('error', ['message' => $exception instanceof BusinessException
                    ? $exception->getMessage()
                    : '未获得完整文字结果，请查询原请求']);
            }
        } finally {
            ignore_user_abort((bool) $previous);
        }
    }

    private function event(string $name, array $payload): void
    {
        $this->write('event: ' . $name . "\n" . 'data: '
            . json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n\n");
    }

    private function write(string $content): void
    {
        echo $content;
        if (ob_get_level() > 0 && (ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_FLUSHABLE) !== 0) {
            ob_flush();
        }
        flush();
    }
}
