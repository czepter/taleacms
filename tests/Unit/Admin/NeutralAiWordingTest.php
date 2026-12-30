<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Talea\Core\Language;

/**
 * TALEA-227: Admin UI texts (EN, DE formal, DE informal) must use tool-neutral "AI" wording
 * everywhere an arbitrary AI/MCP tool is meant, reserving "Claude" strictly for places that
 * explicitly refer to Anthropic's product (Claude app, Claude Code, Claude models/crawlers/API).
 */
final class NeutralAiWordingTest extends TestCase
{
    /**
     * Exact English source strings where mentioning the product "Claude" is intentional.
     * Every other user-facing admin/core string must stay tool-neutral.
     *
     * @var list<string>
     */
    private const array ALLOWED_PRODUCT_CLAUDE_STRINGS = [
        'Anthropic (Claude)',
        'In the builder, new sections from a description and text rewrites; in news, headlines, intro, SEO description, tags, proofreading, image descriptions and translation. Needs your own Claude, OpenAI, Google or Mistral key (AI settings); text is sent only when you click an assistant button.',
        'In Claude Code, run:',
        'For tools with automatic sign-in (such as the Claude app), add a custom connector with the address %s – no token needed.',
        'Tools with automatic sign-in (such as the Claude app) connect with the address %s – no token to copy. Create a personal token below for Claude Code and other tools.',
        'Copied – paste it into Claude',
        'Copy for the Claude app',
        'Claude app and Claude Code',
        'In the Claude app open Settings → Connectors → Add custom connector.',
        'In Claude, open Settings → Connectors, add a custom connector with this address and sign in with the account you have just created:',
        'The site cannot run an AI tool by itself. It keeps the schedules below, tells a scheduled AI routine what is due, records each run and notices runs nobody picked up. The run itself happens in your AI tool – for example a scheduled task in the Claude app or a Claude Code routine – connected to this site with drafts-only access, so a run never publishes, deletes or sends anything.',
        'In your AI tool (such as a scheduled task in the Claude app or a Claude Code routine), create a run a little after the earliest time in your schedules – for example every day at 07:15 – with this prompt:',
        'disallow – ChatGPT, Claude, Perplexity, Gemini and others',
    ];

    protected function tearDown(): void
    {
        Language::set('en');
        Language::setSiteRegister('');
        Language::setAdminRegister('');
    }

    public function testNoGenericClaudeStringsRemainInAdminViewsAndCoreMessages(): void
    {
        $allowed = array_fill_keys(self::ALLOWED_PRODUCT_CLAUDE_STRINGS, true);
        $roots = [
            TALEA_SYSTEM . '/views/admin',
            TALEA_SYSTEM . '/views/install',
            TALEA_SYSTEM . '/src/Admin',
            TALEA_SYSTEM . '/src/Core',
            TALEA_SYSTEM . '/src/Mcp',
            TALEA_ROOT . '/extensions',
        ];
        $extraFiles = [
            TALEA_SYSTEM . '/src/Front/Kernel.php',
            TALEA_SYSTEM . '/src/Front/OAuth.php',
        ];

        $files = $extraFiles;
        foreach ($roots as $root) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }
        sort($files);

