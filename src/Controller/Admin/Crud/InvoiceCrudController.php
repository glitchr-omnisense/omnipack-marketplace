<?php

namespace Base\Marketplace\Controller\Admin\Crud;

use Base\Admin\Config\Action;
use Base\Admin\Config\Actions;
use Base\Admin\Config\Crud;
use Base\Admin\Filter\Filters;
use Base\Field\DateTimeField;
use Base\Field\IdField;
use Base\Field\SelectField;
use Base\Field\TextField;
use Base\Marketplace\Controller\Admin\AbstractMarketplaceCrudController;
use Base\Marketplace\Controller\Admin\BackOfficeZone;
use Base\Marketplace\Controller\Admin\OwnStoresTrait;
use Base\Marketplace\Entity\Invoice;
use Base\Marketplace\Form\PriceType;
use Base\Marketplace\Invoice\UnissuedInvoices;
use Base\Marketplace\Service\Invoices;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The shop's invoices and credit notes: read, never edited - an issued
 * invoice does not change. Its actions: its PDF, sending it to its buyer,
 * marking it paid, cancelling it by a credit note. An order's invoice is
 * issued from the order (OrderCrudController's "Issue the invoice"), or by
 * itself when the order is paid (marketplace.invoice.auto_issue).
 *
 * With omnisense/omnibill, sending goes through its gateway: the screen shows
 * where the invoice stands there (its lifecycle status), and asks again. What
 * the platform cannot settle is left to a person, on the invoice's screen: a
 * deposit whose answer was lost on a gateway that cannot look it up (or whose
 * lookup answered nothing to rely on), a status declared whose answer was
 * lost - received by the platform, or absent and sent again.
 *
 * The actions are pages of their own beside it (Controller\Admin\Invoice\Send, Refresh, MarkPaid, Reissue,
 * Credit, ConfirmDeposit, ConfirmStatus); the buttons are here.
 */
class InvoiceCrudController extends AbstractMarketplaceCrudController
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

    /** Above the invoices: the orders paid whose own did not issue itself, and what the seller has to supply. */
    protected function renderCrud(string $template, array $parameters): Response
    {
        if ('@Admin/crud/index.html.twig' === $template && null !== $warning = $this->unissued->warning($this->ownStoreIds())) {
            $this->addFlash('danger', $warning); // stays until it is closed
        }

        return parent::renderCrud($template, $parameters);
    }

    public static function getEntityFqcn(): string
    {
        return Invoice::class;
    }

    public static function getPreferredIcon(): ?string
    {
        return 'fa-solid fa-file-invoice';
    }

    public function isDeletable(object $entity): bool
    {
        return false;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setDefaultSort(['id' => 'DESC']);
    }

    public function configureActions(Actions $actions): Actions
    {
        $pdf = Action::new('pdf', '@marketplace.invoice.admin.download', 'fa-solid fa-file-pdf')
            ->linkToUrl(fn (Invoice $invoice) => $this->generateUrl('marketplace_invoice', ['number' => $invoice->getNumber()]));
        $send = Action::new('send', '@marketplace.invoice.admin.send', 'fa-solid fa-paper-plane')
            ->linkToCrudAction('send')
            ->displayIf(fn (Invoice $invoice) => !$invoice->isCancelled() && (null !== ($invoice->getBuyer()['email'] ?? null) || $this->invoices->isEInvoice($invoice)));
        $paid = Action::new('markPaid', '@marketplace.invoice.admin.paid', 'fa-solid fa-check')
            ->linkToCrudAction('markPaid')
            ->displayIf(fn (Invoice $invoice) => !$invoice->isCreditNote() && !$invoice->isPaid() && !$invoice->isCancelled());
        $refresh = Action::new('refresh', '@marketplace.invoice.admin.refresh', 'fa-solid fa-arrows-rotate')
            ->linkToCrudAction('refresh')
            ->displayIf(fn (Invoice $invoice) => null !== $this->invoices->gateway() && null !== $this->invoices->lifecycle($invoice));
        // Rejected by the platform, refused by the buyer: corrected by a credit note and a new invoice, never edited.
        $reissue = Action::new('reissue', '@marketplace.invoice.admin.reissue', 'fa-solid fa-file-circle-exclamation')
            ->linkToCrudAction('reissue')
            ->askConfirmation('@marketplace.invoice.admin.reissue_confirm')
            ->displayIf(fn (Invoice $invoice) => !$invoice->isCreditNote() && !$invoice->isCancelled() && null !== $this->invoices->guidance($invoice) && \in_array($this->invoices->lifecycleStatus($invoice), ['rejected', 'refused'], true));
        $credit = Action::new('credit', '@marketplace.invoice.admin.credit', 'fa-solid fa-rotate-left')
            ->linkToCrudAction('credit')
            ->askConfirmation('@marketplace.invoice.admin.credit_confirm')
            ->displayIf(fn (Invoice $invoice) => !$invoice->isCreditNote() && !$invoice->isCancelled());

        $actions = parent::configureActions($actions)->disable(Action::NEW, Action::EDIT);
        foreach ([Actions::PAGE_INDEX, Actions::PAGE_DETAIL] as $page) {
            $actions->add($page, $pdf)->add($page, $send)->add($page, $refresh)->add($page, $paid)->add($page, $reissue)->add($page, $credit);
        }

        return $actions;
    }

    public function new(Request $request): Response
    {
        throw $this->createNotFoundException('An invoice is issued for an order.');
    }

    public function edit(Request $request, string $entityId): Response
    {
        throw $this->createNotFoundException('An issued invoice does not change: correct it with a credit note.');
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters->add('type')->add('state')->add('order');
    }

    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')->onlyOnIndex();
        yield TextField::new('number', '@marketplace.admin.field.number')->setColumns(3);
        yield SelectField::new('type', '@marketplace.admin.field.type')->setColumns(2)->setChoices(['@marketplace.invoice.invoice' => Invoice::TYPE_INVOICE, '@marketplace.invoice.credit_note' => Invoice::TYPE_CREDIT_NOTE]);
        yield PriceType::field('total', '@marketplace.admin.price.total')->setSortable(false);
        // With omnisense/omnibill, where it stands on the gateway it went through: "Envoyée · Encaissée (email)".
        yield TextField::new('state', '@marketplace.admin.field.state')->setColumns(2)
            ->formatValue(function (?string $state, Invoice $invoice): string {
                $label = $this->translator?->trans('@marketplace.invoice.admin.state.'.$state) ?? (string) $state;

                return null !== $this->invoices->gateway() && null !== ($lifecycle = $this->invoices->lifecycle($invoice)) ? $label.' · '.$lifecycle : $label;
            });
        yield TextField::new('orderReference', '@marketplace.admin.field.order_reference')->setRequired(false)->setColumns(3);
        yield DateTimeField::new('issuedAt', '@marketplace.admin.field.issued_at')->setColumns(2)->formatValue(BackOfficeZone::show(...));
        yield DateTimeField::new('sentAt', '@marketplace.admin.field.sent_at')->setRequired(false)->hideOnIndex()->formatValue(BackOfficeZone::show(...));
        yield DateTimeField::new('paidAt', '@marketplace.admin.field.paid_at')->setRequired(false)->hideOnIndex()->formatValue(BackOfficeZone::show(...));
        yield DateTimeField::new('cancelledAt', '@marketplace.admin.field.cancelled_at')->setRequired(false)->hideOnIndex()->formatValue(BackOfficeZone::show(...));
        // Where it stands on its gateway and what to do about it: a rejection's reasons, a status waiting to be declared,
        // and the answers a person gives about what the platform cannot settle (confirmDeposit(), confirmStatus()).
        yield TextField::new('lifecycle', '@marketplace.invoice.admin.lifecycle')->hideOnIndex()->hideOnForm()->renderAsHtml()
            ->formatValue(fn ($value, Invoice $invoice) => $this->renderView('@Marketplace/admin/invoice/_lifecycle.html.twig', [
                'invoice' => $invoice,
                'text' => implode(' — ', array_filter([$this->invoices->lifecycle($invoice), $this->invoices->guidance($invoice)])),
                'statuses' => $this->invoices->unknownStatuses($invoice),
                'awaits_confirmation' => $this->invoices->awaitsConfirmation($invoice),
                'controller' => static::class,
            ]));
    }
}
