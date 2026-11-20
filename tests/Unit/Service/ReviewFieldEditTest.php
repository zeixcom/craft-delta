<?php

declare(strict_types=1);

namespace zeixcom\craftdelta\tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use zeixcom\craftdelta\models\FieldDiff;

/**
 * Every custom field, the title and the slug can be edited in place. The other
 * element attributes the diff lists are not editable on the review page.
 */
class ReviewFieldEditTest extends TestCase
{
    /** @return array<string, array{string, string, bool}> */
    public static function fields(): array
    {
        return [
            'title' => ['attribute', 'title', true],
            'slug' => ['attribute', 'slug', true],
            'other attribute' => ['attribute', 'postDate', false],
            'plain text' => ['craft\\fields\\PlainText', 'notes', true],
            'ckeditor' => ['craft\\ckeditor\\Field', 'body', true],
            'matrix' => ['craft\\fields\\Matrix', 'blocks', true],
            'dropdown' => ['craft\\fields\\Dropdown', 'kind', true],
            'entries' => ['craft\\fields\\Entries', 'related', true],
        ];
    }

    #[DataProvider('fields')]
    public function testInlineEditableRule(string $type, string $handle, bool $expected): void
    {
        $diff = new FieldDiff(['fieldHandle' => $handle, 'fieldLabel' => $handle, 'fieldType' => $type]);
        $this->assertSame($expected, $diff->isInlineEditable());
    }
}
