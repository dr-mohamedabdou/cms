<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime;

use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Mail\MailerInterface;
use Cms\Contracts\Site\SiteContext;
use Cms\Extension\Api\Capability;
use Cms\Extension\Api\CapabilityNotGrantedException;
use Cms\Extension\Api\ContentAccess;
use Cms\Extension\Api\ContentModel;
use Cms\Extension\Api\Database\PluginDatabase;
use Cms\Extension\Api\Http\Responder;
use Cms\Extension\Api\Http\Visitor;
use Cms\Extension\Api\MediaAccess;
use Cms\Extension\Api\PluginAudit;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginFiles;
use Cms\Extension\Api\PluginNotifier;
use Cms\Extension\Api\PluginSettings;
use Cms\Extension\Api\RedirectAccess;
use Cms\Extension\Api\UserDirectory;
use Cms\Extension\Runtime\Services\ContentAccessService;
use Cms\Extension\Runtime\Services\ContentModelService;
use Cms\Extension\Runtime\Services\MediaAccessService;
use Cms\Extension\Runtime\Services\PluginAuditService;
use Cms\Extension\Runtime\Services\PluginDatabaseService;
use Cms\Extension\Runtime\Services\PluginFilesService;
use Cms\Extension\Runtime\Services\PluginNotifierService;
use Cms\Extension\Runtime\Services\PluginSettingsService;
use Cms\Extension\Runtime\Services\RedirectAccessService;
use Cms\Extension\Runtime\Services\ResponderService;
use Cms\Extension\Runtime\Services\UserDirectoryService;
use Cms\Extension\Runtime\Services\VisitorService;
use Cms\Foundation\Application;
use Cms\I18n\LocaleFormatterFactory;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The context handed to one plugin. Services are created on first use and
 * only for granted capabilities.
 *
 * @internal
 */
final class PluginContextImpl implements PluginContext
{
    private ?LoggerInterface $logger = null;

    /** @var array<string, object> */
    private array $services = [];

    /** @var array<string, array<string, string>> */
    private array $messages = [];

    public function __construct(private readonly LoadedPlugin $plugin, private readonly Application $app) {}

    public function slug(): string
    {
        return $this->plugin->state->slug;
    }

    public function version(): string
    {
        return $this->plugin->state->version;
    }

    public function path(): string
    {
        return $this->plugin->path;
    }

    public function site(): SiteContext
    {
        return $this->app->make(SiteContext::class);
    }

    public function clock(): ClockInterface
    {
        return $this->app->make(ClockInterface::class);
    }

    public function logger(): LoggerInterface
    {
        if ($this->logger === null) {
            $logger = $this->app->make(LoggerInterface::class);
            $this->logger = $logger instanceof \Monolog\Logger ? $logger->withName('plugin.' . $this->slug()) : $logger;
        }

        return $this->logger;
    }

    public function formatDate(\DateTimeInterface $value, string $language, string $dateStyle = 'medium', string $timeStyle = 'none'): string
    {
        $formatter = $this->app->make(LocaleFormatterFactory::class)->for($language, $this->site()->timezone);

        return $timeStyle === 'none' ? $formatter->date($value, $dateStyle) : $formatter->dateTime($value, $dateStyle, $timeStyle);
    }

    public function translate(string $key, array $parameters = [], ?string $locale = null): string
    {
        $locale ??= $this->site()->defaultLanguage;
        // The plugin's own keys come from its lang/ files, also while it is not loaded yet (install()).
        if (str_starts_with($key, $this->slug() . '.')) {
            foreach (array_unique([$locale, 'en']) as $code) {
                $pattern = $this->messages($code)[$key] ?? null;
                if ($pattern !== null) {
                    $formatted = $parameters === [] ? $pattern : \MessageFormatter::formatMessage($locale, $pattern, $parameters);

                    return is_string($formatted) ? $formatted : $pattern;
                }
            }
        }

        return $this->app->make(TranslatorInterface::class)->translate($key, $parameters, $locale);
    }

