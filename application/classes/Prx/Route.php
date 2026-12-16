<?php defined('SYSPATH') or die('No direct script access.');

/** Shared helpers for canonical module UI paths and legacy UI aliases. */
class Prx_Route
{
    /** @var array<string, array{legacy: string, canonical: string, exact_only: bool, except: array}> */
    private static array $ui_aliases = [];

    /**
     * Register a UI alias from its owning module. Keeping the mapping beside
     * the route lets shared URL consumers normalize legacy hrefs without the
     * core knowing which modules own those paths.
     */
    public static function register_ui_alias(string $legacy_prefix, string $canonical_prefix, array $options = []): void
    {
        $legacy_prefix = self::path_prefix($legacy_prefix);
        $canonical_prefix = self::path_prefix($canonical_prefix);
        $except = [];

        foreach ((array) ($options['except'] ?? []) as $prefix)
        {
            if (is_string($prefix) && $prefix !== '')
            {
                $except[] = self::path_prefix($prefix);
            }
        }

        $except = array_values(array_unique($except));
        $exact_only = ! empty($options['exact_only']);
        $key = $legacy_prefix."\0".$canonical_prefix."\0".($exact_only ? '1' : '0')."\0".implode("\0", $except);

        self::$ui_aliases[$key] = [
            'legacy' => $legacy_prefix,
            'canonical' => $canonical_prefix,
            'exact_only' => $exact_only,
            'except' => $except,
        ];
    }

    /**
     * Turn a legacy UI route into a permanent canonical redirect for safe
     * requests while leaving non-idempotent methods on their existing action.
     *
     * The route keeps its normal controller/action on POST, PUT, DELETE, etc.
     * Those handlers remain responsible for their usual post-success 303.
     *
     * @param array $options Optional alias rules shared by redirects and href normalization.
     */
    public static function legacy_ui_alias(string $legacy_prefix, string $canonical_prefix, array $options = []): callable
    {
        $legacy_prefix = self::path_prefix($legacy_prefix);
        $canonical_prefix = self::path_prefix($canonical_prefix);
        self::register_ui_alias($legacy_prefix, $canonical_prefix, $options);
        $exact_only = ! empty($options['exact_only']);
        $except = [];
        foreach ((array) ($options['except'] ?? []) as $prefix)
        {
            if (is_string($prefix) && $prefix !== '')
            {
                $except[] = self::path_prefix($prefix);
            }
        }

        return static function (Route $route, array $params, Request $request) use ($legacy_prefix, $canonical_prefix, $exact_only, $except) {
            if ( ! in_array($request->method(), ['GET', 'HEAD'], TRUE))
            {
                return $params;
            }

            $uri = '/'.trim((string) $request->uri(), '/');
            foreach ($except as $prefix)
            {
                if (self::path_has_prefix($uri, $prefix))
                {
                    return $params;
                }
            }

            if ($uri === $legacy_prefix)
            {
                $suffix = '';
            }
            elseif ( ! $exact_only && strpos($uri, $legacy_prefix.'/') === 0)
            {
                $suffix = substr($uri, strlen($legacy_prefix));
            }
            else
            {
                // Avoid redirecting if a route regex accepted a surprising URI.
                return $params;
            }

            unset($params['directory']);
            $params['controller'] = 'Prx_CanonicalRedirect';
            $params['action'] = 'index';
            $params['canonical_uri'] = rtrim(rtrim($canonical_prefix, '/').$suffix, '/') ?: '/';

            return $params;
        };
    }

    /**
     * Normalize only registered legacy UI paths. API, worker, auth, and global
     * endpoints pass through unless their owning module explicitly aliases them.
     */
    public static function canonical_ui_href(string $href): string
    {
        // Preserve malformed input so the owning caller can reject it; parse_url
        // may otherwise strip control bytes and hide a Location-header attack.
        if (strpbrk($href, "\r\n\0\\") !== FALSE)
        {
            return $href;
        }

        $parts = parse_url($href);
        if ($parts === FALSE || ! isset($parts['path'])
            || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user']) || isset($parts['pass']))
        {
            // Do not turn external/protocol-relative links into local URLs.
            return $href;
        }

        $path = (string) $parts['path'];
        $aliases = array_values(self::$ui_aliases);
        usort($aliases, static function (array $left, array $right): int {
            return strlen($right['legacy']) <=> strlen($left['legacy']);
        });

        foreach ($aliases as $alias)
        {
            $legacy = $alias['legacy'];
            $is_exact = ($path === $legacy);
            if ( ! $is_exact && ($alias['exact_only'] || ! self::path_has_prefix($path, $legacy)))
            {
                continue;
            }

            $excluded = FALSE;
            foreach ($alias['except'] as $prefix)
            {
                if (self::path_has_prefix($path, $prefix))
                {
                    $excluded = TRUE;
                    break;
                }
            }
            if ($excluded) continue;

            $suffix = substr($path, strlen($legacy));
            $path = rtrim($alias['canonical'], '/').$suffix;
            break;
        }

        $normalized = $path;
        if (isset($parts['query'])) $normalized .= '?'.$parts['query'];
        if (isset($parts['fragment'])) $normalized .= '#'.$parts['fragment'];

        return $normalized;
    }

    private static function path_prefix(string $path): string
    {
        return '/'.trim($path, '/');
    }

    private static function path_has_prefix(string $path, string $prefix): bool
    {
        return $path === $prefix || ($prefix !== '/' && strpos($path, $prefix.'/') === 0);
    }
}
