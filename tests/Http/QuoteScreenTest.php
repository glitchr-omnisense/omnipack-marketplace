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
}
