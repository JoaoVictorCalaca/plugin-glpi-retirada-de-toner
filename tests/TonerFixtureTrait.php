<?php

/**
 * Cria impressoras, modelos e toners descartáveis. Cada teste roda dentro de uma transação
 * que é desfeita no fim, então o banco de homologação não acumula dados de teste.
 */
trait TonerFixtureTrait
{
    protected int $modelA;
    protected int $modelB;
    protected int $printerA;
    protected int $printerB;
    protected int $printerNoModel;
    protected int $tonerA1;   // compatível com o modelo A, 2 em estoque
    protected int $tonerA2;   // compatível com o modelo A, 0 em estoque
    protected int $tonerB1;   // compatível com o modelo B, 3 em estoque

    protected function setUpFixtures(): void
    {
        global $DB;
        $DB->beginTransaction();
        $_SESSION['glpiactiveentities'] = [0];
        $_SESSION['glpiparententities'] = [];

        $u = uniqid('t', true);
        $this->modelA = (new PrinterModel())->add(['name' => "TQ modelo A $u"]);
        $this->modelB = (new PrinterModel())->add(['name' => "TQ modelo B $u"]);

        $this->printerA       = (new Printer())->add(['name' => "TQ imp A $u", 'entities_id' => 0, 'printermodels_id' => $this->modelA]);
        $this->printerB       = (new Printer())->add(['name' => "TQ imp B $u", 'entities_id' => 0, 'printermodels_id' => $this->modelB]);
        $this->printerNoModel = (new Printer())->add(['name' => "TQ imp sem modelo $u", 'entities_id' => 0]);

        $this->tonerA1 = (new CartridgeItem())->add(['name' => "TQ toner A1 $u", 'entities_id' => 0]);
        $this->tonerA2 = (new CartridgeItem())->add(['name' => "TQ toner A2 $u", 'entities_id' => 0]);
        $this->tonerB1 = (new CartridgeItem())->add(['name' => "TQ toner B1 $u", 'entities_id' => 0]);

        foreach ([[$this->tonerA1, $this->modelA], [$this->tonerA2, $this->modelA], [$this->tonerB1, $this->modelB]] as [$t, $m]) {
            $DB->insert('glpi_cartridgeitems_printermodels', ['cartridgeitems_id' => $t, 'printermodels_id' => $m]);
        }
        foreach ([[$this->tonerA1, 2], [$this->tonerB1, 3]] as [$t, $n]) {
            for ($i = 0; $i < $n; $i++) {
                (new Cartridge())->add(['cartridgeitems_id' => $t, 'entities_id' => 0]);
            }
        }
    }

    protected function tearDownFixtures(): void
    {
        global $DB;
        unset($_SESSION['glpiactiveentities'], $_SESSION['glpiparententities']);
        if ($DB->inTransaction()) {
            $DB->rollBack();
        }
    }
}
