<?php

namespace Tests\Base\Marketplace\Http;

use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Marketplace\Enum\OrderState;
use Base\Marketplace\Enum\QuoteStatus;
use Base\Marketplace\Service\CartException;
use Base\Marketplace\Service\Checkout;
use Base\Marketplace\Service\Invoices;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Email;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\Service\TransmissionSchemaTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/** An accepted quote is an agreement: its seller only reads it, or withdraws it - its waiting order with it, never a paid one. */
final class QuoteWithdrawalTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;
    use TransmissionSchemaTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTransmissionSchema();
        $this->signInToTheBackOffice();
    }

    private function quote(): Quote
    {
        $quote = $this->sentQuote(new QuoteLine($this->goods('panneau', 10000), 1, 10000));
        $this->accepted($quote);
        $this->entityManager->flush();

        return $quote;
    }

    /** @return array{Quote, Order} as the database has them */
    private function kept(Quote $quote): array
    {
        $this->entityManager->clear();
        $quote = $this->entityManager->find(Quote::class, $quote->getId());

        return [$quote, $quote->getOrder()];
    }

    /** The quote's sheet, and the form of its button when it has one. */
    private function button(Quote $quote): ?string
    {
        $page = $this->open('/admin/quotes/'.$quote->getId());
        self::assertSame(200, $page->getStatusCode(), $this->said($page));

        return preg_match('~<form[^>]*action="/admin/quotes/'.$quote->getId().'/withdraw/?"[^>]*>.*?name="_token" value="([^"]+)".*?</form>~s', (string) $page->getContent(), $form) ? $form[1] : null;
    }

    private function withdraw(Quote $quote): Response
    {
        $response = $this->ask('/admin/quotes/'.$quote->getId().'/withdraw', ['_token' => $this->actionToken('withdraw')]);
        self::assertTrue($response->isRedirection(), $this->said($response));

        return $response;
    }

    public function testAnAcceptedQuoteIsReadNotChanged(): void
    {
        $quote = $this->sentQuote(new QuoteLine($this->goods('panneau', 10000), 1, 10000));
        $path = '/admin/quotes/'.$quote->getId().'/edit';
        [$html, $fields] = $this->form($path);
        self::assertMatchesRegularExpression('~<select[^>]*name="crud_form\[status\]"~', $html, 'a status is chosen');
        self::assertStringContainsString($path, (string) $this->open('/admin/quotes')->getContent());

        // Accepted while its form was open.
        [$quote] = $this->kept($quote);
        $this->accepted($quote, $this->user('client'));
        $this->entityManager->flush();
        $fields['lines'][0]['lotPrice'] = '50';
        $fields['discountPercent'] = '10';
        $response = $this->ask($path, ['crud_form' => $fields]);

        self::assertSame(302, $response->getStatusCode(), $this->said($response));
        self::assertStringEndsWith('/admin/quotes/'.$quote->getId(), (string) $response->headers->get('Location'));
        [$quote, $order] = $this->kept($quote);
        self::assertSame([10000, 0, QuoteStatus::ACCEPTED], [$quote->getTotal(), $quote->getDiscountPercent(), $quote->getStatus()]);
        self::assertSame(10000, $order->getSalePrice());
        self::assertTrue($this->ask($path)->isRedirection(), 'its form no longer opens');
        self::assertStringNotContainsString($path, (string) $this->open('/admin/quotes')->getContent(), 'nor is it offered');
        self::assertStringNotContainsString($path, (string) $this->open('/admin/quotes/'.$quote->getId())->getContent());
    }

    public function testItsWaitingOrderGoesWithIt(): void
    {
        $quote = $this->quote();
        self::assertNotNull($this->button($quote));

        $this->withdraw($quote);

        [$quote, $order] = $this->kept($quote);
        self::assertSame([QuoteStatus::DECLINED, OrderState::CANCEL], [$quote->getStatus(), $order->getState()]);
        self::assertNull($this->button($quote), 'once');
        $this->signIn($order->getCustomer());
        self::assertStringNotContainsString($quote->getReference(), $this->text($this->open('/panier')), 'no longer in the basket');
        $this->expectException(CartException::class);
        [, $order] = $this->kept($quote);
        self::getContainer()->get(Checkout::class)->settle($order, $this->payment());
    }

    public function testItMayBeSentAndAcceptedAgain(): void
    {
        $quote = $this->quote();
        $first = $quote->getOrder()->getId();
        $this->withdraw($quote);

        [$quote] = $this->kept($quote);
        $quote->setStatus(QuoteStatus::SENT);
        $this->entityManager->flush();

        $order = $this->accepted($quote, $this->user('client'));
        self::assertNotSame($first, $order->getId(), 'an order of its own');
        self::assertSame(OrderState::CART, $order->getState());
    }

    public function testAnOrderAwaitingItsTransferIsCancelledAndStaysSo(): void
    {
        $quote = $this->quote();
        $checkout = self::getContainer()->get(Checkout::class);
        self::assertTrue($checkout->settle($quote->getOrder(), $this->payment('manual'))->isPending());

        $this->withdraw($quote);

        [$quote, $order] = $this->kept($quote);
        $payment = $order->getTransactions()->first();
        self::assertSame([OrderState::CANCEL, false], [$order->getState(), $payment->isWaiting()]);
        // A card page left open expires a day later.
        self::getContainer()->get(Checkout::class)->cancel($order, $payment);
        self::assertSame(OrderState::CANCEL, $order->getState(), 'not a cart again');
    }

    public function testAPaidQuoteStays(): void
    {
        $quote = $this->quote();
        self::getContainer()->get(Checkout::class)->settle($quote->getOrder(), $this->payment());
        [$quote] = $this->kept($quote);
        self::assertSame(QuoteStatus::PAID, $quote->getStatus());
        self::assertNull($this->button($quote));

        $this->withdraw($quote);

        [$quote, $order] = $this->kept($quote);
        self::assertSame([QuoteStatus::PAID, OrderState::CONFIRM], [$quote->getStatus(), $order->getState()]);
        self::assertNotNull($order->getPaidAt());
    }

    public function testAnInvoiceIssuedIsCreditedFirst(): void
    {
        $quote = $this->quote();
        self::getContainer()->get(Checkout::class)->settle($quote->getOrder(), $this->payment('manual'));
        self::getContainer()->get(Invoices::class)->issue($quote->getOrder());

        $this->withdraw($quote);

        self::assertStringContainsString('credit note', $this->text($this->open('/admin/quotes/'.$quote->getId())));
        [$quote, $order] = $this->kept($quote);
        self::assertSame([QuoteStatus::ACCEPTED, OrderState::PENDING], [$quote->getStatus(), $order->getState()]);
    }

    public function testMarkedByHandItIsReopenedAsItWasClosed(): void
    {
        $quote = $this->sentQuote(new QuoteLine($this->goods(), 1, 1900))->setStatus(QuoteStatus::PAID);
        $this->entityManager->flush();

        $this->withdraw($quote);

        $this->entityManager->clear();
        self::assertSame(QuoteStatus::DECLINED, $this->entityManager->find(Quote::class, $quote->getId())->getStatus());
        self::assertSame(200, $this->open('/admin/quotes/'.$quote->getId().'/edit')->getStatusCode());
    }

    /**
     * Put to paid by hand once its client had accepted: no money came, its order still waits - or is cancelled already.
     *
     * @testWith [false]
     *           [true]
     */
    public function testMarkedPaidByHandWithoutItsMoneyItIsWithdrawnToo(bool $cancelled): void
    {
        $quote = $this->quote()->setStatus(QuoteStatus::PAID);
        if ($cancelled) {
            $quote->getOrder()->markAsCancelled();
        }
        $this->entityManager->flush();
        self::assertNotNull($this->button($quote), 'the way back');

        $this->withdraw($quote);

        [$quote, $order] = $this->kept($quote);
        self::assertSame([QuoteStatus::DECLINED, OrderState::CANCEL], [$quote->getStatus(), $order->getState()]);
        self::assertSame(200, $this->open('/admin/quotes/'.$quote->getId().'/edit')->getStatusCode());
    }

    /** The client accepts and pays: neither is a word of the seller's. */
    public function testAcceptedAndPaidAreNotChosenByHand(): void
    {
        $quote = $this->sentQuote(new QuoteLine($this->goods('panneau', 10000), 1, 10000));
        $path = '/admin/quotes/'.$quote->getId().'/edit';
        foreach ([$path, '/admin/quotes/new'] as $form) {
            [$html, $fields] = $this->form($form);
            self::assertSame(1, preg_match('~<select[^>]*name="crud_form\[status\]".*?</select>~s', $html, $select));
            preg_match_all('~<option value="([^"]*)"~', $select[0], $offered);
            self::assertSame(['requested', 'draft', 'sent', 'declined'], $offered[1]);
        }
        [, $fields] = $this->form($path);

        foreach (['paid', 'accepted'] as $status) {
            $response = $this->ask($path, ['crud_form' => ['status' => $status] + $fields]);
            self::assertSame(422, $response->getStatusCode(), $status.' is refused');
            self::assertSame(QuoteStatus::SENT, $this->kept($quote)[0]->getStatus());
        }

        self::assertSame(302, $this->ask($path, ['crud_form' => ['status' => 'declined'] + $fields])->getStatusCode());
        self::assertSame(QuoteStatus::DECLINED, $this->kept($quote)[0]->getStatus(), 'the others are');

        // One that is there reads so, on its page and in the list.
        $this->store = null;
        $accepted = $this->quote();
        self::assertStringContainsString('Accepted', $this->text($this->open('/admin/quotes/'.$accepted->getId())));
        self::assertMatchesRegularExpression('~'.$accepted->getReference().'.{0,400}Accepted~', $this->text($this->open('/admin/quotes')));
    }

    public function testItIsNotDeletedEither(): void
    {
        $accepted = $this->quote();
        $sent = $this->sentQuote(new QuoteLine($this->goods(), 1, 1900));

        self::assertStringContainsString('/admin/quotes/'.$sent->getId().'/delete', (string) $this->open('/admin/quotes/'.$sent->getId())->getContent());
        self::assertStringNotContainsString('/admin/quotes/'.$accepted->getId().'/delete', (string) $this->open('/admin/quotes/'.$accepted->getId())->getContent());
    }

    public function testItsClientGivesItUpWhole(): void
    {
        self::getContainer()->get('event_dispatcher')->addListener(MessageEvent::class, static function (MessageEvent $event): void {
            if ($event->getMessage() instanceof Email && !$event->getMessage()->getFrom()) {
                $event->getMessage()->from('shop@example.org');
            }
        }, 100);
        $quote = $this->quote();
        $client = $quote->getOrder()->getCustomer();
        $this->signIn($client);
        self::assertStringContainsString('href="/mes-cotations"', (string) $this->open('/panier')->getContent(), 'the way out, from the basket');
        $path = '/cotation/'.$quote->getToken();
        $page = (string) $this->open($path)->getContent();
        self::assertSame(1, preg_match('~<form[^>]*action="'.$path.'/refuser"[^>]*>.*?name="_token" value="([^"]+)"~s', $page, $form), 'the page offers it');

        self::assertTrue($this->ask($path.'/refuser', ['_token' => $form[1]])->isRedirection());

        [$quote, $order] = $this->kept($quote);
        self::assertSame([QuoteStatus::DECLINED, OrderState::CANCEL], [$quote->getStatus(), $order->getState()]);
        self::assertStringNotContainsString($quote->getReference().' :', $this->text($this->open('/panier')));
        self::assertStringNotContainsString('/refuser', (string) $this->open($path)->getContent());
    }
}
