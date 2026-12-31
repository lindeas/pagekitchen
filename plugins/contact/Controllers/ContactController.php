<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Contact\Controllers;

use PageKitchen\Core\Kernel;
use PageKitchen\Core\Response;
use PageKitchen\Plugins\Contact\Services\ContactFlash;

/**
 * Contact form controller.
 *
 * The controller keeps transport details outside the core and uses the same
 * URL for GET and POST. Successful submissions redirect back to the form with
 * a session flash message so a browser refresh cannot silently send the same
 * message again.
 *
 * Spam protection is deliberately not implemented here. The controller fires
 * the `antispam.*` hook contract at the three decision points — form fields,
 * pre-validation gate, post-validation screen — and honors the verdicts.
 * When no antispam plugin is enabled the filters pass their defaults through
 * and the form works unprotected; the plugin README says why production
 * deployments should not accept that.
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
        $flash = ContactFlash::consume($this->kernel->session());
        return $this->render(200, $flash['type'], $flash['message'], [], $this->emptyValues());
    }

    private function submit(): Response
    {
        $request = $this->kernel->request();
        $post = $request?->post ?? [];
        $values = $this->readValues($post);

        // The pre-validation gate comes before anything is even looked at.
        // A `drop` verdict means a definite bot: pretend success and deliver
        // nothing, so the bot learns nothing.
        $gate = pk_apply_filter('antispam.gate', ['verdict' => 'pass'], [
            'kernel' => $this->kernel,
            'form' => 'contact',
            'post' => $post,
        ]);
        if (($gate['verdict'] ?? 'pass') === 'drop') {
            ContactFlash::set($this->kernel->session(), 'success', 'Your message has been sent. We will get back to you soon.');
            return $this->redirectToContact();
        }
        if (($gate['verdict'] ?? 'pass') !== 'pass') {
            return $this->render(
                (int)($gate['status'] ?? 403),
                'error',
                (string)($gate['message'] ?? 'The submission was rejected. Please try again.'),
                [],
                $values
            );
        }

        $errors = $this->validate($values);
        if ($errors !== []) {
            return $this->render(422, 'error', 'Please correct the highlighted fields and try again.', $errors, $values);
        }

        // Content screening runs after validation: scoring input that fails
        // validation anyway would be wasted work.
        $screen = pk_apply_filter('antispam.screen', ['verdict' => 'pass'], [
            'kernel' => $this->kernel,
            'form' => 'contact',
            'post' => $post,
            'values' => $values,
            'content_field' => 'message',
        ]);
        if (($screen['verdict'] ?? 'pass') !== 'pass') {
            return $this->render(
                (int)($screen['status'] ?? 403),
                'error',
                (string)($screen['message'] ?? 'The submission was rejected. Please try again.'),
                [],
                $values
            );
        }

        // Delivery goes through the neutral email contract: contact composes
        // the notification, a provider plugin owns transport, spooling, and
        // retry. The pass-through default means no provider is enabled — the
        // same "not configured" surface operators saw before the extraction.
        $contactConfig = (array)$this->kernel->config()->get('contact', []);
        $recipient = trim((string)($contactConfig['recipient'] ?? ''));
        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return $this->render(500, 'error', 'Contact delivery is not configured. Please try again later.', [], $values);
        }
        $siteName = (string)(((array)$this->kernel->config()->get('site', []))['name'] ?? '');
        $result = pk_apply_filter('email.send', [
            'sent' => false,
            'status' => 'unavailable',
            'message_id' => null,
            'error' => 'No email provider is enabled',
        ], [
            'kernel' => $this->kernel,
            'message' => [
                'to' => $recipient,
                'subject' => 'Contact form: ' . trim(str_replace(["\r", "\n"], ' ', $values['subject'])),
                'template' => 'contact-notification',
                'templates_dirs' => [dirname(__DIR__) . '/Views/emails'],
                'reply_to' => $values['email'],
                'site_name' => $siteName,
                'source' => 'contact',
                'variables' => [
                    'site_name' => $siteName,
                    'name' => $values['name'],
                    'email' => $values['email'],
                    'subject' => $values['subject'],
                    'message' => $values['message'],
                ],
            ],
        ]);
        $status = (string)($result['status'] ?? 'unavailable');
        if ($status === 'unavailable') {
            return $this->render(500, 'error', 'Contact delivery is not configured. Please try again later.', [], $values);
        }
        // 'spooled' counts as success for the visitor: the provider accepted
        // the message and its retry queue owns delivery from here.
        if (!(bool)($result['sent'] ?? false) && $status !== 'spooled') {
            return $this->render(500, 'error', 'Your message could not be sent. Please try again later.', [], $values);
        }

        ContactFlash::set($this->kernel->session(), 'success', 'Your message has been sent. We will get back to you soon.');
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

    private function redirectToContact(): Response
    {
        return new Response('', 303, ['Location' => $this->kernel->urlFor('contact')] + $this->kernel->securityHeaders());
    }

    private function render(int $status, string $noticeType, string $notice, array $errors, array $values): Response
    {
        // Protection fields come from whatever implements the antispam hook
        // contract — a fresh nonce per render included. With no listener the
        // filter passes the empty default through and the form renders plain.
        $protectionFields = pk_apply_filter('antispam.fields', '', [
            'kernel' => $this->kernel,
            'form' => 'contact',
        ]);
        $content = $this->renderPluginView('form', [
            'notice_type' => $noticeType,
            'notice' => $notice,
            'errors' => $errors,
            'values' => $values,
            'protection_fields' => is_string($protectionFields) ? $protectionFields : '',
            'url_for' => fn(string $path = ''): string => $this->kernel->urlFor($path),
        ]);
        $body = $this->kernel->view()->renderPartial('layouts/base', [
            'content' => $content,
            'title' => 'Contact',
            'meta' => [
                'description' => 'Contact ' . (string)($this->kernel->site()['name'] ?? 'the site team') . '.',
                'canonical' => $this->kernel->absoluteUrlFor('contact'),
            ],
        ]);
        return new Response($body, $status, $this->kernel->securityHeaders());
    }

    /** Plugin views stay inside the plugin unless the active theme overrides them. */
    private function renderPluginView(string $template, array $data): string
    {
        return $this->kernel->view()->renderPlugin('contact', $template, $data);
    }
}
