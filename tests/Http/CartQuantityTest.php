<?php

namespace Tests\Base\Marketplace\Http;

use Base\Marketplace\Entity\Product;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\ShopFixtureTrait;

/** Asked for more than there is, or than one order holds: the basket takes what it can, and says so. */
final class CartQuantityTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use ShopFixtureTrait;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->product = $this->goods('panneau', 3000);
        $this->product->setStock(5);
        $buyer = $this->user('buyer');
        $buyer->verify();
        $this->entityManager->flush();
        $this->signIn($buyer);
    }

    /** The basket's page after a quantity asked, on the product's page or in the basket. */
    private function asked(int $quantity, bool $inTheBasket = false): string
    {
        $html = (string) $this->open('/panier')->getContent();
        if ($inTheBasket) {
            self::assertSame(1, preg_match('~action="([^"]*/ligne/\d+)/?".*?name="_token" value="([^"]+)"~s', $html, $form));
            [, $path, $token] = $form;
        } else {
            $path = '/panier/ajouter/'.$this->product->getId();
            self::assertSame(1, preg_match('~action="'.$path.'/?".*?name="_token" value="([^"]+)"~s', (string) $this->open('/boutique/'.$this->store()->getSlug().'/'.$this->product->getSlug())->getContent(), $form));
            $token = $form[1];
        }
        self::assertTrue($this->ask($path, ['_token' => $token, 'quantity' => $quantity])->isRedirection());

        return $this->text($this->open('/panier'));
    }

    public function testAQuantityAboveTheStockIsReducedAndSaidSo(): void
    {
        $page = $this->asked(2);
        self::assertStringContainsString('was added', $page);
        self::assertStringNotContainsString('brought down', $page);

        $page = $this->asked(9);
        self::assertStringContainsString('“panneau”: quantity brought down to 5, the stock allows no more.', $page);
        self::assertStringContainsString('was added', $page);

        $page = $this->asked(1);
        self::assertStringContainsString('brought down to 5', $page);
        self::assertStringNotContainsString('was added', $page, 'nothing was');

        self::assertStringNotContainsString('brought down', $this->asked(3, true));
        self::assertStringContainsString('brought down to 5, the stock', $this->asked(12, true));
    }

    public function testAQuantityAboveWhatOneOrderHoldsIsSaidToo(): void
    {
        $this->entityManager->find(Product::class, $this->product->getId())->setStock(null);
        $this->entityManager->flush();
        $max = (int) self::getContainer()->getParameter('marketplace.cart_max_quantity');

        self::assertStringContainsString('brought down to '.$max.', one order takes no more.', $this->asked($max + 1));
    }
}
