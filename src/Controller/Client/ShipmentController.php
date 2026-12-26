<?php

namespace Base\Marketplace\Controller\Client;

use Base\Admin\Context\AdminContext;
use Base\Admin\EventSubscriber\NestHeaderSubscriber;
use Base\Admin\Menu\MenuBuilder;
use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Order\Pickup;
use Base\Marketplace\Enum\OrderState;
use Base\Marketplace\Security\OwnStores;
use Base\Marketplace\Service\Shipping;
use Base\Contract\UnitOfWork;
use Base\Database\Repository\Finder\Criterion;
use Base\Database\Repository\Finder\Group;
use Base\Database\Repository\Finder\Key;
use Base\Database\Repository\Finder\Parser;
use Base\Database\UnitOfWorks;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The staff side of posting goods: the orders waiting to leave, each with
 * its address, and the two steps - shipped (with the tracking number) and
 * delivered. The member follows both on their order page.
 *
 * A screen of the back office: under /admin, in its layout with its menus,
 * and nestable (X-Transparent-Nest) like every admin page - not a page of
 * the shop. Its first address, /commandes/a-expedier, leads there.
 */
#[IsGranted('ROLE_ADMIN')]
class ShipmentController extends AbstractController
{
    public function __construct(
        private readonly UnitOfWork $unitOfWork,
        private readonly Shipping $shipping,
        private readonly TranslatorInterface $translator,
        private readonly AdminContext $adminContext,
        private readonly MenuBuilder $menuBuilder,
        private readonly ?OwnStores $ownStores = null,
    ) {
    }

    #[Route('/admin/commandes/a-expedier', name: 'marketplace_shipping_queue', methods: ['GET'])]
    public function Queue(): Response
    {
        // Same seeding as omnibase/admin's own non-CRUD pages (TrashController):
        // without it the layout renders an empty sidebar and no account menu.
        if ([] === $this->adminContext->getMainMenu()) {
            $this->adminContext->setMainMenu($this->menuBuilder->buildDefault());
        }
        if ([] === $this->adminContext->getUserMenu()) {
            $this->adminContext->setUserMenu($this->menuBuilder->buildUserMenuDefault($this->getUser()));
        }

        // The owner of some of the stores sends their stores' parcels.
        $own = $this->ownStores?->ids();
        $orders = array_values(array_filter($this->shipping->queue(), static fn (Order $order) => null === $own || \in_array($order->getStore()?->getId(), $own, true)));

        $response = $this->render('@Marketplace/admin/shipping_queue.html.twig', [
            'admin_context' => $this->adminContext,
            'orders' => $orders,
            'collected' => $this->collected($orders),
            'waiting' => $this->waiting($own),
        ]);
        // Set here rather than left to the subscriber, which knows the
        // admin's own routes (admin_*) and not this one.
        $response->headers->set(NestHeaderSubscriber::HEADER, 'overlay');

        return $response;
    }

    /**
     * The orders their customer comes for: nothing is sent. The hand-over chosen says it (Entity\Order\Pickup); without
     * one, a method that takes no day, names no carrier and is not followed.
     *
     * @param Order[] $orders
     *
     * @return list<int|null> their ids
     */
    private function collected(array $orders): array
    {
        if ([] === $orders) {
            return [];
        }
        $handOvers = [];
        foreach (UnitOfWorks::repositories($this->unitOfWork)->of(Pickup::class)->findBy(['order' => Key::of(array_map(static fn (Order $order) => $order->getId(), $orders))]) as $pickup) {
            $handOvers[$pickup->getOrder()->getId()] = $pickup->isPickup();
        }
        $collected = [];
        foreach ($orders as $order) {
            $method = $order->getShippingMethod();
            if ($handOvers[$order->getId()] ?? (0 === $method?->getDeliveryTime() && !$method->hasCarrier() && !$method->getTrackingUrl())) {
                $collected[] = $order->getId();
            }
        }

        return $collected;
    }

    /** How many orders wait, listed (Shipping::queue() reads the latest) or not. */
    private function waiting(?array $stores): int
    {
        $criteria = [
            Group::of(Parser::SEPARATOR_AND, Criterion::of('state', OrderState::CONFIRM)),
            Group::of(Parser::SEPARATOR_AND, Criterion::of('shippingAddress', Key::of(null), Parser::OPTION_NOT_EQUAL)),
        ];
        if (null !== $stores) {
            $criteria[] = Group::of(Parser::SEPARATOR_AND, Criterion::of('store', Key::of($stores)));
        }

        return UnitOfWorks::repositories($this->unitOfWork)->of(Order::class)->count($criteria);
    }

    /** The queue's address before it moved into the back office: bookmarks and old links still land. */
    #[Route('/commandes/a-expedier', name: 'marketplace_shipping_queue_legacy', methods: ['GET'], priority: 1)]
    public function LegacyQueue(): Response
    {
        return $this->redirectToRoute('marketplace_shipping_queue', [], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/commandes/{reference}/expedier', name: 'marketplace_order_ship', methods: ['POST'], requirements: ['reference' => '[A-Za-z0-9\-]+'])]
    public function Ship(Request $request, string $reference): Response
    {
        $order = $this->order($request, $reference);
        $number = trim((string) $request->request->get('tracking'));
        $method = $order->getShippingMethod();
        if (!$order->isConfirmed()) {
            $this->addFlash('error', $this->translator->trans('@marketplace.shipping.error.state'));
        } elseif ('' === $number && $method && ($method->hasCarrier() || $method->getTrackingUrl())) {
            $this->addFlash('error', $this->translator->trans('@marketplace.shipping.error.tracking'));
        } else {
            // A shipment is a parcel with its number: a letter, the shop's own round leave without one.
            '' !== $number && $method ? $this->shipping->ship($order, $number) : $order->markAsShipped();
            $this->unitOfWork->flush();
            $this->addFlash('success', $this->translator->trans('@marketplace.shipping.shipped', ['{reference}' => $order->getReference()]));
        }

        return $this->redirectToRoute('marketplace_shipping_queue');
    }

    #[Route('/commandes/{reference}/livree', name: 'marketplace_order_deliver', methods: ['POST'], requirements: ['reference' => '[A-Za-z0-9\-]+'])]
    public function Deliver(Request $request, string $reference): Response
    {
        $order = $this->order($request, $reference);
        if (!$order->isPaid() || $order->isCancelled() || $order->isRefunded()) {
            $this->addFlash('error', $this->translator->trans('@marketplace.shipping.error.state'));

            return $this->redirectToRoute('marketplace_shipping_queue');
        }
        // Shipped, then delivered - or collected at the shop, or a job done: nothing was sent.
        $message = $order->isBeingShipped() ? '@marketplace.shipping.delivered' : '@marketplace.shipping.done';
        $order->markAsCompleted();
        $this->unitOfWork->flush();
        $this->addFlash('success', $this->translator->trans($message, ['{reference}' => $order->getReference()]));

        return $this->redirectToRoute('marketplace_shipping_queue');
    }

    private function order(Request $request, string $reference): Order
    {
        if (!$this->isCsrfTokenValid('marketplace_ship', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid token.');
        }
        $order = UnitOfWorks::repositories($this->unitOfWork)->of(Order::class)->findOneBy(['reference' => $reference]);
        if (!$order instanceof Order) {
            throw $this->createNotFoundException('Unknown order.');
        }
        $own = $this->ownStores?->ids();
        if (null !== $own && !\in_array($order->getStore()?->getId(), $own, true)) {
            throw $this->createAccessDeniedException('This order is another store\'s.');
        }

        return $order;
    }
}
