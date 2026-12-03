<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\ErrorHint;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal */
final class ErrorHintTest extends CIUnitTestCase
{
    /** @return array<string,array{0:int,1:?string,2:string}> */
    public static function mapping(): array
    {
        return [
            '401'     => [401, null, 'انتهت الجلسة أو الرمز غير صالح. على العميل تسجيل الدخول من جديد.'],
            '403'     => [403, null, 'العميل ليس صاحب هذا الطلب أو لا يملك الصلاحية.'],
            '404'     => [404, null, 'بيانات غير صحيحة أو عنصر غير موجود.'],
            '422'     => [422, null, 'بيانات غير صحيحة أو عنصر غير موجود.'],
            '409'     => [409, null, 'تعارض مع حالة الطلب أو المخزون الحالية. على العميل تحديث الصفحة والمحاولة من جديد.'],
            '429'     => [429, null, 'محاولات كثيرة في وقت قصير.'],
            '500'     => [500, 'RuntimeException', 'مشكلة في الخادم. راجع ملف السجل بهذا الرقم.'],
            '502'     => [502, null, 'مشكلة في الخادم. راجع ملف السجل بهذا الرقم.'],
            '503'     => [503, 'ApiException', 'الخادم كان في صيانة أو غير متاح مؤقتًا. على العميل إعادة المحاولة بعد دقيقة.'],
            '500 db'  => [500, 'DatabaseException', 'مشكلة في قاعدة البيانات. راجع ملف السجل بهذا الرقم، وتأكد من تشغيل الترحيلات.'],
            '503 mail' => [503, 'MailUnavailableException', 'تعذّر إرسال البريد من الخادم. راجع إعدادات البريد.'],
            '400'     => [400, null, 'تعذّر فهم الطلب. راجع المسار والبيانات المرسلة.'],
            '413'     => [413, null, 'تعذّر فهم الطلب. راجع المسار والبيانات المرسلة.'],
        ];
    }

    /** @dataProvider mapping */
    public function testEveryMapping(int $status, ?string $class, string $expected): void
    {
        $this->assertSame($expected, ErrorHint::for($status, $class));
    }

    public function testHintsLiveInTheArabicLanguageFile(): void
    {
        $this->assertSame(ErrorHint::for(429), lang('ErrorLookup.hint_429'));
        $this->assertNotSame('', lang('ErrorLookup.not_found'));
        $this->assertSame('لا يوجد سجل لهذا الرقم. غالبًا لم يصل الطلب إلى الخادم بسبب ضعف اتصال العميل أو أنه مرّ عليه أكثر من 30 يومًا.', lang('ErrorLookup.not_found'));
    }
}