    /**
     * @return array<string, string>
     */
    private function messages(string $code): array
    {
        if (!isset($this->messages[$code])) {
            $messages = [];
            $file = $this->path() . '/lang/' . $code . '.json';
            if (preg_match('/^[a-z]{2,3}$/D', $code) === 1 && is_file($file) && filesize($file) <= 1_048_576) {
                $data = json_decode((string) file_get_contents($file), true);
                foreach (is_array($data) ? $data : [] as $key => $message) {
                    if (is_string($message) && str_starts_with((string) $key, $this->slug() . '.')) {
                        $messages[(string) $key] = $message;
                    }
                }
            }
            $this->messages[$code] = $messages;
        }

        return $this->messages[$code];
    }

    public function settings(): PluginSettings
    {
        return $this->service(PluginSettings::class, null, fn(): PluginSettings => new PluginSettingsService($this->slug(), $this->app));
    }

    public function database(): PluginDatabase
    {
        return $this->service(PluginDatabase::class, Capability::DATABASE, fn(): PluginDatabase => new PluginDatabaseService($this->slug(), $this->app));
    }

    public function content(): ContentAccess
    {
        if (!$this->has(Capability::CONTENT_READ) && !$this->has(Capability::CONTENT_WRITE)) {
            throw new CapabilityNotGrantedException($this->slug(), Capability::CONTENT_READ);
        }

        return $this->service(ContentAccess::class, null, fn(): ContentAccess => new ContentAccessService(
            $this->slug(),
            $this->has(Capability::CONTENT_READ) || $this->has(Capability::CONTENT_WRITE),
            $this->has(Capability::CONTENT_WRITE),
            $this->app,
        ));
    }

    public function contentModel(): ContentModel
    {
        return $this->service(ContentModel::class, Capability::CONTENT_TYPES, fn(): ContentModel => new ContentModelService($this->slug(), $this->app));
    }

    public function users(): UserDirectory
    {
        return $this->service(UserDirectory::class, Capability::USERS_READ, fn(): UserDirectory => new UserDirectoryService($this->app));
    }

    public function mailer(): MailerInterface
    {
        return $this->service(MailerInterface::class, Capability::MAIL_SEND, fn(): MailerInterface => $this->app->make(MailerInterface::class));
    }

    public function notifications(): PluginNotifier
    {
        return $this->service(PluginNotifier::class, Capability::NOTIFICATIONS, fn(): PluginNotifier => new PluginNotifierService($this->slug(), $this->app));
    }

    public function audit(): PluginAudit
    {
        return $this->service(PluginAudit::class, Capability::AUDIT_WRITE, fn(): PluginAudit => new PluginAuditService($this->slug(), $this->app));
    }

    public function files(): PluginFiles
    {
        return $this->service(PluginFiles::class, Capability::FILESYSTEM_PRIVATE, fn(): PluginFiles => new PluginFilesService($this->slug(), $this->app));
    }

    public function media(): MediaAccess
    {
        return $this->service(MediaAccess::class, Capability::MEDIA_READ, fn(): MediaAccess => new MediaAccessService($this->app));
    }

    public function redirects(): RedirectAccess
    {
        return $this->service(RedirectAccess::class, Capability::REDIRECTS_MANAGE, fn(): RedirectAccess => new RedirectAccessService($this->app));
    }

    public function http(): Responder
    {
        return $this->service(Responder::class, null, fn(): Responder => new ResponderService($this->slug(), $this->app));
    }

    public function visitor(): Visitor
    {
        return $this->service(Visitor::class, Capability::ROUTES_PUBLIC, fn(): Visitor => new VisitorService($this->slug(), $this->app));
    }

    public function has(string $capability): bool
    {
        return $this->plugin->state->has($capability);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     * @param callable(): T $factory
     *
     * @return T
     */
    private function service(string $id, ?string $capability, callable $factory): object
    {
        if ($capability !== null && !$this->has($capability)) {
            throw new CapabilityNotGrantedException($this->slug(), $capability);
        }
        $service = $this->services[$id] ??= $factory();
        if (!$service instanceof $id) {
            throw new \LogicException(sprintf('Plugin service "%s" has an unexpected type.', $id));
        }

        return $service;
    }
}
