<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Contact\Controllers;

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;
use PageKitchen\Plugins\Contact\Services\ContactMailer;
use PageKitchen\Plugins\Contact\Services\ContactSecurity;

/**
 * Contact form controller.
 *
 * The controller keeps transport details outside the core and uses the same
 * URL for GET and POST. Successful submissions redirect back to the form with
 * a session flash message so a browser refresh cannot silently send the same
 * message again.
 */
final class ContactController
{
    public function __construct(private Kernel $kernel) {}

    public function handle(string $action): Response
    {
        if ($action !== '') {
            return $this->kernel->notFoundResponse();
        }
        $method = $this->kernel->request()?->method ?? 'GET';
        return $method === 'POST' ? $this->submit() : $this->show();
    }

    private function show(): Response
    {
        $security = $this->security();
        $flash = $security->consumeFlash();
        return $this->render(
            200,
            $flash['type'],
            $flash['message'],
            [],
            $this->emptyValues(),
            $security->token()
        );
    }

    private function submit(): Response
    {
        $security = $this->security();
        $request = $this->kernel->request();
        $post = $request?->post ?? [];
        $values = $this->readValues($post);

        if (!$security->validToken($post['csrf_token'] ?? null)) {
            return $this->render(
                403,
                'error',
                'The form security token is invalid. Please try again.',
                [],
                $values,
                $security->token()
            );
        }

        // The honeypot is invisible to normal visitors. A filled value is
        // treated as a bot submission: report success without delivering mail.
        if ($values['website'] !== '') {
            $security->flash('success', 'Your message has been sent. We will get back to you soon.');
            return $this->redirectToContact();
        }
        unset($values['website']);

        $errors = $this->validate($values);
        if ($errors !== []) {
            return $this->render(
                422,
                'error',
                'Please correct the highlighted fields and try again.',
                $errors,
                $values,
                $security->token()
            );
        }

        $mailer = new ContactMailer(
            $this->kernel->root(),
            (array)$this->kernel->config()->get('contact', []),
            (array)$this->kernel->config()->get('site', [])
        );
        if (!$mailer->isConfigured()) {
            return $this->render(
                500,
                'error',
                'Contact delivery is not configured. Please try again later.',
                [],
                $values,
                $security->token()
            );
        }
        if (!$mailer->send($values)) {
            return $this->render(
                500,
                'error',
                'Your message could not be sent. Please try again later.',
                [],
                $values,
                $security->token()
            );
        }

        $security->flash('success', 'Your message has been sent. We will get back to you soon.');
        return $this->redirectToContact();
    }

    private function validate(array $values): array
    {
        $errors = [];
        if ($values['name'] === '') {
            $errors['name'] = 'Please enter your name.';
        } elseif ($this->length($values['name']) > 120) {
            $errors['name'] = 'The name must be 120 characters or fewer.';
        }
        if (!filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Please enter a valid email address.';
        } elseif ($this->length($values['email']) > 320) {
            $errors['email'] = 'The email address must be 320 characters or fewer.';
        }
        if ($values['subject'] === '') {
            $errors['subject'] = 'Please enter a subject.';
        } elseif ($this->length($values['subject']) > 150) {
            $errors['subject'] = 'The subject must be 150 characters or fewer.';
        }
        if ($values['message'] === '') {
            $errors['message'] = 'Please enter a message.';
        } elseif ($this->length($values['message']) > 5000) {
            $errors['message'] = 'The message must be 5000 characters or fewer.';
        }
        return $errors;
    }

    /** Convert untrusted POST input to plain strings before validation. */
    private function readValues(array $post): array
    {
        return [
            'name' => $this->singleLine($post['name'] ?? ''),
            'email' => $this->singleLine($post['email'] ?? ''),
            'subject' => $this->singleLine($post['subject'] ?? ''),
            'message' => $this->text($post['message'] ?? ''),
            'website' => $this->singleLine($post['website'] ?? ''),
        ];
    }

    private function emptyValues(): array
    {
        return ['name' => '', 'email' => '', 'subject' => '', 'message' => ''];
    }

    private function singleLine(mixed $value): string
    {
        return trim(str_replace(["\r", "\n"], ' ', $this->text($value)));
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private function length(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
    }

    private function security(): ContactSecurity
    {
        $server = $this->kernel->request()?->server ?? [];
        $https = strtolower((string)($server['HTTPS'] ?? ''));
        $basePath = trim((string)($this->kernel->request()?->basePath ?? ''), '/');
        $cookiePath = $basePath === '' ? '/' : '/' . $basePath;
        return new ContactSecurity(in_array($https, ['on', '1', 'true'], true), $cookiePath);
    }

    private function redirectToContact(): Response
    {
        return new Response('', 303, ['Location' => $this->kernel->urlFor('contact')] + $this->kernel->securityHeaders());
    }

    private function render(int $status, string $noticeType, string $notice, array $errors, array $values, string $csrfToken): Response
    {
        $content = $this->renderPluginView('form', [
            'notice_type' => $noticeType,
            'notice' => $notice,
            'errors' => $errors,
            'values' => $values,
            'csrf_token' => $csrfToken,
            'url_for' => fn(string $path = ''): string => $this->kernel->urlFor($path),
        ]);
        $body = $this->kernel->view()->renderPartial('layouts/base', [
            'content' => $content,
            'title' => 'Contact',
            'meta' => [
                'description' => 'Contact ' . (string)$this->kernel->config()->get('site.name', 'the site team') . '.',
                'canonical' => $this->kernel->absoluteUrlFor('contact'),
            ],
        ]);
        return new Response($body, $status, $this->kernel->securityHeaders());
    }

    /** Plugin views stay inside the plugin instead of becoming core templates. */
    private function renderPluginView(string $template, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__) . '/Views/' . $template . '.php';
        return (string)ob_get_clean();
    }
}
