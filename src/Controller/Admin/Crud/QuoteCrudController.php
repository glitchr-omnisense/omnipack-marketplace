<?php

namespace Base\Marketplace\Controller\Admin\Crud;

use Base\Admin\Config\Action;
use Base\Admin\Config\Actions;
use Base\Admin\Config\Crud;
use Base\Database\Repository\Finder\Criterion;
use Base\Database\Repository\Finder\Group;
use Base\Database\Repository\Finder\Key;
use Base\Database\Repository\Finder\Parser;
use Base\Field\CollectionField;
use Base\Field\CountryField;
use Base\Field\DateField;
use Base\Field\DateTimeField;
use Base\Field\EmailField;
use Base\Field\IdField;
use Base\Field\IntegerField;
use Base\Field\SelectField;
use Base\Field\TextareaField;
use Base\Field\TextField;
use Base\Marketplace\Controller\Admin\AbstractMarketplaceCrudController;
use Base\Marketplace\Controller\Admin\BackOfficeZone;
use Base\Marketplace\Controller\Admin\OwnStoresTrait;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Marketplace\Entity\Store;
use Base\Marketplace\Enum\Incoterm;
use Base\Marketplace\Enum\QuoteStatus;
use Base\Marketplace\Enum\TradeDirection;
use Base\Marketplace\Form\PriceType;
use Base\Marketplace\Form\QuoteLineType;
use Base\Marketplace\Repository\QuoteRepository;
use Base\Marketplace\Security\MarketplaceVoter;
use Base\Marketplace\Service\QuoteSending;
use Base\Marketplace\Service\QuoteVat;
use Base\Marketplace\Service\QuoteWithdrawal;
use Base\Contract\UnitOfWork;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The quotes asked from the site: price the lines (a product of the
 * catalogue or a free line, by the lot), the terms (which way, the
 * Incoterm and its place, the country), a discount and a date, then
 * "Send" mails the client their link. The pipeline (QuotePipelineController)
 * shows them by status. Accepted, a quote is only read, or withdrawn with its
 * waiting order (Controller\Admin\Quote\Withdraw).
 */
class QuoteCrudController extends AbstractMarketplaceCrudController
{
    use OwnStoresTrait;

    private const SAVE_AND_SEND = 'saveAndSend';

    private TranslatorInterface $translator;
    private QuoteRepository $quotes;
    private QuoteSending $sending;
    private QuoteVat $vat;

    private ?\Base\Marketplace\Quote\Signature\QuoteSignatures $signatures = null;

    /** The quotes signed in the page: with omnisense/omnisign only (the service does not exist without it). */
    #[Required]
    public function setQuoteSignatures(?\Base\Marketplace\Quote\Signature\QuoteSignatures $signatures = null): void
    {
        $this->signatures = $signatures;
    }

    /** @internal */
    #[Required]
    public function setQuoteSending(QuoteSending $sending): void
    {
        $this->sending = $sending;
    }

    /** @internal */
    #[Required]
    public function setQuoteVat(QuoteVat $vat): void
    {
        $this->vat = $vat;
    }

    #[Required]
    public function setQuoteServices(TranslatorInterface $translator): void
    {
        $this->translator = $translator;
    }

    /** Prices: the shops' owners write quotes too (MARKETPLACE_PRICING). */
    protected function isPricing(): bool
    {
        return true;
    }

    /** Their stores' - and, of those that name none, the ones their lines or marketplace.quotes.store give them. */
    protected function ofStores(array $ids): Criterion|Group
    {
        $theirs = array_filter($this->quotes->findBy(['store' => Key::of(null)]), fn (Quote $quote) => $this->isGranted(MarketplaceVoter::PRICING, $quote));

        return Group::of(Parser::SEPARATOR_OR, Criterion::of('store', Key::of($ids)), ...($theirs ? [Criterion::of('id', array_values(array_map(static fn (Quote $quote) => $quote->getId(), $theirs)))] : []));
    }

    public static function getEntityFqcn(): string
    {
        return Quote::class;
    }

