<?php

declare(strict_types=1);

namespace Cartxis\System\Support;

/**
 * Minimal Composer-style constraint matching for extension requirements:
 * "^1.2", "~1.2.3", ">=1.0 <2.0", ">=1.0,<2.0", "1.0.*", "1.0.5", "*", "a || b".
 */
class VersionConstraint
{
    public static function satisfies(string $version, string $constraint): bool
    {
        $version = self::normalize($version);
        $constraint = trim($constraint);

        if ($constraint === '' || $constraint === '*') {
            return true;
        }

        foreach (preg_split('/\s*\|\|?\s*/', $constraint) ?: [] as $alternative) {
            $parts = preg_split('/\s*,\s*|\s+/', trim($alternative)) ?: [];
            $parts = array_values(array_filter($parts, fn ($part) => $part !== ''));

            if ($parts === []) {
                continue;
            }

            $matches = true;

            foreach ($parts as $part) {
                if (! self::matchesSingle($version, $part)) {
                    $matches = false;
                    break;
                }
            }

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    protected static function matchesSingle(string $version, string $constraint): bool
    {
        if ($constraint === '*') {
            return true;
        }

        if (preg_match('/^(>=|<=|>|<|==|=|!=)\s*v?(.+)$/', $constraint, $m) === 1) {
            $operator = $m[1] === '=' ? '==' : $m[1];

            return version_compare($version, self::normalize($m[2]), $operator);
        }

        if (str_starts_with($constraint, '^')) {
            $min = self::normalize(substr($constraint, 1));
            $segments = array_map('intval', explode('.', $min));

            if ($segments[0] > 0) {
                $max = ($segments[0] + 1).'.0.0';
            } elseif (($segments[1] ?? 0) > 0) {
                $max = '0.'.($segments[1] + 1).'.0';
            } else {
                $max = '0.0.'.(($segments[2] ?? 0) + 1);
            }

            return version_compare($version, $min, '>=') && version_compare($version, $max, '<');
        }

        if (str_starts_with($constraint, '~')) {
            $raw = ltrim(substr($constraint, 1), 'v');
            $count = count(explode('.', $raw));
            $min = self::normalize($raw);
            $segments = array_map('intval', explode('.', $min));
            $max = $count <= 2
                ? ($segments[0] + 1).'.0.0'
                : $segments[0].'.'.($segments[1] + 1).'.0';

            return version_compare($version, $min, '>=') && version_compare($version, $max, '<');
        }

        if (str_contains($constraint, '*')) {
            $prefix = rtrim(str_replace('*', '', ltrim($constraint, 'v')), '.');
            $segments = $prefix === '' ? [] : array_map('intval', explode('.', $prefix));

            if ($segments === []) {
                return true;
            }

            $min = implode('.', array_pad($segments, 3, 0));
            $upper = $segments;
            $upper[count($upper) - 1]++;
            $max = implode('.', array_pad($upper, 3, 0));

            return version_compare($version, $min, '>=') && version_compare($version, $max, '<');
        }

        return version_compare($version, self::normalize($constraint), '==');
    }

    protected static function normalize(string $version): string
    {
        $version = ltrim(trim($version), 'vV');
        $version = preg_replace('/[-+].*$/', '', $version) ?? $version;
        $segments = explode('.', $version);

        return implode('.', array_pad(array_slice($segments, 0, 3), 3, '0'));
    }
}
