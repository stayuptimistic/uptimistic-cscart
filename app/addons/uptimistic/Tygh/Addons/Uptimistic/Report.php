<?php

namespace Tygh\Addons\Uptimistic;

/**
 * What the shop runs on, in the "uptimistic.app-report/1" format: CS-Cart, PHP,
 * the web server, the database, Redis when the shop uses it, the Composer
 * packages CS-Cart ships, the JavaScript libraries it loads and the active
 * add-ons, with the updates CS-Cart knows of for itself and its add-ons. Names
 * and versions only; no paths, hosts or settings.
 */
class Report
{
    const FORMAT = 'uptimistic.app-report/1';

    /** Add-ons have no public advisories; their own ecosystem keeps them out of version lookups. */
    const ADDON_ECOSYSTEM = 'CS-Cart add-on';

    /** @var string */
    private $root_dir;

    /**
     * @param string $root_dir The shop's root folder.
     */
    public function __construct($root_dir)
    {
        $this->root_dir = rtrim($root_dir, '/');
    }

    /**
     * @param array{name: string, environment: string, debug: bool, platform: string, platform_version: string, server_software: string|null, database_version: string|null, redis_version: string|null, addons: array<string, string>, external_addons: list<string>, latest_available_version: string|null} $facts
     *
     * @return array{format: string, app: array{name: string, environment: string, debug: bool}, components: list<array<string, string|null>>}
     */
    public function build(array $facts)
    {
        $updates = $this->availableUpdates();
        $components = [
            $this->platform($facts, $updates),
            ['type' => 'runtime', 'name' => 'PHP', 'version' => PHP_VERSION],
        ];

        $server = $this->server($facts['server_software']);

        if ($server !== null) {
            $components[] = $server;
        }

        $components[] = ['type' => 'database', 'name' => 'mysql', 'version' => $facts['database_version']];

        if ($facts['redis_version'] !== null) {
            $components[] = ['type' => 'database', 'name' => 'Redis', 'version' => $facts['redis_version']];
        }

        return [
            'format'     => self::FORMAT,
            'app'        => [
                'name'        => $facts['name'],
                'environment' => $facts['environment'],
                'debug'       => $facts['debug'],
            ],
            'components' => array_merge(
                $components,
                $this->composerPackages($facts['platform']),
                $this->javascriptLibraries($facts['platform']),
                $this->addons($facts['addons'], $facts['external_addons'], $updates)
            ),
        ];
    }

    /**
     * CS-Cart with its updates: "latest" is the next upgrade it offers, which
     * may be a step on the way, and "newest" the newest release of all.
     *
     * @param array<string, mixed>                                  $facts
     * @param array<string, array{to: string, newest: string|null}> $updates
     *
     * @return array<string, string|null>
     */
    private function platform(array $facts, array $updates)
    {
        $version = $facts['platform_version'];
        $component = ['type' => 'platform', 'name' => $facts['platform'], 'version' => $version];
        $next = isset($updates['core']) ? $updates['core']['to'] : null;
        $newest = isset($updates['core']['newest']) ? $updates['core']['newest'] : $facts['latest_available_version'];

        $next = $next !== null && self::isNewer($next, $version) ? $next : null;
        $newest = $newest !== null && self::isNewer($newest, $version) ? $newest : null;

        if ($next === null && $newest === null) {
            return $component;
        }

        $component['latest'] = $next !== null ? $next : $newest;

        if ($newest !== null) {
            $component['newest'] = $newest;
        }

        return $component;
    }

    /**
     * The upgrades CS-Cart's Upgrade Center has found, from the files it keeps
     * in var/upgrade/packages.
     *
     * @return array<string, array{to: string, newest: string|null}> Keyed by "core" or the add-on id.
     */
    private function availableUpdates()
    {
        $updates = [];

        foreach (glob($this->root_dir . '/var/upgrade/packages/*/schema.json') ?: [] as $file) {
            $schema = $this->json($file);

            if (isset($schema['to_version']) && is_string($schema['to_version'])) {
                $updates[basename(dirname($file))] = [
                    'to'     => $schema['to_version'],
                    'newest' => isset($schema['latest_available_version']) && is_string($schema['latest_available_version'])
                        ? $schema['latest_available_version']
                        : null,
                ];
            }
        }

        return $updates;
    }

    /**
     * The version an add-on's addon.xml declares.
     *
     * @param string $addon_xml
     *
     * @return string|null
     */
    public static function versionIn($addon_xml)
    {
        $xml = is_file($addon_xml) ? file_get_contents($addon_xml) : false;

        return $xml !== false && preg_match('~<version>\s*([^<\s]+)\s*</version>~', $xml, $match) === 1 ? $match[1] : null;
    }

    /**
     * Whether a version is newer, service packs included: 4.14.2.SP1 comes after 4.14.2.
     *
     * @param string $version
     * @param string $than
     *
     * @return bool
     */
    private static function isNewer($version, $than)
    {
        return version_compare(str_ireplace('.sp', '.', $version), str_ireplace('.sp', '.', $than), '>');
    }

