<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Antispam\Services;

use PageKitchen\Core\Session;

/**
 * Self-hosted captcha challenge — the no-JavaScript provider.
 *
 * Unlike the third-party providers nothing here leaves the host: the widget
 * is a distorted character image rendered locally and inlined as a data URI,
 * so it works without JavaScript, without external requests, and without
 * leaking visitor traffic to a third party. When the GD extension is missing
 * the challenge degrades to a plain-text arithmetic question rather than
 * disappearing silently — weaker, but present.
 *
 * The honest strength label: this is a speed bump, not a wall. Distorted
 * text stops generic botnets because they do not know the format, and the
 * attempt budgets bound any brute force hard, but a targeted attacker with
 * modern OCR adapts. Operators facing persistent targeted abuse should use
 * one of the third-party providers instead. Visual challenges are also not
 * accessible to blind visitors — an inherent limitation of every image
 * captcha, documented here rather than smoothed over.
 *
 * One active challenge per session AND SURFACE, minted once and reused
 * until consumed or expired: re-rendering a form must never invalidate the
 * image the visitor is reading, and concurrent tabs simply show the same
 * code. The surface split matters because success consumes: without it, a
 * visitor solving the login challenge would silently kill the image their
 * contact-form tab is still showing. Success consumes the challenge so a
 * solved answer cannot be replayed; failure keeps it, because mistyping is
 * human and the attempt budgets bound how many guesses any client gets.
 */
final class Challenge
{
    private const SESSION_KEY = 'pagekitchen_antispam_challenge';

    // The pool excludes every visually ambiguous character: no 0/O, no 1/I,
    // so a correct reading is never a wrong answer.
    private const POOL = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const LENGTH = 5;
    private const LIFETIME = 1200;

    /**
     * @param callable|null $clock Injectable clock for tests.
     * @param bool|null $gdAvailable Override GD detection for tests.
     */
    /**
     * @param string $surface Which captcha surface this instance serves —
     *   login, forms, or another consumer. Challenges are independent per
     *   surface so one surface's consumption never invalidates another's.
     */
    public function __construct(
        private Session $session,
        private string $surface = 'form',
        private $clock = null,
        private ?bool $gdAvailable = null,
    ) {}

    /**
     * Trusted HTML for the challenge itself — image or arithmetic question,
     * without the answer input, which the captcha service owns so the field
     * naming stays in one place.
     */
    public function questionHtml(): string
    {
        $challenge = $this->current();
        if ($challenge['kind'] === 'arithmetic') {
            return '<span class="pk-as-challenge-text">What is '
                . htmlspecialchars($challenge['question'], ENT_QUOTES, 'UTF-8')
                . '?</span>';
        }
        return 'Type the characters shown <img class="pk-as-challenge-image" src="data:image/png;base64,'
            . base64_encode($this->renderImage($challenge['answer']))
            . '" alt="" width="180" height="60">';
    }

    /**
     * Verify one submitted answer. Case-insensitive because character case
     * is meaningless in a distorted image. Consumption happens only on
     * success; an absent or expired challenge never passes.
     */
    public function verify(mixed $response): bool
    {
        $this->session->start();
        $challenge = is_array($_SESSION[$this->key()] ?? null) ? $_SESSION[$this->key()] : null;
        if ($challenge === null || !is_string($response) || trim($response) === '') {
            return false;
        }
        if (($challenge['time'] ?? 0) + self::LIFETIME < $this->now()) {
            unset($_SESSION[$this->key()]);
            return false;
        }
        if (strtoupper(trim($response)) !== (string)($challenge['answer'] ?? '')) {
            return false;
        }
        unset($_SESSION[$this->key()]);
        return true;
    }

    /** The active challenge, minting one when none exists or it expired. */
    private function current(): array
    {
        $this->session->start();
        $challenge = is_array($_SESSION[$this->key()] ?? null) ? $_SESSION[$this->key()] : null;
        if ($challenge !== null && ($challenge['time'] ?? 0) + self::LIFETIME >= $this->now()) {
            return $challenge;
        }
        $challenge = $this->mint();
        $_SESSION[$this->key()] = $challenge;
        return $challenge;
    }

