<?php

namespace Tygh\Addons\Uptimistic;

/**
 * What the shop runs on, in the "uptimistic.app-report/1" format: CS-Cart, PHP,
 * the web server, the database, Redis when the shop uses it, the Composer
 * packages CS-Cart ships, the JavaScript libraries it loads and the active
 * add-ons. Names and versions only; no paths, hosts or settings.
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
     * @param array{name: string, environment: string, debug: bool, platform: string, platform_version: string, server_software: string|null, database_version: string|null, redis_version: string|null, addons: array<string, string>} $facts
     *
     * @return array{format: string, app: array{name: string, environment: string, debug: bool}, components: list<array<string, string|null>>}
     */
    public function build(array $facts)
    {
        $components = [
            ['type' => 'platform', 'name' => $facts['platform'], 'version' => $facts['platform_version']],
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
                $this->composerPackages(),
                $this->javascriptLibraries(),
                $this->addons($facts['addons'])
            ),
        ];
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
     * @return list<array<string, string|null>>
     */
    private function composerPackages()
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
            ];
        }

        return $components;
    }

    /**
     * The libraries CS-Cart's own templates load, as npm names so their
     * advisories can be looked up. CS-Cart does not install them through npm:
     * the versions come from the file names and the files' banners.
     *
     * @return list<array<string, string|null>>
     */
    private function javascriptLibraries()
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
                $components[] = ['type' => 'package', 'ecosystem' => 'npm', 'name' => $name, 'version' => $version];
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
     * @param array<string, string> $addons Add-on ids and their versions.
     *
     * @return list<array<string, string|null>>
     */
    private function addons(array $addons)
    {
        $components = [];

        foreach ($addons as $id => $version) {
            $components[] = [
                'type'      => 'package',
                'ecosystem' => self::ADDON_ECOSYSTEM,
                'name'      => (string) $id,
                'version'   => $version !== '' ? (string) $version : null,
            ];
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
