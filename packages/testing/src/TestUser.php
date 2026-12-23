<?php

declare(strict_types=1);

namespace Cms\Testing;

/**
 * A user created by PluginTestCase::createUser(). Its password is PASSWORD.
 */
final readonly class TestUser
{
    /** The password of every test user. */
    public const string PASSWORD = 'quiet lantern orchard 42';

    /**
     * @param list<string> $roles
     *
     * @internal created by PluginTestCase
     */
    public function __construct(
        /** The user's public identifier. */
        public string $uuid,
        public string $email,
        public string $displayName,
        public array $roles,
    ) {}
}
