<?php

declare(strict_types=1);

namespace Cms\Content;

use Cms\Console\CommandProviderInterface;
use Cms\Content\Block\BlockTypeRegistry;
use Cms\Content\Block\ReusableBlockSource;
use Cms\Content\Block\Type;
use Cms\Content\Field\FieldTypeRegistry;
use Cms\Content\Field\Type as FieldType;
use Cms\Content\Item\DatabaseReusableBlocks;
use Cms\Content\Pattern\PatternProviderInterface;
use Cms\Content\Pattern\ReusablePatterns;
use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Contracts\Content\BlockTypeProviderInterface;
use Cms\Contracts\Content\FieldTypeProviderInterface;
use Cms\Foundation\Application;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Scheduler\Frequency;
use Cms\Scheduler\ScheduledTask;
use Cms\Scheduler\TaskProviderInterface;
use Cms\View\TwigExtensionProviderInterface;

use function DI\factory;
use function DI\get;

/**
 * The content engine (Phase 6, ADR-025).
 */
final class ContentServiceProvider implements ServiceProviderInterface, PermissionProviderInterface, CommandProviderInterface, FieldTypeProviderInterface, BlockTypeProviderInterface, TwigExtensionProviderInterface, TaskProviderInterface, PatternProviderInterface
{
    public function definitions(): array
    {
        return [
            FieldTypeRegistry::class => factory([FieldTypeRegistry::class, 'fromProviders']),
            BlockTypeRegistry::class => factory([BlockTypeRegistry::class, 'fromProviders']),
            ReusableBlockSource::class => get(DatabaseReusableBlocks::class),
            Workflow\TransitionGuards::class => factory([Workflow\TransitionGuards::class, 'fromProviders']),
        ];
    }

    public function permissions(): array
    {
        return ContentPermissions::definitions();
    }

    public function commands(): array
    {
        return [Command\PublishScheduledCommand::class, Command\ReindexCommand::class, Command\TransferOwnershipCommand::class];
    }

    public function scheduledTasks(): array
    {
        return [
            new ScheduledTask('content.publish-scheduled', Frequency::EveryMinute, [Task\PublishScheduledTask::class, '__invoke'], description: 'Publishes scheduled content and unpublishes expired content.'),
        ];
    }

    public function fieldTypes(): array
    {
        return [
            FieldType\TextField::class,
            FieldType\TextareaField::class,
            FieldType\RichTextField::class,
            FieldType\NumberField::class,
            FieldType\BooleanField::class,
            FieldType\DateField::class,
            FieldType\DateTimeField::class,
            FieldType\SelectField::class,
            FieldType\MultiSelectField::class,
            FieldType\LinkField::class,
            FieldType\ColorField::class,
            FieldType\RelationField::class,
            FieldType\GroupField::class,
            FieldType\RepeaterField::class,
        ];
    }

    public function blockTypes(): array
    {
        return [
            Type\ParagraphBlock::class,
            Type\HeadingBlock::class,
            Type\ListBlock::class,
            Type\QuoteBlock::class,
            Type\TableBlock::class,
            Type\ButtonBlock::class,
            Type\SeparatorBlock::class,
            Type\ColumnsBlock::class,
            Type\ColumnBlock::class,
            Type\EmbedBlock::class,
            Type\ReusableBlockReference::class,
            Type\HtmlBlock::class,
        ];
    }

    public function twigExtensions(): array
    {
        return [ContentTwigExtension::class];
    }

    public function patterns(Application $app, string $language): array
    {
        return $app->make(ReusablePatterns::class)->patterns($language);
    }
}
