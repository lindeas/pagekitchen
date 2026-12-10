<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Controllers;

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;

/**
 * Render the resources collection and individual resource articles.
 * Resource URLs keep their collection prefix so nested articles do not become
 * unintended top-level pages.
 */

final class ResourceController
{
    public function __construct(private Kernel $kernel) {}

    public function index(): Response
    {
        $resources = array_values(array_filter(
            $this->kernel->content()->all(),
            fn(array $item): bool => ($item['section'] ?? '') === 'resources' && ($item['meta']['status'] ?? '') === 'published'
        ));
        $body = $this->kernel->view()->render('pages/resources', [
            'resources' => $resources,
            'title' => 'Resources',
            'meta' => ['canonical' => $this->kernel->absoluteUrlFor('resources')],
            'site' => $this->kernel->config()->get('site'),
        ]);
        return new Response($body, 200, $this->kernel->securityHeaders());
    }

    public function show(string $slug): Response
    {
        $page = $this->kernel->content()->find('resources/' . $slug);
        if (!$page || ($page['meta']['status'] ?? '') !== 'published') {
            return new Response($this->kernel->view()->render('errors/404', ['title' => 'Page not found']), 404, $this->kernel->securityHeaders());
        }
        $page['meta']['canonical'] = $this->kernel->absoluteUrlFor('resources/' . $slug);
        $body = $this->kernel->view()->render('pages/' . $page['meta']['template'], [
            'page' => $page,
            'meta' => $page['meta'],
            'title' => $page['meta']['title'],
            'site' => $this->kernel->config()->get('site'),
        ]);
        return new Response($body, 200, $this->kernel->securityHeaders());
    }
}
