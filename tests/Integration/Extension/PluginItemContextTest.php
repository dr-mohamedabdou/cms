<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\Runtime\Services\ContentModelService;
use Cms\Foundation\Paths;
use Cms\Tests\Support\ThemeFixtures;

/**
 * ADR-038: a plugin's field groups, and the item given to the
 * content.render.blocks and seo.structured_data filters.
 */
final class PluginItemContextTest extends ExtensionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $this->placePlugin(self::FIXTURES . '/item-aware');
        $this->plugins()->install('item-aware');
        $this->plugins()->activate('item-aware');
        $this->next();
        $this->app->boot();
    }

    public function testAPluginOwnsTheFieldGroupsOfItsTypes(): void
    {
        $group = $this->service(FieldGroupRepository::class)->find('gig_details');
        self::assertNotNull($group);
        self::assertSame('plugin:item-aware', $group->source);
        self::assertSame(['gig'], $group->contentTypes);
        self::assertTrue($group->fields[0]->indexed);

        $model = new ContentModelService('item-aware', $this->app);
        $model->defineFieldGroup(['key' => 'gig_details', 'name' => ['en' => 'Gig details'], 'types' => ['gig'], 'fields' => [['key' => 'when', 'type' => 'datetime', 'label' => ['en' => 'Starts'], 'indexed' => '1']]]);
        self::assertSame('Starts', $this->service(FieldGroupRepository::class)->find('gig_details')?->fields[0]->label['en'], 'Defining it again updates it.');
        foreach ([
            [['key' => 'on_pages', 'name' => ['en' => 'X'], 'types' => ['page'], 'fields' => []], 'types'],
            [['key' => 'gig_details', 'name' => ['en' => 'X'], 'types' => ['gig'], 'fields' => []], 'types'],
            [['key' => 'gig_details', 'name' => ['en' => 'X'], 'types' => [], 'fields' => []], 'key'],
        ] as [$definition, $field]) {
            try {
                (new ContentModelService($definition['key'] === 'gig_details' ? 'someone-else' : 'item-aware', $this->app))->defineFieldGroup($definition);
                self::fail('Refused: ' . $definition['key']);
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->errors);
            }
        }

        $this->plugins()->deactivate('item-aware');
        $this->plugins()->uninstall('item-aware', false);
        self::assertNull($this->service(ContentTypeRepository::class)->find('gig'));
        self::assertNull($this->service(FieldGroupRepository::class)->find('gig_details'), 'The group goes with its type.');
    }

    public function testFiltersReceiveTheItemOfThePage(): void
    {
        $gig = $this->content()->create('gig', 'en', ['title' => 'Night show', 'slug' => 'night-show', 'fields' => ['when' => '2027-05-01T19:00:00Z'], 'blocks' => [['type' => 'paragraph', 'v' => 1, 'attrs' => ['text' => 'Body text.'], 'children' => []]]]);
        $this->service(WorkflowService::class)->apply($gig->uuid, 'publish');
        $page = $this->page('Plain', 'en', ['slug' => 'plain', 'blocks' => [['type' => 'paragraph', 'v' => 1, 'attrs' => ['text' => 'Page text.'], 'children' => []]]]);
        $this->service(WorkflowService::class)->apply($page->uuid, 'publish');

        $html = (string) $this->client()->get('/gigs/night-show')->getBody();
        self::assertStringContainsString('Gig ' . $gig->uuid . ' in en', $html);
        self::assertStringContainsString('Body text.', $html);
        self::assertSame(1, preg_match('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $match));
        $json = $match[1] ?? '';
        self::assertStringNotContainsString('</script><b>', $json, 'Plugin JSON-LD is escaped.');
        $graph = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($graph);
        self::assertIsArray($graph['@graph']);
        $events = array_values(array_filter($graph['@graph'], static fn(mixed $node): bool => is_array($node) && ($node['@type'] ?? null) === 'Event'));
        self::assertCount(1, $events, 'Values that are not nodes are dropped.');
        self::assertSame('</script><b>', $events[0]['name']);
        self::assertStringEndsWith('/gigs/night-show', is_string($events[0]['url']) ? $events[0]['url'] : '');

        $plain = (string) $this->client()->get('/plain')->getBody();
        self::assertStringContainsString('Page text.', $plain);
        self::assertStringNotContainsString('Gig ', $plain);
        self::assertStringNotContainsString('"Event"', $plain);
    }
}
