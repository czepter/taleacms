<?php

declare(strict_types=1);

namespace Talea\Core;

final class Request
{
    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, mixed> $server
     * @param array<string, mixed> $files
     */
    public function __construct(
        private readonly array $query,
        private readonly array $post,
        private readonly array $server,
        private readonly array $files = [],
    ) {
    }

    /** Path without the language version prefix ("/en/news/x" -> "/news/x"); set by Front\Kernel. */
    private ?string $path = null;

    /**
     * Site URL from Settings (site_url). The Host header cannot be trusted - whoever forges it would get their domain
     * into links in e-mails (new password!), into the webhook and into notifications. Both kernels set it right after start.
     */
    private ?string $origin = null;

    public function setOrigin(string $url): void
    {
        if (preg_match('#^https?://[a-z0-9.-]+(:\d+)?$#i', $url)) {
            $this->origin = $url;
        }
    }

    public function setPath(string $path): void
    {
        $this->path = '/' . trim($path, '/');
    }

    public static function fromGlobals(): self
    {
        return new self($_GET, $_POST, $_SERVER, $_FILES);
    }

    public function isPost(): bool
    {
        return ($this->server['REQUEST_METHOD'] ?? 'GET') === 'POST';
    }

    /** Whether the address has the query parameter at all (also with an empty value: ?variant). */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->query);
    }

    /** Whether the form sent the field at all (also empty). */
    public function hasPost(string $key): bool
    {
        return array_key_exists($key, $this->post);
    }

    /** Text value from GET; an array or a missing key returns the default value. */
    public function get(string $key, string $default = ''): string
    {
        $value = $this->query[$key] ?? null;

        return is_string($value) ? trim($value) : $default;
    }

    public function getInt(string $key, int $default = 0): int
    {
        $value = $this->query[$key] ?? null;

        return is_string($value) && preg_match('/^-?\d{1,18}$/', $value) ? (int) $value : $default;
    }

    /** A posted text without blank space at its edges (Whitespace); passwords are read with postRaw(). */
    public function post(string $key, string $default = ''): string
    {
        $value = $this->post[$key] ?? null;

        return is_string($value) ? Whitespace::trim($value) : $default;
    }

    /** The value as typed, not trimmed: passwords are taken as typed (3.3.3, N61); '' for a missing or non-text value. */
    public function postRaw(string $key): string
    {
        $value = $this->post[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    public function postInt(string $key, int $default = 0): int
    {
        $value = $this->post[$key] ?? null;

        return is_string($value) && preg_match('/^-?\d{1,18}$/', $value) ? (int) $value : $default;
    }

    public function postBool(string $key): bool
    {
        return !empty($this->post[$key]);
    }

    /** @return list<string> */
    public function postList(string $key): array
    {
        $value = $this->post[$key] ?? [];

        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /** A group of fields posted as name[key][…] (rows of a list form); anything else is []. @return array<array-key, mixed> */
    public function postArray(string $key): array
    {
        $value = $this->post[$key] ?? [];

        return is_array($value) ? $value : [];
    }

    /** All posted fields (raw array from the request). @return array<string, mixed> */
    public function postAll(): array
    {
        return $this->post;
    }

    /** How many fields the form sent (each name[…] counts once, as for max_input_vars). */
    public function postFieldCount(): int
    {
        $count = 0;
        $post = $this->post; // array_walk_recursive() takes a reference, the property is readonly
        array_walk_recursive($post, function () use (&$count): void {
            $count++;
        });

        return $count;
    }

    /** @return array<string, mixed>|null */
    public function file(string $key): ?array
    {
        $file = $this->files[$key] ?? null;

        return is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE ? $file : null;
    }

    /**
     * The server values of the request (the visitor address helper and add-ons read the CDN's headers from them).
     *
     * @return array<string, mixed>
     */
    public function serverValues(): array
    {
        return $this->server;
    }

    public function ip(): string
    {
        // behind TALEA_TRUSTED_PROXIES this is the client, not the proxy (the Cloudflare header needs the setting, so a limit counts by Antispam::limitKey(), not by this)
        return Antispam::visitorIp($this->server, '');
    }

    /** URL of the page the request came from (the Referer header; the browser may omit it). */
    public function referer(): string
    {
        return (string) ($this->server['HTTP_REFERER'] ?? '');
    }

    public function isHttps(): bool
    {
        return (!empty($this->server['HTTPS']) && $this->server['HTTPS'] !== 'off')
            || ($this->server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    /** Scheme and domain without a trailing slash: "https://www.example.cz". */
    public function origin(): string
    {
        if ($this->origin !== null) {
            return $this->origin;
        }
        $host = (string) ($this->server['HTTP_HOST'] ?? 'localhost');
        if (!preg_match('/^[a-z0-9.\-]+(:\d+)?$/i', $host)) {
            $host = 'localhost';
        }

        return ($this->isHttps() ? 'https://' : 'http://') . $host;
    }

    /**
     * Path to the installation relative to the domain root, without a trailing slash ("" or "/magazin").
     * Without a web request (the command line: cron, bin/…) SCRIPT_NAME is a file path such as system/docker.php, not an
     * address: no base path then, otherwise links in e-mails sent by cron read https://example.orgsystem/admin/….
     */
    public function basePath(): string
    {
        $script = (string) ($this->server['SCRIPT_NAME'] ?? '/');
        if (!str_starts_with($script, '/') || !isset($this->server['REQUEST_URI'])) {
            return '';
        }
        $dir = str_replace('\\', '/', dirname($script));

        return $dir === '/' || $dir === '.' ? '' : rtrim($dir, '/');
    }

    /**
     * Request path inside the installation, always starts with a slash: "/news/muj-titulek".
     * Without mod_rewrite the form index.php?cesta=/news/muj-titulek works too.
     */
    public function path(): string
    {
        return $this->path ?? $this->requestedPath();
    }

    /** The path as it was asked for, whatever setPath() made of it (language prefix, system addresses of a language). */
    public function requestedPath(): string
    {
        $fallback = $this->get('path');
        if ($fallback !== '') {
            return '/' . trim($fallback, '/');
        }
        $uri = (string) parse_url((string) ($this->server['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $base = $this->basePath();
        if ($base !== '' && str_starts_with($uri, $base)) {
            $uri = substr($uri, strlen($base));
        }
        $uri = rawurldecode($uri);

        return '/' . trim($uri, '/');
    }

    /** Name of the running script: "index.php", "admin.php"... */
    public function script(): string
    {
        return basename((string) ($this->server['SCRIPT_NAME'] ?? 'index.php'));
    }
}