    public static function getPreferredIcon(): ?string
    {
        return 'fa-solid fa-file-signature';
    }

    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setDefaultSort(['createdAt' => 'DESC']);
    }

    public function configureActions(Actions $actions): Actions
    {
        $send = Action::new('send', '@marketplace.quote.admin.send', 'fa-solid fa-paper-plane')
            ->linkToCrudAction('send')
            ->displayIf(fn (Quote $quote) => $quote->getStatus()->isEditable());

        // On its form, a button of the form: what is typed there is saved, then sent (redirectAfterSubmit()). Posted on
        // its own it sent the quote as it was last saved, and the prices just typed were lost.
        $saveAndSend = Action::new(self::SAVE_AND_SEND, '@marketplace.quote.admin.save_and_send', 'fa-solid fa-paper-plane')
            ->setCssClass('btn btn-secondary action-save')
            ->setHtmlAttributes(['name' => 'submit_action', 'value' => self::SAVE_AND_SEND])
            ->renderAsButton()
            ->linkToCrudAction(Action::EDIT)
            ->displayIf(fn (Quote $quote) => $quote->getStatus()->isEditable());

        // Accepted: its order was made of its lines, the only change left is to undo both.
        $withdraw = Action::new('withdraw', '@marketplace.quote.admin.withdraw', 'fa-solid fa-ban')
            ->linkToCrudAction('withdraw')
            ->askConfirmation('@marketplace.quote.admin.withdraw_confirm')
            ->displayIf(fn (Quote $quote) => QuoteWithdrawal::isWithdrawable($quote));

        $actions = parent::configureActions($actions)
            ->add(Actions::PAGE_INDEX, $send)->add(Actions::PAGE_DETAIL, $send)->add(Actions::PAGE_EDIT, $saveAndSend)
            ->add(Actions::PAGE_INDEX, $withdraw)->add(Actions::PAGE_DETAIL, $withdraw)
            ->setPermission('withdraw', MarketplaceVoter::PRICING);
        foreach ([Actions::PAGE_INDEX, Actions::PAGE_DETAIL] as $page) {
            $actions->update($page, Action::EDIT, fn (Action $edit) => $edit->displayIf(fn (Quote $quote) => !QuoteWithdrawal::isLocked($quote)));
        }
        // Signed in the page (omnisense/omnisign, marketplace.quotes.signature): the signed quote and its evidence.
        if (null !== $this->signatures) {
            foreach (['document' => 'fa-solid fa-file-signature', 'preuve' => 'fa-solid fa-stamp'] as $kind => $icon) {
                $actions->add(Actions::PAGE_DETAIL, Action::new('signature_'.$kind, '@marketplace.quote.signature.'.('preuve' === $kind ? 'evidence' : 'download'), $icon)
                    ->linkToUrl(fn (Quote $quote) => $this->generateUrl('marketplace_quote_signature_file', ['token' => $quote->getToken(), 'kind' => $kind]))
                    ->displayIf(fn (Quote $quote) => (bool) $this->signatures->latest($quote)?->isCompleted()));
            }
        }

        return $actions;
    }

    /** Accepted, it is an agreement: read, never changed - not by a form left open while its client accepted either. */
    public function edit(Request $request, string $entityId): Response
    {
        $quote = $this->findEntity($entityId);
        if (!$quote instanceof Quote || !QuoteWithdrawal::isLocked($quote)) {
            return parent::edit($request, $entityId);
        }
        $this->denyAccessUnlessGrantedToRun($this->getCrudConfig(Crud::PAGE_EDIT, Action::EDIT));
        $this->denyAccessUnlessGrantedOn(Action::EDIT, $quote);
        $this->addFlash('warning', $this->translator->trans('@marketplace.quote.admin.locked', ['{reference}' => $quote->getReference()]));

        return $this->redirect($this->crudActionUrl(Action::DETAIL, $quote));
    }

    public function isDeletable(object $entity): bool
    {
        return parent::isDeletable($entity) && !($entity instanceof Quote && QuoteWithdrawal::isLocked($entity));
    }

    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')->onlyOnIndex();
        yield TextField::new('reference', '@marketplace.quote.reference')->setColumns(3)->setDisabled();
        yield TextField::new('title', '@marketplace.quote.title')->setColumns(9);
        // Accepted and paid come of the client's answer and of the money (EventListener\QuotePaidListener), not of this list.
        $status = $this->adminContext->getEntity() instanceof Quote ? $this->adminContext->getEntity()->getStatus() : null;
        $statuses = array_filter(QuoteStatus::pipeline(), static fn (QuoteStatus $s) => $s === $status || !\in_array($s, [QuoteStatus::ACCEPTED, QuoteStatus::PAID], true));
        yield TextField::new('status', '@marketplace.quote.status')->setColumns(3)
            ->setFormType(EnumType::class)->setFormTypeOptions(['class' => QuoteStatus::class, 'choices' => array_values($statuses), 'choice_label' => fn (QuoteStatus $s) => '@marketplace.quote.state.'.$s->value])
            ->setHelp('@marketplace.quote.status_help')
            ->formatValue(fn ($value) => $value instanceof QuoteStatus ? $this->translator->trans('@marketplace.quote.state.'.$value->value) : $value);
        yield TextField::new('contactName', '@marketplace.quote.contact')->setColumns(3);
        yield EmailField::new('email', '@marketplace.admin.field.email')->setColumns(3);
        yield TextField::new('phone', '@marketplace.quote.form.phone')->setColumns(3)->hideOnIndex()->setRequired(false);
        yield TextField::new('companyName', '@marketplace.quote.company')->setRequired(false)->setColumns(3);
        yield TextField::new('siret', 'SIRET')->setRequired(false)->setColumns(3)->hideOnIndex();
        yield TextField::new('vatNumber', '@marketplace.quote.vat')->setRequired(false)->setColumns(3)->hideOnIndex();
        yield TextField::new('companyBadge', '@marketplace.quote.register')->setColumns(6)->setDisabled()->hideOnForm()->hideOnIndex();
        yield TextField::new('direction', '@marketplace.quote.form.direction')->setColumns(3)->hideOnIndex()
            ->setFormType(EnumType::class)->setFormTypeOptions(['class' => TradeDirection::class, 'required' => false, 'placeholder' => '—', 'choice_label' => fn (TradeDirection $d) => '@marketplace.quote.direction.'.$d->value])
            ->formatValue(fn ($value) => $value instanceof TradeDirection ? $value->value : $value);
        yield TextField::new('incoterm', 'Incoterm')->setColumns(2)
            ->setFormType(EnumType::class)->setFormTypeOptions(['class' => Incoterm::class, 'required' => false, 'placeholder' => '—'])
            ->formatValue(fn ($value) => $value instanceof Incoterm ? $value->value : $value);
        yield TextField::new('place', '@marketplace.quote.form.place')->setRequired(false)->setColumns(3)->hideOnIndex();
        yield CountryField::new('country', '@marketplace.quote.form.country')->setRequired(false)->setColumns(2);
        yield TextField::new('volume', '@marketplace.quote.form.volume')->setRequired(false)->setColumns(4)->hideOnIndex();
        yield DateField::new('targetDate', '@marketplace.quote.form.target_date')->setRequired(false)->setColumns(3)->hideOnIndex();
        yield TextareaField::new('deliveryAddress', '@marketplace.quote.form.delivery')->setRequired(false)->hideOnIndex()->setTemplatePath('@Marketplace/admin/field/lines.html.twig');
        yield SelectField::new('store', '@marketplace.quote.store')->setClass(Store::class)->setRequired(false)->setColumns(4)->hideOnIndex()
            // As it will be kept, its lines included: a quote given to somebody else's store would be theirs.
            ->setFormTypeOption('constraints', [new Callback(function (mixed $store, ExecutionContextInterface $context): void {
                $quote = $context->getRoot() instanceof FormInterface ? $context->getRoot()->getData() : null;
                if ($quote instanceof Quote && null !== $this->ownStoreIds() && !$this->isGranted(MarketplaceVoter::PRICING, $quote)) {
                    $context->addViolation('@marketplace.quote.error.store');
                }
            })]);
        yield DateField::new('validUntil', '@marketplace.quote.valid_until')->setRequired(false)->setColumns(3)->hideOnIndex();
        yield IntegerField::new('discountPercent', '@marketplace.quote.discount')->setColumns(2)->hideOnIndex();
        yield TextareaField::new('request', '@marketplace.quote.request')->setRequired(false)->hideOnIndex()->setHelp('@marketplace.quote.request_help')->setTemplatePath('@Marketplace/admin/field/lines.html.twig');
        // What came with the request: downloads, kept out of the public directory.
        yield TextField::new('attachments', '@marketplace.quote.attachments')->hideOnForm()->hideOnIndex()
            ->setTemplatePath('@Marketplace/admin/field/attachments.html.twig');
        yield TextareaField::new('message', '@marketplace.quote.message')->setRequired(false)->hideOnIndex()->setHelp('@marketplace.quote.message_help')->setTemplatePath('@Marketplace/admin/field/lines.html.twig');
        yield CollectionField::new('lines', '@marketplace.quote.lines')->setHelp(Crud::PAGE_EDIT === $pageName ? $this->vatHelp() : '')->setEntryType(QuoteLineType::class)->allowAdd()->allowDelete()->onlyOnForms()
            // A line added starts as a QuoteLine does, one unit sold by one: its fields came empty, and required.
            // Refused, the form comes back with its lines unfolded: folded, they hid why.
            ->setFormTypeOptions(['by_reference' => false, 'allow_object' => true, 'prototype_data' => new QuoteLine(), 'entry_collapsed' => !$this->container->get('request_stack')?->getCurrentRequest()?->isMethod('POST')]);
        yield TextField::new('lines', '@marketplace.quote.lines')->onlyOnDetail()->setTemplatePath('@Marketplace/admin/field/quote_lines.html.twig')
            ->formatValue(fn ($value, Quote $quote) => ['vat' => $this->vat->of($quote), 'untaxed' => $this->vat->untaxed($quote)]);
        yield PriceType::field('total', '@marketplace.quote.total_ht')->onlyOnIndex();
        yield DateTimeField::new('createdAt', '@marketplace.admin.field.created_at')->onlyOnIndex()->formatValue(BackOfficeZone::show(...));
    }

    /** The lines without VAT are said when the quote is written, before it is sent. */
    protected function renderCrud(string $template, array $parameters): Response
    {
        if ('@Admin/crud/edit.html.twig' === $template && ($parameters['entity'] ?? null) instanceof Quote && $untaxed = $this->vat->untaxed($parameters['entity'])) {
            $this->addFlash('warning', $this->translator->trans('@marketplace.quote.line.untaxed', ['{lines}' => htmlspecialchars(implode(', ', $untaxed), \ENT_NOQUOTES)]));
        }

        return parent::renderCrud($template, $parameters);
    }

    /** What VAT the lines will bear, as they were saved. */
    private function vatHelp(): string
    {
        $quote = $this->adminContext->getEntity();
        if (!$quote instanceof Quote || $quote->getLines()->isEmpty() || null === $vat = $this->vat->of($quote)) {
            return '';
        }
        $percent = new \NumberFormatter($this->translator->getLocale(), \NumberFormatter::PERCENT);
        $percent->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 2);
        $lines = array_map(static fn (QuoteLine $line, float $rate) => $line.' '.$percent->format($rate), array_values($quote->getLines()->toArray()), $vat['rates']);

        return $this->translator->trans('@marketplace.quote.line.vat_saved', ['{lines}' => implode(', ', $lines)]);
    }

    public function createEntity(string $entityFqcn): object
    {
        $quote = (new Quote())->setStatus(QuoteStatus::DRAFT);
        // The owner of one store among several writes for it: left without one, the quote would not be theirs.
        if (null !== ($ids = $this->ownStoreIds()) && 1 === \count($ids)) {
            $quote->setStore($this->repositories->of(Store::class)->find($ids[0]));
        }

        return $quote;
    }

    #[Required]
    public function setQuotes(QuoteRepository $quotes): void
    {
        $this->quotes = $quotes;
    }

    /** Saved, and sent where that is the button pressed: back to the list, where its row says so. */
    protected function redirectAfterSubmit(Request $request, object $entity): Response
    {
        if ($entity instanceof Quote && self::SAVE_AND_SEND === $request->request->getString('submit_action')) {
            $this->addFlash(...$this->sending->send($entity));
        }

        return parent::redirectAfterSubmit($request, $entity);
    }

    /** Numbered when saved, not when the form opens: two forms open took the same number. */
    public function persistRecord(UnitOfWork $unitOfWork, object $entity): void
    {
        if ($entity instanceof Quote) {
            $this->quotes->saveNumbered($entity);

            return;
        }
        parent::persistRecord($unitOfWork, $entity);
    }
}
