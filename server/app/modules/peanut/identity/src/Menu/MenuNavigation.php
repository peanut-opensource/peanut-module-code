<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Menu;

final class MenuNavigation
{
    public static function validLinkTarget(string $mode, string $target): bool
    {
        if ($target === '' || str_contains($target, '\\') || preg_match('/[\x00-\x20\x7f]/', $target) !== 0) {
            return false;
        }

        if ($mode === 'internal' || ($mode === 'iframe' && str_starts_with($target, '/'))) {
            return str_starts_with($target, '/') && !str_starts_with($target, '//');
        }

        $protocols = match ($mode) {
            'external', 'external-new-window' => ['http', 'https'],
            'iframe' => ['https'],
            default => [],
        };
        if ($protocols === [] || filter_var($target, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($target);
        return is_array($parts) && !isset($parts['user']) && !isset($parts['pass'])
            && in_array(strtolower($parts['scheme'] ?? ''), $protocols, true);
    }
}
