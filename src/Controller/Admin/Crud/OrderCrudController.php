<?php

namespace Base\Marketplace\Controller\Admin\Crud;

use Base\Admin\Config\Action;
use Base\Admin\Config\Actions;
use Base\Admin\Config\Crud;
use Base\Marketplace\Controller\Admin\AbstractMarketplaceCrudController;
use Base\Marketplace\Controller\Admin\BackOfficeZone;
use Base\Marketplace\Controller\Admin\OwnStoresTrait;
use Base\Admin\Filter\Filters;
use Base\Field\AssociationField;
use Base\Field\DateTimeField;
use Base\Field\IdField;
use Base\Field\SelectField;
use Base\Field\TextField;
use Base\Marketplace\Entity\Invoice;
use Base\Marketplace\Entity\Order;
use Base\Marketplace\Form\PriceType;
use Base\Marketplace\Service\Invoices;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use Base\Admin\Filter\Filter;
use Base\Database\Repository\Finder\Criterion;
use Base\Database\Repository\Finder\Group;
use Base\Database\Repository\Finder\Key;
use Base\Database\Repository\Finder\Parser;
use Base\Marketplace\Enum\OrderState;
use Base\Marketplace\Invoice\UnissuedInvoices;

/**
 * Admin view of the orders: a list and a detail page. Their state moves
 * through the shop (cart, checkout, payment), so nothing here edits them.
 */
class OrderCrudController extends AbstractMarketplaceCrudController
{
    use OwnStoresTrait;

    private Invoices $invoices;
    private UnissuedInvoices $unissued;
    private ?TranslatorInterface $translator = null;

    #[Required]
    public function setInvoiceServices(Invoices $invoices, ?TranslatorInterface $translator = null): void
    {
        $this->invoices = $invoices;
        $this->translator = $translator;
    }

