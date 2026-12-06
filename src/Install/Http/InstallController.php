<?php

declare(strict_types=1);

namespace Cms\Install\Http;

use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Csrf\DoubleSubmitCsrf;
use Cms\Http\Exception\HttpException;
use Cms\Http\Response\Responses;
use Cms\Http\Routing\BasePath;
use Cms\I18n\LocalizedTranslator;
use Cms\Install\InstallationFailedException;
use Cms\Install\Installer;
use Cms\Install\InstallRequest;
use Cms\Install\Requirements\RequirementResult;
use Cms\Install\Requirements\RequirementsChecker;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;

/**
 * Web installer: one accessible form (requirements, database, site) that works
 * without sessions or JavaScript. Reachable only before installation
 * (InstallGuardMiddleware).
 */
final readonly class InstallController
{
    public const array LANGUAGES = ['en', 'ar'];

    public function __construct(
        private Environment $twig,
        private Responses $responses,
        private TranslatorInterface $translator,
        private RequirementsChecker $requirements,
        private Installer $installer,
        private DoubleSubmitCsrf $csrf,
    ) {}

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $locale = $this->locale($request);

        return $this->form($request, $locale, $this->defaults($request, $locale), []);
    }

    public function submit(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->csrf->isValid($request)) {
            throw new HttpException(403, 'The form has expired or was not submitted from this site. Reload the page and try again.');
        }
        $body = $request->getParsedBody();
        $input = [];
        foreach (is_array($body) ? $body : [] as $key => $value) {
            $input[(string) $key] = $value;
        }
        $locale = $this->locale($request);
        $values = $input;
        unset($values['db_password'], $values[DoubleSubmitCsrf::FIELD]);

        try {
            $install = InstallRequest::fromArray($input);
            $result = $this->installer->install($install, false, $this->documentRoot($request));
        } catch (ValidationException $e) {
            return $this->form($request, $locale, $values + $this->defaults($request, $locale), $e->errors, 422);
        } catch (InstallationFailedException $e) {
            return $this->form($request, $locale, $values + $this->defaults($request, $locale), ['_form' => $e->getMessage()], 500);
        }

        $i18n = new LocalizedTranslator($this->translator, $locale);

        return $this->responses->html($this->twig->render('install/done.html.twig', [
            'i18n' => $i18n,
            'base_path' => BasePath::fromRequest($request),
            'result' => $result->toArray(),
            'site_url' => $install->baseUrl,
        ]));
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, string $locale, array $values, array $errors, int $status = 200): ResponseInterface
    {
        $results = $this->requirements->check($this->documentRoot($request), $this->publicUrl($request));
        $token = $this->csrf->token($request);
        $html = $this->twig->render('install/form.html.twig', [
            'i18n' => new LocalizedTranslator($this->translator, $locale),
            'base_path' => BasePath::fromRequest($request),
            'requirements' => array_map(static fn(RequirementResult $r): array => [
                'id' => $r->id, 'status' => $r->status->value, 'label' => $r->label, 'message' => $r->message, 'parameters' => $r->parameters,
            ], $results),
            'requirements_pass' => RequirementsChecker::passes($results),
            'values' => $values,
            'errors' => $errors,
            'csrf_field' => DoubleSubmitCsrf::FIELD,
            'csrf_token' => $token,
            'languages' => self::LANGUAGES,
            'timezones' => \DateTimeZone::listIdentifiers(),
            'environments' => ['production', 'staging', 'development'],
        ]);

        return $this->csrf->withCookie($this->responses->html($html, $status), $request, $token)
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * @return array<string, mixed>
     */
    private function defaults(ServerRequestInterface $request, string $locale): array
    {
        return [
            'db_host' => 'localhost',
            'db_port' => '3306',
            'db_name' => '',
            'db_user' => '',
            'db_prefix' => 'cms_',
            'site_name' => '',
            'base_url' => $this->publicUrl($request),
            'default_language' => $locale,
            'languages' => self::LANGUAGES,
            'timezone' => 'UTC',
            'environment' => 'production',
        ];
    }

    private function locale(ServerRequestInterface $request): string
    {
        $query = $request->getQueryParams()['lang'] ?? null;
        if (is_string($query) && in_array($query, self::LANGUAGES, true)) {
            return $query;
        }
        $accept = strtolower($request->getHeaderLine('Accept-Language'));

        return str_starts_with($accept, 'ar') ? 'ar' : 'en';
    }

    private function publicUrl(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();
        $port = $uri->getPort();

        return $uri->getScheme() . '://' . $uri->getHost() . ($port !== null ? ':' . $port : '') . BasePath::fromRequest($request);
    }

    private function documentRoot(ServerRequestInterface $request): ?string
    {
        $root = $request->getServerParams()['DOCUMENT_ROOT'] ?? null;

        return is_string($root) && $root !== '' ? $root : null;
    }
}
