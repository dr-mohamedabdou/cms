# Sample notes plugin

An example of the public plugin API (docs/PLUGIN_DEVELOPMENT.md). It uses only
`Cms\Extension\Api\*`, `Cms\Contracts\*` and PSR interfaces, and passes the
plugin contract tests (`tests/Integration/Extension/SamplePluginContractTest.php`).

To try it, copy this folder to `extensions/plugins/sample-notes/` on a site, then:

    php bin/cms plugin:install sample-notes
    php bin/cms plugin:activate sample-notes
