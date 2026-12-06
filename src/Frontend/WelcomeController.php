<?php

declare(strict_types=1);

namespace Cms\Frontend;

use Cms\Foundation\Application;
use Cms\Foundation\Version;
use Cms\Http\Response\Responses;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Temporary home page shown until the installer (Phase 3) and theme engine
 * (Phase 8) exist. Proves the full HTTP pipeline works end to end.
 */
final class WelcomeController
{
    public function __construct(
        private readonly Responses $responses,
        private readonly Application $app,
    ) {}

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $version = htmlspecialchars(Version::CORE, ENT_QUOTES, 'UTF-8');
        $status = $this->app->isInstalled() ? 'Installed' : 'Not installed yet';
        $statusAr = $this->app->isInstalled() ? 'مثبّت' : 'لم يتم التثبيت بعد';

        $html = <<<HTML
            <!DOCTYPE html>
            <html lang="en" dir="ltr">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="robots" content="noindex">
            <title>CMS</title>
            <style>
            body{font-family:system-ui,-apple-system,"Segoe UI",Tahoma,sans-serif;margin:0;padding:3rem 1.5rem;color:#1f2328;line-height:1.6}
            main{max-width:40rem;margin-inline:auto}
            [lang=ar]{font-family:Tahoma,"Segoe UI",sans-serif}
            </style>
            </head>
            <body>
            <main id="main">
            <h1>CMS {$version}</h1>
            <p>The application is running. Status: <strong>{$status}</strong>.</p>
            <p lang="ar" dir="rtl">النظام يعمل. الحالة: <strong>{$statusAr}</strong>.</p>
            </main>
            </body>
            </html>
            HTML;

        return $this->responses->html($html);
    }
}
