<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Test\Unit;

use KramKit\ProductLabelsInsights\Console\Report;
use KramKit\ProductLabelsInsights\Model\Config;
use KramKit\ProductLabelsInsights\Model\MetricStore;
use KramKit\ProductLabelsInsights\Model\RequestContext;
use KramKit\ProductLabelsInsights\Model\Study;
use KramKit\ProductLabelsInsights\Model\StudySchedule;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class StudyScheduleTest extends TestCase
{
    private const PATH = 'kramkit_productlabels/insights/study';
    private const EARLY = [
        'id' => 'early', 'family' => 'offer', 'products' => [51, 52],
        'start' => '2027-01-01T00:00:00Z', 'end' => '2027-01-12T00:00:00Z',
        'minimum_per_arm' => 100, 'minimum_visibility' => 0.8,
    ];
    private const LATER = [
        'id' => 'later', 'start' => '2027-01-12T00:00:00Z', 'end' => '2027-01-23T00:00:00Z',
    ] + self::EARLY;
    private const PARALLEL = [
        'id' => 'parallel', 'products' => [53],
    ] + self::EARLY;

    public function testBoundaryAndIndependentProductsAreDeterministic(): void
    {
        $schedule = StudySchedule::parse($this->json([self::LATER, self::PARALLEL, self::EARLY]), 2);
        self::assertSame(['early', 'parallel', 'later'], array_map(static fn (Study $s) => $s->id, $schedule->list()));

        $boundary = strtotime(self::EARLY['end']);
        self::assertSame('early', $schedule->eligible('product', 51, 'offer', 'name', $boundary - 1)->id);
        self::assertSame('parallel', $schedule->eligible('product', 53, 'offer', 'name', $boundary - 1)->id);
        self::assertSame('later', $schedule->eligible('product', 51, 'offer', 'name', $boundary)->id);
        self::assertNull($schedule->eligible('product', 51, 'other', 'name', $boundary));
        self::assertNull($schedule->eligible('product', 53, 'offer', 'name', $boundary));
        self::assertNull($schedule->eligible('product', 51, 'offer', 'price', $boundary));
        self::assertNull($schedule->eligible('list', 51, 'offer', 'name', $boundary));
    }

    public function testAmbiguousWindowsDuplicateIdsAndWrongStoreFailClosed(): void
    {
        self::assertNull(StudySchedule::parse($this->json([self::EARLY, self::PARALLEL]), 3));
        self::assertNull(StudySchedule::parse($this->json([self::EARLY, ['id' => 'early'] + self::PARALLEL]), 2));
        $overlap = ['id' => 'conflict', 'family' => 'unrelated-family', 'products' => [52]] + self::EARLY;
        self::assertNull(StudySchedule::parse($this->json([self::EARLY, $overlap]), 2));
        self::assertNull(StudySchedule::parse($this->json([['start' => 'next week'] + self::EARLY]), 2));
        self::assertSame([], StudySchedule::parse('', 2)->list());
        self::assertSame([], StudySchedule::parse($this->json([]), 2)->list());
    }

    public function testBetaDigestSurvivesWrappingTheSameDefinitionInAStoreSchedule(): void
    {
        $legacy = StudySchedule::parse(json_encode(self::EARLY, JSON_THROW_ON_ERROR), 2);
        $modern = StudySchedule::parse($this->json([self::EARLY]), 2);
        self::assertTrue($legacy->legacy);
        self::assertFalse($modern->legacy);
        self::assertSame($legacy->get('early')->digest(), $modern->get('early')->digest());
    }

    public function testBetaDefinitionMustNotBeInheritedFromWebsite(): void
    {
        $definition = json_encode(self::EARLY, JSON_THROW_ON_ERROR);
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnMap([
            [self::PATH, 'store', 2, $definition],
            [self::PATH, 'website', 7, $definition],
            [self::PATH, 'store', 3, $definition],
            [self::PATH, 'website', 8, ''],
        ]);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturnMap([[2, $this->store(2, 7)], [3, $this->store(3, 8)]]);
        $config = new Config($scope, $stores);
        self::assertNull($config->schedule(2));
        self::assertSame('early', $config->schedule(3)->list()[0]->id);
    }

    public function testOnlyTheScheduledBrowserContractCanAskForAnExperiment(): void
    {
        $visit = str_repeat('b', 32);
        $request = $this->createStub(Http::class);
        $request->method('getHeader')->willReturnOnConsecutiveCalls($visit . '.study', $visit . '.study-v2');
        $request->method('isXmlHttpRequest')->willReturn(true);
        $context = new RequestContext(
            $request,
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(Config::class)
        );
        self::assertSame(['id' => $visit, 'study' => false], $context->visit());
        self::assertSame(['id' => $visit, 'study' => true], $context->visit());
    }

    public function testCliListingAndSelectionUseTheStoreAndDefinitionWithoutMixingCounts(): void
    {
        $schedule = StudySchedule::parse($this->json([self::PARALLEL, self::EARLY]), 2);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($this->store(2, 7));
        $config = $this->createStub(Config::class);
        $config->method('schedule')->willReturn($schedule);
        $metrics = $this->createMock(MetricStore::class);
        $metrics->expects($this->once())->method('totals')
            ->with(2, $schedule->get('parallel')->digest(), '2027-01-01')->willReturn([]);
        $command = new CommandTester(new Report($stores, $config, $metrics));

        self::assertSame(0, $command->execute(['--store' => 'example', '--studies' => true]));
        self::assertSame(['early', 'parallel'], array_column(json_decode($command->getDisplay(), true)['studies'], 'id'));
        self::assertSame(0, $command->execute(['--store' => 'example', '--study' => 'parallel']));
        self::assertSame('parallel', json_decode($command->getDisplay(), true)['id']);
        self::assertSame(2, $command->execute(['--store' => 'example', '--study' => null]));
        self::assertSame(2, $command->execute(['--store' => 'example', '--study' => 'absent']));
    }

    private function json(array $studies): string
    {
        return json_encode(['store_id' => 2, 'studies' => $studies], JSON_THROW_ON_ERROR);
    }

    private function store(int $id, int $website): StoreInterface
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($id);
        $store->method('getWebsiteId')->willReturn($website);
        return $store;
    }
}
