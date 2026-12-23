<?php

declare(strict_types=1);

namespace Cms\Sdk;

use Cms\Extension\Api\Capability;
use Cms\Extension\Plugin\ManifestValidator;
use Cms\Extension\Plugin\PluginManifest;
use Cms\Foundation\Paths;

/**
 * Adds a block type to a plugin (make:block, ADR-037): a class implementing
 * BlockTypeInterface named "{slug with underscores}/{name}", its template,
 * and its label in English and Arabic. It adds the blocks capability to the
 * manifest when missing and registers the block in the entry class where the
 * generated marker is; it never replaces a file it creates.
 *
 * @internal
 */
final readonly class BlockScaffolder
{
    public function __construct(private Paths $paths) {}

    /**
     * @return array{files: list<string>, name: string, registered: bool, register: string, capability_added: bool}
     */
    public function create(string $slug, string $name, string $label, string $labelAr): array
    {
        if (preg_match(Names::LOCAL, $name) !== 1) {
            throw new ScaffoldException(sprintf('"%s" is not a valid block name: use lower-case letters, digits and underscores, starting with a letter, at most 48 characters.', $name));
        }
        $label = Names::text($label === '' ? ucfirst(str_replace('_', ' ', $name)) : $label);
        $labelAr = Names::text($labelAr === '' ? $label : $labelAr);
        $manifest = $this->manifest($slug);
        $directory = $manifest->path;
        $namespace = self::namespace($manifest);
        $class = Names::studly($name) . 'Block';
        $blockName = PluginManifest::underscored($slug) . '/' . $name;
        $labelKey = $slug . '.block.' . $name;

        $scaffold = new Scaffold($directory);
        $scaffold->create('src/Blocks/' . $class . '.php', $this->blockClass($namespace, $class, $blockName, $labelKey, $slug, $name));
        $scaffold->create('views/blocks/' . $name . '.html.twig', $this->template($slug, $name));
        foreach (['en' => $label, 'ar' => $labelAr] as $language => $text) {
            $scaffold->update('lang/' . $language . '.json', Names::json($this->strings($directory . '/lang/' . $language . '.json') + [$labelKey => $text]));
        }

        $raw = $manifest->raw;
        $capabilities = is_array($raw['permissions'] ?? null) ? array_values($raw['permissions']) : [];
        $capabilityAdded = !in_array(Capability::BLOCKS, $capabilities, true);
        if ($capabilityAdded) {
            $raw['permissions'] = [...$capabilities, Capability::BLOCKS];
            $scaffold->update('plugin.json', Names::json($raw));
        }

        $register = sprintf('$plugin->block(\\%s\\Blocks\\%s::class);', rtrim($namespace, '\\'), $class);
        $registered = false;
        $entryFile = $this->entryFile($manifest);
        if ($entryFile !== null) {
            $entry = (string) file_get_contents($directory . '/' . $entryFile);
            $at = strpos($entry, PluginScaffolder::BLOCK_MARKER);
            if ($at !== false) {
                $lineStart = strrpos(substr($entry, 0, $at), "\n");
                $indent = substr($entry, $lineStart === false ? 0 : $lineStart + 1, $at - ($lineStart === false ? 0 : $lineStart + 1));
                $scaffold->update($entryFile, substr($entry, 0, $at) . sprintf('$plugin->block(Blocks\\%s::class);', $class) . "\n" . $indent . substr($entry, $at));
                $registered = true;
            }
        }

        return ['files' => $scaffold->write(), 'name' => $blockName, 'registered' => $registered, 'register' => $register, 'capability_added' => $capabilityAdded];
    }

    private function manifest(string $slug): PluginManifest
    {
        $directory = $this->paths->extensions('plugins/' . $slug);
        if (!ManifestValidator::slugIsValid($slug) || !is_dir($directory)) {
            throw new ScaffoldException(sprintf('There is no plugin "%s" in extensions/plugins.', $slug));
        }
        $loaded = ManifestValidator::load($directory);
        if ($loaded['manifest'] === null) {
            throw new ScaffoldException(sprintf('The manifest of "%s" is not valid; fix it first.', $slug));
        }

        return $loaded['manifest'];
    }

    private static function namespace(PluginManifest $manifest): string
    {
        foreach ($manifest->autoload as $namespace => $path) {
            if (rtrim($path, '/') === 'src') {
                return $namespace;
            }
        }
        throw new ScaffoldException('The plugin has no PSR-4 namespace mapped to src/ in its manifest.');
    }

    /** The entry class's file, when it lives in src/ under the autoloaded namespace. */
    private function entryFile(PluginManifest $manifest): ?string
    {
        $namespace = self::namespace($manifest);
        if (!str_starts_with($manifest->entry, $namespace)) {
            return null;
        }
        $file = 'src/' . str_replace('\\', '/', substr($manifest->entry, strlen($namespace))) . '.php';

        return is_file($manifest->path . '/' . $file) ? $file : null;
    }

    /**
     * @return array<string, string>
     */
    private function strings(string $file): array
    {
        if (!is_file($file)) {
            throw new ScaffoldException(sprintf('%s is missing: a plugin keeps its strings in lang/en.json and lang/ar.json.', basename(dirname($file)) . '/' . basename($file)));
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            throw new ScaffoldException(sprintf('%s is not a JSON object; fix it first.', basename($file)));
        }
        $strings = [];
        foreach ($data as $key => $value) {
            $strings[(string) $key] = is_string($value) ? $value : '';
        }

        return $strings;
    }

    private function blockClass(string $namespace, string $class, string $blockName, string $labelKey, string $slug, string $name): string
    {
        $ns = rtrim($namespace, '\\') . '\\Blocks';
        $nameLiteral = var_export($blockName, true);
        $labelLiteral = var_export($labelKey, true);
        $template = var_export('@' . $slug . '/blocks/' . $name . '.html.twig', true);

        return <<<PHP
            <?php

            declare(strict_types=1);

            namespace {$ns};

            use Cms\\Contracts\\Content\\BlockTypeInterface;
            use Cms\\Contracts\\Content\\FieldDefinition;

            /**
             * The {$blockName} block. Its attributes are fields, edited and validated by
             * the field types; the template renders them with auto-escaping.
             */
            final class {$class} implements BlockTypeInterface
            {
                public function name(): string
                {
                    return {$nameLiteral};
                }

                public function label(): string
                {
                    return {$labelLiteral};
                }

                public function version(): int
                {
                    return 1;
                }

                public function attributes(): array
                {
                    return [
                        new FieldDefinition('text', 'text', ['en' => 'Text', 'ar' => 'النص'], [], ['max_length' => 255], true),
                    ];
                }

                public function children(): ?array
                {
                    return null;
                }

                public function childLimits(): array
                {
                    return [0, 1];
                }

                public function parents(): ?array
                {
                    return null;
                }

                public function validate(array \$attrs): array
                {
                    return [];
                }

                public function template(): string
                {
                    return {$template};
                }
            }

            PHP;
    }

    private function template(string $slug, string $name): string
    {
        $class = $slug . '-' . str_replace('_', '-', $name);

        return <<<TWIG
            {#- The block's markup. attrs holds its attributes, language the page's language. -#}
            <div class="{$class} mb-3">
                <p class="mb-0">{{ attrs.text }}</p>
            </div>

            TWIG;
    }
}
