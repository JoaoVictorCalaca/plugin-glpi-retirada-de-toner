<?php

use GlpiPlugin\Tonerqr\Request;
use GlpiPlugin\Tonerqr\StockService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TonerFixtureTrait.php';

class StockServiceTest extends TestCase
{
    use TonerFixtureTrait;

    protected function setUp(): void
    {
        $this->setUpFixtures();
    }

    protected function tearDown(): void
    {
        $this->tearDownFixtures();
    }

    public function testCompatibleTonersFollowThePrinterModel(): void
    {
        $a = StockService::getCompatibleCartridgeItemIds($this->printerA);
        sort($a);
        $this->assertSame([$this->tonerA1, $this->tonerA2], $a);
        $this->assertSame([$this->tonerB1], StockService::getCompatibleCartridgeItemIds($this->printerB));
    }

    public function testPrinterWithoutModelOrUnknownHasNoToners(): void
    {
        $this->assertSame([], StockService::getCompatibleCartridgeItemIds($this->printerNoModel));
        $this->assertSame([], StockService::getCompatibleCartridgeItemIds(999999999));
        $this->assertSame([], StockService::getCompatibleCartridgeItemIds(0));
    }

    public function testPhysicalStockUsesNewCartridgesOnly(): void
    {
        $this->assertSame(2, StockService::getPhysicalStock($this->tonerA1));
        $this->assertSame(0, StockService::getPhysicalStock($this->tonerA2));
    }

    public function testAvailableIsPhysicalMinusActiveReservations(): void
    {
        $this->assertSame(2, StockService::getAvailable($this->tonerA1));

        $r1 = Request::createFor(101, $this->printerA, $this->tonerA1, '', false);
        $this->assertTrue($r1['ok'], implode(' ', $r1['errors']));
        $this->assertSame(1, StockService::getAvailable($this->tonerA1));

        $r2 = Request::createFor(102, $this->printerA, $this->tonerA1, '', false);
        $this->assertTrue($r2['ok'], implode(' ', $r2['errors']));
        $this->assertSame(0, StockService::getAvailable($this->tonerA1));
        $this->assertSame(2, StockService::getReservedCount($this->tonerA1));
    }

    public function testExpiredReservationNoLongerCounts(): void
    {
        global $DB;
        $r = Request::createFor(101, $this->printerA, $this->tonerA1, '', false);
        $this->assertSame(1, StockService::getReservedCount($this->tonerA1));

        $DB->update(Request::getTable(), ['reserved_until' => date('Y-m-d H:i:s', time() - 60)], ['id' => $r['id']]);
        $this->assertSame(0, StockService::getReservedCount($this->tonerA1));
        $this->assertSame(2, StockService::getAvailable($this->tonerA1));
    }

    public function testOnlyCompatibleTonersWithBalanceAreListed(): void
    {
        $list = StockService::getAvailableToners($this->printerA, false);
        $ids  = array_column($list, 'id');
        $this->assertSame([$this->tonerA1], $ids, 'A2 não tem estoque e B1 é de outro modelo');
        $this->assertSame(2, $list[0]['available']);

        $this->assertSame([$this->tonerB1], array_column(StockService::getAvailableToners($this->printerB, false), 'id'));
    }

    public function testListShrinksAsReservationsAccumulate(): void
    {
        Request::createFor(101, $this->printerA, $this->tonerA1, '', false);
        Request::createFor(102, $this->printerA, $this->tonerA1, '', false);
        $this->assertSame([], StockService::getAvailableToners($this->printerA, false));
    }
}
