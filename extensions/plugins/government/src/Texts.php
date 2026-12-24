<?php

declare(strict_types=1);

namespace CmsGovernment;

use Cms\Extension\Api\PluginContext;

/**
 * The module's texts in one language, for the arrays its templates print.
 */
final readonly class Texts
{
    public function __construct(private PluginContext $context, private string $language) {}

    /**
     * @param array<string, int|float|string> $parameters
     */
    public function __invoke(string $key, array $parameters = []): string
    {
        return $this->context->translate($key, $parameters, $this->language);
    }
}
