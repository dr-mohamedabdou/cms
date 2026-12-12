<?php

declare(strict_types=1);

namespace Cms\Admin\Http;

use Cms\Api\ApiPermissions;
use Cms\Auth\AccountService;
use Cms\Auth\Http\AuthPage;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The signed-in user's own account: profile, admin language, timezone and
 * password (ADR-024). Two-factor settings are on /account/2fa.
 */
final readonly class AccountController
{
    public function __construct(
        private AdminPage $page,
        private AuthPage $authPage,
        private AccountService $accounts,
        private TranslatorInterface $translator,
        private AuthorizerInterface $authorizer,
    ) {}

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->page->user($request);

        return $this->form($request, [
            'display_name' => $user->displayName,
            'admin_locale' => $user->adminLocale,
            'timezone' => $user->timezone ?? '',
        ]);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $values = [
            'display_name' => $this->page->input($request, 'display_name'),
            'admin_locale' => $this->page->input($request, 'admin_locale'),
            'timezone' => $this->page->input($request, 'timezone'),
        ];
        try {
            $this->accounts->updateProfile($this->page->user($request), $values['display_name'], $values['admin_locale'], $values['timezone']);
        } catch (ValidationException $e) {
            return $this->form($request, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'account.saved');

        return $this->page->redirect($request, '/account');
    }

    public function changePassword(ServerRequestInterface $request): ResponseInterface
    {
        if (($redirect = $this->page->requireSudo($request, '/account')) !== null) {
            return $redirect;
        }
        $user = $this->page->user($request);
        try {
            $this->accounts->changePassword($this->page->session($request), $user, $this->page->input($request, 'password'), $this->page->input($request, 'password_confirmation'));
        } catch (ValidationException $e) {
            return $this->form($request, ['display_name' => $user->displayName, 'admin_locale' => $user->adminLocale, 'timezone' => $user->timezone ?? ''], $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'account.password_changed');

        return $this->page->redirect($request, '/account');
    }

    public function switchLanguage(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $this->accounts->switchLanguage($this->page->user($request), $this->page->input($request, 'locale'));
        } catch (ValidationException) {
            // Unknown language: keep the current one.
        }

        return $this->page->redirect($request, $this->authPage->next($request, '/admin'));
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $languages = array_map(fn(string $code): array => ['value' => $code, 'label' => $this->translator->translate('language.native.' . $code, [], $code), 'lang' => $code], $this->translator->available());
        $timezones = [['value' => '', 'label' => $this->translator->translate('account.timezone_site', [], $this->page->locale($request))]];
        foreach (\DateTimeZone::listIdentifiers() as $zone) {
            $timezones[] = ['value' => $zone, 'label' => $zone];
        }

        return $this->page->render($request, 'admin/account.html.twig', [
            'page_title' => 'account.title',
            'values' => $values,
            'errors' => $errors,
            'language_options' => $languages,
            'timezone_options' => $timezones,
            'can_tokens' => $this->authorizer->isAllowed(ApiPermissions::TOKENS),
        ], $status);
    }
}
