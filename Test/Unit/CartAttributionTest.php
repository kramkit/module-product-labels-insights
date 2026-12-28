<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Test\Unit;

use KramKit\ProductLabelsInsights\Model\CartAttribution;
use Magento\Framework\App\Request\Http;
use PHPUnit\Framework\TestCase;

class CartAttributionTest extends TestCase
{
    public function testTicketIsRemovedFromNativeRequestBeforeCheckoutAndCanOnlyBeTakenOnce(): void
    {
        $request = $this->getMockBuilder(Http::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getPostValue', 'setPostValue'])
            ->getMock();
        $request->method('getPostValue')->willReturn([
            'product' => '23', 'super_attribute' => ['12' => '2'],
            'form_key' => 'example', CartAttribution::PARAMETER => 'first,second',
        ]);
        $request->expects($this->once())->method('setPostValue')
            ->with(['product' => '23', 'super_attribute' => ['12' => '2'], 'form_key' => 'example'])
            ->willReturnSelf();

        $attribution = new CartAttribution();
        $attribution->begin($request);
        self::assertSame(['first', 'second'], $attribution->take());
        self::assertSame([], $attribution->take());
    }

    public function testAlreadyMissingAttributionLeavesNativePostDataAlone(): void
    {
        $request = $this->getMockBuilder(Http::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getPostValue', 'setPostValue'])
            ->getMock();
        $request->method('getPostValue')->willReturn(['product' => '23']);
        $request->expects($this->never())->method('setPostValue');

        $attribution = new CartAttribution();
        $attribution->begin($request);
        self::assertSame([], $attribution->take());
    }
}
