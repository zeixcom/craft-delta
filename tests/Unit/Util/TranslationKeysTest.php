<?php

declare(strict_types=1);

namespace zeixcom\craftdelta\tests\Unit\Util;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use zeixcom\craftdelta\i18n\TranslationKeys;

class TranslationKeysTest extends TestCase
{
    private const TRANSLATIONS = __DIR__ . '/../../../src/translations';

    /** @return array<string, array{string}> */
    public static function languages(): array
    {
        $languages = [];
        foreach (glob(self::TRANSLATIONS . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $languages[basename($dir)] = [basename($dir)];
        }
        return $languages;
    }

    #[DataProvider('languages')]
    public function testEveryKeyIsTranslated(string $language): void
    {
        $messages = require self::TRANSLATIONS . "/$language/craft-delta.php";
        $missing = array_diff(array_values(TranslationKeys::propertyMap()), array_keys($messages));
        $this->assertSame([], array_values($missing), "$language lacks translations");
    }

    public function testFieldEditKeysReachTheBrowser(): void
    {
        $js = TranslationKeys::jsPropertyMap();
        foreach (['fieldEdit', 'fieldEditSave', 'fieldEditCancel', 'fieldEditConflict', 'fieldEditFailed'] as $property) {
            $this->assertArrayHasKey($property, $js);
            $this->assertContains($js[$property], TranslationKeys::jsMessageKeys());
        }
    }
}
