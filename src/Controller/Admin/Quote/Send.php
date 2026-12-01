<?php

namespace Base\Marketplace\Controller\Admin\Quote;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\Controller\AbstractCrudAction;
use Base\Marketplace\Controller\Admin\Crud\QuoteCrudController;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Enum\QuoteStatus;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Sent: the client gets their link by mail, and may accept it until its date. */
#[CrudAction('/{entityId}/send', crud: QuoteCrudController::class)]
final class Send extends AbstractCrudAction
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly TranslatorInterface $translator,
        #[Autowire('%marketplace.quotes.validity%')] private readonly int $validity = 30,
    ) {
    }

    public function __invoke(string $entityId): Response
    {
        /** @var Quote $quote */
        $quote = $this->findEntity($entityId);
        if (!$quote->hasSomethingToSell()) {
            $this->addFlash('danger', $this->translator->trans('@marketplace.quote.admin.empty', ['{reference}' => $quote->getReference()]));

            return $this->redirectToIndex();
        }
        $quote->setStatus(QuoteStatus::SENT);
        $quote->setValidUntil($quote->getValidUntil() ?? new \DateTimeImmutable(sprintf('+%d days', $this->validity)));
        $this->unitOfWork()->flush();

        $this->mailer->send((new TemplatedEmail())
            ->to($quote->getEmail())
            ->subject($this->translator->trans('@marketplace.quote.mail.sent_subject', ['{reference}' => $quote->getReference(), '{title}' => $quote->getTitle()]))
            ->htmlTemplate('@Marketplace/email/quote_sent.html.twig')
            ->context(['quote' => $quote]));
        $this->addFlash('success', $this->translator->trans('@marketplace.quote.admin.sent', ['{reference}' => $quote->getReference(), '{email}' => $quote->getEmail()]));

        return $this->redirectToIndex();
    }
}
