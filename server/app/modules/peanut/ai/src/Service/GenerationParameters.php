<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai\Service;

use app\common\exception\BusinessException;

final class GenerationParameters
{
    public const WAN3_VIDEO_PRIME = 'wan3.0-video-prime';

    public static function parse(string $capability, mixed $input): array
    {
        if (!is_array($input)) {
            self::invalid();
        }
        $firstFrame = $capability === 'video' && array_key_exists('image_url', $input);
        $parameters = [];
        foreach ($input as $key => $value) {
            $valid = match ($capability . '.' . $key) {
                'text.max_output_tokens' => is_int($value) && $value >= 1 && $value <= 128000,
                'image.size' => in_array($value, ['1024x1024', '1536x1024', '1024x1536'], true),
                'video.image_url' => self::httpsUrl($value),
                'video.resolution' => $firstFrame && in_array($value, ['720P', '1080P'], true),
                'video.size' => !$firstFrame && in_array($value, [
                    '1280*720', '720*1280', '960*960', '1088*832', '832*1088',
                    '1920*1080', '1080*1920', '1440*1440', '1632*1248', '1248*1632',
                ], true),
                'video.duration' => is_int($value) && $value >= 2 && $value <= 15,
                'video.prompt_extend', 'video.watermark' => is_bool($value),
                default => false,
            };
            if (!$valid) {
                self::invalid();
            }
            $parameters[$key] = $value;
        }
        ksort($parameters);
        return $parameters;
    }

    public static function outbound(array $request): array
    {
        $prompt = $request['prompt'];
        $model = ['model' => $request['model']];
        $tokens = $request['max_output_tokens'];
        $parameters = $request['parameters'];
        $messages = [['role' => 'user', 'content' => $prompt]];

        return match ($request['protocol']) {
            'openai_text' => ['/chat/completions', $model + [
                'messages' => $messages, 'max_completion_tokens' => $tokens,
            ]],
            'openai_responses' => ['/responses', $model + [
                'input' => $prompt, 'max_output_tokens' => $tokens, 'store' => false,
            ]],
            'anthropic_messages' => ['/messages', $model + [
                'messages' => $messages, 'max_tokens' => $tokens,
            ]],
            'openai_image' => ['/images/generations', $model + [
                'prompt' => $prompt, 'n' => 1, 'output_format' => 'png',
                'size' => $parameters['size'] ?? '1024x1024',
            ]],
            'dashscope_image_video' => ['/services/aigc/video-generation/video-synthesis', $model + [
                'input' => ['prompt' => $prompt, 'img_url' => $parameters['image_url']],
                'parameters' => array_diff_key($parameters, ['image_url' => true]) + ['resolution' => '720P', 'duration' => 5],
            ]],
            'dashscope_video' => ['/services/aigc/video-generation/video-synthesis', $model + [
                'input' => ['prompt' => $prompt],
                'parameters' => $request['model'] === self::WAN3_VIDEO_PRIME
                    ? ['resolution' => '480P', 'ratio' => '16:9', 'duration' => 5, 'audio' => false]
                    : $parameters + ['size' => '1280*720', 'duration' => 5],
            ]],
            default => self::invalid(),
        };
    }

    public static function httpsUrl(mixed $url): bool
    {
        if (!is_string($url) || strlen($url) > 8192 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);
        return ($parts['scheme'] ?? null) === 'https' && isset($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']);
    }

    private static function invalid(): never
    {
        throw BusinessException::invalid('AI_PARAMETERS_INVALID', '生成参数超出当前能力支持的范围');
    }
}
