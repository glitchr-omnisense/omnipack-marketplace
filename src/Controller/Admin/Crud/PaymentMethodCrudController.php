<?php

namespace Base\Marketplace\Controller\Admin\Crud;

use Base\Marketplace\Controller\Admin\AbstractMarketplaceCrudController;
use Base\Field\IdField;
use Base\Field\SelectField;
use Base\Field\SlugField;
use Base\Field\TextField;
use Base\Marketplace\Entity\Order\Method\PaymentMethod;
use Base\Marketplace\Entity\Sales\Fee;
use Base\Entity\Layout\Attribute\Adapter\Common\AbstractRuleAdapter;
use Base\Entity\Layout\Attribute\Adapter\Common\AbstractScopeAdapter;
use Base\Field\AttributeField;
use Base\Field\ImageField;
use Base\Marketplace\Payment\PaymentGatewayRegistry;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admin CRUD for the payment methods offered at checkout. The gateway is the
 * name() of a service tagged marketplace.payment_gateway ("manual" ships with the
 * bundle; an application adds its own).
 */
class PaymentMethodCrudController extends AbstractMarketplaceCrudController
{
    private ?TranslatorInterface $translator = null;

    #[Required]
    public function setTranslator(?TranslatorInterface $translator = null): void
    {
        $this->translator = $translator;
    }

    public function __construct(private readonly PaymentGatewayRegistry $gateways)
    {
    }

    public static function getEntityFqcn(): string
    {
        return PaymentMethod::class;
    }

    public static function getPreferredIcon(): ?string
    {
        return 'fa-solid fa-credit-card';
    }

    /** A method orders were paid with stays: they point to it. */
    public function isDeletable(object $entity): bool
    {
        return 0 === \count($entity->getOrders());
    }

    /** Whether its gateway is installed, and how many of its settings are filled (marketplace.gateways.<slug>). */
    public function configureRecordNote(object $entity): ?string
    {
        $settings = \count(array_filter($entity->getGatewayParameters()));

        return $this->translator?->trans('@marketplace.admin.payment.'.(null !== $this->gateways->for($entity) ? 'installed' : 'missing'), [
            'gateway' => $entity->getGatewayFactory(), 'count' => $settings, 'slug' => str_replace('-', '_', (string) $entity->getSlug()),
        ]);
    }

    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')->onlyOnIndex();
        yield TextField::new('label', '@marketplace.admin.field.label')->setColumns(6);
        yield SlugField::new('slug', '@marketplace.admin.field.slug')->setTargetFieldName('label')->setColumns(6)->hideOnIndex();
        yield TextField::new('gatewayFactory', '@marketplace.admin.field.gateway')->setColumns(6);
        // One of the shop's fees (Sales\Fee), not an amount.
        yield SelectField::new('refundFee', '@marketplace.admin.price.refund_fee')->setClass(Fee::class)->setRequired(false)->setColumns(3)->hideOnIndex();
        yield ImageField::new('thumbnail', '@marketplace.admin.field.thumbnail')->setRequired(false)->setColumns(3)->hideOnIndex();
        yield AttributeField::new('scopes', '@marketplace.admin.field.scopes')->setFilter(AbstractScopeAdapter::class)->hideOnIndex();
        yield AttributeField::new('rules', '@marketplace.admin.field.rules')->setFilter(AbstractRuleAdapter::class)->hideOnIndex();
    }
}
