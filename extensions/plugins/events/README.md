# Events

A plugin made with `php bin/cms make:plugin`. See `docs/PLUGIN_DEVELOPMENT.md` for the plugin API.

- `plugin.json`: the manifest. Add capabilities to `permissions` as the plugin needs them.
- `src/Plugin.php`: the entry class. `register()` declares what the plugin adds.
- `src/AdminPage.php` and `views/admin.html.twig`: the admin page at `/admin/ext/events`.
- `lang/en.json` and `lang/ar.json`: every string in English and Arabic, with the same keys.
- `tests/`: tests on the `cms/testing` kit.

Install and activate it:

```bash
php bin/cms plugin:install events
php bin/cms plugin:activate events
```

Run its tests (they need the `CMS_TEST_DB_*` variables of a test database):

```bash
vendor/bin/phpunit -c extensions/plugins/events/phpunit.xml.dist
```

Add a block type or a migration with `php bin/cms make:block events NAME` and `php bin/cms make:migration events NAME`.
