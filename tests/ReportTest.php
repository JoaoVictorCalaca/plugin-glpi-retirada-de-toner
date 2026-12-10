<?php

use GlpiPlugin\Tonerqr\Report;
use GlpiPlugin\Tonerqr\Request;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TonerFixtureTrait.php';

class ReportTest extends TestCase
{
    use TonerFixtureTrait;

    private int $budget;

    protected function setUp(): void
    {
        global $DB;
        $this->setUpFixtures();
        $_SESSION['plugin_tonerqr_qr'] = [];
        $this->budget = (new Budget())->add(['name' => 'TQ CC ' . uniqid(), 'entities_id' => 0]);
        $DB->insert('glpi_infocoms', ['itemtype' => 'Printer', 'items_id' => $this->printerA, 'budgets_id' => $this->budget, 'entities_id' => 0]);
    }

    protected function tearDown(): void
    {
        $this->tearDownFixtures();
    }

    /** Cria e entrega uma requisição; devolve o id. */
    private function deliver(int $requester, int $printer, int $toner, ?string $deliveredAt = null): int
    {
        global $DB;
        $res = Request::createFor($requester, $printer, $toner, '', false);
        $this->assertTrue($res['ok'], implode(' ', $res['errors']));
        $this->assertTrue(Request::deliver($res['qr']['payload'], 900, false, true)['ok']);
        if ($deliveredAt !== null) {
            $DB->update(Request::getTable(), ['delivered_at' => $deliveredAt], ['id' => $res['id']]);
        }
        return $res['id'];
    }

    /** Conta só as linhas que o teste criou (o banco de homologação já tem outras entregas). */
    private function countFor(array $table, string $label): int
    {
        foreach ($table['rows'] as $row) {
            if (strpos((string) $row[0], $label) !== false) {
                return (int) $row[1];
            }
        }
        return 0;
    }

    public function testTotalMatchesDeliveredRequestsInThePeriod(): void
    {
        global $DB;
        $before = Report::build('2026-01-01', '2026-01-31', Report::GROUP_PRINTER, false)['total'];

        $this->deliver(101, $this->printerA, $this->tonerA1, '2026-01-10 10:00:00');
        $this->deliver(102, $this->printerA, $this->tonerA1, '2026-01-31 23:59:59'); // limite superior incluído
        $this->deliver(103, $this->printerB, $this->tonerB1, '2026-02-01 00:00:00'); // fora
        $this->deliver(104, $this->printerB, $this->tonerB1, '2025-12-31 23:59:59'); // fora

        $t = Report::build('2026-01-01', '2026-01-31', Report::GROUP_PRINTER, false);
        $this->assertSame($before + 2, $t['total']);

        $direct = count(iterator_to_array($DB->request([
            'FROM'  => Request::getTable(),
            'WHERE' => ['status' => 'delivered', ['delivered_at' => ['>=', '2026-01-01 00:00:00']], ['delivered_at' => ['<=', '2026-01-31 23:59:59']]],
        ])));
        $this->assertSame($direct, $t['total'], 'o total bate com as requisições entregues no período');
        $this->assertSame($t['total'], array_sum(array_column($t['rows'], 1)), 'soma dos grupos = total');
    }

    public function testOnlyDeliveredRequestsAreCounted(): void
    {
        $before = Report::build('2026-03-01', '2026-03-31', Report::GROUP_TONER, false)['total'];
        $pending = Request::createFor(101, $this->printerA, $this->tonerA1, '', false);
        $this->assertTrue($pending['ok']);
        $this->assertSame($before, Report::build('2026-03-01', '2026-03-31', Report::GROUP_TONER, false)['total']);
    }

    public function testGroupingByPrinterTonerAndCostCenter(): void
    {
        $this->deliver(101, $this->printerA, $this->tonerA1, '2026-04-10 10:00:00');
        $this->deliver(102, $this->printerA, $this->tonerA1, '2026-04-11 10:00:00');
        $this->deliver(103, $this->printerB, $this->tonerB1, '2026-04-12 10:00:00');

        $byPrinter = Report::build('2026-04-01', '2026-04-30', Report::GROUP_PRINTER, false);
        $this->assertSame(2, $this->countFor($byPrinter, 'TQ imp A'));
        $this->assertSame(1, $this->countFor($byPrinter, 'TQ imp B'));

        $byToner = Report::build('2026-04-01', '2026-04-30', Report::GROUP_TONER, false);
        $this->assertSame(2, $this->countFor($byToner, 'TQ toner A1'));
        $this->assertSame(1, $this->countFor($byToner, 'TQ toner B1'));

        $byCost = Report::build('2026-04-01', '2026-04-30', Report::GROUP_COSTCENTER, false);
        $this->assertSame(2, $this->countFor($byCost, 'TQ CC'));
        $this->assertSame(1, $this->countFor($byCost, '(sem centro de custo)'));
    }

    public function testDetailListsOneRowPerDelivery(): void
    {
        $id = $this->deliver(101, $this->printerA, $this->tonerA1, '2026-05-10 10:00:00');
        $t  = Report::build('2026-05-10', '2026-05-10', Report::GROUP_DETAIL, false);
        $found = array_values(array_filter($t['rows'], static fn ($r) => $r[0] === $id));
        $this->assertCount(1, $found);
        $this->assertSame('2026-05-10 10:00:00', $found[0][1]);
        $this->assertCount(count($t['headers']), $found[0]);
    }

    public function testInvalidDatesAreIgnored(): void
    {
        $this->assertNull(Report::normalizeDate("2026-13-40"));
        $this->assertNull(Report::normalizeDate("2026-01-01' OR 1=1"));
        $this->assertSame('2026-01-31', Report::normalizeDate('2026-01-31'));
    }

    public function testCsvHasBomSemicolonAccentsAndTotal(): void
    {
        $csv = Report::toCsv([
            'headers' => ['Impressora', 'Quantidade entregue'],
            'rows'    => [['Recepção; "A"', 3]],
            'total'   => 3,
        ]);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertTrue(mb_check_encoding($csv, 'UTF-8'));
        $this->assertStringContainsString("Impressora;Quantidade entregue\r\n", $csv);
        $this->assertStringContainsString("\"Recepção; \"\"A\"\"\";3\r\n", $csv);
        $this->assertStringEndsWith("Total;3\r\n", $csv);
    }

    public function testCsvNeutralizesSpreadsheetFormulas(): void
    {
        $this->assertSame("'=1+1", Report::csvCell('=1+1'));
        $this->assertSame("'@x", Report::csvCell('@x'));
        $this->assertSame('-5', Report::csvCell(-5), 'número legítimo é preservado');
        $this->assertSame('normal', Report::csvCell('normal'));
    }
}
