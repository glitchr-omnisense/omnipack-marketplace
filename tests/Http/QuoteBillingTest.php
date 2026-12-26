<?php

namespace Tests\Base\Marketplace\Http;

use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Marketplace\Enum\PaymentState;
use Base\Marketplace\Service\Invoices;
use Symfony\Component\HttpFoundation\Response;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/**
 * Whom an order made from a quote is invoiced to: asked before it is paid,
 * with what its quote knows already written in, so that its invoice has a
 * street, a postcode and a city.
 */
final class QuoteBillingTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;

    /** The order of a quote, and its checkout's address. */
    private function order(?string $deliveryAddress = null, ?string $company = null, ?string $siret = null): Order
    {
        $quote = $this->sentQuote(new QuoteLine(null, 1, 45000, 1, 'Pose'));
        $quote->setDeliveryAddress($deliveryAddress)->setCompanyName($company)->setSiret($siret);
        $this->entityManager->flush();
        $order = $this->accepted($quote);
        $this->signIn($order->getCustomer());

        return $order;
    }

    /** The fields the page shows, with their values. */
    private function fields(string $html): array
    {
        preg_match_all('/<input[^>]*name="billing\[(\w+)\]" value="([^"]*)"/', $html, $inputs);

        return array_combine($inputs[1], array_map(static fn (string $value) => html_entity_decode($value, \ENT_QUOTES), $inputs[2]));
    }

    /** @param array<string, string> $billing over what the page shows */
    private function pay(Order $order, array $billing = []): Response
    {
        $method = $this->entityManager->getRepository(\Base\Marketplace\Entity\Order\Method\PaymentMethod::class)->findOneBy(['gatewayFactory' => 'dev']) ?? $this->payment();
        $path = '/panier/'.$order->getId().'/commander';
        $html = (string) $this->open($path)->getContent();
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $html, $token));

        return $this->ask($path, ['_token' => $token[1], 'method' => $method->getId(), 'billing' => $billing + $this->fields($html)]);
    }

    private function kept(Order $order): Order
    {
        $this->entityManager->clear();

        return $this->entityManager->find(Order::class, $order->getId());
    }

    public function testTheAddressTypedOnTheQuoteIsReadAndOffered(): void
    {
        $order = $this->order("12 rue des Tonneliers\nBâtiment B\n67000 Strasbourg", 'Atelier Durand');
        self::assertSame(['12 rue des Tonneliers', 'Bâtiment B', '67000', 'Strasbourg'], [$order->getShippingAddress()->getStreetAddress(), $order->getShippingAddress()->getAffix(), $order->getShippingAddress()->getZipCode(), $order->getShippingAddress()->getCity()]);
        $this->payment();

        $html = (string) $this->open('/panier/'.$order->getId().'/commander')->getContent();
        self::assertSame(['name' => 'Atelier Durand', 'street' => '12 rue des Tonneliers', 'additional' => 'Bâtiment B', 'zip' => '67000', 'city' => 'Strasbourg', 'country' => 'FR'], $this->fields($html));
    }

    /** As on an envelope: the first line is for whom, not the street. */
    public function testTheNameWrittenAboveTheStreetIsNotTheStreet(): void
    {
        $read = fn (Order $order): array => [$order->getShippingAddress()->getStreetAddress(), $order->getShippingAddress()->getAffix(), $order->getShippingAddress()->getZipCode(), $order->getShippingAddress()->getCity()];
        $contact = $this->order()->getCustomer() ? $this->entityManager->getRepository(\Base\Marketplace\Entity\Quote::class)->findOneBy([])->getContactName() : '';

        self::assertSame(['12 rue des Tonneliers', null, '67000', 'Strasbourg'], $read($this->order("atelier durand\n12 rue des Tonneliers\n67000 Strasbourg", 'Atelier Durand')), 'the company, however it is written');
        self::assertSame(['12 rue des Tonneliers', $contact, '67000', 'Strasbourg'], $read($this->order("$contact\n12 rue des Tonneliers\n67000 Strasbourg", 'Atelier Durand')), 'somebody of the company completes the address');
        self::assertSame(['12 rue des Tonneliers', 'Bâtiment B', '67000', 'Strasbourg'], $read($this->order("$contact\n12 rue des Tonneliers\nBâtiment B\n67000 Strasbourg")), 'a person alone');
        self::assertSame(['Résidence Durand', '12 rue des Tonneliers', '67000', 'Strasbourg'], $read($this->order("Résidence Durand\n12 rue des Tonneliers\n67000 Strasbourg", 'Atelier Durand')), 'another name is left as it was typed');
    }

    public function testAnIncompleteAddressIsNotPaidAndWhatWasTypedStays(): void
    {
        $order = $this->order();

        $response = $this->pay($order, ['street' => '12 rue des Tonneliers', 'zip' => '', 'city' => 'Strasbourg']);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('12 rue des Tonneliers', $this->fields((string) $response->getContent())['street'], 'not typed twice');
        self::assertNull($this->kept($order)->getPaidAt());
    }

    public function testTheInvoiceNamesTheBuyerInFull(): void
    {
        $order = $this->order(null, 'Atelier Durand', '73282932000074');

        $response = $this->pay($order, ['street' => '12 rue des Tonneliers', 'additional' => 'Bâtiment B', 'zip' => '67000', 'city' => 'Strasbourg']);
        self::assertSame(302, $response->getStatusCode(), substr(strip_tags((string) $response->getContent()), 0, 800));

        $order = $this->kept($order);
        self::assertNotNull($order->getPaidAt());
        $buyer = self::getContainer()->get(Invoices::class)->issue($order)->getBuyer();
        self::assertSame('Atelier Durand', $buyer['name']);
        self::assertSame(['street' => ['12 rue des Tonneliers', 'Bâtiment B'], 'postcode' => '67000', 'city' => 'Strasbourg', 'country' => 'FR'], $buyer['address']);
        self::assertSame(['73282932000074', '732829320', true], [$buyer['siret'], $buyer['siren'], $buyer['business']], 'the company its quote names');
        self::assertNull($buyer['delivery'], 'a fitting is delivered nowhere');

        $page = (string) $this->open('/commandes/'.$order->getReference())->getContent();
        self::assertStringContainsString('12 rue des Tonneliers', $page);

        // The next quote of the same client: the address is offered again.
        $order = $this->kept($order);
        $this->store = $order->getStore();
        $again = $this->accepted($this->sentQuote(new QuoteLine(null, 1, 9000, 1, 'Dépose')), $order->getCustomer());
        self::assertSame('67000', $this->fields((string) $this->open('/panier/'.$again->getId().'/commander')->getContent())['zip']);
    }

    /** Paid by transfer: its page tells the account to pay to, until the money has come. */
    public function testThePageOfAnOrderPaidNoLongerSaysHowToPay(): void
    {
        $order = $this->order();
        self::assertSame(302, $this->pay($order, ['street' => '12 rue des Tonneliers', 'zip' => '67000', 'city' => 'Strasbourg'])->getStatusCode());
        $order = $this->kept($order);
        $transaction = $order->getTransactions()->first();
        $transaction->setDetails(['instructions' => 'Transfer to the account 1234']);
        $this->entityManager->flush();
        self::assertStringNotContainsString('the account 1234', (string) $this->open('/commandes/'.$order->getReference())->getContent());

        $order = $this->kept($order);
        $order->getTransactions()->first()->setState(PaymentState::AWAITING);
        $this->entityManager->flush();
        $this->entityManager->createQuery('UPDATE '.Order::class.' o SET o.paidAt = NULL')->execute();
        $this->entityManager->clear();
        self::assertStringContainsString('the account 1234', (string) $this->open('/commandes/'.$order->getReference())->getContent());
    }

    /** A site whose own checkout template has no such fields sells as before. */
    public function testACheckoutThatDoesNotAskIsNotRefused(): void
    {
        $order = $this->order();
        $method = $this->payment();
        $path = '/panier/'.$order->getId().'/commander';
        preg_match('/name="_token" value="([^"]+)"/', (string) $this->open($path)->getContent(), $token);

        self::assertSame(302, $this->ask($path, ['_token' => $token[1], 'method' => $method->getId()])->getStatusCode());
        self::assertNotNull($this->kept($order)->getPaidAt());
    }
}
