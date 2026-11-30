<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\BannedPhrases;
use CodeIgniter\Test\CIUnitTestCase;

/** Round C 5.5. @internal */
final class BannedPhrasesTest extends CIUnitTestCase
{
    public function testRuntimeListEqualsSharedDocsList(): void
    {
        $this->assertSame(file_get_contents(ROOTPATH . 'docs/copy/banned_phrases.txt'), file_get_contents(APPPATH . 'Libraries/data/banned_phrases.txt'));
    }

    public function testEveryListedTermIsFound(): void
    {
        foreach (file(APPPATH . 'Libraries/data/banned_phrases.txt', FILE_IGNORE_NEW_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $this->assertNotNull(BannedPhrases::find("نص {$line} عادي"), $line);
        }
    }

    public function testCleanTextAndWholeWordMatching(): void
    {
        $this->assertNull(BannedPhrases::find('خصم على الحواسيب المحمولة المستعملة'));
        $this->assertNull(BannedPhrases::find('مميزات الجهاز في الصفحة')); // "مميز" is a word only when standalone
        $this->assertSame('مميز', BannedPhrases::find('عرض مميز'));
        $this->assertSame('اكتشف', BannedPhrases::find('إكتشف'), 'letter variants normalise');
        $this->assertSame('لا تفوّت', BannedPhrases::find('لا تَفوّتْ العرض'), 'tashkeel is ignored');
        $this->assertSame('هذه العبارة غير مسموحة في النصوص التسويقية: شنو', BannedPhrases::check('شنو ده'));
        $this->assertNull(BannedPhrases::check(null));
    }
}