    private function mint(): array
    {
        if (!$this->gd()) {
            // Arithmetic fallback for hosts without GD. Operands stay small,
            // subtraction never goes negative, and the phrasing mixes words
            // and digits so one regex does not parse every question.
            $a = random_int(2, 9);
            $b = random_int(1, $a);
            $words = [2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine'];
            if (random_int(0, 1) === 0) {
                return [
                    'kind' => 'arithmetic',
                    'question' => $words[$a] . ' plus ' . $b,
                    'answer' => (string)($a + $b),
                    'time' => $this->now(),
                ];
            }
            return [
                'kind' => 'arithmetic',
                'question' => $words[$a] . ' minus ' . $words[$b],
                'answer' => (string)($a - $b),
                'time' => $this->now(),
            ];
        }
        $code = '';
        $poolLength = strlen(self::POOL);
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::POOL[random_int(0, $poolLength - 1)];
        }
        return ['kind' => 'image', 'question' => '', 'answer' => $code, 'time' => $this->now()];
    }

    /**
     * Render the distorted character image. Every character gets its own
     * size, angle, position jitter, and shade — a single uniform baseline is
     * trivially OCR-able, which is the weakness the noise alone does not fix.
     */
    private function renderImage(string $code): string
    {
        $width = 180;
        $height = 60;
        $image = imagecreatetruecolor($width, $height);
        $background = imagecolorallocate($image, 245, 245, 245);
        imagefill($image, 0, 0, $background);

        for ($i = 0; $i < 8; $i++) {
            $color = imagecolorallocate($image, random_int(120, 210), random_int(120, 210), random_int(120, 210));
            imageline($image, random_int(0, $width), random_int(0, $height), random_int(0, $width), random_int(0, $height), $color);
        }
        for ($i = 0; $i < 200; $i++) {
            $color = imagecolorallocate($image, random_int(120, 210), random_int(120, 210), random_int(120, 210));
            imagesetpixel($image, random_int(0, $width - 1), random_int(0, $height - 1), $color);
        }

        $font = $this->fontFile();
        $step = (int)(($width - 30) / max(1, strlen($code)));
        foreach (str_split($code) as $index => $character) {
            $shade = random_int(10, 90);
            $color = imagecolorallocate($image, $shade, $shade, (int)min(255, $shade + random_int(0, 60)));
            $x = 15 + $index * $step + random_int(-3, 3);
            if ($font !== null) {
                $size = random_int(20, 27);
                $y = random_int(36, 48);
                imagettftext($image, $size, random_int(-25, 25), $x, $y, $color, $font, $character);
            } else {
                imagestring($image, 5, $x, random_int(16, 32), $character, $color);
            }
        }

        // A few lines crossing the text itself: noise underneath bothers
        // OCR far less than strokes intersecting the glyphs.
        for ($i = 0; $i < 3; $i++) {
            $color = imagecolorallocate($image, random_int(60, 140), random_int(60, 140), random_int(60, 140));
            imageline($image, random_int(0, 30), random_int(10, $height - 10), random_int($width - 30, $width), random_int(10, $height - 10), $color);
        }

        ob_start();
        imagepng($image);
        imagedestroy($image);
        return (string)ob_get_clean();
    }

    /** First usable TrueType font on the host, or null for bitmap fallback. */
    private function fontFile(): ?string
    {
        foreach ([
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
            '/usr/share/fonts/truetype/freefont/FreeSans.ttf',
            '/System/Library/Fonts/Helvetica.ttc',
            'C:\\Windows\\Fonts\\arial.ttf',
        ] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    private function gd(): bool
    {
        return $this->gdAvailable ?? (function_exists('imagecreatetruecolor') && function_exists('imagepng'));
    }

    /** Session key for this surface, alphanumeric characters only. */
    private function key(): string
    {
        $surface = preg_replace('/[^a-z0-9_]/', '', strtolower($this->surface));
        return self::SESSION_KEY . '_' . ($surface === '' ? 'form' : $surface);
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
