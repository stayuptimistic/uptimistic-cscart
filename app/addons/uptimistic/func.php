<?php

use Tygh\Addons\Uptimistic\Report;
use Tygh\Addons\Uptimistic\Signature;
use Tygh\Addons\SchemesManager;
use Tygh\Registry;
use Tygh\Snapshot;
use Tygh\UpgradeCenter\App;

defined('BOOTSTRAP') or die('Access denied');

/** The API resource the report answers at. */
const UPTIMISTIC_REPORT_RESOURCE = 'uptimistic/report';

/** How often the report asks CS-Cart to look for updates, in seconds. */
const UPTIMISTIC_UPDATE_CHECK_INTERVAL = 86400;

/**
 * Answers a signed report request. api.php starts no session and sets no
 * cookies, and it runs no storefront redirects or closed-store page. Any other
 * request carries on through the API, which treats it as it would an unknown
 * resource, so a scan cannot tell that the report exists.
 *
 * @param \Tygh\Api $api
 * @param bool      $authorized
 *
 * @return void
 */
function fn_uptimistic_api_handle_request($api, &$authorized)
{
    $request = $api->getRequest();

    if ($request->getResource() !== UPTIMISTIC_REPORT_RESOURCE || $request->getMethod() !== 'GET') {
        return;
    }

    $signature = isset($_SERVER['HTTP_X_UPTIMISTIC_SIGNATURE']) ? (string) $_SERVER['HTTP_X_UPTIMISTIC_SIGNATURE'] : '';
    $timestamp = isset($_SERVER['HTTP_X_UPTIMISTIC_TIMESTAMP']) ? (string) $_SERVER['HTTP_X_UPTIMISTIC_TIMESTAMP'] : '';
    $request_uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';

    if (!Signature::isValid(fn_uptimistic_secret(), $timestamp, $signature, $request_uri, time())
        || !fn_uptimistic_is_first_use($signature)
    ) {
        return;
    }

    $report = new Report(Registry::get('config.dir.root'));

    $body = json_encode($report->build(fn_uptimistic_facts()), JSON_UNESCAPED_SLASHES);

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex');

    fn_uptimistic_send_and_look_for_updates($body);

    exit;
}

/**
 * Sends the report, then lets CS-Cart look for updates once a day, so the next
 * report knows of them and this one is not kept waiting. The shop's owner can
 * turn this off with CS-Cart's own "Check for updates automatically" setting.
 *
 * @param string $body
 *
 * @return void
 */
function fn_uptimistic_send_and_look_for_updates($body)
{
    $is_due = Registry::get('settings.General.auto_check_updates') !== 'N'
        && time() - (int) fn_get_storage_data('uptimistic_update_check_at') >= UPTIMISTIC_UPDATE_CHECK_INTERVAL;

    if (!$is_due) {
        echo $body;

        return;
    }

    fn_set_storage_data('uptimistic_update_check_at', time());
    ignore_user_abort(true);

    header('Content-Length: ' . strlen($body));
    header('Connection: close');

    echo $body;

    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } else {
        flush();
    }

    try {
        App::instance()->checkUpgrades(false);
    } catch (\Exception $e) {
        return;
    } catch (\Throwable $e) {
        return;
    }
}

/**
 * The report secret from the add-on's settings.
 *
 * @return string
 */
function fn_uptimistic_secret()
{
    return trim((string) Registry::get('addons.uptimistic.report_secret'));
}

/**
 * Whether this signature is new, decided by the primary key so two requests at
 * once cannot both win. When the database cannot say, the signature and the
 * time limit still hold.
 *
 * @param string $signature
 *
 * @return bool
 */
function fn_uptimistic_is_first_use($signature)
{
    $now = time();

    try {
        db_query('DELETE FROM ?:uptimistic_report_signatures WHERE expires_at < ?i', $now);
        db_query('INSERT IGNORE INTO ?:uptimistic_report_signatures ?e', [
            'signature_hash' => sha1($signature),
            'expires_at'     => $now + Signature::TOLERANCE * 2 + 60,
        ]);

        return (int) db_get_field('SELECT ROW_COUNT()') === 1;
    } catch (\Exception $e) {
        return true;
    }
}

/**
 * What only CS-Cart can tell the report.
 *
 * @return array<string, mixed>
 */