        $offenders = [];
        foreach (array_unique($files) as $path) {
            $rel = substr($path, strlen(TALEA_ROOT) + 1);
            $code = (string) file_get_contents($path);
            foreach (token_get_all($code) as $token) {
                if (!is_array($token) || !in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                    continue;
                }
                if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
                    $raw = $token[1];
                    $quote = $raw[0];
                    $value = $quote === "'"
                        ? str_replace(["\\'", '\\\\'], ["'", '\\'], substr($raw, 1, -1))
                        : stripcslashes(substr($raw, 1, -1));
                } else {
                    $value = $token[1];
                }
                if (!str_contains($value, 'Claude')) {
                    continue;
                }
                // Skip non-prose identifiers/URLs/HTML attributes
                if (str_contains($value, 'claude.ai') || str_contains($value, 'AskClaude') || str_contains($value, 'ClaudeConnection')) {
                    continue;
                }
                if (isset($allowed[$value])) {
                    continue;
                }
                $offenders[] = $rel . ':' . $token[2] . ': ' . mb_substr($value, 0, 120);
            }
        }

        $this->assertSame([], $offenders, 'Only intentional product-Claude references may contain "Claude" in admin/core PHP string literals');
    }

    public function testKeyGermanScreensUseNeutralAiWordingInFormalAndInformalRegister(): void
    {
        $formal = static fn (string $en): string => Language::runWith('de', static fn (): string => t($en), 'admin-', 'formal');
        $informal = static fn (string $en): string => Language::runWith('de', static fn (): string => t($en), 'admin-', 'informal');

        $samples = [
            // OAuth consent
            'It will act with your account %s (%s) – never with more than your role allows.',
            // Changelog
            'AI (MCP)',
            'undo everything one AI session changed',
            'people and AI',
            'Made by AI through the connection %s',
            'No AI session yet.',
            'AI token created',
            // Settings -> General & Address
            'The sign-in, password reset and AI connection limits and the limits of the public site (forms, newsletter, bookings, search) count visitors by it; behind Cloudflare choose Cloudflare. A reverse proxy in front of the container is set with the TALEA_TRUSTED_PROXIES environment variable (see docs/DEPLOYMENT.md), otherwise all visitors look alike.',
            'Redirects other addresses (with or without www, an old domain) to the site address. The administration, the AI connection and preview links are excluded.',
            // Status
            'AI connection',
            '%d request(s) wait, but no AI tool is connected to the site',
            'Undo journal of AI sessions: older than 30 days removed',
            'Scheduled AI runs: noticing runs nobody picked up',
            // Reports
            'Once a month ends, the site keeps a report of what happened to it: requests to the AI, changes by people and by AI, pages and news published, backups, security, the site audit, traffic, enquiries, bookings and the newsletter. It is a summary for you or your client – counts, titles and page addresses only, never personal data, hours or prices. Print it or save it as PDF, download it, or send it by e-mail.',
            'AI sessions and scheduled runs',
            '%d by people, %d by AI',
            'Requests to the AI',
            'Changes by AI',
            // Firewall add-on
            'The firewall guards the public site and the AI connection – never the administration, so you cannot lock yourself out. Addresses of your local network are never blocked.',
            // Audit, Appearance, Blueprints
            'Found %d things to fix. Each one links to where you fix it; the AI can go through them too (site_audit).',
            'You do not have to put a look for your brand together by hand: connect an AI tool and write, for example, “Set the look of the site to our brand – primary colour #0E6E6E, serif headings, subtle rounding”. It saves the colours and fonts to the design system, and you see the result here.',
            'A blueprint sets the site up for a kind of business: the ready-made collections it needs, the facts to fill in, questions for the owner, checks in the site audit and instructions for the AI.',
            'Request for the AI',
            'Send to AI',
        ];

        foreach ($samples as $en) {
            $deFormal = $formal($en);
            $deInformal = $informal($en);
            if ($en !== 'AI (MCP)') {
                $this->assertNotSame($en, $deFormal, "Formal German translation must exist for: {$en}");
            }
            $this->assertStringNotContainsString('Claude', $deFormal, "Formal German must not say Claude for: {$en}");
            $this->assertStringNotContainsString('Claude', $deInformal, "Informal German must not say Claude for: {$en}");
            $this->assertStringNotContainsString('KI', $deFormal, "Formal German uses AI, not KI, for: {$en}");
            $this->assertStringNotContainsString('KI', $deInformal, "Informal German uses AI, not KI, for: {$en}");
        }

        // Verify formal vs informal register distinction on strings with address forms
        $blueprintEn = 'Ask the AI to make a blueprint for your kind of business: it asks you what it needs to know, shows you the draft and applies it only when you agree (the prompt is called draft_blueprint).';
        $this->assertStringContainsString('Bitten Sie', $formal($blueprintEn));
        $this->assertStringContainsString('Ihr Geschäft', $formal($blueprintEn));
        $this->assertStringContainsString('Bitte die AI', $informal($blueprintEn));
        $this->assertStringContainsString('dein Geschäft', $informal($blueprintEn));
        $this->assertStringNotContainsString('Ihr Geschäft', $informal($blueprintEn));

        // Firewall add-on formal vs informal register
        $firewallEn = 'The firewall guards the public site and the AI connection – never the administration, so you cannot lock yourself out. Addresses of your local network are never blocked.';
        $this->assertStringContainsString('Sie können sich', $formal($firewallEn));
        $this->assertStringContainsString('du kannst dich', $informal($firewallEn));

        // TALEA-238: German grammar (articles and unambiguous subject in schedules)
        $this->assertSame('Die AI hat diese Anfrage als Spam eingeordnet.', $formal('The AI sorted this enquiry as spam.'));
        $this->assertSame('Die AI hat diese Anfrage als Spam eingeordnet.', $informal('The AI sorted this enquiry as spam.'));
        $this->assertSame('Sortiert von der AI', $formal('Sorted by the AI'));
        $this->assertSame('Sortiert von der AI', $informal('Sorted by the AI'));
        $this->assertSame('An die AI senden', $formal('Send to AI'));
        $this->assertSame('An die AI senden', $informal('Send to AI'));

        $schedulesEn = 'The AI never runs on the site: the site holds no AI sign-in and creates no tokens here – the routine lives in your AI tool and connects with the token you give it.';
        $this->assertStringContainsString('Die Website hält keine AI-Anmeldung', $formal($schedulesEn));
        $this->assertStringNotContainsString(': Sie hält', $formal($schedulesEn));
        $this->assertStringContainsString('Die Website hält keine AI-Anmeldung', $informal($schedulesEn));
        $this->assertStringNotContainsString(': Sie hält', $informal($schedulesEn));
    }

    public function testInstallerDoneAndFeaturesUseNeutralAiWordingExceptClaudeAppInstruction(): void
    {
        $formal = static fn (string $en): string => Language::runWith('de', static fn (): string => t($en), 'install-', 'formal');
        $informal = static fn (string $en): string => Language::runWith('de', static fn (): string => t($en), 'install-', 'informal');

        $this->assertSame('Mit AI aufbauen', $formal('Build it with AI'));
        $this->assertSame('Mit AI aufbauen', $informal('Build it with AI'));
        $this->assertSame('Erzählen Sie der AI dann von Ihrem Unternehmen, zum Beispiel:', $formal('Then tell the AI about your business, for example:'));
        $this->assertSame('Erzähle der AI dann von deinem Unternehmen, zum Beispiel:', $informal('Then tell the AI about your business, for example:'));
        $this->assertSame('Anleitung: AI-Tool verbinden', $formal('Guide: connect an AI tool'));
        $this->assertSame('Anleitung: AI-Tool verbinden', $informal('Guide: connect an AI tool'));

        // Explicit Claude-app instruction stays product-specific
        $claudeStep = 'In Claude, open Settings → Connectors, add a custom connector with this address and sign in with the account you have just created:';
        $this->assertStringContainsString('Öffnen Sie in Claude', $formal($claudeStep));
        $this->assertStringContainsString('Öffne in Claude', $informal($claudeStep));

        // Installer features description for AI connections
        $this->assertSame('AI-Verbindungen', $formal('AI connections'));
        $mcpDesc = 'MCP server at /mcp: an AI tool builds pages in the builder with your account\'s permissions, edits the header, footer, collections and look, and writes news. Pages and news are saved as drafts that you publish, the menu and look go into the draft look; settings apply straight away. Everyone manages their own connections under AI connections and My account.';
        $this->assertStringContainsString('Ein AI-Tool baut Seiten im Builder mit den Rechten Ihres Kontos', $formal($mcpDesc));
        $this->assertStringContainsString('Ein AI-Tool baut Seiten im Builder mit den Rechten deines Kontos', $informal($mcpDesc));
    }

    /** TALEA-237: German texts across all dictionaries (PHP + JS, formal + informal) use "AI" consistently instead of "KI". */
    public function testGermanDictionariesUseAiInsteadOfKi(): void
    {
        $pattern = '/(?<![A-Za-zÄÖÜäöüß])KI(?![A-Za-zÄÖÜäöüß])/u';
        $offenders = [];

        foreach ([
            TALEA_SYSTEM . '/languages/admin-de.php',
            TALEA_SYSTEM . '/languages/admin-de-du.php',
            TALEA_SYSTEM . '/languages/install-de.php',
            TALEA_SYSTEM . '/languages/install-de-du.php',
            TALEA_SYSTEM . '/languages/de.php',
            TALEA_SYSTEM . '/languages/de-du.php',
        ] as $path) {
            $rel = substr($path, strlen(TALEA_ROOT) + 1);
            /** @var array<string, string> $dict */
            $dict = require $path;
            foreach ($dict as $key => $value) {
                if (preg_match($pattern, $value) === 1) {
                    $offenders[] = $rel . ': ' . mb_substr($key, 0, 70) . ' => ' . mb_substr($value, 0, 90);
                }
            }
        }

        foreach ([
            TALEA_ROOT . '/image/languages/admin-de.js',
            TALEA_ROOT . '/image/languages/admin-de-du.js',
        ] as $path) {
            $rel = substr($path, strlen(TALEA_ROOT) + 1);
            foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $idx => $line) {
                if (preg_match($pattern, $line) === 1) {
                    $offenders[] = $rel . ':' . ($idx + 1) . ': ' . mb_substr(trim($line), 0, 120);
                }
            }
        }

        $this->assertSame([], $offenders, 'German dictionaries must use "AI" consistently instead of "KI"');
    }

    /** TALEA-242: unambiguous AI subject after colon, consistent Connector(s) and plural Tokens in German dictionaries. */
    public function testGermanAiTextPolishAndConsistentTerms(): void
    {
        $formal = static fn (string $en): string => Language::runWith('de', static fn (): string => t($en), 'admin-', 'formal');
        $informal = static fn (string $en): string => Language::runWith('de', static fn (): string => t($en), 'admin-', 'informal');

        $blueprintEn = 'Ask the AI to make a blueprint for your kind of business: it asks you what it needs to know, shows you the draft and applies it only when you agree (the prompt is called draft_blueprint).';
        $this->assertStringContainsString(': Die AI fragt', $formal($blueprintEn));
        $this->assertStringNotContainsString(': Sie fragt', $formal($blueprintEn));
        $this->assertStringContainsString(': Die AI fragt', $informal($blueprintEn));
        $this->assertStringNotContainsString(': Sie fragt', $informal($blueprintEn));

        $translateEn = 'Or let the AI do it: it creates the translation as a draft for you to check.';
        $this->assertStringContainsString(': Die AI legt', $formal($translateEn));
        $this->assertStringNotContainsString(': Sie legt', $formal($translateEn));
        $this->assertStringContainsString(': Die AI legt', $informal($translateEn));
        $this->assertStringNotContainsString(': Sie legt', $informal($translateEn));

        // Consistent English term "Connector(s)" instead of mixed "Konnektor(en)" across all German dictionaries
        $konnektorOffenders = [];
        foreach ([
            TALEA_SYSTEM . '/languages/admin-de.php',
            TALEA_SYSTEM . '/languages/admin-de-du.php',
            TALEA_SYSTEM . '/languages/install-de.php',
            TALEA_SYSTEM . '/languages/install-de-du.php',
            TALEA_SYSTEM . '/languages/de.php',
            TALEA_SYSTEM . '/languages/de-du.php',
            TALEA_ROOT . '/image/languages/admin-de.js',
            TALEA_ROOT . '/image/languages/admin-de-du.js',
        ] as $path) {
            $rel = substr($path, strlen(TALEA_ROOT) + 1);
            foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $idx => $line) {
                if (stripos($line, 'konnektor') !== false) {
                    $konnektorOffenders[] = $rel . ':' . ($idx + 1);
                }
            }
        }
        $this->assertSame([], $konnektorOffenders, 'German dictionaries must use Connector(s) consistently instead of Konnektor(en)');

        // Consistent plural "Tokens" in German admin texts
        $personalTokensEn = 'Personal tokens and connected applications of this account. A connection nobody has used for %d days is reported in System status; revoke what is not needed any more.';
        $this->assertStringStartsWith('Persönliche Tokens', $formal($personalTokensEn));
        $this->assertStringStartsWith('Persönliche Tokens', $informal($personalTokensEn));

        $schedulesEn = 'The AI never runs on the site: the site holds no AI sign-in and creates no tokens here – the routine lives in your AI tool and connects with the token you give it.';
        $this->assertStringContainsString('erstellt hier keine Tokens', $formal($schedulesEn));
        $this->assertStringContainsString('erstellt hier keine Tokens', $informal($schedulesEn));

        $this->assertSame('%d Anbindungs-Tokens widerrufen', $formal('%d connection tokens revoked'));
        $this->assertStringContainsString('Anbindungs-Tokens widerrufen', $formal('The password has been changed, other sign-ins ended and connection tokens revoked.'));

        // TALEA-244: Account -> AI connection paragraph matches feminine "AI-Verbindung" / "die AI" and neuter "das Token"
        $accountAiEn = 'It creates new news items as drafts and new pages as hidden. All its changes are in the Change log. Protect the token like a password.';
        $this->assertSame(
            'Neue News-Beiträge legt sie als Entwürfe an und neue Seiten als verborgen. Alle ihre Eingriffe finden Sie im Änderungsprotokoll. Schützen Sie das Token wie ein Passwort.',
            $formal($accountAiEn),
        );
        $this->assertSame(
            'Neue News-Beiträge legt sie als Entwürfe an und neue Seiten als verborgen. Alle ihre Eingriffe findest du im Änderungsprotokoll. Schütze das Token wie ein Passwort.',
            $informal($accountAiEn),
        );

        foreach (['image/languages/admin-de.js', 'image/languages/admin-de-du.js'] as $jsRel) {
            $js = (string) file_get_contents(TALEA_ROOT . '/' . $jsRel);
            $this->assertStringContainsString('Neue News-Beiträge legt sie als Entwürfe an und neue Seiten als verborgen. Alle ihre Eingriffe', $js, "$jsRel must use feminine pronouns for AI-Verbindung/AI");
            $this->assertStringNotContainsString('Alle seine Eingriffe', $js, "$jsRel must not use masculine 'seine' for AI-Verbindung/AI");
        }
    }
}