    /**
     * "nginx/1.24.0", "Apache/2.4.62 (Unix)" or just "LiteSpeed".
     *
     * @param string|null $software
     *
     * @return array<string, string|null>|null
     */
    private function server($software)
    {
        if ($software === null || preg_match('~^([A-Za-z][\w.-]*)(?:/(\S+))?~', trim($software), $match) !== 1) {
            return null;
        }

        // "PHP 8.4.1 Development Server" is php -S, not a web server.
        if ($match[1] === 'PHP') {
            return null;
        }

        return ['type' => 'server', 'name' => $match[1], 'version' => isset($match[2]) ? $match[2] : null];
    }

    /**
     * The packages Composer installed, development-only ones left out.
     *
     * @param string $platform What ships them: the shop's owner cannot update them alone.
     *
     * @return list<array<string, string|null>>
     */
    private function composerPackages($platform)
    {
        $installed = $this->json($this->root_dir . '/app/lib/vendor/composer/installed.json');
        // Composer 2 wraps the list and names the dev packages; Composer 1 is a bare list.
        $packages = isset($installed['packages']) && is_array($installed['packages']) ? $installed['packages'] : $installed;
        $dev = isset($installed['dev-package-names']) && is_array($installed['dev-package-names']) ? $installed['dev-package-names'] : [];
        $components = [];

        foreach ($packages as $package) {
            if (!is_array($package) || !isset($package['name']) || !is_string($package['name']) || in_array($package['name'], $dev, true)) {
                continue;
            }

            $components[] = [
                'type'      => 'package',
                'ecosystem' => 'Packagist',
                'name'      => $package['name'],
                'version'   => isset($package['version']) && is_string($package['version']) ? $package['version'] : null,
                'bundled_with' => $platform,
            ];
        }

        return $components;
    }

    /**
     * The libraries CS-Cart's own templates load, as npm names so their
     * advisories can be looked up. CS-Cart does not install them through npm:
     * the versions come from the file names and the files' banners.
     *
     * @param string $platform What ships them: the shop's owner cannot update them alone.
     *
     * @return list<array<string, string|null>>
     */
    private function javascriptLibraries($platform)
    {
        $folder = $this->root_dir . '/js/lib';
        $versions = [
            'jquery'         => $this->newestInName($folder . '/jquery', 'jquery')
                ?: $this->versionInBanner($folder . '/jquery/jquery.min.js', '/jQuery v(\d[\w.-]*)/'),
            'jquery-migrate' => $this->newestInName($folder . '/jquery', 'jquery-migrate'),
            'jquery-ui'      => $this->versionInBanner($folder . '/jqueryui/jquery-ui.custom.min.js', '/jQuery UI - v(\d[\w.-]*)/'),
            'bootstrap'      => $this->versionInBanner($folder . '/twitterbootstrap/bootstrap.min.js', '/Bootstrap(?:\.js)? v(\d[\w.-]*)/'),
        ];
        $components = [];

        foreach ($versions as $name => $version) {
            if ($version !== null) {
                $components[] = ['type' => 'package', 'ecosystem' => 'npm', 'name' => $name, 'version' => $version, 'bundled_with' => $platform];
            }
        }

        return $components;
    }

    /**
     * The newest version among files named "{library}-{version}.min.js".
     *
     * @param string $folder
     * @param string $library
     *
     * @return string|null
     */
    private function newestInName($folder, $library)
    {
        $newest = null;
        $files = is_dir($folder) ? scandir($folder) : [];

        foreach ($files ?: [] as $file) {
            if (preg_match('/^' . preg_quote($library, '/') . '-(\d[\d.]*)\.min\.js$/', $file, $match) === 1
                && ($newest === null || version_compare($match[1], $newest, '>'))
            ) {
                $newest = $match[1];
            }
        }

        return $newest;
    }

    /**
     * @param string $file
     * @param string $pattern
     *
     * @return string|null
     */
    private function versionInBanner($file, $pattern)
    {
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }

        $banner = (string) file_get_contents($file, false, null, 0, 512);

        return preg_match($pattern, $banner, $match) === 1 ? $match[1] : null;
    }

    /**
     * @param array<string, string>                                 $addons  Add-on ids and their versions.
     * @param array<string, array{to: string, newest: string|null}> $updates
     *
     * @return list<array<string, string|null>>
     */
    private function addons(array $addons, array $external, array $updates)
    {
        $components = [];

        foreach ($addons as $id => $version) {
            $component = [
                'type'      => 'package',
                'ecosystem' => self::ADDON_ECOSYSTEM,
                'name'      => (string) $id,
                'version'   => $version !== '' ? (string) $version : null,
            ];

            if (in_array((string) $id, $external, true)) {
                $component['external'] = true;
            }

            // An upgrade the add-on has already passed stays on disk until someone clears it.
            if ($version !== '' && isset($updates[$id]) && self::isNewer($updates[$id]['to'], (string) $version)) {
                $component['latest'] = $updates[$id]['to'];
            }

            $components[] = $component;
        }

        return $components;
    }

    /**
     * @param string $file
     *
     * @return array<mixed>
     */
    private function json($file)
    {
        if (!is_file($file) || !is_readable($file)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }
}
