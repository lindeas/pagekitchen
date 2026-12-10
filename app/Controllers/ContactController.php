<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Controllers;

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;

/**
 * Validate and display the static contact form.
 *
 * The static core intentionally stops before transport. Real email delivery,
 * CSRF protection, and abuse controls belong to the future email/contact
 * module rather than being hard-coded into this controller.
 */

final class ContactController
{
    public function __construct(private Kernel $kernel) {}

    public function show(): Response
    {
        return $this->render(false);
    }

    public function submit(): Response
    {
        // Static-first contact delivery is intentionally conservative: the
        // initial core validates input but leaves transport to a future email module.
        $post = $this->kernel->request()?->post ?? [];
        $email = filter_var($post['email'] ?? '', FILTER_VALIDATE_EMAIL);
        $message = trim((string)($post['message'] ?? ''));
        $valid = $email && $message !== '' && strlen($message) <= 5000;
        return $this->render($valid, $valid ? 'Message validated. Configure the email module to enable delivery.' : 'Please provide a valid email address and message.');
    }

    private function render(bool $submitted, string $notice = ''): Response
    {
        $body = $this->kernel->view()->render('pages/contact', [
            'title' => 'Contact',
            'submitted' => $submitted,
            'notice' => $notice,
            'meta' => ['canonical' => $this->kernel->absoluteUrlFor('contact')],
            'site' => $this->kernel->config()->get('site'),
        ]);
        return new Response($body, 200, $this->kernel->securityHeaders());
    }
}
