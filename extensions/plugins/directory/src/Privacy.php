<?php

declare(strict_types=1);

namespace CmsDirectory;

use Cms\Extension\Api\PluginContext;

/**
 * Which contact details of people the site shows (ADR-039). Every place
 * that prints a profile (pages, blocks, vCard, structured data, the
 * content API) goes through this one setting pair.
 */
final readonly class Privacy
{
    public function __construct(public bool $showEmail, public bool $showPhone) {}

    public static function of(PluginContext $context): self
    {
        $settings = $context->settings();

        return new self($settings->get('show_email') !== false, $settings->get('show_phone') !== false);
    }

    /**
     * Field keys that must not leave the module.
     *
     * @return list<string>
     */
    public function hidden(): array
    {
        return array_values(array_filter([$this->showEmail ? null : 'email', $this->showPhone ? null : 'phone']));
    }
}