function fn_uptimistic_facts()
{
    $environment = Registry::get('config.uptimistic_environment');

    $addons = fn_uptimistic_active_addons();

    return [
        'name'                     => Registry::get('settings.Company.company_name') ?: PRODUCT_NAME,
        'environment'              => $environment ? (string) $environment : 'production',
        'debug'                    => (defined('DEVELOPMENT') && DEVELOPMENT) || (defined('DEBUG_MODE') && DEBUG_MODE),
        'platform'                 => PRODUCT_NAME,
        'platform_version'         => PRODUCT_VERSION,
        'server_software'          => isset($_SERVER['SERVER_SOFTWARE']) ? (string) $_SERVER['SERVER_SOFTWARE'] : null,
        'database_version'         => fn_uptimistic_database_version(),
        'redis_version'            => fn_uptimistic_redis_version(),
        'addons'                   => $addons,
        'external_addons'          => fn_uptimistic_external_addons(array_keys($addons)),
        'latest_available_version' => fn_get_storage_data('latest_available_version') ?: null,
    ];
}

/**
 * @return string|null
 */
function fn_uptimistic_database_version()
{
    try {
        $version = db_get_field('SELECT VERSION()');
    } catch (\Exception $e) {
        return null;
    }

    return $version ? (string) $version : null;
}

/**
 * The active add-ons and their versions.
 *
 * @return array<string, string>
 */
function fn_uptimistic_active_addons()
{
    try {
        $addons = db_get_hash_single_array(
            'SELECT addon, version FROM ?:addons WHERE status = ?s ORDER BY addon',
            ['addon', 'version'],
            'A'
        );
    } catch (\Exception $e) {
        return [];
    }

    $addons = is_array($addons) ? $addons : [];

    // Overwriting the add-on with a newer zip leaves the old version in the database.
    if (isset($addons['uptimistic'])) {
        $version = Report::versionIn(__DIR__ . '/addon.xml');
        $addons['uptimistic'] = $version !== null ? $version : $addons['uptimistic'];
    }

    return $addons;
}

/**
 * The add-ons not from CS-Cart itself, as CS-Cart tells them apart. Without its
 * list of core add-ons none count as external, so no alert rests on a guess.
 *
 * @param array<int, string> $addons
 *
 * @return list<string>
 */
function fn_uptimistic_external_addons(array $addons)
{
    $external = [];

    try {
        if (!Snapshot::getCoreAddons()) {
            return [];
        }

        foreach ($addons as $addon) {
            $scheme = SchemesManager::getScheme($addon);

            if ($scheme && !$scheme->isCoreAddon()) {
                $external[] = (string) $addon;
            }
        }
    } catch (\Exception $e) {
        return [];
    }

    return $external;
}

/**
 * Redis, asked only when the cache, sessions or locks use it.
 *
 * @return string|null
 */
function fn_uptimistic_redis_version()
{
    if (!class_exists('Redis')) {
        return null;
    }

    foreach (['cache', 'session', 'lock'] as $user) {
        if (Registry::get("config.{$user}_backend") !== 'redis') {
            continue;
        }

        try {
            $redis = new \Redis();
            $host = (string) Registry::get("config.{$user}_redis_server");
            $parsed = parse_url($host);

            if (strncmp($host, '/', 1) === 0) {
                $redis->connect($host, 0, 1.0);
            } elseif (isset($parsed['host'], $parsed['port'])) {
                $redis->connect($parsed['host'], $parsed['port'], 1.0);
            } else {
                $redis->connect($host, 6379, 1.0);
            }

            $password = Registry::get("config.{$user}_redis_server_password");

            if ($password) {
                $redis->auth($password);
            }

            $info = $redis->info('server');

            return isset($info['redis_version']) ? (string) $info['redis_version'] : null;
        } catch (\Exception $e) {
            return null;
        }
    }

    return null;
}

/**
 * The add-on settings page: the URL for the monitor, or what is still missing.
 *
 * @return string
 */
function fn_uptimistic_settings_info()
{
    if (strlen(fn_uptimistic_secret()) < Signature::MIN_SECRET_LENGTH) {
        return __('uptimistic.secret_missing', ['[length]' => Signature::MIN_SECRET_LENGTH]);
    }

    $url = rtrim((string) Registry::get('config.https_location'), '/') . '/api.php?_d=' . UPTIMISTIC_REPORT_RESOURCE;

    return __('uptimistic.monitor_url', ['[url]' => fn_html_escape($url)]);
}
