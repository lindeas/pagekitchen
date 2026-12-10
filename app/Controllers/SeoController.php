<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Controllers;

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;
use PageKitchen\Services\SitemapGenerator;

/**
 * Serve environment-aware SEO endpoints.
 *
 * Sitemap and robots output are generated from the active configuration on
 * every request. They are not static build artifacts, so subdirectory and
 * query-mode deployments do not go stale.
 */

final class SeoController
{
    public function __construct(private Kernel $kernel) {}

    public function sitemap(): Response
    {
        $xml = $this->generator()->xml();
        return new Response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8'] + $this->kernel->securityHeaders());
    }

    public function robots(): Response
    {
        $base = rtrim((string)$this->kernel->config()->get('site.base_url', ''), '/');
        $body = "User-agent: *\nAllow: /\n";
        if ($base !== '') {
            $body .= 'Sitemap: ' . $this->kernel->absoluteUrlFor('sitemap.xml') . "\n";
        }
        return new Response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8'] + $this->kernel->securityHeaders());
    }

    private function generator(): SitemapGenerator
    {
        return new SitemapGenerator(
            $this->kernel->content(),
            fn(string $path = ''): string => $this->kernel->absoluteUrlFor($path)
        );
    }
}
