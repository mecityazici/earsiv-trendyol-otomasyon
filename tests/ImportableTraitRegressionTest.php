<?php

declare(strict_types=1);

use Mlevent\Fatura\Models\InvoiceItemModel;
use Mlevent\Fatura\Models\InvoiceModel;
use PHPUnit\Framework\TestCase;

class ImportableTraitRegressionTest extends TestCase
{
    public function testImportDoesNotDisableCalculationsOnNewInstances(): void
    {
        $imported = InvoiceItemModel::import([
            'malHizmet'       => 'Imported item',
            'miktar'          => 2,
            'birimFiyat'      => 10,
            'kdvOrani'        => 20,
            'fiyat'           => 20,
            'malHizmetTutari' => 20,
            'kdvTutari'       => 4,
        ]);

        $this->assertTrue($imported->isImported());
        $this->assertSame(20.0, $imported->fiyat);
        $this->assertSame(4.0, $imported->kdvTutari);

        $apiImported = InvoiceItemModel::importFromApi([
            'malHizmet'       => 'API item',
            'miktar'          => 1,
            'birimFiyat'      => 15,
            'kdvOrani'        => 20,
            'fiyat'           => 15,
            'malHizmetTutari' => 15,
            'kdvTutari'       => 3,
        ]);

        $this->assertTrue($apiImported->isImportedSafe());

        $newItem = new InvoiceItemModel('New item', 3, 10, 20);

        $this->assertFalse($newItem->isImported());
        $this->assertSame(30.0, $newItem->fiyat);
        $this->assertSame(30.0, $newItem->malHizmetTutari);
        $this->assertSame(6.0, $newItem->kdvTutari);
    }

    public function testConsecutiveApiImportsCanReplaceRawItemsIndependently(): void
    {
        for ($i = 0; $i < 2; $i++) {
            $invoice = InvoiceModel::importFromApi([
                'vknTckn' => '',
                'malHizmetTable' => [[
                    'malHizmet'  => 'Existing item',
                    'miktar'     => 1,
                    'birimFiyat' => 5,
                    'kdvOrani'   => 20,
                ]],
            ]);

            $invoice->addItem(new InvoiceItemModel('Replacement item', 2, 10, 20));

            $this->assertCount(1, $invoice->getItems());
            $this->assertInstanceOf(InvoiceItemModel::class, $invoice->getItems()[0]);
            $this->assertSame(24.0, $invoice->getPaymentTotal());
        }
    }

    public function testImportKeepsStrictConstructorScalarValidation(): void
    {
        try {
            InvoiceItemModel::import([
                'malHizmet'  => 'Invalid numeric strings',
                'miktar'     => '2',
                'birimFiyat' => '10',
                'kdvOrani'   => '20',
            ]);
            $this->fail('Import should preserve strict constructor scalar validation.');
        } catch (TypeError) {
            $this->addToAssertionCount(1);
        }

        $newItem = new InvoiceItemModel('After failed import', 2, 10, 20);
        $this->assertFalse($newItem->isImported());
        $this->assertSame(20.0, $newItem->malHizmetTutari);
    }
}
