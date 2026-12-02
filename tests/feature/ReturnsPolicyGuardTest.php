<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\ReturnsPolicyGuard;
use CodeIgniter\Test\CIUnitTestCase;

/** Page text may not contradict the owner return policy (no returns after receipt). Port of wex-web tools/lint_returns.py. @internal */
final class ReturnsPolicyGuardTest extends CIUnitTestCase
{
    /** @return array<string,array{0:string,1:string}> */
    public static function contradictions(): array
    {
        return [
            'period in days'      => ['يمكنك إرجاع الجهاز خلال 7 أيام', 'returns-period'],
            'word number period'  => ['استرداد المبلغ خلال ثلاثة أيام', 'returns-period'],
            'english period'      => ['Refund within 30 days', 'returns-period'],
            'handling charge'      => ['رسوم إعادة التخزين 10% عند الإرجاع', 'costs'],
            'accepted after'      => ['يُقبل الاستبدال بعد الاستلام', 'returns-accepted'],
            'free returns'        => ['We offer free returns', 'returns-accepted'],
            'money back'          => ['money-back guarantee', 'returns-accepted'],
            'negation then yes'   => ['لا يحق لك الإرجاع لكن يمكنك استبدال الجهاز', 'returns-accepted'],
        ];
    }

    /** @dataProvider contradictions */
    #[\PHPUnit\Framework\Attributes\DataProvider('contradictions')]
    public function testPlantedContradictionsAreRejected(string $text, string $rule): void
    {
        $rules = array_column(ReturnsPolicyGuard::check($text), 0);
        $this->assertContains($rule, $rules, $text);
        $this->assertNotNull(ReturnsPolicyGuard::message($text));
    }

    public function testTheApprovedWordingAndNegatedClausesPass(): void
    {
        $ok = [
            'لا يوجد إرجاع بعد الاستلام. يعاين العميل الجهاز عند الاستلام، فإذا ظهر فيه عيب تقني واضح يمنع الاستخدام العادي ولم يُذكر في صفحة الجهاز، يُرد إليه المبلغ المدفوع فورًا. وفي غير هذه الحالة لا يُقبل الإرجاع ولا الاسترداد بعد الاستلام.',
            'يُرد المبلغ المدفوع كاملًا، بالتحويل إلى الحساب الذي حوّل منه العميل.',
            'There are no returns after receipt.',
            'Returns are not accepted after receipt.',
            'مدة التوصيل من يوم إلى ثلاثة أيام عمل.',
            'هل يمكن الإرجاع؟',
        ];
        foreach ($ok as $t) {
            $this->assertSame([], ReturnsPolicyGuard::check($t), $t);
            $this->assertNull(ReturnsPolicyGuard::message($t));
        }
    }
}
