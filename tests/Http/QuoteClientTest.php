<?php

namespace Tests\Base\Marketplace\Http;

use App\Entity\User\Token;
use Base\Entity\User;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Marketplace\Enum\QuoteStatus;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/**
 * Whose a quote is. Made for an address, before its reader has an account:
 * the account of that address has it once the address is confirmed - an
 * account opened with somebody else's address, and never confirmed, has
 * nothing. The private link of the e-mail opens it to whoever received it.
 */
final class QuoteClientTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;

    private Quote $quote;
    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->quote = $this->sentQuote(new QuoteLine($this->goods('panneau', 3000), 10, 3000));
        $this->reader = $this->user('reader');
        $this->reader->setEmail($this->quote->getEmail());
        $this->reader->verify(false);
        $this->entityManager->flush();
        $this->signIn($this->reader);
    }

    private function path(string $action = ''): string
    {
        return '/'.self::getContainer()->getParameter('marketplace.quotes.path').'/'.$this->quote->getToken().$action;
    }

    private function status(): QuoteStatus
    {
        $this->entityManager->clear();

        return $this->entityManager->find(Quote::class, $this->quote->getId())->getStatus();
    }

    /** The token of the quote's forms, as the shop makes it for this visitor's session: known to whoever forges them. */
    private function token(): string
    {
        $this->reader->verify();
        $this->entityManager->flush();
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', (string) $this->open($this->path())->getContent(), $token));
        $this->entityManager->find(User::class, $this->reader->getId())->verify(false);
        $this->entityManager->flush();

        return $token[1];
    }

    public function testAnUnconfirmedAddressListsNothing(): void
    {
        $page = $this->open('/mes-cotations');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringNotContainsString($this->quote->getReference(), (string) $page->getContent());
        self::assertMatchesRegularExpression('~'.preg_quote($this->reader->getEmail(), '~').'.*<a href="[^"]*/verify-email"~', (string) $page->getContent(), 'but why, and what to do');
        self::assertSame([], $this->repository(Quote::class)->findForClient($this->reader));

        $this->reader->verify();
        $this->entityManager->flush();
        $page = (string) $this->open('/mes-cotations')->getContent();
        self::assertStringContainsString($this->quote->getReference(), $page, 'confirmed: theirs');
        self::assertStringNotContainsString('/verify-email', $page);
    }

    /** The link of the confirmation's mail, followed. */
    private function confirm(): ?string
    {
        $token = new Token('verify-email', 3600);
        $token->setUser($this->reader);
        $this->entityManager->persist($token);
        $this->entityManager->flush();
        $value = $token->get();
        $this->entityManager->clear();
        $response = $this->ask('/verify-email/'.$value);
        self::assertTrue($response->isRedirection(), $this->said($response));
        $this->entityManager->clear();
        self::assertTrue($this->entityManager->find(User::class, $this->reader->getId())->isVerified());

        return $response->headers->get('Location');
    }

    public function testTheAddressConfirmedTheReaderComesBackToTheQuote(): void
    {
        self::assertStringEndsWith($this->path(), (string) $this->confirm());
        self::assertStringContainsString($this->path('/accepter'), (string) $this->open($this->path())->getContent(), 'which may be accepted');
    }

    public function testAnAddressNoQuoteWaitsForIsConfirmedAsBefore(): void
    {
        $this->quote->setStatus(QuoteStatus::DECLINED);
        $this->entityManager->flush();

        self::assertStringNotContainsString($this->quote->getToken(), (string) $this->confirm());
    }

    public function testAnUnconfirmedAddressNeitherAcceptsNorDeclines(): void
    {
        $token = $this->token();
        foreach (['/accepter', '/refuser'] as $action) {
            $response = $this->ask($this->path($action), ['_token' => $token]);
            self::assertStringEndsWith($this->path(), (string) $response->headers->get('Location'), 'back to the quote, told to confirm the address');
            self::assertSame(QuoteStatus::SENT, $this->status());
        }
    }

    public function testTheLinkOfTheMailOpensItAndSaysToConfirmTheAddress(): void
    {
        $page = $this->open($this->path());
        self::assertSame(200, $page->getStatusCode());
        $html = (string) $page->getContent();
        self::assertStringContainsString($this->quote->getReference(), $html);
        self::assertStringNotContainsString($this->path('/accepter'), $html, 'no button that would be refused');
        self::assertStringContainsString('/verify-email', $html, 'the way to confirm it');

        $this->cookies = [];
        self::assertSame(200, $this->open($this->path())->getStatusCode(), 'and to a reader with no account');
    }

    public function testAConfirmedAddressAcceptsIt(): void
    {
        $this->reader->verify();
        $this->entityManager->flush();
        self::assertSame(1, preg_match('~action="'.preg_quote($this->path('/accepter'), '~').'".*?name="_token" value="([^"]+)"~s', (string) $this->open($this->path())->getContent(), $token));

        $response = $this->ask($this->path('/accepter'), ['_token' => $token[1]]);
        self::assertStringContainsString('/commander', (string) $response->headers->get('Location'));
        self::assertSame(QuoteStatus::ACCEPTED, $this->status());
    }

    public function testAnotherAccountIsToldItIsNotTheirs(): void
    {
        $other = $this->user('other');
        $other->verify();
        $this->entityManager->flush();
        $this->signIn($other);

        $page = $this->open($this->path());
        self::assertSame(200, $page->getStatusCode());
        self::assertStringNotContainsString($this->path('/accepter'), (string) $page->getContent());
    }
}
