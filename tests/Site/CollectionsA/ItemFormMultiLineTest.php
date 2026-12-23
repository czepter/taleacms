<?php

declare(strict_types=1);

namespace Talea\Tests\Site\CollectionsA;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/** An item saved unchanged through the admin form keeps every multi-line value: the form control must not drop line breaks. */
#[Group('site')]
final class ItemFormMultiLineTest extends SiteTestCase
{
    use CollectionsHelpers;

    public function testUnchangedSaveKeepsMultiLineValues(): void
    {
        $this->mcpText('create_collection', ['name' => 'Catalogue', 'slug' => 'catalogue', 'fields' => [
            ['label' => 'Summary', 'type' => 'lines'],
            ['label' => 'Parameters', 'type' => 'parameters', 'required' => true, 'placeholder' => 'Width: 60 cm'],
            ['label' => 'Variants', 'type' => 'variants', 'required' => true, 'placeholder' => 'Blue | B-1'],
            ['label' => 'Photos', 'type' => 'gallery'],
            ['label' => 'Body', 'type' => 'html'],
        ]]);
        $numbers = range(1, 60); // Products::MAX_LINES, far over the 500 characters of a single-line input
        $this->mcpText('save_collection_item', ['collection' => 'catalogue', 'name' => 'Lounger', 'slug' => 'lounger', 'values' => [
            'summary' => implode("\n", array_map(fn (int $i): string => "Summary line number $i", $numbers)),
            'parameters' => implode("\n", array_map(fn (int $i): string => "Parameter $i: value of the parameter $i", $numbers)),
            'variants' => implode("\n", array_map(fn (int $i): string => "Variant $i | CODE-$i | \$$i", $numbers)),
            'photos' => "media/one.jpg | First\nmedia/two.jpg | Second",
            'body' => "<p>First paragraph</p>\n<ul>\n<li>One</li>\n</ul>",
        ], 'visible' => true]);
        $site = $this->site();
        $site->exec("UPDATE tl_collection_items SET language = 'ar' WHERE slug = 'lounger'"); // a right-to-left item: the fields carry dir
        $site->exec("UPDATE tl_collection_items SET updated_at = '2000-01-01 00:00:00' WHERE slug = 'lounger'");
        $stored = fn (): array => (array) json_decode($this->sq("SELECT data FROM tl_collection_items WHERE slug = 'lounger'"), true);
        $before = $stored();
        $this->assertCount(60, explode("\n", $before['parameters']));
        $this->assertCount(60, explode("\n", $before['variants']));

        $collection = $site->publicId('collections', (int) $this->sq("SELECT collection_id FROM tl_collections WHERE slug = 'catalogue'"));
        $item = $site->publicId('collection_items', (int) $this->sq("SELECT item_id FROM tl_collection_items WHERE slug = 'lounger'"));
        $page = $this->assertPage("/admin.php?module=collections&action=item&id=$collection&item=$item");
        $document = \Dom\HTMLDocument::createFromString($page->body, LIBXML_NOERROR);

        $response = $site->admin()->post('/admin.php?module=collections&action=save_item', self::submission($document));
        $this->assertSame(302, $response->status);
        $this->assertStringNotContainsString('2000-01-01', $this->sq("SELECT updated_at FROM tl_collection_items WHERE slug = 'lounger'"), 'the item was saved, not refused');
        $this->assertSame($before, $stored(), 'an unchanged save changes no value');

        foreach (['parameters' => 'Width: 60 cm', 'variants' => 'Blue | B-1'] as $key => $placeholder) {
            $field = $document->getElementById('field-' . $key);
            $this->assertSame('TEXTAREA', $field->tagName, $key);
            $this->assertSame($placeholder, $field->getAttribute('placeholder'), $key);
            $this->assertTrue($field->hasAttribute('required'), $key);
            $this->assertSame('rtl', $field->getAttribute('dir'), $key);
            $this->assertFalse($field->hasAttribute('maxlength'), $key);
        }
    }

    /**
     * The fields of the item form as a browser would send them: an input loses line breaks, a textarea sends CRLF.
     *
     * @return array<string, mixed>
     */
    private static function submission(\Dom\HTMLDocument $document): array
    {
        $pairs = [];
        foreach ($document->querySelectorAll('form.item-editor :is(input, select, textarea)') as $control) {
            $name = (string) $control->getAttribute('name');
            $type = (string) $control->getAttribute('type');
            if ($name === '' || $control->hasAttribute('disabled') || $control->hasAttribute('form') || $type === 'submit'
                || (in_array($type, ['radio', 'checkbox'], true) && !$control->hasAttribute('checked'))) {
                continue;
            }
            if ($control->tagName === 'TEXTAREA') {
                $value = str_replace("\n", "\r\n", $control->textContent);
            } elseif ($control->tagName === 'SELECT') {
                $value = ($control->querySelector('option[selected]') ?? $control->querySelector('option'))?->getAttribute('value') ?? '';
            } else {
                $value = str_replace(["\r", "\n"], '', (string) $control->getAttribute('value'));
                self::assertTrue(!$control->hasAttribute('maxlength') || mb_strlen($value) <= (int) $control->getAttribute('maxlength'), "$name is longer than its maxlength");
            }
            $pairs[] = rawurlencode($name) . '=' . rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $fields);

        return $fields;
    }
}
