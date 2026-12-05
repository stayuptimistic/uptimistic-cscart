# Uptimistic for CS-Cart

Lets the **App report** monitor in [Uptimistic](https://github.com/stayuptimistic) see what a CS-Cart or
Multi-Vendor shop runs on: CS-Cart, PHP, the web server, the database, Redis, the Composer packages and
JavaScript libraries CS-Cart ships, and the active add-ons, all with their versions, and which updates
are out for CS-Cart and its add-ons. Uptimistic uses this
list to show updates, end-of-life dates and known vulnerabilities across all your apps.

The report is read-only. It answers only requests that Uptimistic signs with your secret; any other
request gets the same answer as an unknown API address.

Supports CS-Cart and Multi-Vendor 4.9.1 or later and PHP 5.6 or later, so it also covers the older shops
that most need watching.

## Releases

The version lives in `addon.xml`. `bin/version` prints it, `bin/version 1.0.1` sets it. `bin/build.sh` builds
`build/uptimistic-<version>.zip` and its `.sha256` from the last commit; `--dirty` includes uncommitted
changes. The package holds only `app`, `design` and `var`: `.gitattributes` marks everything else
`export-ignore`, and the build stops if anything else would get in.

To release, set the version, commit, and push a plain SemVer tag that matches it (no `v`):

```bash
bin/version 1.0.1
git commit -am "Release 1.0.1"
git tag 1.0.1
git push origin main 1.0.1
```

The tag runs the tests and publishes the zip as a GitHub release. On the CS-Cart Marketplace, the
product's **Update with Git** tab is connected to this repository through a push webhook, so the same tag
also builds the Marketplace package from the tagged commit. The Marketplace adds it as *Disabled*: switch
it to *Active* on the **Product packages** tab to release it.

## Installation

1. Build the add-on with `bin/build.sh`, or take the zip from a release.
2. In the admin panel, open **Add-ons → Manage add-ons**, click **+** (Manual installation) and upload
   `uptimistic-<version>.zip`.
3. In Uptimistic, add a monitor of the **App report** type. The form creates a secret for you.
4. Paste the secret into the add-on's **Report secret** setting and save.
5. Set the monitor's URL to the address the add-on's settings show, then save the monitor:

   ```text
   https://shop.example.com/api.php?_d=uptimistic/report
   ```

The monitor must use the shop's final address. Uptimistic does not follow redirects, so a redirect from
`http` to `https` or to `www` fails the check. CS-Cart's own REST API settings do not need changing, and no
API user or key is needed.

## What is reported

```json
{
    "format": "uptimistic.app-report/1",
    "app": {"name": "My Shop", "environment": "production", "debug": false},
    "components": [
        {"type": "platform", "name": "CS-Cart", "version": "4.18.3", "latest": "4.18.4", "newest": "4.21.2"},
        {"type": "runtime", "name": "PHP", "version": "8.2.28"},
        {"type": "server", "name": "nginx", "version": "1.26.2"},
        {"type": "database", "name": "mysql", "version": "8.0.41"},
        {"type": "package", "ecosystem": "Packagist", "name": "smarty/smarty", "version": "v4.5.5"},
        {"type": "package", "ecosystem": "npm", "name": "jquery", "version": "3.5.1"},
        {"type": "package", "ecosystem": "CS-Cart add-on", "name": "ab__antibot", "version": "1.1.0", "latest": "1.1.1"}
    ]
}
```

- **CS-Cart and PHP**: the edition's product name and the versions in use.
- **Web server**: taken from the request's `SERVER_SOFTWARE`, where the server reveals it.
- **Database**: the server's version. Uptimistic recognises MariaDB from it.
- **Redis**: reported only when the cache, sessions or locks use it and PHP has the Redis extension.
- **Composer packages**: everything in `app/lib/vendor/composer/installed.json`, development-only ones left out.
  They and the JavaScript libraries carry `bundled_with`: CS-Cart ships them, so a shop's owner cannot update them
  alone, and Uptimistic lists their vulnerabilities as information without changing the monitor's status.
- **JavaScript libraries**: jQuery, jQuery Migrate, jQuery UI and Bootstrap from `js/lib`, under their npm
  names so that their advisories can be looked up.
- **Add-ons**: the id and version of each active add-on. They are listed only; no lookups run on them. Add-ons
  not from CS-Cart carry `external`, so the monitor can be set to alert on their updates.
- **Updates**: what CS-Cart's Upgrade Center has found, as `latest` (the next upgrade on offer) and, for
  CS-Cart, `newest` (the newest release of all). Add-ons are covered when they have an upgrade connector, such
  as those from the Marketplace. Once a day, after answering, the report asks the Upgrade Center to look again,
  which sends the shop's licence number to CS-Cart's and the add-on vendors' servers, as the admin panel does.
  To turn this off, switch off **Check for updates automatically** in CS-Cart's settings; the report then
  shows what the admin panel last found.
- **Debug mode**: on when `DEVELOPMENT` or `DEBUG_MODE` is defined. Uptimistic flags it in production.

CS-Cart has no environment setting, so the report says `production`. On a development copy that has debug
mode on, say so in `config.local.php` to avoid the finding:

```php
$config['uptimistic_environment'] = 'local';
```

The report contains no paths, host names, credentials or other settings.

## Security

- **Signed requests**: each request carries `X-Uptimistic-Timestamp` and
  `X-Uptimistic-Signature: sha256=HMAC-SHA256(secret, "{timestamp}.{path and query}")`. The signature is
  compared in constant time.
- **No replays**: a request is valid for 5 minutes, and each signature is accepted once.
- **Strong secret required**: without a secret of at least 32 characters, the report answers nobody.
- **The report stays hidden**: a refused request carries on through CS-Cart's REST API and gets the answer of
  an unknown resource, normally a 401, so a scan can't tell that the report exists. A wrong secret therefore
  shows up on the monitor as `HTTP 401`.
- **No session or cookies**: the report runs inside `api.php`, which starts no session. It is unaffected by a
  closed storefront and by storefront redirects.
- **No caching**: responses are sent with `Cache-Control: no-store` and `X-Robots-Tag: noindex`.

If `config.tweaks.api_https_only` is on, the report answers over HTTPS only.

## Testing

```bash
composer install
vendor/bin/phpunit
```

## License

MIT. See [LICENSE](LICENSE).
