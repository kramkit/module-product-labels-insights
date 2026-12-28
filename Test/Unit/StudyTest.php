<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Test\Unit;

use KramKit\ProductLabelsInsights\Model\Study;
use KramKit\ProductLabelsInsights\Model\StudyResult;
use KramKit\ProductLabelsInsights\Model\StudySchedule;
use KramKit\ProductLabelsInsights\Model\Ticket;
use Magento\Framework\App\DeploymentConfig;
use PHPUnit\Framework\TestCase;

class StudyTest extends TestCase
{
    private const DEFINITION = [
        'id' => 'name-label', 'family' => 'spotlight', 'products' => [46, 18],
        'start' => '2027-01-01T00:00:00Z', 'end' => '2027-01-12T00:00:00Z',
        'minimum_per_arm' => 100, 'minimum_visibility' => 0.8,
    ];

    public function testStudyOnlyMatchesConfiguredFamilyProductsWindowAndLocation(): void
    {
        $study = $this->study();
        self::assertTrue($study->matches('product', 46, 'spotlight', 'name', $study->start));
        self::assertFalse($study->matches('product', 46, 'spotlight', 'name', $study->end));
        self::assertFalse($study->matches('product', 47, 'spotlight', 'name', $study->start));
        self::assertFalse($study->matches('product', 46, 'discount', 'name', $study->start));
        self::assertFalse($study->matches('product', 46, 'spotlight', 'price', $study->start));
        self::assertFalse($study->matches('list', 46, 'spotlight', 'name', $study->start));
        self::assertNull(Study::parse(json_encode(['end' => '2027-02-29T00:00:00Z'] + self::DEFINITION)));
        self::assertNull(Study::parse(json_encode(['products' => ['46']] + self::DEFINITION)));
        self::assertNull(Study::parse(json_encode(['minimum_per_arm' => 10] + self::DEFINITION)));
        self::assertSame($study->digest(), $this->study(['products' => [18, 46, 18]])->digest());
        self::assertNotSame($study->digest(), $this->study(['minimum_per_arm' => 200])->digest());
    }

    public function testSignedStudyTicketsShareOnePurposeScopedDeduplicationKeyAndArm(): void
    {
        $study = $this->study();
        $tickets = $this->tickets();
        $schedule = $this->schedule();
        $visit = str_repeat('1', 32);
        $time = $study->start + 100;
        $one = $tickets->issue($visit, 2, 'product', 'spotlight', 46, $time, $study);
        $two = $tickets->issue($visit, 2, 'product', 'spotlight', 18, $time + 86400, $study);
        self::assertSame($one['arm'], $two['arm']);
        $first = $tickets->read($one['ticket'], 2, $time, $schedule);
        $second = $tickets->read($two['ticket'], 2, $time + 86400, $schedule);
        self::assertSame($first['entry_key'], $second['entry_key']);
        self::assertSame(46, $first['product']);
        self::assertSame(18, $second['product']);
        self::assertStringNotContainsString($visit, json_encode($first));
        self::assertNull($tickets->read($one['ticket'], 3, $time, $schedule));
        self::assertNull($tickets->read($one['ticket'], 2, $time, $this->schedule(['minimum_visibility' => 0.9])));
        self::assertNull($tickets->read($one['ticket'], 2, $time + Ticket::LIFETIME, $schedule));
        self::assertNull($tickets->read('X' . $one['ticket'], 2, $time, $schedule));
        $last = $tickets->issue($visit, 2, 'product', 'spotlight', 18, $study->end - 3, $study);
        self::assertNull($tickets->read($last['ticket'], 2, $study->end, $schedule));
    }

    public function testObservedTicketsDeduplicateByDayStoreSurfaceAndFamily(): void
    {
        $tickets = $this->tickets();
        $visit = str_repeat('2', 32);
        $now = strtotime(self::DEFINITION['start']);
        $digest = static function (int $store, string $surface, string $family, int $product, int $time) use ($tickets, $visit) {
            $ticket = $tickets->issue($visit, $store, $surface, $family, $product, $time, null);
            return $tickets->read($ticket['ticket'], $store, $time, null)['entry_key'];
        };
        $first = $digest(1, 'list', 'offer', 33, $now);
        self::assertSame($first, $digest(1, 'list', 'offer', 44, $now + 60));
        self::assertNotSame($first, $digest(1, 'product', 'offer', 33, $now));
        self::assertNotSame($first, $digest(1, 'list', 'spotlight', 33, $now));
        self::assertNotSame($first, $digest(2, 'list', 'offer', 33, $now));
        self::assertNotSame($first, $digest(1, 'list', 'offer', 33, $now + 86400));
        self::assertNotSame($first, $digest(1, 'list', 'offer', 33, $now - 86400));
    }

    public function testHoldoutLiftRequiresCompletedWindowAndPassingGuardrails(): void
    {
        $study = $this->study();
        $control = ['arm' => 'control', 'eligible' => 200, 'impression' => 0, 'cart' => 30];
        $treatment = ['arm' => 'treatment', 'eligible' => 200, 'impression' => 180, 'cart' => 38];
        $atEnd = StudyResult::build($study, [$control, $treatment], $study->end);
        self::assertSame('complete', $atEnd['status']);
        self::assertEqualsWithDelta(0.04, $atEnd['cart_rate_difference'], 0.00001);

        $active = StudyResult::build($study, [$control, $treatment], $study->end - 1);
        self::assertSame('running', $active['status']);
        self::assertNull($active['cart_rate_difference']);

        $tooFew = StudyResult::build($study, [$control, ['eligible' => 4] + $treatment], $study->end);
        self::assertSame('insufficient_sample', $tooFew['status']);
        self::assertNull($tooFew['treatment']['eligible']);

        $unbalanced = StudyResult::build($study, [$control, ['eligible' => 120] + $treatment], $study->end);
        self::assertSame('allocation_guardrail_failed', $unbalanced['status']);
        self::assertNull($unbalanced['cart_rate_difference']);

        $obscured = StudyResult::build($study, [$control, ['impression' => 140] + $treatment], $study->end);
        self::assertSame('visibility_guardrail_failed', $obscured['status']);
        self::assertNull($obscured['cart_rate_difference']);

        $old = StudyResult::build($study, [$control, $treatment], $study->start + 46 * 86400);
        self::assertSame('data_expired', $old['status']);
        self::assertNull($old['cart_rate_difference']);
    }

    private function study(array $changes = []): Study
    {
        return Study::parse(json_encode($changes + self::DEFINITION, JSON_THROW_ON_ERROR));
    }

    private function schedule(array $changes = []): StudySchedule
    {
        return StudySchedule::parse(
            json_encode(['store_id' => 2, 'studies' => [$changes + self::DEFINITION]], JSON_THROW_ON_ERROR),
            2
        );
    }

    private function tickets(): Ticket
    {
        $deployment = $this->createMock(DeploymentConfig::class);
        $deployment->method('get')->with('crypt/key')->willReturn('a-test-deployment-key');
        return new Ticket($deployment);
    }
}
