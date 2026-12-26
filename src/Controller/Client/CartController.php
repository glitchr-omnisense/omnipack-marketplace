<?php

namespace Base\Marketplace\Controller\Client;

use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Order\Consent;
use Base\Marketplace\Entity\Order\Method\PaymentMethod;
use Base\Marketplace\Entity\Order\Method\ShippingMethod;
use Base\Marketplace\Entity\Order\OrderItem;
use Base\Marketplace\Entity\Product;
use Base\Marketplace\Entity\Store;
use Base\Marketplace\Form\CheckoutConsentType;
use Base\Marketplace\Model\ConsentStatement;
use Base\Marketplace\Payment\PaymentResult;
use Base\Marketplace\Service\Billing;
use Base\Marketplace\Service\Cart;
use Base\Marketplace\Service\CartException;
use Base\Marketplace\Service\Checkout;
use Base\Marketplace\Service\Consents;
use Base\Marketplace\Service\Pricing;
use Base\Marketplace\Service\Shipping;
use Base\Contract\UnitOfWork;
use Base\Database\UnitOfWorks;
use Symfony\Component\Form\FormInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The carts and the checkout. Every change is a POST with a CSRF token; nothing needs JavaScript. */
#[IsGranted('ROLE_USER')]
class CartController extends AbstractController
{
    public function __construct(
        private readonly UnitOfWork $unitOfWork,
        private readonly Cart $cart,
        private readonly Checkout $checkout,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/panier', name: 'marketplace_cart')]
    public function Index(Pricing $pricing): Response
    {
        $carts = $this->cart->all();
        foreach ($carts as $cart) {
            $pricing->reprice($cart);
        }
        $this->unitOfWork->flush();

        return $this->render('@Marketplace/client/cart.html.twig', ['carts' => $carts]);
    }

    #[Route('/panier/ajouter/{id}', name: 'marketplace_cart_add', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function Add(Request $request, int $id): Response
    {
        $this->csrf($request, 'marketplace_cart');
        $product = UnitOfWorks::repositories($this->unitOfWork)->of(Product::class)->find($id);
        if (!$product instanceof Product) {
            throw $this->createNotFoundException('Unknown product.');
        }

        try {
            // options[<group id>] = an option's id, or a list of them (Product\OptionGroup).
            $options = [];
            $posted = (array) ($request->request->all()['options'] ?? []);
            array_walk_recursive($posted, function ($id) use (&$options): void {
                if ('' !== (string) $id) {
                    $options[] = (int) $id;
                }
            });
            $asked = max(1, $request->request->getInt('quantity', 1));
            $before = $product->getStore() instanceof Store ? self::held($this->cart->of($product->getStore()), $product) : 0;
            $after = self::held($this->cart->add($product, $asked, $options), $product);
            if ($after > $before) {
                $this->addFlash('success', $this->translator->trans('@marketplace.cart.added', ['{product}' => (string) $product]));
            }
            $this->sayReduced($product, $before + $asked, $after);
        } catch (CartException $e) {
            $this->addFlash('error', $this->translator->trans('@marketplace.'.$e->getMessage(), $e->getParameters()));
        }

        return $this->redirect($request->headers->get('referer') ?: $this->generateUrl('marketplace_cart'));
    }

    #[Route('/panier/{order}/ligne/{item}', name: 'marketplace_cart_update', methods: ['POST'], requirements: ['order' => '\d+', 'item' => '\d+'])]
    public function Update(Request $request, int $order, int $item): Response
    {
        $this->csrf($request, 'marketplace_cart');
        [$cart, $line] = $this->line($order, $item);

        try {
            $asked = $request->request->getInt('quantity', 0);
            $this->cart->update($cart, $line, $asked);
            if ($asked > 0 && $line->getProduct() instanceof Product) {
                $this->sayReduced($line->getProduct(), $asked, (int) $line->getQuantity());
            }
        } catch (CartException $e) {
            $this->addFlash('error', $this->translator->trans('@marketplace.'.$e->getMessage(), $e->getParameters()));
        }

        return $this->redirectToRoute('marketplace_cart');
    }

    /** How many of a product a cart holds, whatever their options. */
    private static function held(?Order $cart, Product $product): int
    {
        return array_sum(array_map(static fn (OrderItem $line) => $line->getProduct() === $product ? (int) $line->getQuantity() : 0, $cart?->getItems()->toArray() ?? []));
    }

    /** Fewer than asked for: said, with why - the stock, or what one order may hold (Service\Cart). */
    private function sayReduced(Product $product, int $asked, int $held): void
    {
        if ($held < $asked) {
            $stock = $product->getStock();
            $this->addFlash('info', $this->translator->trans('@marketplace.cart.'.(null !== $stock && $product->boundQuantity($asked, $stock) <= $held ? 'reduced_stock' : 'reduced'), ['{product}' => (string) $product, '{quantity}' => $held]));
        }
    }

    #[Route('/panier/{order}/commander', name: 'marketplace_checkout', requirements: ['order' => '\d+'])]
    public function Checkout(Request $request, int $order, Pricing $pricing, Shipping $shipping, Consents $consents, Billing $billing): Response
    {
        $cart = UnitOfWorks::repositories($this->unitOfWork)->of(Order::class)->find($order);
        if (!$cart instanceof Order) {
            throw $this->createNotFoundException('Unknown cart.');
        }

        try {
            $this->cart->assertMine($cart);
        } catch (CartException $e) {
            $this->addFlash('error', $this->translator->trans('@marketplace.'.$e->getMessage()));
            return $this->redirectToRoute('marketplace_cart');
        }

        $methods = $this->checkout->methodsFor($cart);
        // What the buyer states before paying (marketplace.consent): the terms of sale, the
        // withdrawal statements the lines call for. None: the checkout as it always was.
        $statements = $consents->statementsFor($cart);
        $consent = [] !== $statements ? $this->consentForm($statements, $consents->version($statements)) : null;

        if ($request->isMethod('POST')) {
            $this->csrf($request, 'marketplace_checkout_'.$cart->getId());
            if (null !== $consent) {
                // Submitted whatever was posted: a box left unticked is not posted at all.
                $consent->submit($request->request->all('consent'));
                if (!$consent->isValid()) {
                    return $this->page($cart, $methods, $pricing, $shipping, $billing, $consent, $statements, $request);
                }
            }
            $method = UnitOfWorks::repositories($this->unitOfWork)->of(PaymentMethod::class)->find($request->request->getInt('method'));
            if (!$method instanceof PaymentMethod || !in_array($method, $methods, true)) {
                $this->addFlash('error', $this->translator->trans('@marketplace.checkout.error.method'));
                return $this->redirectToRoute('marketplace_checkout', ['order' => $cart->getId()]);
            }

            // Asked where the page has the fields: a site's own checkout template from before them still sells.
            if ($billing->isAsked($cart) && $request->request->has('billing') && ($error = $billing->apply($cart, $request->request->all('billing')))) {
                $this->addFlash('error', $this->translator->trans('@marketplace.'.$error));

                return $this->page($cart, $methods, $pricing, $shipping, $billing, $consent, $statements, $request);
            }

            if ($shipping->needsShipping($cart)) {
                $address = (array) $request->request->all('address');
                $error = $shipping->apply($cart, $address, $request->request->getInt('shipping'));
                // Outside the shop's regions (Japan for a French cellar): the
                // cart does not go there; a quote does.
                if (Shipping::OUT_OF_ZONE === $error && $this->getParameter('marketplace.quotes.enabled')) {
                    $this->addFlash('info', $this->translator->trans('@marketplace.'.$error));

                    return $this->redirectToRoute('marketplace_quote_request', [
                        'country' => strtoupper((string) ($address['country'] ?? '')),
                        'product' => array_values(array_filter(array_map(fn ($item) => $item->getProduct()?->getId(), $cart->getItems()->toArray()))),
                    ]);
                }
                if ($error) {
                    $this->addFlash('error', $this->translator->trans('@marketplace.'.$error));

                    return $this->redirectToRoute('marketplace_checkout', ['order' => $cart->getId()]);
                }
            }
            if ([] !== $statements) {
                $consents->record($cart, $statements, Consent::CHECKOUT);
            }
            $pricing->reprice($cart);
            $this->unitOfWork->flush();

            try {
                $result = $this->checkout->pay($cart, $method);
            } catch (CartException $e) {
                $this->addFlash('error', $this->translator->trans('@marketplace.'.$e->getMessage(), $e->getParameters()));
                return $this->redirectToRoute('marketplace_cart');
            }

            return match ($result->status) {
                PaymentResult::REDIRECT => $this->redirect($result->redirectUrl),
                PaymentResult::REFUSED => $this->refused($cart, $result),
                default => $this->done($cart, $result),
            };
        }

        $pricing->reprice($cart);
        $this->unitOfWork->flush();

        return $this->page($cart, $methods, $pricing, $shipping, $billing, $consent, $statements);
    }

    /**
     * @param PaymentMethod[]        $methods
     * @param list<ConsentStatement> $statements
     * @param Request|null           $refused    what was posted and is given back, something wrong or missing in it
     */
    private function page(Order $cart, array $methods, Pricing $pricing, Shipping $shipping, Billing $billing, ?FormInterface $consent, array $statements, ?Request $refused = null): Response
    {
        $options = $shipping->optionsFor($cart);
        $needsShipping = $shipping->needsShipping($cart);

        return $this->render('@Marketplace/client/checkout.html.twig', [
            'order' => $cart,
            'methods' => $methods,
            'needs_shipping' => $needsShipping,
            'shipping_options' => $options,
            'delivery_totals' => $needsShipping && [] !== $methods ? $this->deliveryTotals($cart, $options, $pricing) : [],
            'address' => $shipping->addressOf($cart),
            'needs_billing' => $billing->isAsked($cart),
            'billing' => $refused?->request->has('billing') ? Billing::typed($refused->request->all('billing')) : $billing->addressOf($cart),
            'consent' => $consent?->createView(),
            'consent_statements' => $statements,
        ], new Response(null, $refused ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * What the order comes to with each way to deliver it: the order itself, priced with that one as paying does, then
     * given back the one it has. The page needs no script to say the total of the one chosen.
     *
     * @param array<array{method: ShippingMethod, charge: int}> $options
     *
     * @return array<int, string> the lines under the articles, by the method's id
     */
    private function deliveryTotals(Order $cart, array $options, Pricing $pricing): array
    {
        [$method, $charge] = [$cart->getShippingMethod(), $cart->getShippingCharge()];
        $totals = [];
        try {
            foreach ($options as $option) {
                $cart->setShippingMethod($option['method'])->setShippingCharge($option['charge']);
                $pricing->reprice($cart);
                $totals[(int) $option['method']->getId()] = $this->renderView('@Marketplace/client/_totals.html.twig', ['order' => $cart, 'part' => 'totals']);
            }
        } finally {
            $cart->setShippingMethod($method)->setShippingCharge($charge);
            $pricing->reprice($cart);
        }

        return $totals;
    }

    /** @param list<ConsentStatement> $statements */
    private function consentForm(array $statements, string $version): FormInterface
    {
        return $this->container->get('form.factory')->createNamed('consent', CheckoutConsentType::class, null, ['statements' => $statements, 'version' => $version]);
    }

    private function done(Order $order, PaymentResult $result): Response
    {
        $this->addFlash('success', $this->translator->trans($result->isPaid() ? '@marketplace.checkout.paid' : '@marketplace.checkout.pending', ['{reference}' => (string) $order->getReference()]));

        return $this->redirectToRoute('marketplace_order', ['reference' => $order->getReference()]);
    }

    private function refused(Order $order, PaymentResult $result): Response
    {
        $this->addFlash('error', $this->translator->trans('@marketplace.'.($result->reason ?? 'checkout.error.refused'), $result->parameters));

        return $this->redirectToRoute('marketplace_checkout', ['order' => $order->getId()]);
    }

    /** @return array{0: Order, 1: OrderItem} */
    /** The buyer's files for a line of their cart - the artwork of a printed item (Service\Attachments). */
    #[Route('/panier/{order}/ligne/{item}/fichiers', name: 'marketplace_cart_files', methods: ['POST'], requirements: ['order' => '\d+', 'item' => '\d+'])]
    public function Files(Request $request, int $order, int $item, \Base\Marketplace\Service\Attachments $attachments): Response
    {
        $this->csrf($request, 'marketplace_cart');
        [$cart, $line] = $this->line($order, $item);

        try {
            $this->cart->assertMine($cart);
            $files = $request->files->all()['files'] ?? [];
            $stored = $attachments->attachToItem($line, \is_array($files) ? $files : [$files]);
            $this->unitOfWork->flush();
            if ($stored) {
                $this->addFlash('success', $this->translator->trans('@marketplace.attachment.added', ['{count}' => \count($stored)]));
            }
        } catch (CartException $e) {
            $this->addFlash('error', $this->translator->trans('@marketplace.'.$e->getMessage(), $e->getParameters()));
        }

        return $this->redirectToRoute('marketplace_cart');
    }

    private function line(int $order, int $item): array
    {
        $cart = UnitOfWorks::repositories($this->unitOfWork)->of(Order::class)->find($order);
        $line = UnitOfWorks::repositories($this->unitOfWork)->of(OrderItem::class)->find($item);
        if (!$cart instanceof Order || !$line instanceof OrderItem || $line->getOrder() !== $cart) {
            throw $this->createNotFoundException('Unknown cart line.');
        }

        return [$cart, $line];
    }

    private function csrf(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid token.');
        }
    }
}
