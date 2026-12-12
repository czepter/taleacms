<?php

declare(strict_types=1);

namespace Talea\Tests\Site\FormsHygiene;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\FormsLook\SiteHelpers;
use Talea\Tests\Site\Support\SiteTestCase;

/** A notification address that is no address is reported to whoever builds the form: on save over MCP, before publishing and in the site audit. */
#[Group('site')]
final class FormRecipientsReportTest extends SiteTestCase
{
    use SiteHelpers;

    public function testSavingAFormWithAWrongAddressSaysSo(): void
    {
        $this->site()->setting('site_email', 'owner@example.test');
        $page = (string) $this->call('create_page', ['title' => 'Ask us', 'slug' => 'ask-us', 'visible' => true])['id'];
        $saved = $this->call('save_build', ['id' => $page, 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [['type' => 'form', 'content' => [
            'name' => 'Ask', 'recipient' => 'sales@example,com', 'fields' => [['label' => 'Email', 'type' => 'email', 'required' => true, 'name' => 'mail']],
        ]]]]]]]);
        $this->assertStringContainsString('sends no notification to sales@example, com', (string) json_encode($saved['check'] ?? [], JSON_UNESCAPED_SLASHES), 'the answer to the save names what is skipped');
    }

    #[Depends('testSavingAFormWithAWrongAddressSaysSo')]
    public function testTheAuditAndTheBuilderKnow(): void
    {
        $this->assertStringContainsString('sends no notification to sales@example, com', $this->site()->mcpText('site_audit', []));

        $form = $this->sql('SELECT public_id FROM tl_forms');
        $this->assertStringContainsString('sends no notification to', (string) json_encode($this->call('get_build', ['form' => $form])['check'] ?? []), 'the published form record too');
        $this->assertPage('/admin.php?module=forms&action=builder&id=' . $form, 200, '"site_email":true', message: 'the builder knows the site e-mail takes over');
    }
}
