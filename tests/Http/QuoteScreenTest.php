<?php

namespace Tests\Base\Marketplace\Http;

use Base\Marketplace\Entity\Quote\QuoteLine;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/** A quote's page and its form, as its seller reads them. */
final class QuoteScreenTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInToTheBackOffice();
    }

    /** What the client wrote is read whole, line by line, and as text. */
    public function testTheRequestTheAddressAndTheMessageKeepTheirLines(): void
    {
        $quote = $this->sentQuote(new QuoteLine($this->goods('panneau', 10000), 1, 10000))
            ->setRequest("Une enseigne lumineuse de 3 m pour la façade,\r\net son panneau sur pied.\n\n- pose <b>comprise</b>\n- avant la fin du mois")
            ->setDeliveryAddress("3 quai Haut\n67000 Strasbourg")
            ->setMessage("Merci de votre visite.\nLa pose dure une matinée.");
        $this->entityManager->flush();

        $page = (string) $this->open('/admin/quotes/'.$quote->getId())->getContent();

        foreach ([
            "Une enseigne lumineuse de 3 m pour la façade,<br />\r\net son panneau sur pied.<br />\n<br />\n- pose &lt;b&gt;comprise&lt;/b&gt;<br />\n- avant la fin du mois<",
            "3 quai Haut<br />\n67000 Strasbourg<",
            "Merci de votre visite.<br />\nLa pose dure une matinée.<",
        ] as $written) {
            self::assertStringContainsString($written, $page);
        }

        $quote->setRequest(null)->setMessage(null);
        $this->entityManager->flush();
        self::assertStringContainsString("The client's request — Attachments — Message to the client —", $this->text($this->open('/admin/quotes/'.$quote->getId())));
    }

    /** What is left empty beside a product is the product's once saved: the form says so where it is chosen. */
    public function testALineSaysWhatItsProductFills(): void
    {
        $quote = $this->sentQuote(new QuoteLine($this->goods('panneau', 10000), 1, 10000));

        [$html] = $this->form('/admin/quotes/'.$quote->getId().'/edit');

        self::assertStringContainsString('Left empty, the label and the price are filled from the product when the quote is saved.', $html);
        // Its help is an icon to open: the two fields, empty, say it themselves.
        self::assertMatchesRegularExpression('~<input[^>]*name="crud_form\[lines\]\[0\]\[label\]"[^>]*placeholder="The product&\#0?39;s, once saved"~', $html);
        self::assertSame(1, preg_match('~<input[^>]*name="crud_form\[lines\]\[0\]\[lotPrice\]"[^>]*>~', $html, $price));
        self::assertMatchesRegularExpression('~placeholder="The product&\#0?39;s, once saved"~', $price[0]);
        self::assertStringContainsString('inputmode="decimal"', $price[0]);
    }
}
