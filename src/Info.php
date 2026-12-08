<?php

namespace Playcare\Support;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use ReflectionClass;
use Throwable;

/**
 * The `info` answer: PHP version, framework, site URL and every package Composer installed, read
 * from vendor/composer/installed.json (what is on the server, not what composer.lock asks for), each
 * with the constraint the project's own composer.json requires it by, if it does.
 */
final class Info
{
    /** Checked in this order: Laravel requires symfony/http-kernel, so Symfony goes last. */
    public const FRAMEWORKS = [
        'laravel/framework' => 'Laravel',
        'yiisoft/yii2' => 'Yii 2',
        'slim/slim' => 'Slim',
        'symfony/http-kernel' => 'Symfony',
    ];

    /**
     * @param ?string $projectDir where the project's composer.json is; null: the parent of vendor/
     */
    public function __construct(private readonly ?string $vendorDir, private readonly ?string $projectDir = null)
    {
    }

    public function vendorDir(): ?string
    {
        return $this->vendorDir;
    }

    /**
     * vendor/ as Composer's own autoloader sees it (ClassLoader lives in vendor/composer/), and the project
     * root as Composer names it (InstalledVersions, Composer 2.1+), so a custom vendor-dir or a shared
     * vendor/ still finds the project's composer.json.
     */
    public static function fromAutoloader(): self
    {
        if (! class_exists(ClassLoader::class, false)) {
            return new self(null);
        }
        $file = (new ReflectionClass(ClassLoader::class))->getFileName();

        return new self($file === false ? null : dirname($file, 2), self::composerRoot());
    }

    /** The root package's install path from Composer's InstalledVersions; null when Composer does not say. */
    private static function composerRoot(): ?string
    {
        try {
            if (! class_exists(InstalledVersions::class) || ! method_exists(InstalledVersions::class, 'getRootPackage')) {
                return null;
            }
            $path = InstalledVersions::getRootPackage()['install_path'] ?? null;
        } catch (Throwable) {
            return null;
        }

        return is_string($path) && $path !== '' ? rtrim($path, '/\\') : null;
    }

    /**
     * The answer, or null when installed.json cannot be read (never an empty, "clean" list).
     *
     * @return array<string,mixed>|null
     */
    public function answer(string $siteUrl): ?array
    {
        $packages = $this->packages();
        if ($packages === null) {
            return null;
        }

        return [
            'success' => true,
            'php_version' => PHP_VERSION,
            'framework' => self::framework($packages),
            'site_url' => $siteUrl,
            'packages' => $packages,
        ];
    }

    /** @return list<array{name: string, version: string, source_url: ?string, reference: ?string, time: ?string, constraint: ?string}>|null */
    public function packages(): ?array
    {
        $file = $this->vendorDir === null ? null : $this->vendorDir.'/composer/installed.json';
        if ($file === null || ! is_readable($file)) {
            return null;
        }
        $decoded = json_decode((string) file_get_contents($file), true);
        // Composer 2 writes {"packages": [...], "dev": …}; Composer 1 a bare list.
        $list = is_array($decoded) && isset($decoded['packages']) ? $decoded['packages'] : $decoded;
        if (! is_array($list) || ! array_is_list($list)) {
            return null;
        }

        $constraints = $this->rootConstraints();
        $packages = [];
        foreach ($list as $p) {
            if (! is_array($p) || ! isset($p['name'], $p['version']) || ! is_string($p['name'])) {
                continue;
            }
            $packages[] = [
                'name' => $p['name'],
                'version' => (string) $p['version'],
                'source_url' => self::sourceUrl($p['source']['url'] ?? $p['dist']['url'] ?? null),
                'reference' => self::str($p['source']['reference'] ?? $p['dist']['reference'] ?? null),
                // Composer's `time`: when this version (or, for a branch, this commit) was released.
                'time' => self::str($p['time'] ?? null),
                // The project's composer.json constraint (`^5.9`); null for a package only another one requires.
                'constraint' => $constraints[strtolower($p['name'])] ?? null,
            ];
        }
        usort($packages, fn (array $a, array $b) => strcmp($a['name'], $b['name']));

        return $packages;
    }

    /**
     * @param list<array{name: string, version: string}> $packages
     * @return array{name: string, package: string, version: string}|null
     */
    public static function framework(array $packages): ?array
    {
        $versions = array_column($packages, 'version', 'name');
        foreach (self::FRAMEWORKS as $package => $name) {
            if (isset($versions[$package])) {
                return ['name' => $name, 'package' => $package, 'version' => $versions[$package]];
            }
        }

        return null;
    }

    /**
     * The `require` and `require-dev` constraints of the project's composer.json (in the project root
     * Composer names, else next to vendor/), by lower-case name; empty when it cannot be read (a file not
     * deployed).
     *
     * @return array<string,string>
     */
    private function rootConstraints(): array
    {
        $file = ($this->projectDir ?? dirname((string) $this->vendorDir)).'/composer.json';
        $decoded = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
        $constraints = [];
        foreach (['require-dev', 'require'] as $section) {
            $requires = is_array($decoded) && is_array($decoded[$section] ?? null) ? $decoded[$section] : [];
            foreach ($requires as $name => $constraint) {
                if (is_string($name) && is_string($constraint)) {
                    $constraints[strtolower($name)] = $constraint;
                }
            }
        }

        return $constraints;
    }

    /**
     * A source or dist URL with nothing a private repository may have put in it: scheme, host, port and
     * path only. A user and password (`https://user:token@…`), a query (`?key=…`) and a fragment are
     * dropped; scp-style `git@host:org/repo.git` becomes `ssh://host/org/repo.git`; a local path (a path
     * repository) keeps its path. Null for anything else, so nothing unparsed ever leaves the site.
     */
    public static function sourceUrl(mixed $url): ?string
    {
        if (! is_string($url) || $url === '' || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return null;
        }
        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            if (preg_match('#^[^@/:]+@([a-z0-9.-]+):([^?\#]+)#i', $url, $m)) {
                return 'ssh://'.strtolower($m[1]).'/'.ltrim($m[2], '/');
            }
            $path = (string) strtok($url, '?#');

            return $path !== '' && ! str_contains($path, '@') ? $path : null;
        }

        $p = parse_url($url) ?: [];
        $host = strtolower((string) ($p['host'] ?? ''));
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        if ($scheme === '' || ! preg_match('#^([a-z0-9-]+\.)*[a-z0-9-]+$|^\[[0-9a-f:.]+\]$|^$#D', $host)
            || ($host === '' && $scheme !== 'file')) {
            return null;
        }

        return $scheme.'://'.$host.(isset($p['port']) ? ':'.$p['port'] : '').($p['path'] ?? '');
    }

    private static function str(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
