<?php

namespace Tests\Base\Marketplace\Http;

use Base\Entity\User;
use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Product;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Symfony\Component\HttpFoundation\Response;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/**
 * The basket of an accepted quote, as its client's browser has it: what the
 * seller priced is paid as it is, or left there - its quantities, its lines
 * and its price are not the client's to change.
 */
final class QuotedCartTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;

    private User $client;
    private Product $panel;
    private Order $cart;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = $this->user('client');
        $this->panel = $this->goods('panneau', 3000);
        $this->cart = $this->accepted($this->sentQuote(new QuoteLine($this->panel, 100, 1200), new QuoteLine(null, 1, 45000, 1, 'Pose')), $this->client);
        $this->signIn($this->client);
    }

    private function shopSays(): string
    {
        return html_entity_decode(strip_tags((string) $this->open('/panier')->getContent()), \ENT_QUOTES);
    }

    /** @return array<string, int> */
    private function lines(): array
    {
        $this->entityManager->clear();
        $cart = $this->entityManager->find(Order::class, $this->cart->getId());

        return array_combine(
            $cart->getItems()->map(fn ($item) => (string) $item->getComment())->getValues(),
            $cart->getItems()->map(fn ($item) => (int) $item->getQuantity())->getValues(),
        );
    }

    public function testItsPageOffersToPayItAndNothingElse(): void
    {
        $page = $this->open('/panier');
        self::assertSame(200, $page->getStatusCode(), substr((string) $page->getContent(), 0, 1500));
        $html = (string) $page->getContent();

        self::assertStringContainsString('href="/panier/'.$this->cart->getId().'/commander"', $html);
        self::assertStringContainsString($this->cart->getQuoteReference(), $html, 'whose basket it is');
        self::assertStringNotContainsString('name="quantity"', $html, 'neither a quantity nor a line to take out');
        self::assertStringNotContainsString('name="code"', $html, 'no promotional code');
        self::assertStringNotContainsString($this->cart->getItems()->last()->getProduct()->getSlug(), $html, 'the fitting has no page to go to');
    }

    public function testNothingPostedChangesIt(): void
    {
        $token = $this->token();
        $before = $this->lines();
        self::assertSame(['panneau' => 100, 'Pose' => 1], $before);

        [$panel, $fitting] = $this->entityManager->find(Order::class, $this->cart->getId())->getItems()->getValues();
        foreach ([[$panel, 1], [$panel, 0], [$fitting, 0]] as [$line, $quantity]) {
            $response = $this->ask('/panier/'.$this->cart->getId().'/ligne/'.$line->getId(), ['_token' => $token, 'quantity' => $quantity]);
            self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
            self::assertStringContainsString($this->cart->getQuoteReference(), $this->shopSays(), 'told why');
            self::assertSame($before, $this->lines());
        }
    }

    public function testAProductAddedGoesToABasketOfItsOwn(): void
    {
        $token = $this->token();
        $response = $this->ask('/panier/ajouter/'.$this->panel->getId(), ['_token' => $token, 'quantity' => 2]);
        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());

        self::assertSame(['panneau' => 100, 'Pose' => 1], $this->lines(), 'the quote\'s basket as it was');
        $carts = $this->entityManager->getRepository(Order::class)->findBy(['customer' => $this->client->getId()]);
        self::assertCount(2, $carts);
    }

    /** The token the shop gives this visitor for its cart, in a product's form: the quote's basket has none. */
    private function token(): string
    {
        $mug = $this->goods('mug', 1900);
        $page = $this->open('/boutique/'.$this->store()->getSlug().'/'.$mug->getSlug());
        self::assertSame(1, preg_match('~action="/panier/ajouter/\d+".*?name="_token" value="([^"]+)"~s', (string) $page->getContent(), $token), 'the product\'s form');

        return $token[1];
    }
}
