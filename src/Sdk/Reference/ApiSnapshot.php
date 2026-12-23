<?php

declare(strict_types=1);

namespace Cms\Sdk\Reference;

/**
 * The public API as text, one symbol per line (tests/Fixtures/sdk/public-api.txt,
 * ADR-037). A change to it is a change to the public API.
 *
 * @internal
 */
final readonly class ApiSnapshot
{
    public function __construct(private PublicApi $api) {}

    public function render(): string
    {
        $lines = ['# The public API (ADR-037). Regenerate with: php tools/sdk/api-snapshot.php', ''];
        foreach ($this->api->classes() as $class) {
            $lines[] = PublicApi::declaration($class);
            $members = PublicApi::members($class);
            foreach ($members['constants'] as $constant) {
                $lines[] = '    ' . PublicApi::constant($constant);
            }
            foreach ($members['properties'] as $property) {
                if (!$property->isPromoted()) {
                    $lines[] = '    ' . PublicApi::property($property);
                }
            }
            foreach ($members['methods'] as $method) {
                $lines[] = '    ' . PublicApi::method($method);
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * The public symbols without a docblock summary: classes, and methods
     * that are not documented by the interface or parent they implement.
     *
     * @return list<string>
     */
    public function undocumented(): array
    {
        $missing = [];
        foreach ($this->api->classes() as $class) {
            if (PublicApi::summary($class->getDocComment()) === '') {
                $missing[] = $class->getName();
            }
            foreach (PublicApi::members($class)['methods'] as $method) {
                if ($method->getName() === '__construct' || PublicApi::summary($method->getDocComment()) !== '' || self::inherited($method)) {
                    continue;
                }
                $missing[] = $class->getName() . '::' . $method->getName() . '()';
            }
        }

        return $missing;
    }

    /** Whether the method implements or overrides a documented one. */
    private static function inherited(\ReflectionMethod $method): bool
    {
        $class = $method->getDeclaringClass();
        $ancestors = $class->getInterfaces();
        $parent = $class->getParentClass();
        while ($parent !== false) {
            $ancestors[] = $parent;
            $parent = $parent->getParentClass();
        }
        foreach ($ancestors as $ancestor) {
            if ($ancestor->hasMethod($method->getName()) && PublicApi::summary($ancestor->getMethod($method->getName())->getDocComment()) !== '') {
                return true;
            }
        }

        return false;
    }
}
