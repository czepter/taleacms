<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Admin\Modules\Settings as SettingsModule;
use Talea\Admin\SensitiveSettings;
use Talea\Core\Exposure;
use Talea\Front\Kernel;
use Talea\Tests\Support\FakeSettings;

/** The settings that need a fresh proof (#359), the daily self-check of private files and the policy of draft previews. */
final class SensitiveSettingsTest extends TestCase
{
    /** @return array<string, array<string, string>> tab => field => type */
    private static function fields(): array
    {
        return (new \ReflectionClassConstant(SettingsModule::class, 'FIELDS'))->getValue();
    }

    public function testEveryListedKeyIsInOneGroupOnly(): void
    {
        $groups = [SensitiveSettings::CODE, SensitiveSettings::CONNECTIONS, SensitiveSettings::WEBHOOKS, SensitiveSettings::BACKUPS, SensitiveSettings::ADDRESS];
        $this->assertSame(SensitiveSettings::keys(), array_values(array_unique(SensitiveSettings::keys())), 'no key is listed twice');
        $this->assertSame(array_keys(SensitiveSettings::GROUPS), ['code', 'connections', 'webhooks', 'backups', 'address']);
        $this->assertSame(['code', 'connections', 'webhooks', 'backups', 'address'], array_map(fn (array $g): string => SensitiveSettings::group($g[0]), $groups));
        $this->assertSame('', SensitiveSettings::group('site_name'));
    }

    public function testTheSiteAddressAndTheCaptchaFallbackAreWatched(): void
    {
        // reset and invitation links are built from the site address, and the fail-open switch decides whether the CAPTCHA can be passed by an outage
        $this->assertSame(['site_url', 'redirect_to_site_url', 'short_link_domain', 'captcha_fail_open'], SensitiveSettings::among(['site_name', 'site_url', 'redirect_to_site_url', 'short_link_domain', 'captcha_fail_open']));
    }

    public function testEveryCodeAndSecretFieldNeedsAProof(): void
    {
        $unwatched = [];
        foreach (self::fields() as $tab => $fields) {
            foreach ($fields as $key => $type) {
                if (($type === 'code' || str_starts_with($type, 'secret')) && !in_array($key, SensitiveSettings::keys(), true)) {
                    $unwatched[] = "$tab/$key";
                }
            }
        }
        $this->assertSame([], $unwatched, 'a field that runs code on the site or holds a secret is in SensitiveSettings');
    }

    public function testWatchedKeysAreFieldsOfSomeTab(): void
    {
        $fields = array_merge(...array_map('array_keys', array_values(self::fields())));
        $this->assertSame([], array_values(array_diff(SensitiveSettings::keys(), $fields)), 'a listed key that no tab saves guards nothing');
    }

    public function testChangedSeesRealChangesOnly(): void
    {
        $settings = FakeSettings::site(['head_code' => "<script>a</script>\n", 'webhook_url' => 'https://a.example', 'site_name' => 'x']);
        $before = SensitiveSettings::snapshot($settings, ['head_code', 'webhook_url', 'site_name']);
        $this->assertSame(['head_code', 'webhook_url'], array_keys($before), 'the site name is not watched');
        $this->assertSame([], SensitiveSettings::changed($settings, $before));
        $this->put($settings, 'head_code', "<script>a</script>\r\n");
        $this->assertSame([], SensitiveSettings::changed($settings, $before), 'a browser posts CRLF: line endings alone are no change');
        $this->put($settings, 'webhook_url', 'https://evil.example');
        $this->assertSame(['webhook_url'], SensitiveSettings::changed($settings, $before));
    }

    /** A value written without a database. */
    private function put(\Talea\Core\Settings $settings, string $key, string $value): void
    {
        $property = new \ReflectionProperty(\Talea\Core\Settings::class, 'values');
        $property->setValue($settings, [$key => $value] + (array) $property->getValue($settings));
    }

    public function testRefusalNamesTheGroups(): void
    {
        $this->assertSame('code for every page, webhooks', SensitiveSettings::describe(['head_code', 'marketing_code', 'webhook_url']));
    }

    public function testAnExposedProbeOrConfigIsALeak(): void
    {
        $ok = ['status' => 200, 'body' => 'x'];
        $this->assertTrue(Exposure::leaks('probe', ['status' => 200, 'body' => 'abc'], 'abc'), 'the probe file came back');
        $this->assertFalse(Exposure::leaks('probe', ['status' => 403, 'body' => 'abc'], 'abc'), 'a refusal is no leak');
        $this->assertFalse(Exposure::leaks('probe', $ok, 'abc'), 'a page that answers for every address (200 with other content) is no leak');
        $this->assertTrue(Exposure::leaks('config', ['status' => 200, 'body' => "<?php\nreturn ['db' => 'x'];"], 't'), 'the source of config.php');
        $this->assertFalse(Exposure::leaks('config', ['status' => 200, 'body' => ''], 't'), 'a config.php the server ran answers with nothing');
    }

    public function testADraftPreviewKeepsScriptsFromOtherServersOut(): void
    {
        $this->assertStringContainsString("script-src 'self'", Kernel::PREVIEW_POLICY);
        $this->assertStringNotContainsString('http', Kernel::PREVIEW_POLICY, 'no other server is allowed');
        $this->assertStringContainsString("object-src 'none'", Kernel::PREVIEW_POLICY);
    }
}
