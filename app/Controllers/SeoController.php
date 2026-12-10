<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Controllers;

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;
use PageKitchen\Services\SitemapGenerator;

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
            $body .= 'Sitemap: ' . $base . "/sitemap.xml\n";
        }
        return new Response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8'] + $this->kernel->securityHeaders());
    }

    private function generator(): SitemapGenerator
    {
        return new SitemapGenerator(
            $this->kernel->content(),
            (string)$this->kernel->config()->get('site.base_url', '')
        );
    }
}