    /** @internal */
    #[Required]
    public function setUnissuedInvoices(UnissuedInvoices $unissued): void
    {
        $this->unissued = $unissued;
    }

    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator?->trans($key, $parameters) ?? $key;
    }

    /** @return array<string, string> label => state, as the shop's pages name them */
    private static function states(): array
    {
        $states = [];
        foreach (array_filter((new \ReflectionClass(OrderState::class))->getConstants(), 'is_string') as $state) {
            if (str_starts_with($state, 'ORDER_')) {
                $states['@marketplace.state.'.strtolower($state)] = $state;
            }
        }

        return $states;
    }

    protected function ofStores(array $ids): Criterion|Group
    {
        return Criterion::of('store', Key::of($ids));
    }

    public static function getEntityFqcn(): string
    {
        return Order::class;
    }

    public static function getPreferredIcon(): ?string
    {
        return 'fa-solid fa-receipt';
    }

    /**
     * Orders are born at checkout and move through it: the admin reads them.
     * Shipping, refunds and the like belong in dedicated actions, not in a
     * form over the order's columns.
     */
    public function configureActions(Actions $actions): Actions
    {
        // An order whose money came (Order::isPaid() says "placed", pending ones too) has its invoice issued here, once;
        // one that waits for a transfer, only by saying so.
        $issue = Action::new('issueInvoice', '@marketplace.invoice.admin.issue', 'fa-solid fa-file-invoice')
            ->linkToCrudAction('issueInvoice')
            ->displayIf(fn (Order $order) => null !== $order->getPaidAt() && null === $this->invoices->of($order));
        $unpaid = Action::new('issueInvoiceBeforePayment', '@marketplace.invoice.admin.issue_unpaid', 'fa-solid fa-file-invoice')
            ->linkToCrudAction('issueInvoiceBeforePayment')
            ->askConfirmation('@marketplace.invoice.admin.issue_unpaid_confirm')
            ->displayIf(fn (Order $order) => $order->isPaid() && null === $order->getPaidAt() && !$order->isCancelled() && null === $this->invoices->of($order));

        return parent::configureActions($actions)->disable(Action::NEW, Action::EDIT)
            ->add(Actions::PAGE_DETAIL, $issue)->add(Actions::PAGE_INDEX, $issue)
            ->add(Actions::PAGE_DETAIL, $unpaid)->add(Actions::PAGE_INDEX, $unpaid);
    }

    /** Above the orders: those paid whose invoice did not issue itself, and what the seller has to supply. */
    protected function renderCrud(string $template, array $parameters): Response
    {
        if ('@Admin/crud/index.html.twig' === $template && null !== $warning = $this->unissued->warning($this->ownStoreIds())) {
            $this->addFlash('danger', $warning); // stays until it is closed
        }

        return parent::renderCrud($template, $parameters);
    }

    /**
     * A disabled action only loses its button in base-bundle-admin; the
     * route itself still answers. Close both here.
     */
    public function new(Request $request): Response
    {
        throw $this->createNotFoundException('Orders are created at checkout.');
    }

    public function edit(Request $request, string $entityId): Response
    {
        throw $this->createNotFoundException('Orders are read-only here.');
    }

    public function configureRecordNote(object $entity): ?string
    {
        return $entity->getUpdatedAt() ? $this->trans('@marketplace.admin.order.updated_at', ['date' => BackOfficeZone::written($entity->getUpdatedAt())]) : null;
    }

    public function configureFilters(Filters $filters): Filters
    {
        // Carts and orders share the table: "cart" splits them (every
        // ORDER_CART* state is a cart, abandoned ones included). Said in the
        // core's finder language, which every persistence reads (matchWith();
        // OrderRepository reads it).
        $isCart = static fn (mixed $value): bool => '1' === $value || 'true' === $value || true === $value;

        return $filters
            ->add(Filter::new('cart', '@marketplace.admin.order.carts')->asBoolean()
                ->matchWith(static fn (mixed $value) => $isCart($value)
                    ? Criterion::of('state', OrderState::CART.'%', Parser::OPTION_PARTIAL)
                    : Criterion::of('state', OrderState::CART.'%', Parser::OPTION_NOT_EQUAL, Parser::OPTION_PARTIAL)))
            ->add('store')->add('state')->add('customer');
    }

    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')->onlyOnIndex();
        yield TextField::new('reference', '@marketplace.admin.field.reference')->setColumns(4)->setDisabled();
        yield AssociationField::new('store', '@marketplace.admin.field.store')->setColumns(4)->setDisabled();
        yield AssociationField::new('customer', '@marketplace.admin.field.customer')->setColumns(4)->setDisabled();
        yield SelectField::new('state', '@marketplace.admin.field.state')->setChoices(self::states())->setColumns(3)->hideOnForm();
        yield PriceType::field('netPrice', '@marketplace.admin.price.total')->setSortable(false)->onlyOnIndex();
        // Placed is not paid: whether the money came, and how much is awaited.
        yield TextField::new('payment', '@marketplace.admin.order.payment')->onlyOnDetail()->setTemplatePath('@Marketplace/admin/field/payment.html.twig');
        yield DateTimeField::new('createdAt', '@marketplace.admin.field.created_at')->setColumns(3)->setDisabled();
        yield AssociationField::new('paymentMethod', '@marketplace.admin.field.payment_method')->setColumns(3)->setDisabled()->onlyOnIndex();
        yield DateTimeField::new('paidAt', '@marketplace.admin.field.paid_at')->setColumns(3)->setDisabled()->hideOnDetail();
        yield TextField::new('quoteReference', '@marketplace.quote.pdf.title')->onlyOnDetail();
        yield TextField::new('items', '@marketplace.admin.order.lines')->onlyOnDetail()->setTemplatePath('@Marketplace/admin/field/order_lines.html.twig');
        // The buyers' files for its lines (the artwork of a printed item): downloads.
        yield TextField::new('attachments', '@marketplace.attachment.line')->onlyOnDetail()
            ->setTemplatePath('@Marketplace/admin/field/attachments.html.twig');
        yield TextField::new('billingAddress', '@marketplace.billing.address')->onlyOnDetail()->setTemplatePath('@Marketplace/admin/field/address.html.twig');
        yield TextField::new('shippingAddress', '@marketplace.shipping.address')->onlyOnDetail()->setTemplatePath('@Marketplace/admin/field/address.html.twig');
        yield AssociationField::new('shippingMethod', '@marketplace.admin.field.shipping_method')->setRequired(false)->setColumns(3)->hideOnIndex();
        yield AssociationField::new('shipments', '@marketplace.admin.field.shipments')->onlyOnDetail()->setTemplatePath('@Marketplace/admin/field/shipments.html.twig');
        yield AssociationField::new('region', '@marketplace.admin.field.region')->setColumns(3)->hideOnIndex();
        // Its invoices, each a link to its document and where it stands - on its gateway too (omnisense/omnibill):
        // "Facture F-2026-000041 · Envoyée · Déposée (afnor)".
        yield TextField::new('invoices', '@marketplace.invoice.admin.invoices')->onlyOnDetail()
            ->setTemplatePath('@Marketplace/admin/field/invoices.html.twig')
            ->formatValue(fn ($value, Order $order) => array_map(fn (Invoice $invoice) => [
                'invoice' => $invoice,
                'state' => implode(' · ', array_filter([$this->trans('@marketplace.invoice.admin.state.'.$invoice->getState()), $this->invoices->lifecycle($invoice), $this->invoices->guidance($invoice)])),
            ], $this->invoices->repository()->ofOrder($order)));
        if (Crud::PAGE_DETAIL === $pageName && ($order = $this->adminContext->getEntity()) instanceof Order && null !== $reason = $this->unissued->reason($order)) {
            yield TextField::new('invoiceRefused', '@marketplace.invoice.admin.no_invoice')->onlyOnDetail()->setCustomOption('maxLength', 1000)->formatValue(static fn () => $reason);
        }
    }
}
