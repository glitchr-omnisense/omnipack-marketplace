<?php

namespace Tests\Base\Marketplace;

use Base\Entity\User;
use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Order\Method\PaymentMethod;
use Base\Marketplace\Entity\Product;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Marketplace\Entity\Sales\Attribute\Scope\ProductAdapter;
use Base\Marketplace\Entity\Sales\Attribute\Scope\StoreAdapter;
use Base\Marketplace\Entity\Sales\Attribute\TaxScope;
use Base\Marketplace\Entity\Sales\Tax\Vat;
use Base\Marketplace\Enum\QuoteStatus;
use Base\Marketplace\Service\QuoteToOrder;

/** Quotes of ShopFixtureTrait's store: written, sent, accepted into an order - and the store's VAT. */
trait QuoteFixtureTrait
{
    /** @var list<int> */
    private array $payments = [];

    /** The payment methods made here go with the test: the next one finds the shop's own. */
    protected function tearDown(): void
    {
        foreach ($this->payments as $id) {
            if ($method = $this->entityManager->find(PaymentMethod::class, $id)) {
                foreach ($this->entityManager->getRepository(Order::class)->findBy(['paymentMethod' => $method]) as $order) {
                    $order->setPaymentMethod(null);
                }
                $this->entityManager->remove($method);
            }
        }
        $this->entityManager->flush();
        parent::tearDown();
    }

    /** A quote the shop sent, of these lines. */
    private function sentQuote(QuoteLine ...$lines): Quote
    {
        $quote = (new Quote('D-'.bin2hex(random_bytes(4))))
            ->setTitle('Une enseigne, posée')->setContactName('Camille Durand')->setEmail('camille-'.bin2hex(random_bytes(3)).'@example.org')
            ->setStore($this->store())->setCountry('FR')->setStatus(QuoteStatus::SENT);
        foreach ($lines as $line) {
            $quote->addLine($line);
        }
        $this->entityManager->persist($quote);
        $this->entityManager->flush();

        return $quote;
    }

    /** The order its client gets by accepting it. */
    private function accepted(Quote $quote, ?User $client = null): Order
    {
        return self::getContainer()->get(QuoteToOrder::class)->accept($quote, $client ?? $this->user('client'));
    }

    /** VAT at this rate, on everything the store sells or on one of its products. */
    private function vatAt(float $rate, ?Product $product = null): void
    {
        $scope = $product ? new ProductAdapter('Product', 'scope-product-'.bin2hex(random_bytes(3))) : new StoreAdapter('Shop', 'scope-store-'.bin2hex(random_bytes(3)));
        $this->entityManager->persist($scope);
        $vat = new Vat();
        $vat->setLabel(sprintf('TVA %s', $rate * 100));
        $vat->setRate($rate);
        $held = new TaxScope($scope);
        $held->setValue($product ?? $this->store());
        $vat->addScope($held);
        $this->entityManager->persist($vat);
        $this->entityManager->flush();
        // Read once a request: this one goes on.
        self::getContainer()->get(\Base\Marketplace\Service\Pricing::class)->reset();
    }

    /** A payment method on this gateway: "dev" pays on the spot, "virement" (the harness's transfer) waits for the money. */
    private function payment(string $gateway = 'dev'): PaymentMethod
    {
        $method = new PaymentMethod();
        $method->setSlug($gateway.'-'.bin2hex(random_bytes(3)));
        $method->setLabel($gateway);
        $method->setGatewayFactory($gateway);
        $this->entityManager->persist($method);
        $this->entityManager->flush();
        $this->payments[] = $method->getId();

        return $method;
    }
}
