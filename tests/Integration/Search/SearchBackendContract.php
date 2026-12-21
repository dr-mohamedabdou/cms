<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Search;

use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Search\SearchBackendInterface;
use Cms\Contracts\Search\SearchDocument;
use Cms\Search\DocumentBuilder;
use Cms\Search\QueryParser;

/**
 * What every search backend must do (ADR-034), for the database index and
 * for plugins' engines alike. A test using it extends ContentTestCase.
 */
trait SearchBackendContract
{
    abstract protected function contractBackend(): SearchBackendInterface;

    public function testTheBackendKeepsTheContract(): void
    {
        $backend = $this->contractBackend();
        self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]{0,31}$/D', $backend->key());
        self::assertNotSame('', $backend->label()['en'] ?? '');
        $backend->clear();

        $ministry = $this->contractDocument('وزارة الصحة تفتتح مستشفى', 'ar');
        $school = $this->contractDocument('المدرسة الجديدة', 'ar');
        $english = $this->contractDocument('New hospital opens', 'en');
        foreach ([$ministry, $school, $english] as $document) {
            $backend->index($document);
        }

        self::assertSame([$ministry->uuid], $this->contractSearch($backend, 'وزاره مستشفي', 'ar'), 'Every word matches, across letter variants.');
        self::assertSame([$ministry->uuid], $this->contractSearch($backend, 'الصحة تفت', 'ar'), 'The last word is a prefix.');
        self::assertSame([$school->uuid], $this->contractSearch($backend, 'مدرسة', 'ar'), 'The article is optional.');
        self::assertSame([], $this->contractSearch($backend, 'وزارة مدرسة', 'ar'));
        self::assertSame([$english->uuid], $this->contractSearch($backend, 'hospital', 'en'), 'Only the query language.');
        self::assertSame([], $this->contractSearch($backend, 'hospital', 'en', ['page']), 'Only the query types.');

        $backend->index(new SearchDocument($ministry->uuid, 'ar', 'post', 'وزارة التعليم', '', '', ['وزاره' => 5, 'التعليم' => 5, 'تعليم' => 5], $ministry->date));
        self::assertSame([], $this->contractSearch($backend, 'مستشفى', 'ar'), 'Indexing again replaces the document.');
        self::assertSame([$ministry->uuid], $this->contractSearch($backend, 'تعليم', 'ar'));

        $backend->remove($ministry->uuid);
        $backend->remove('00000000-0000-4000-8000-000000000000');
        self::assertSame([], $this->contractSearch($backend, 'تعليم', 'ar'));
        self::assertSame([$school->uuid], $this->contractSearch($backend, 'مدرسة', 'ar'));

        $backend->clear();
        self::assertSame([], $this->contractSearch($backend, 'مدرسة', 'ar'));
    }

    private function contractDocument(string $title, string $language): SearchDocument
    {
        $item = $this->app->make(WorkflowService::class)->apply($this->content()->create('post', $language, ['title' => $title])->uuid, 'publish');
        $document = $this->app->make(DocumentBuilder::class)->build($item);
        self::assertNotNull($document);

        return $document;
    }

    /**
     * @param list<string> $types
     *
     * @return list<string>
     */
    private function contractSearch(SearchBackendInterface $backend, string $text, string $language, array $types = []): array
    {
        $query = QueryParser::parse($text, $language, $types);
        self::assertNotNull($query);

        return $backend->search($query);
    }
}
