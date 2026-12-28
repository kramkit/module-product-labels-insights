<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Test\Unit;

use KramKit\ProductLabelsInsights\Model\AdminStudies;
use KramKit\ProductLabelsInsights\Model\StudyResult;
use KramKit\ProductLabelsInsights\Model\StudySchedule;
use PHPUnit\Framework\TestCase;

class AdminStudiesTest extends TestCase
{
    private function fields(): array
    {
        return ['id' => 'spring', 'family' => 'sale', 'products' => '12, 23, 12',
            'start' => '2027-03-01T12:30', 'end' => '2027-03-08T12:30',
            'minimum_per_arm' => '100', 'visibility' => '80'];
    }

    public function testFormProducesTheExistingValidatedDefinition(): void
    {
        $study = AdminStudies::fromForm($this->fields());
        self::assertNotNull($study);
        self::assertSame([12, 23], $study->products);
        self::assertSame(0.8, $study->minimumVisibility);
        self::assertSame('2027-03-01T12:30:00Z', gmdate('Y-m-d\TH:i:s\Z', $study->start));
    }

    public function testMalformedAndOutOfRangeFieldsAreRejected(): void
    {
        foreach ([['products' => '12, invalid'], ['minimum_per_arm' => '99'], ['visibility' => '49'],
            ['start' => '2027-02-30T12:30'], ['id' => 'BAD'], ['products' => ['12']]] as $bad) {
            self::assertNull(AdminStudies::fromForm($bad + $this->fields()));
        }
    }

    public function testIntervalRequiresACompletedStudyAndIncludesBothArms(): void
    {
        $study = AdminStudies::fromForm($this->fields());
        $rows = [
            ['arm' => 'control', 'eligible' => 100, 'cart' => 10],
            ['arm' => 'treatment', 'eligible' => 100, 'impression' => 90, 'cart' => 15],
        ];
        self::assertNull(StudyResult::interval(StudyResult::build($study, $rows, $study->start - 1)));
        $interval = StudyResult::interval(StudyResult::build($study, $rows, $study->end));
        self::assertNotNull($interval);
        self::assertEqualsWithDelta(-0.04366, $interval[0], 0.00001);
        self::assertEqualsWithDelta(0.14416, $interval[1], 0.00001);
    }

    public function testScheduleStillRejectsOverlappingProductWindows(): void
    {
        $definition = ['id' => 'one', 'family' => 'sale', 'products' => [12],
            'start' => '2027-03-01T12:30:00Z', 'end' => '2027-03-08T12:30:00Z',
            'minimum_per_arm' => 100, 'minimum_visibility' => 0.8];
        self::assertNull(StudySchedule::parse(json_encode(['store_id' => 1, 'studies' => [
            $definition, ['id' => 'two'] + $definition,
        ]]), 1));
    }
}
