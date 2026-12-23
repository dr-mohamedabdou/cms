<?php

declare(strict_types=1);

namespace Cms\Sdk\Reference;

/**
 * The public API (ADR-037): every class, interface, trait and enum in
 * Cms\Contracts, Cms\Extension\Api and Cms\Testing that is not marked
 * @internal, read by Reflection. The API snapshot, its test and the
 * reference site share it.
 *
 * @internal
 */
final readonly class PublicApi
{
    /** Namespace prefix => directory relative to the code root. */
    public const array NAMESPACES = [
        'Cms\\Contracts\\' => 'src/Contracts',
        'Cms\\Extension\\Api\\' => 'src/Extension/Api',
        'Cms\\Testing\\' => 'packages/testing/src',
    ];

    public function __construct(private string $codeRoot) {}

    /**
     * The public symbols, sorted by name. A namespace whose directory is
     * missing is left out.
     *
     * @return list<\ReflectionClass<object>>
     */
    public function classes(): array
    {
        $classes = [];
        foreach (self::NAMESPACES as $namespace => $directory) {
            $root = $this->codeRoot . '/' . $directory;
            if (!is_dir($root)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $name = $namespace . str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4));
                if (!class_exists($name) && !interface_exists($name) && !trait_exists($name) && !enum_exists($name)) {
                    continue;
                }
                $class = new \ReflectionClass($name);
                if (!self::isInternal($class->getDocComment())) {
                    $classes[$name] = $class;
                }
            }
        }
        ksort($classes);

        return array_values($classes);
    }

    /**
     * The members a plugin may use, declared in the class itself: public
     * constants, public properties, and public methods (and protected ones
     * of a class that is not final, which a plugin may extend).
     *
     * @param \ReflectionClass<object> $class
     *
     * @return array{constants: list<\ReflectionClassConstant>, properties: list<\ReflectionProperty>, methods: list<\ReflectionMethod>}
     */
    public static function members(\ReflectionClass $class): array
    {
        $constants = array_values(array_filter(
            $class->getReflectionConstants(),
            static fn(\ReflectionClassConstant $c): bool => $c->isPublic() && $c->getDeclaringClass()->getName() === $class->getName() && !self::isInternal($c->getDocComment()),
        ));
        $properties = array_values(array_filter(
            $class->getProperties(\ReflectionProperty::IS_PUBLIC),
            static fn(\ReflectionProperty $p): bool => !$class->isEnum() && $p->getDeclaringClass()->getName() === $class->getName() && !self::isInternal($p->getDocComment()),
        ));
        $extendable = !$class->isFinal() && !$class->isEnum();
        $methods = array_values(array_filter(
            $class->getMethods(),
            static fn(\ReflectionMethod $m): bool => ($m->isPublic() || ($extendable && $m->isProtected()))
                && $m->getDeclaringClass()->getName() === $class->getName()
                && !self::isInternal($m->getDocComment())
                && !($class->isEnum() && in_array($m->getName(), ['cases', 'from', 'tryFrom'], true)),
        ));
        usort($constants, static fn($a, $b): int => strcmp($a->getName(), $b->getName()));
        usort($properties, static fn($a, $b): int => strcmp($a->getName(), $b->getName()));
        usort($methods, static fn($a, $b): int => strcmp($a->getName(), $b->getName()));

        return ['constants' => $constants, 'properties' => $properties, 'methods' => $methods];
    }

    /**
     * "final class", "abstract class", "interface", "trait", "enum" or "class".
     *
     * @param \ReflectionClass<object> $class
     */
    public static function kind(\ReflectionClass $class): string
    {
        return match (true) {
            $class->isInterface() => 'interface',
            $class->isTrait() => 'trait',
            $class->isEnum() => 'enum',
            $class->isAbstract() => 'abstract class',
            $class->isFinal() => ($class->isReadOnly() ? 'final readonly class' : 'final class'),
            default => $class->isReadOnly() ? 'readonly class' : 'class',
        };
    }

    /**
     * The declaration line of a class: kind, name, parent and interfaces.
     *
     * @param \ReflectionClass<object> $class
     */
    public static function declaration(\ReflectionClass $class): string
    {
        $line = self::kind($class) . ' ' . $class->getName();
        $parent = $class->getParentClass();
        if ($parent !== false) {
            $line .= ' extends ' . $parent->getName();
        }
        $own = $class->getInterfaceNames();
        if ($parent !== false) {
            $own = array_diff($own, $parent->getInterfaceNames());
        }
        $own = array_values(array_filter($own, static fn(string $i): bool => !in_array($i, ['UnitEnum', 'BackedEnum'], true)));
        sort($own);
        if ($own !== []) {
            $line .= ($class->isInterface() ? ' extends ' : ' implements ') . implode(', ', $own);
        }
        $name = $class->getName();
        if (enum_exists($name)) {
            $backing = (new \ReflectionEnum($name))->getBackingType();
            if ($backing !== null) {
                $line .= ': ' . $backing;
            }
        }

        return $line;
    }

    public static function method(\ReflectionMethod $method): string
    {
        $modifiers = [];
        if ($method->isAbstract() && !$method->getDeclaringClass()->isInterface()) {
            $modifiers[] = 'abstract';
        }
        if ($method->isFinal()) {
            $modifiers[] = 'final';
        }
        $modifiers[] = $method->isPublic() ? 'public' : 'protected';
        if ($method->isStatic()) {
            $modifiers[] = 'static';
        }
        $parameters = array_map(self::parameter(...), $method->getParameters());
        $return = $method->getReturnType();

        return implode(' ', $modifiers) . ' function ' . $method->getName() . '(' . implode(', ', $parameters) . ')' . ($return !== null ? ': ' . $return : '');
    }

    public static function parameter(\ReflectionParameter $parameter): string
    {
        $text = '';
        if ($parameter->isPromoted()) {
            $property = $parameter->getDeclaringClass()?->getProperty($parameter->getName());
            $text .= ($property !== null && $property->isPublic() ? 'public ' : ($property !== null && $property->isProtected() ? 'protected ' : 'private ')) . ($property !== null && $property->isReadOnly() ? 'readonly ' : '');
        }
        $type = $parameter->getType();
        $text .= ($type !== null ? $type . ' ' : '') . ($parameter->isPassedByReference() ? '&' : '') . ($parameter->isVariadic() ? '...' : '') . '$' . $parameter->getName();
        if ($parameter->isDefaultValueAvailable()) {
            $text .= ' = ' . ($parameter->isDefaultValueConstant() ? (string) $parameter->getDefaultValueConstantName() : self::value($parameter->getDefaultValue()));
        }

        return $text;
    }

    public static function property(\ReflectionProperty $property): string
    {
        $type = $property->getType();

        return 'public ' . ($property->isStatic() ? 'static ' : '') . ($property->isReadOnly() ? 'readonly ' : '') . ($type !== null ? $type . ' ' : '') . '$' . $property->getName();
    }

    public static function constant(\ReflectionClassConstant $constant): string
    {
        if ($constant->isEnumCase()) {
            $value = $constant->getValue();

            return 'case ' . $constant->getName() . ($value instanceof \BackedEnum ? ' = ' . self::value($value->value) : '');
        }
        $type = $constant->getType();

        return ($constant->isFinal() ? 'final ' : '') . 'const ' . ($type !== null ? $type . ' ' : '') . $constant->getName() . ' = ' . self::value($constant->getValue());
    }

    /** A value as one line of PHP. */
    public static function value(mixed $value): string
    {
        if (is_array($value)) {
            $list = array_is_list($value);
            $items = [];
            foreach ($value as $key => $item) {
                $items[] = ($list ? '' : self::value($key) . ' => ') . self::value($item);
            }

            return '[' . implode(', ', $items) . ']';
        }
        if ($value instanceof \UnitEnum) {
            return $value::class . '::' . $value->name;
        }
        if (is_object($value)) {
            return 'new ' . $value::class . '()';
        }

        return $value === null ? 'null' : var_export($value, true);
    }

    /** The first paragraph of a docblock, as one line ('' when there is none). */
    public static function summary(string|false $doc): string
    {
        if ($doc === false) {
            return '';
        }
        $lines = [];
        foreach (preg_split('/\R/', $doc) ?: [] as $line) {
            $line = trim((string) preg_replace('#^\s*(/\*\*|\*/|\*)?\s?#', '', $line));
            $line = trim((string) preg_replace('#\*/$#D', '', $line));
            if ($line === '' && $lines !== []) {
                break;
            }
            if (str_starts_with($line, '@')) {
                break;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return implode(' ', $lines);
    }

    /**
     * The whole description of a docblock (its paragraphs before the tags).
     *
     * @return list<string> paragraphs
     */
    public static function description(string|false $doc): array
    {
        if ($doc === false) {
            return [];
        }
        $paragraphs = [];
        $current = [];
        foreach (preg_split('/\R/', $doc) ?: [] as $line) {
            $line = rtrim((string) preg_replace('#^\s*(/\*\*|\*/|\*)?\s?#', '', $line));
            $line = rtrim((string) preg_replace('#\*/$#D', '', $line));
            if (str_starts_with(ltrim($line), '@')) {
                break;
            }
            if (trim($line) === '') {
                if ($current !== []) {
                    $paragraphs[] = implode("\n", $current);
                    $current = [];
                }
                continue;
            }
            $current[] = $line;
        }
        if ($current !== []) {
            $paragraphs[] = implode("\n", $current);
        }

        return $paragraphs;
    }

    private static function isInternal(string|false $doc): bool
    {
        return $doc !== false && preg_match('/^\s*\*\s*@internal\b/m', $doc) === 1;
    }
}
