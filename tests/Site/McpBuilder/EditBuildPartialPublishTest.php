<?php

declare(strict_types=1);

namespace Talea\Tests\Site\McpBuilder;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * edit_build with publish: when an operation of the batch fails, the batch is saved as a draft only – the published version stays
 * as it was, and the answer says so (a half-applied page must never reach visitors). Every target of edit_build has a draft.
 */
#[Group('site')]
final class EditBuildPartialPublishTest extends SiteTestCase
{
    /** @return array<string, mixed> */
    private function call(string $tool, array $args): array
    {
        $result = $this->site()->mcpResult($tool, $args);

        return is_array($result) ? $result : ['_text' => (string) $result];
    }

    /** @return list<array<string, mixed>> */
    private function heading(string $text): array
    {
        return [['op' => 'insert', 'elements' => [['type' => 'heading', 'content' => ['text' => $text]]], 'into' => null, 'position' => 0]];
    }

    /**
     * Each target kind: how to make one, the argument that names it and where its published and draft builds are stored.
     *
     * @return array<string, array{create: callable(): array<string, string>, table: string, where: string, params: list<string>, edits: bool}>
     */
    private function kinds(string $n): array
    {
        $site = $this->site();

        return [
            'page' => ['create' => function () use ($site, $n): array {
                $id = (string) $this->call('create_page', ['title' => 'Partial page ' . $n, 'slug' => 'partial-page-' . $n, 'visible' => true])['id'];

                return ['id' => $id];
            }, 'table' => 'tl_pages', 'where' => 'public_id = ?', 'params' => ['{id}'], 'edits' => true],
            'part' => ['create' => fn (): array => ['part' => 'footer'], 'table' => 'tl_site_parts', 'where' => "type = 'footer' AND language = '' AND variant = ''", 'params' => [], 'edits' => true],
            'popup' => ['create' => function () use ($site, $n): array {
                $this->site()->mcp('save_popup', ['name' => 'Partial popup ' . $n]);

                return ['popup' => (string) $site->value("SELECT public_id FROM tl_popups WHERE name = ?", ['Partial popup ' . $n])];
            }, 'table' => 'tl_popups', 'where' => 'public_id = ?', 'params' => ['{popup}'], 'edits' => true],
            'component' => ['create' => function () use ($site, $n): array {
                $this->site()->mcp('save_component', ['name' => 'Partial component ' . $n]);

                return ['component' => (string) $site->value("SELECT public_id FROM tl_components WHERE name = ?", ['Partial component ' . $n])];
            }, 'table' => 'tl_components', 'where' => 'public_id = ?', 'params' => ['{component}'], 'edits' => true],
            'collection' => ['create' => function () use ($site, $n): array {
                $this->site()->mcp('create_collection', ['name' => 'Partial things ' . $n, 'preset' => 'faq']);

                return ['collection' => (string) $site->value("SELECT slug FROM tl_collections WHERE name = ?", ['Partial things ' . $n])];
            }, 'table' => 'tl_collections', 'where' => 'slug = ?', 'params' => ['{collection}'], 'edits' => true],
            // a form's build is its one form element: a heading is dropped, so only "nothing published" can be told
            'form' => ['create' => function () use ($site, $n): array {
                $this->site()->mcp('create_form', ['name' => 'Partial form ' . $n]);

                return ['form' => (string) $site->value("SELECT public_id FROM tl_forms WHERE name = ?", ['Partial form ' . $n])];
            }, 'table' => 'tl_forms', 'where' => 'public_id = ?', 'params' => ['{form}'], 'edits' => false],
        ];
    }

    /** @param array<string, string> $target @param list<string> $params */
    private function stored(string $column, string $table, string $where, array $params, array $target): string
    {
        $values = array_map(static fn (string $p): string => $p[0] === '{' ? (string) $target[trim($p, '{}')] : $p, $params);

        return (string) $this->site()->value("SELECT $column FROM $table WHERE $where", $values);
    }

    public function testABatchWithAFailedOperationIsSavedAsADraftOnly(): void
    {
        foreach ($this->kinds('one') as $kind => $k) {
            $target = ($k['create'])();
            if ($k['edits']) {
                $this->call('edit_build', $target + ['operations' => $this->heading('Baseline ' . $kind)]);
            }
            $this->call('publish_build', $target);
            $published = $this->stored('build', $k['table'], $k['where'], $k['params'], $target);
            $this->assertNotSame('', $published, $kind . ': there is a published version');

            $result = $this->call('edit_build', $target + ['publish' => true, 'operations' => [...$this->heading('Marker ' . $kind), ['op' => 'delete', 'id' => 'missing']]]);

            $this->assertSame($published, $this->stored('build', $k['table'], $k['where'], $k['params'], $target), $kind . ': the published version is unchanged');
            $this->assertNotEmpty($result['operation_errors'] ?? [], $kind . ': the failed operation is reported');
            $this->assertFalse($result['published'] ?? null, $kind . ': the answer says that nothing was published');
            $this->assertNotSame('published', $result['status'] ?? '', $kind . ': the status is not "published"');
            $this->assertStringContainsString('publish_build', (string) ($result['next'] ?? ''), $kind . ': the answer names the next step');
            $this->assertStringContainsString('1', (string) ($result['next'] ?? ''), $kind . ': the answer counts the failed operations');
            if ($k['edits']) {
                $this->assertStringContainsString('Marker ' . $kind, $this->stored('build_draft', $k['table'], $k['where'], $k['params'], $target), $kind . ': the operations that worked stay in the draft');
            }
        }
    }

    public function testABatchWithoutErrorsIsPublishedAsBefore(): void
    {
        foreach (['page', 'part', 'popup', 'component', 'collection'] as $kind) {
            $k = $this->kinds('two')[$kind];
            $target = ($k['create'])();
            $result = $this->call('edit_build', $target + ['publish' => true, 'operations' => $this->heading('Live ' . $kind)]);

            $this->assertSame('published', $result['status'] ?? '', $kind . ': published');
            $this->assertEmpty($result['operation_errors'] ?? [], $kind . ': no errors');
            $this->assertStringContainsString('Live ' . $kind, $this->stored('build', $k['table'], $k['where'], $k['params'], $target), $kind . ': the published version has the edit');
        }
    }
}
