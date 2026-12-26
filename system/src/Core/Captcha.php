<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * An optional CAPTCHA for visitors' forms (2.6): hCaptcha, Google reCAPTCHA v3 or Cloudflare Turnstile, on top of the
 * built-in protection (Antispam). Off by default. The provider's script loads only on pages with a form – a widget's (Turnstile,
 * hCaptcha) only when image/captcha.js sees a form near the screen or focused, and a form waits there for its token before it sends;
 * the answer is checked on the server. The secret key stays in the settings (type tajne) and is never shown or sent to Claude.
 */
final class Captcha
{
    /**
     * provider => [name, script, the field the widget posts, verification address, the global its script defines (null = invisible, v3:
     * no widget)]. A widget's script is loaded and rendered explicitly by image/captcha.js, one widget per form.
     */
    public const array PROVIDERS = [
        'hcaptcha' => ['hCaptcha', 'https://js.hcaptcha.com/1/api.js?render=explicit', 'h-captcha-response', 'https://api.hcaptcha.com/siteverify', 'hcaptcha'],
        'recaptcha' => ['Google reCAPTCHA v3', 'https://www.google.com/recaptcha/api.js?render=%s', 'g-recaptcha-response', 'https://www.google.com/recaptcha/api/siteverify', null],
        'turnstile' => ['Cloudflare Turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit', 'cf-turnstile-response', 'https://challenges.cloudflare.com/turnstile/v0/siteverify', 'turnstile'],
    ];

    /** reCAPTCHA v3 gives a score from 0 (bot) to 1 (person); below this the form is refused. */
    public const float RECAPTCHA_MIN_SCORE = 0.5;

    private static bool $scriptPrinted = false;

    /**
     * The configured provider, or null when the CAPTCHA is off or not fully set up. A secret that is stored but cannot be opened
     * (TALEA_SECRET_KEY changed, Core\Vault) reads as '' and still counts as set: the CAPTCHA stays on, verify() cannot check
     * an answer and captcha_fail_open decides – a lost key must not switch the protection of every form off unseen.
     */
    public static function provider(Settings $s): ?string
    {
        $provider = $s->get('captcha_provider');

        return isset(self::PROVIDERS[$provider]) && $s->get('captcha_site_key') !== '' && ($s->get('captcha_secret') !== '' || $s->unreadable('captcha_secret')) ? $provider : null;
    }

    /** System status: why the CAPTCHA cannot check answers – its secret key is stored but cannot be read with the current TALEA_SECRET_KEY – or null. */
    public static function secretProblem(Settings $s): ?string
    {
        if (self::provider($s) === null || !$s->unreadable('captcha_secret')) {
            return null;
        }

        return $s->bool('captcha_fail_open')
            ? t('The secret key of the CAPTCHA cannot be read with the current key (TALEA_SECRET_KEY changed or missing), so answers cannot be checked: forms are accepted on the built-in protection alone. Enter the key again in Settings → Privacy and cookies.')
            : t('The secret key of the CAPTCHA cannot be read with the current key (TALEA_SECRET_KEY changed or missing), so answers cannot be checked: forms are refused. Enter the key again in Settings → Privacy and cookies.');
    }

    /**
     * The widget for inside a form; '' when the CAPTCHA is off. Turnstile and hCaptcha: an empty box that image/captcha.js fills (it loads the
     * provider's script once, when a form comes near the screen or gets focus, renders one widget per form and holds a send until its
     * token is there). reCAPTCHA v3: a hidden field filled on submit, with the provider's script the first time on the page.
     */
    public static function widget(Settings $s): string
    {
        $provider = self::provider($s);
        if ($provider === null) {
            return '';
        }
        [, $script, $field, , $global] = self::PROVIDERS[$provider];
        $key = $s->get('captcha_site_key');
        if ($global !== null) {
            // TALEA_CAPTCHA_SCRIPT replaces the provider's script on a local test site (tests/Fixtures/captcha), never needed on a real site
            $script = (string) (getenv('TALEA_CAPTCHA_SCRIPT') ?: $script);

            return '<div class="tl-captcha" data-captcha="' . $global . '" data-sitekey="' . e($key) . '" data-field="' . $field . '" data-script="' . e($script) . '"></div>';
        }
        $html = '<input type="hidden" name="' . $field . '" value="" data-recaptcha="' . e($key) . '">'; // reCAPTCHA v3: image/web.js fills it in on submit
        if (!self::$scriptPrinted) {
            self::$scriptPrinted = true;
            $html .= '<script src="' . e(sprintf($script, rawurlencode($key))) . '" async defer></script>';
        }

        return $html;
    }

    /**
     * Checks the visitor's answer with the provider: true passed, false failed, null the provider could not be reached
     * (the site decides with captcha_fail_open whether such a form is accepted on the built-in protection alone).
     */
    public static function verify(Settings $s, Request $r): ?bool
    {
        $provider = self::provider($s);
        if ($provider === null) {
            return true;
        }
        [, , $field, $url] = self::PROVIDERS[$provider];
        if ($s->get('captcha_secret') === '') {
            return null; // the secret cannot be read: nothing to check an answer with (provider())
        }
        $answer = $r->post($field);
        if ($answer === '' || strlen($answer) > 4096) {
            return false;
        }
        // TALEA_CAPTCHA_VERIFY replaces the provider's address in the tests (tools/test.sh), never needed on a real site
        $url = (string) (getenv('TALEA_CAPTCHA_VERIFY') ?: $url);
        $result = self::post($url, ['secret' => $s->get('captcha_secret'), 'response' => $answer, 'remoteip' => $r->ip()]);
        if ($result === null) {
            return null;
        }
        if (($result['success'] ?? false) !== true) {
            return false;
        }

        return $provider !== 'recaptcha' || (float) ($result['score'] ?? 0) >= self::RECAPTCHA_MIN_SCORE;
    }

    /** Whether a form with this result of verify() goes through. */
    public static function accepted(Settings $s, ?bool $verified): bool
    {
        return $verified ?? $s->bool('captcha_fail_open');
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, mixed>|null the provider's JSON answer, null when it did not answer in time
     */
    private static function post(string $url, array $fields): ?array
    {
        $body = http_build_query($fields);
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
            $response = curl_exec($ch);
        } else {
            $response = @file_get_contents($url, false, stream_context_create(['http' => ['method' => 'POST', 'timeout' => 5,
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => $body]]));
        }
        $data = is_string($response) ? json_decode($response, true) : null;

        return is_array($data) ? $data : null;
    }
}
