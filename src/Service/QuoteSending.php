<?php

namespace Base\Marketplace\Service;

use Base\Contract\UnitOfWork;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Enum\QuoteStatus;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A quote sent to its client: from its row and its sheet (Controller\Admin\Quote\Send), or as its form is saved
 * (Controller\Admin\Crud\QuoteCrudController).
 *
 * @internal
 */
class QuoteSending
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly TranslatorInterface $translator,
        private readonly UnitOfWork $unitOfWork,
        #[Autowire('%marketplace.quotes.validity%')] private readonly int $validity = 30,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Sent as it is kept, its client told by e-mail - or not, when it sells nothing or is already answered.
     *
     * @return array{0: string, 1: string} what to tell the seller: a flash's type and text
     */
    public function send(Quote $quote): array
    {
        if (!$quote->getStatus()->isEditable()) {
            return ['danger', $this->say('admin.answered', ['{reference}' => $quote->getReference()])];
        }
        if (!$quote->hasSomethingToSell()) {
            return ['danger', $this->say('admin.empty', ['{reference}' => $quote->getReference()])];
        }
        $status = $quote->getStatus();
        $date = $quote->getValidUntil();
        $quote->setStatus(QuoteStatus::SENT);
        // Its date is the seller's; none, or one gone by (sent again after it lapsed), and it has a new one: nobody
        // could accept it otherwise.
        if (null === $quote->getValidUntil() || $quote->isExpired()) {
            $quote->setValidUntil(new \DateTimeImmutable(sprintf('+%d days', $this->validity)));
        }

        // Its mail first, which says what the quote is once sent: it is kept as sent when it has left, and only then.
        try {
            // In the language of the subject: a worker renders it, which has no visitor and no language of its own.
            $this->mailer->send((new TemplatedEmail())
                ->to($quote->getEmail())
                ->locale($this->translator->getLocale())
                ->subject($this->say('mail.sent_subject', ['{reference}' => $quote->getReference(), '{title}' => $quote->getTitle()]))
                ->htmlTemplate('@Marketplace/email/quote_sent.html.twig')
                ->context(['quote' => $quote]));
        } catch (\Throwable $e) {
            $quote->setStatus($status)->setValidUntil($date);
            $this->logger?->error('The quote {reference} could not be sent: {error}', ['reference' => $quote->getReference(), 'error' => $e->getMessage(), 'exception' => $e]);

            return ['danger', $this->say('admin.not_sent', ['{reference}' => $quote->getReference(), '{email}' => $quote->getEmail(), '{error}' => htmlspecialchars($e->getMessage(), \ENT_NOQUOTES)])]; // printed as HTML
        }
        $this->unitOfWork->flush();

        return ['success', $this->say('admin.sent', ['{reference}' => $quote->getReference(), '{email}' => $quote->getEmail()])];
    }

    /** @param array<string, string> $parameters */
    private function say(string $key, array $parameters): string
    {
        return $this->translator->trans('@marketplace.quote.'.$key, $parameters);
    }
}
