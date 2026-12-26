<?php

namespace Tests\Base\Marketplace\Http;

use Base\Marketplace\Controller\Admin\Crud\QuoteCrudController;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Marketplace\Enum\Incoterm;
use Base\Marketplace\Enum\QuoteStatus;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/**
 * A quote priced and sent from its form, in one go: what its client gets is what was typed, dated the day the seller
 * chose, in one language, whoever renders the e-mail.
 */
final class QuoteSendingTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInToTheBackOffice('fr');
        // The sender is the site's (framework.mailer.headers): the harness names none.
        self::getContainer()->get('event_dispatcher')->addListener(MessageEvent::class, static function (MessageEvent $event): void {
            if ($event->getMessage() instanceof Email && !$event->getMessage()->getFrom()) {
                $event->getMessage()->from('shop@example.org');
            }
        }, 100);
    }

    private function requested(): Quote
    {
        $quote = $this->sentQuote(new QuoteLine($this->goods('enseigne', 30000), 1, 30000))->setStatus(QuoteStatus::REQUESTED);
        $this->entityManager->flush();

        return $quote;
    }

    private function path(Quote $quote): string
    {
        return '/admin/quotes/'.$quote->getId().'/edit';
    }

    /** @return list<Email> */
    private function mailsOf(Quote $quote): array
    {
        return array_values(array_filter(self::getMailerMessages(), static fn ($m) => $m instanceof Email && str_contains((string) $m->getSubject(), $quote->getReference())));
    }

    private function reread(Quote $quote): Quote
    {
        $this->entityManager->clear();

        return $this->entityManager->find(Quote::class, $quote->getId());
    }

    /** @param array<string, mixed> $typed */
    private function saveAndSend(Quote $quote, array $typed): Response
    {
        [, $fields] = $this->form($this->path($quote));

        return $this->ask($this->path($quote), ['crud_form' => array_replace_recursive($fields, $typed), 'submit_action' => 'saveAndSend']);
    }

    public function testThePricesTypedAreSavedThenSent(): void
    {
        $quote = $this->requested();
        [$html] = $this->form($this->path($quote));
        self::assertMatchesRegularExpression('~<button[^>]*\svalue="saveAndSend"~', $html);
        self::assertStringNotContainsString('/admin/quotes/'.$quote->getId().'/send', $html, 'a button outside the form sends the quote as it was last saved');

        $response = $this->saveAndSend($quote, ['lines' => [0 => ['lotPrice' => '1200,50']]]);
        self::assertSame(302, $response->getStatusCode(), $this->said($response));

        $mails = $this->mailsOf($quote);
        self::assertCount(1, $mails);
        self::assertStringContainsString('1 200,50 €', preg_replace('/[\x{00a0}\x{202f}]/u', ' ', (string) $mails[0]->getHtmlBody()));
        $quote = $this->reread($quote);
        self::assertSame(120050, $quote->getTotal());
        self::assertSame(QuoteStatus::SENT, $quote->getStatus());
        self::assertTrue($quote->isAcceptable());
    }

    /** The mail that does not leave: the quote is not said sent, and the seller reads why. */
    public function testAQuoteWhoseMailFailsIsNotSent(): void
    {
        $quote = $this->requested()->setValidUntil(null);
        $this->entityManager->flush();
        self::getContainer()->get('event_dispatcher')->addListener(MessageEvent::class, static function (): void {
            throw new TransportException('Connection refused by smtp.example.org');
        }, 50);

        $response = $this->saveAndSend($quote, ['lines' => [0 => ['lotPrice' => '1200,50']]]);
        self::assertSame(302, $response->getStatusCode(), $this->said($response));

        $page = $this->text($this->open('/admin/quotes'));
        self::assertStringContainsString("n'est pas parti", $page);
        self::assertStringContainsString('Connection refused by smtp.example.org', $page);
        $quote = $this->reread($quote);
        self::assertSame(QuoteStatus::REQUESTED, $quote->getStatus());
        self::assertNull($quote->getValidUntil());
        self::assertSame(120050, $quote->getTotal(), 'what was typed is kept');
    }

    public function testANewLineStartsWithOneUnitSoldByOne(): void
    {
        $lines = null;
        foreach (self::getContainer()->get(QuoteCrudController::class)->configureFields('edit') as $field) {
            $lines = 'lines' === $field->getAsDto()->getProperty() && $field->getAsDto()->getFormType() ? $lines ?? $field->getAsDto() : $lines;
        }
        // The line a script copies when one is added.
        $line = self::getContainer()->get('form.factory')->create($lines->getFormType(), null, $lines->getFormTypeOptions())->getConfig()->getAttribute('prototype');

        self::assertSame('1', $line->get('quantity')->getViewData());
        self::assertSame('1', $line->get('lotSize')->getViewData());
        self::assertSame('', $line->get('lotPrice')->getViewData(), 'its price is not known yet');
    }

    public function testAQuoteAlreadyAnsweredIsNotSentAgain(): void
    {
        $quote = $this->requested()->setStatus(QuoteStatus::ACCEPTED);
        $this->entityManager->flush();

        $response = $this->ask('/admin/quotes/'.$quote->getId().'/send', ['_token' => $this->actionToken('send')]);
        self::assertSame(302, $response->getStatusCode(), $this->said($response));
        self::assertSame([], $this->mailsOf($quote));
        self::assertSame(QuoteStatus::ACCEPTED, $this->reread($quote)->getStatus());
    }

    public function testALapsedQuoteSentAgainHasANewDate(): void
    {
        $quote = $this->requested()->setStatus(QuoteStatus::SENT)->setValidUntil(new \DateTimeImmutable('-3 days'));
        $this->entityManager->flush();
        self::assertFalse($quote->isAcceptable());

        $this->saveAndSend($quote, []);

        self::assertCount(1, $this->mailsOf($quote));
        self::assertTrue($this->reread($quote)->isAcceptable());
    }

    /** A worker's: no visitor, so neither their language nor their time zone. */
    public function testTheMailReadsTheSameRenderedByAWorker(): void
    {
        $quote = $this->requested()->setValidUntil(new \DateTimeImmutable('2031-01-25', new \DateTimeZone('Europe/Paris')));
        $this->saveAndSend($quote, []);
        $sent = $this->mailsOf($quote)[0];
        self::assertInstanceOf(TemplatedEmail::class, $sent);
        self::assertStringStartsWith('fr', (string) $sent->getLocale());

        $timezone = date_default_timezone_get();
        $twig = self::getContainer()->get('twig');
        $extension = $twig->getExtension(\Twig\Extension\CoreExtension::class);
        $before = $extension->getTimezone();
        try {
            $extension->setTimezone('UTC');
            $body = fn (Quote $quote) => strip_tags($twig->load('@Marketplace/email/quote_sent.html.twig')->renderBlock('content', ['quote' => $quote]));
            self::assertStringContainsString('25/01/2031', $body($quote));
            self::assertStringNotContainsString('—', $body($quote), 'a quote without an Incoterm says nothing of its terms');
            self::assertStringContainsString('DAP Metz', $body((clone $quote)->setIncoterm(Incoterm::DAP)->setPlace('Metz')));
        } finally {
            $extension->setTimezone($before);
            date_default_timezone_set($timezone);
        }
    }
}
