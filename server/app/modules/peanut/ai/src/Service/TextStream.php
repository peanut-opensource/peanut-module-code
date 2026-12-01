<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai\Service;

use Closure;
use UnexpectedValueException;

final class TextStream
{
    private const MAX_BYTES = 2097152;
    private string $buffer = '';
    private string $data = '';
    private string $event = '';
    private string $text = '';
    private array $usage = [];
    private bool $done = false;

    private function __construct(private readonly string $protocol, private readonly Closure $onDelta) {}

    public static function supports(?string $protocol): bool
    {
        return in_array($protocol, ['openai_text', 'openai_responses', 'anthropic_messages'], true);
    }

    public static function generate(array $connection, array $request, string $key, callable $onDelta, callable $continue): array
    {
        [$path, $body] = GenerationParameters::outbound($request);
        $stream = new self($request['protocol'], Closure::fromCallable($onDelta));
        TextHttp::post($connection['base'] . $path, $connection['headers'], $body + ['stream' => true], $key,
            static function (string $chunk) use ($stream): bool {
                $stream->read($chunk);
                return !$stream->done;
            },
            $continue,
        );
        if (!$stream->done || trim($stream->text) === '') {
            throw new UnexpectedValueException('AI_STREAM_INCOMPLETE');
        }

        return ['status' => 'succeeded', 'result' => ['text' => $stream->text], 'usage' => $stream->usage];
    }

    private function read(string $chunk): void
    {
        $this->buffer .= $chunk;
        $offset = 0;
        $length = strlen($this->buffer);
        while (!$this->done && $offset < $length) {
            $end = $offset + strcspn($this->buffer, "\r\n", $offset);
            if ($end === $length || ($end === $length - 1 && $this->buffer[$end] === "\r")) {
                break;
            }
            $this->line(substr($this->buffer, $offset, $end - $offset));
            $offset = $end + (substr($this->buffer, $end, 2) === "\r\n" ? 2 : 1);
        }
        $this->buffer = $this->done ? '' : substr($this->buffer, $offset);
        if (strlen($this->buffer) + strlen($this->data) > self::MAX_BYTES) {
            throw new UnexpectedValueException('AI_STREAM_EVENT_TOO_LARGE');
        }
    }

    private function line(string $line): void
    {
        if ($line === '') {
            if ($this->data !== '') {
                $this->dispatch(substr($this->data, 0, -1));
            }
            $this->data = '';
            $this->event = '';
        } elseif (str_starts_with($line, 'data:')) {
            $value = substr($line, 5);
            $this->data .= (str_starts_with($value, ' ') ? substr($value, 1) : $value) . "\n";
            if (strlen($this->data) > self::MAX_BYTES) {
                throw new UnexpectedValueException('AI_STREAM_EVENT_TOO_LARGE');
            }
        } elseif (str_starts_with($line, 'event:')) {
            $this->event = trim(substr($line, 6));
        }
    }

    private function dispatch(string $data): void
    {
        if ($this->protocol === 'openai_text' && $data === '[DONE]') {
            $this->done = true;
            return;
        }
        $payload = json_decode($data, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new UnexpectedValueException('AI_STREAM_EVENT_INVALID');
        }
        $type = $payload['type'] ?? $this->event;
        if (isset($payload['error']) || in_array($type, ['error', 'response.failed', 'response.incomplete'], true)) {
            throw new UnexpectedValueException('AI_STREAM_PROVIDER_ERROR');
        }

        $delta = null;
        $usage = $payload['usage'] ?? null;
        switch ($this->protocol) {
            case 'openai_text':
                $delta = $payload['choices'][0]['delta']['content'] ?? null;
                break;
            case 'openai_responses':
                if ($type === 'response.output_text.delta') {
                    $delta = $payload['delta'] ?? null;
                } elseif ($type === 'response.completed') {
                    $usage = $payload['response']['usage'] ?? null;
                    $this->done = true;
                }
                break;
            case 'anthropic_messages':
                if ($type === 'content_block_delta' && ($payload['delta']['type'] ?? null) === 'text_delta') {
                    $delta = $payload['delta']['text'] ?? null;
                } elseif ($type === 'content_block_start' && ($payload['content_block']['type'] ?? null) === 'text') {
                    $delta = $payload['content_block']['text'] ?? null;
                } elseif ($type === 'message_start') {
                    $usage = $payload['message']['usage'] ?? null;
                } elseif ($type === 'message_stop') {
                    $this->done = true;
                }
                break;
        }

        if (is_array($usage)) {
            $this->usage = array_replace($this->usage, $usage);
        }
        if (is_string($delta) && $delta !== '') {
            $this->text .= $delta;
            if (strlen($this->text) > self::MAX_BYTES) {
                throw new UnexpectedValueException('AI_STREAM_TEXT_TOO_LARGE');
            }
            ($this->onDelta)($delta);
        }
    }
}
