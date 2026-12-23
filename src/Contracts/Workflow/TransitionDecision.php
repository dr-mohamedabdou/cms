<?php

declare(strict_types=1);

namespace Cms\Contracts\Workflow;

/**
 * A guard's answer (ADR-035). Messages are translation keys, translated in
 * the reader's language (a hold's label with its parameters); a plugin's
 * keys start with its slug.
 */
final readonly class TransitionDecision
{
    public const string ALLOW = 'allow';
    public const string REFUSE = 'refuse';
    public const string HOLD = 'hold';

    /**
     * @param array<string, string|int|float> $parameters
     */
    private function __construct(
        public string $outcome,
        public string $messageKey,
        public array $parameters,
    ) {}

    /** Lets the transition happen. */
    public static function allow(): self
    {
        return new self(self::ALLOW, '', []);
    }

    /**
     * Refuses the transition; the message is shown to the actor (and returned
     * by the API as a validation error on "transition").
     */
    public static function refuse(string $messageKey): self
    {
        return new self(self::REFUSE, self::key($messageKey), []);
    }

    /**
     * Accepts the step but keeps the item in its state; the label is shown in
     * the item's history (for example "Approved: level 1 of 2").
     *
     * @param array<string, string|int|float> $parameters
     */
    public static function hold(string $labelKey, array $parameters = []): self
    {
        return new self(self::HOLD, self::key($labelKey), $parameters);
    }

    /** Whether the transition may happen. */
    public function isAllowed(): bool
    {
        return $this->outcome === self::ALLOW;
    }

    /** Whether the transition is refused. */
    public function isRefused(): bool
    {
        return $this->outcome === self::REFUSE;
    }

    /** Whether the step is accepted but the item keeps its state. */
    public function isHeld(): bool
    {
        return $this->outcome === self::HOLD;
    }

    private static function key(string $key): string
    {
        if (preg_match('/^[a-z][a-z0-9_-]*(\.[a-z0-9_]+)+$/D', $key) !== 1 || strlen($key) > 128) {
            throw new \InvalidArgumentException('Invalid message key.');
        }

        return $key;
    }
}
