<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Controllers;

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;

/**
 * Render ordinary Markdown-backed pages.
 *
 * This controller owns HTTP concerns only: publication state, canonical URLs,
 * status codes, and passing explicit data to the view. Content lookup rules
 * stay in the repository.
 */

final class PageController
{
    public function __construct(private Kernel $kernel) {}

    public function home(): Response
    {
        return $this->renderContent('');
    }

    public function show(string $slug): Response
    {
        return $this->renderContent($slug);
    }

    private function renderContent(string $slug): Response
    {
        $page = $this->kernel->content()->find($slug);
        if (!$page || ($page['meta']['status'] ?? '') !== 'published') {
            return $this->kernel->notFoundResponse();
        }
        // `home` and the empty slug are two URLs for the same canonical page.
        $contentPath = in_array($slug, ['', 'home'], true) ? '' : $slug;
        $page['meta']['canonical'] = $this->kernel->absoluteUrlFor($contentPath);
        $body = $this->kernel->view()->render('pages/' . $page['meta']['template'], [
            'page' => $page,
            'meta' => $page['meta'],
            'title' => $page['meta']['title'],
            'site' => $this->kernel->config()->get('site'),
        ], 'layouts/base');
        return new Response($body, 200, $this->kernel->securityHeaders());
    }
}
