<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Content;

use Cms\Auth\Rbac\RbacAuthorizer;
use Cms\Auth\User\User;
use Cms\Content\ContentService;
use Cms\Content\Item\ContentItem;
use Cms\Contracts\Auth\Actor;
use Cms\Security\ActorContext;
use Cms\Tests\Support\AuthTestCase;

/**
 * Content services on a real database, acting as chosen users.
 */
abstract class ContentTestCase extends AuthTestCase
{
    protected function actAs(?User $user): void
    {
        $this->app->make(ActorContext::class)->set($user === null ? Actor::system('test') : Actor::user($user->uuid));
        $this->app->make(RbacAuthorizer::class)->forget();
    }

    protected function content(): ContentService
    {
        return $this->app->make(ContentService::class);
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function page(string $title, string $language = 'en', array $input = []): ContentItem
    {
        return $this->content()->create('page', $language, ['title' => $title] + $input);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function service(string $class): object
    {
        return $this->app->make($class);
    }
}
