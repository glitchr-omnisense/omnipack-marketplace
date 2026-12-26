<?php

namespace Base\Marketplace\EventListener;

use Base\Entity\User;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Repository\QuoteRepository;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * An address is confirmed to read, or accept, the quote made for it: the link of the confirmation's mail leads to that
 * quote, where it ended on the account's profile. An account no quote waits for goes on as before.
 *
 * @internal
 */
final class QuoteAfterConfirmationListener
{
    public function __construct(
        private readonly QuoteRepository $quotes,
        private readonly TokenStorageInterface $tokens,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || 'security_verifyEmailWithToken' !== $event->getRequest()->attributes->get('_route') || !$event->getResponse() instanceof RedirectResponse) {
            return;
        }
        $user = $this->tokens->getToken()?->getUser();
        if (!$user instanceof User || !$user->isVerified()) {
            return;
        }
        $waiting = array_values(array_filter($this->quotes->findForClient($user), static fn (Quote $quote) => null === $quote->getClient() && $quote->isAcceptable()));
        if ($waiting) {
            $event->getResponse()->setTargetUrl($this->urls->generate('marketplace_quote', ['token' => $waiting[0]->getToken()]));
        }
    }
}
