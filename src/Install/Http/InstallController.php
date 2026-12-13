<?php

declare(strict_types=1);

namespace Cms\Install\Http;

use Cms\Auth\Password\PasswordPolicy;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\ExtensionException;
use Cms\Http\RequestAttribute;
use Cms\Http\Response\Responses;
use Cms\Http\Routing\BasePath;
use Cms\I18n\LocalizedTranslator;
use Cms\Install\InstallationFailedException;
use Cms\Install\Installer;
use Cms\Install\InstallRequest;
use Cms\Install\InstallToken;
use Cms\Install\Requirements\RequirementResult;
use Cms\Install\Requirements\RequirementsChecker;
use Cms\Session\CsrfMiddleware;
use Cms\Session\Session;
use Cms\StarterPack\PackLoader;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;

/**
 * Web installer: one accessible form (requirements, database, site) that works
 * without JavaScript; CSRF comes from the session (CsrfMiddleware). Reachable only before installation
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
        private PasswordPolicy $passwords,
        private PackLoader $packs,
        private InstallToken $token,
    ) {}

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $locale = $this->locale($request);

        return $this->form($request, $locale, $this->defaults($request, $locale), []);
    }

    public function submit(ServerRequestInterface $request): ResponseInterface
    {
        $body = $request->getParsedBody();
        $input = [];
        foreach (is_array($body) ? $body : [] as $key => $value) {
            $input[(string) $key] = $value;
        }
        $locale = $this->locale($request);
        $values = $input;
        unset($values['db_password'], $values['admin_password'], $values['admin_password_confirmation'], $values['install_token'], $values[CsrfMiddleware::FIELD]);

        // The token comes first: without it, nothing else in the form is looked at.
        $token = $input['install_token'] ?? '';
        if (!is_string($token) || !$this->token->matches($token)) {
            return $this->form($request, $locale, $values + $this->defaults($request, $locale), ['install_token' => 'install.error.token'], 403);
        }

        try {
            $install = InstallRequest::fromArray($input, $this->passwords);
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
            'admin_email' => $result->adminEmail,
        ]));
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, string $locale, array $values, array $errors, int $status = 200): ResponseInterface
    {
        $results = $this->requirements->check($this->documentRoot($request), $this->publicUrl($request), $this->probeOrigin($request));
        $this->token->ensure();
        $session = $request->getAttribute(RequestAttribute::SESSION);
        if (!$session instanceof Session) {
            throw new \LogicException('The installer needs the session middleware.');
        }
        $html = $this->twig->render('install/form.html.twig', [
            'i18n' => new LocalizedTranslator($this->translator, $locale),
            'base_path' => BasePath::fromRequest($request),
            'requirements' => array_map(static fn(RequirementResult $r): array => [
                'id' => $r->id, 'status' => $r->status->value, 'label' => $r->label, 'message' => $r->message, 'parameters' => $r->parameters,
            ], $results),
            'requirements_pass' => RequirementsChecker::passes($results),
            'values' => $values,
            'errors' => $errors,
            'csrf_field' => CsrfMiddleware::FIELD,
            'csrf_token' => $session->csrfToken(),
            'languages' => self::LANGUAGES,
            'timezones' => \DateTimeZone::listIdentifiers(),
            'environments' => ['production', 'staging', 'development'],
            'packs' => $this->packs($locale),
            'token_path' => $this->token->displayPath(),
        ]);

        return $this->responses->html($html, $status)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * The starter packs that can be read, for the optional starter-pack step.
     *
     * @return list<array{slug: string, name: string, description: string}>
     */
    private function packs(string $locale): array
    {
        $packs = [];
        foreach ($this->packs->slugs() as $slug) {
            try {
                $pack = $this->packs->load($slug);
            } catch (ExtensionException) {
                continue;
            }
            $packs[] = ['slug' => $slug, 'name' => $pack->nameIn($locale), 'description' => $pack->descriptionIn($locale)];
        }

        return $packs;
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
            'admin_email' => '',
            'admin_name' => '',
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

    /**
     * This server's own address, for the web-root probe: never the Host a visitor sent.
     */
    private function probeOrigin(ServerRequestInterface $request): ?string
    {
        $server = $request->getServerParams();
        $address = $server['SERVER_ADDR'] ?? '127.0.0.1';
        $port = $server['SERVER_PORT'] ?? null;
        if (!is_string($address) || filter_var($address, FILTER_VALIDATE_IP) === false || !is_scalar($port) || preg_match('/^[0-9]{1,5}$/D', (string) $port) !== 1) {
            return null;
        }
        $https = $server['HTTPS'] ?? '';
        $scheme = is_string($https) && $https !== '' && strtolower($https) !== 'off' ? 'https' : 'http';

        return $scheme . '://' . (str_contains($address, ':') ? '[' . $address . ']' : $address) . ':' . $port;
    }

    private function documentRoot(ServerRequestInterface $request): ?string
    {
        $root = $request->getServerParams()['DOCUMENT_ROOT'] ?? null;

        return is_string($root) && $root !== '' ? $root : null;
    }
}
