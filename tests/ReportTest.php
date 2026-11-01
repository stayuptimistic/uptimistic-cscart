<?php

namespace Uptimistic\CsCart\Tests;

use PHPUnit\Framework\TestCase;
use Tygh\Addons\Uptimistic\Report;

class ReportTest extends TestCase
{
    /**
     * @param array<string, mixed> $facts
     *
     * @return array<string, mixed>
     */
    private function report(array $facts = [], string $fixture = 'shop'): array
    {
        return (new Report(__DIR__ . '/fixtures/' . $fixture))->build(array_merge([
            'name'             => 'Shop',
            'environment'      => 'production',
            'debug'            => false,
            'platform'         => 'CS-Cart',
            'platform_version' => '4.19.1.SP1',
            'server_software'  => null,
            'database_version' => '8.0.41',
            'redis_version'    => null,
            'addons'           => [],
            'external_addons'  => [],
            'latest_available_version' => null,
        ], $facts));
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return array<string, string|null>|null
     */
    private function find(array $report, string $name, ?string $ecosystem = null): ?array
    {
        foreach ($report['components'] as $component) {
            if ($component['name'] === $name && ($ecosystem === null || ($component['ecosystem'] ?? null) === $ecosystem)) {
                return $component;
            }
        }

        return null;
    }

    public function test_the_report_names_the_shop_and_what_it_runs_on(): void
    {
        $report = $this->report();

        $this->assertSame('uptimistic.app-report/1', $report['format']);
        $this->assertSame(['name' => 'Shop', 'environment' => 'production', 'debug' => false], $report['app']);
        $this->assertSame(['type' => 'platform', 'name' => 'CS-Cart', 'version' => '4.19.1.SP1'], $report['components'][0]);
        $this->assertSame(['type' => 'runtime', 'name' => 'PHP', 'version' => PHP_VERSION], $report['components'][1]);
        $this->assertSame(['type' => 'database', 'name' => 'mysql', 'version' => '8.0.41'], $this->find($report, 'mysql'));
    }

    public function test_debug_mode_is_reported(): void
    {
        $this->assertTrue($this->report(['debug' => true])['app']['debug']);
    }

    public function test_redis_is_listed_only_when_the_shop_uses_it(): void
    {
        $this->assertNull($this->find($this->report(), 'Redis'));
        $this->assertSame('7.2.4', $this->find($this->report(['redis_version' => '7.2.4']), 'Redis')['version']);
    }

    public function test_composer_packages_are_reported_without_the_dev_ones(): void
    {
        $report = $this->report();

        $this->assertSame(
            ['type' => 'package', 'ecosystem' => 'Packagist', 'name' => 'smarty/smarty', 'version' => 'v4.5.5', 'bundled_with' => 'CS-Cart'],
            $this->find($report, 'smarty/smarty', 'Packagist')
        );
        $this->assertNull($this->find($report, 'phpunit/phpunit'));
    }

    public function test_composer_1_package_lists_are_read_too(): void
    {
        $this->assertSame('6.5.8', $this->find($this->report([], 'composer1'), 'guzzlehttp/guzzle', 'Packagist')['version']);
    }

    public function test_the_javascript_libraries_are_reported_with_their_npm_names(): void
    {
        $report = $this->report();

        $this->assertSame('3.5.1', $this->find($report, 'jquery', 'npm')['version']);
        $this->assertSame('3.3.0', $this->find($report, 'jquery-migrate', 'npm')['version']);
        $this->assertSame('1.13.2', $this->find($report, 'jquery-ui', 'npm')['version']);
        $this->assertSame('2.3.0', $this->find($report, 'bootstrap', 'npm')['version']);
    }

    public function test_jquery_without_a_version_in_its_file_name_comes_from_the_banner(): void
    {
        $report = $this->report([], 'oldshop');

        $this->assertSame('1.9.1', $this->find($report, 'jquery', 'npm')['version']);
        $this->assertNull($this->find($report, 'jquery-migrate'));
    }

    public function test_add_ons_stay_out_of_the_lookup_ecosystems(): void
    {
        $component = $this->find($this->report(['addons' => ['seo' => '1.0', 'custom' => '']]), 'seo');

        $this->assertSame(['type' => 'package', 'ecosystem' => 'CS-Cart add-on', 'name' => 'seo', 'version' => '1.0'], $component);
        $this->assertNull($this->find($this->report(['addons' => ['custom' => '']]), 'custom')['version']);
    }

    public function test_no_update_means_no_latest_on_cs_cart(): void
    {
        $this->assertArrayNotHasKey('latest', $this->find($this->report(), 'CS-Cart'));
    }

    public function test_the_next_upgrade_and_the_newest_release_of_cs_cart_are_reported(): void
    {
        $component = $this->find($this->report(['platform_version' => '4.18.3'], 'updates'), 'CS-Cart');

        $this->assertSame('4.18.4', $component['latest']);
        $this->assertSame('4.21.2', $component['newest']);
    }

    public function test_a_service_pack_counts_as_an_update(): void
    {
        $this->assertSame('4.14.2.SP1', $this->find($this->report(['platform_version' => '4.14.2'], 'servicepack'), 'CS-Cart')['latest']);
    }

    public function test_the_newest_release_is_enough_when_no_upgrade_is_on_offer(): void
    {
        $component = $this->find($this->report(['platform_version' => '4.18.3', 'latest_available_version' => '4.21.2']), 'CS-Cart');

        $this->assertSame('4.21.2', $component['latest']);
        $this->assertSame('4.21.2', $component['newest']);
    }

    public function test_an_upgrade_already_passed_is_not_an_update(): void
    {
        $report = $this->report(['platform_version' => '4.21.2', 'addons' => ['ab__antibot' => '1.2.0']], 'updates');

        $this->assertArrayNotHasKey('latest', $this->find($report, 'CS-Cart'));
        $this->assertArrayNotHasKey('newest', $this->find($report, 'CS-Cart'));
        $this->assertArrayNotHasKey('latest', $this->find($report, 'ab__antibot'));
    }

    public function test_add_on_updates_are_reported(): void
    {
        $report = $this->report(['addons' => ['ab__antibot' => '1.1.0', 'seo' => '1.0']], 'updates');

        $this->assertSame('1.1.1', $this->find($report, 'ab__antibot')['latest']);
        $this->assertArrayNotHasKey('latest', $this->find($report, 'seo'));
    }

    public function test_a_broken_upgrade_file_is_ignored(): void
    {
        $this->assertArrayNotHasKey('latest', $this->find($this->report(['addons' => ['broken' => '1.0']], 'updates'), 'broken'));
    }

    public function test_the_web_server_comes_from_the_request(): void
    {
        $this->assertSame(
            ['type' => 'server', 'name' => 'Apache', 'version' => '2.4.62'],
            $this->find($this->report(['server_software' => 'Apache/2.4.62 (Unix)']), 'Apache')
        );
        $this->assertSame(
            ['type' => 'server', 'name' => 'LiteSpeed', 'version' => null],
            $this->find($this->report(['server_software' => 'LiteSpeed']), 'LiteSpeed')
        );
    }

    public function test_what_cs_cart_ships_says_so_and_add_ons_do_not(): void
    {
        $report = $this->report(['platform' => 'Multi-Vendor', 'addons' => ['seo' => '1.0']]);

        $this->assertSame('Multi-Vendor', $this->find($report, 'jquery', 'npm')['bundled_with']);
        $this->assertSame('Multi-Vendor', $this->find($report, 'smarty/smarty', 'Packagist')['bundled_with']);
        $this->assertArrayNotHasKey('bundled_with', $this->find($report, 'seo'));
    }

    public function test_external_add_ons_say_so(): void
    {
        $report = $this->report(['addons' => ['seo' => '1.0', 'ab__antibot' => '1.1.0'], 'external_addons' => ['ab__antibot']]);

        $this->assertTrue($this->find($report, 'ab__antibot')['external']);
        $this->assertArrayNotHasKey('external', $this->find($report, 'seo'));
    }

    public function test_the_version_comes_from_addon_xml(): void
    {
        $this->assertMatchesRegularExpression(
            '/^\d+\.\d+\.\d+$/',
            Report::versionIn(__DIR__ . '/../app/addons/uptimistic/addon.xml')
        );
        $this->assertNull(Report::versionIn(__DIR__ . '/fixtures/no-such-addon.xml'));
    }

    public function test_php_s_built_in_server_is_not_a_web_server(): void
    {
        $this->assertNull($this->find($this->report(['server_software' => 'PHP 8.4.1 Development Server']), 'PHP Development'));
        $types = array_column($this->report(['server_software' => 'PHP 8.4.1 Development Server'])['components'], 'type');

        $this->assertNotContains('server', $types);
    }
}
