<?php

namespace Base\Marketplace\Controller\Admin\Crud;

use Base\Marketplace\Controller\Admin\AbstractMarketplaceCrudController;
use Base\Field\CurrencyField;
use Base\Field\IdField;
use Base\Field\IntegerField;
use Base\Field\SelectField;
use Base\Field\SlugField;
use Base\Field\TextField;
use Base\Marketplace\Entity\Order\Method\ShippingMethod;
use Base\Marketplace\Enum\ShippingRate;
use Base\Marketplace\Form\PriceType;
use Base\Entity\Layout\Attribute\Adapter\Common\AbstractRuleAdapter;
use Base\Entity\Layout\Attribute\Adapter\Common\AbstractScopeAdapter;
use Base\Field\AttributeField;
use Base\Field\ImageField;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Shipping methods offered at checkout for physical goods. Rate type
 * RATE_FLAT costs the unit price once, RATE_PRIORITY per shipping unit;
 * the tracking URL may hold {number}.
 */
class ShippingMethodCrudController extends AbstractMarketplaceCrudController
{
    private ?TranslatorInterface $translator = null;

    #[Required]
    public function setTranslator(?TranslatorInterface $translator = null): void
    {
        $this->translator = $translator;
    }

    public static function getEntityFqcn(): string
    {
        return ShippingMethod::class;
    }

    public static function getPreferredIcon(): ?string
    {
        return 'fa-solid fa-truck';
    }

    /** A method orders were shipped with stays: they point to it. */
    public function isDeletable(object $entity): bool
    {
        return 0 === \count($entity->getOrders());
    }

    /** The carrier behind it and how many of its settings are filled (omnibus.<slug>). */
    public function configureRecordNote(object $entity): ?string
    {
        $settings = \count(array_filter($entity->getGatewayParameters()));

        return $this->translator?->trans('@marketplace.admin.shipping.'.($entity->getGatewayName() ? 'carrier' : 'no_carrier'), [
            'carrier' => $entity->getGatewayName(), 'count' => $settings, 'slug' => str_replace('-', '_', (string) $entity->getSlug()),
        ]);
    }

    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')->onlyOnIndex();
        yield TextField::new('label', '@marketplace.admin.field.label')->setColumns(6);
        yield SlugField::new('slug', '@marketplace.admin.field.slug')->setTargetFieldName('label')->setColumns(6)->hideOnIndex();
        yield SelectField::new('typeRate', '@marketplace.admin.field.type_rate')->setColumns(3)->setChoices([
            '@enums.shipping_rate.rate_flat._singular' => ShippingRate::FLAT_RATE,
            '@enums.shipping_rate.rate_priority._singular' => ShippingRate::PRIORITY_RATE,
            '@enums.shipping_rate.rate_international._singular' => ShippingRate::INTERNATIONAL_RATE,
        ]);
        // Before the price, which is read in it when the form is sent.
        yield CurrencyField::new('currency', '@marketplace.admin.field.currency')->setColumns(2);
        yield PriceType::field('unitPrice', '@marketplace.admin.price.shipping')->setHelp('@marketplace.admin.price.shipping_help')->setColumns(3);
        yield IntegerField::new('deliveryTime', '@marketplace.admin.field.delivery_time')->setHelp('@marketplace.admin.shipping.delivery_time_help')->setColumns(2);
        yield IntegerField::new('shippingDelay', '@marketplace.admin.field.shipping_delay')->setColumns(2)->hideOnIndex();
        yield TextField::new('trackingUrl', '@marketplace.admin.field.tracking_url')->setRequired(false)->hideOnIndex()->setHelp('https://www.laposte.fr/outils/suivre-vos-envois?code={number}');
        yield TextField::new('gatewayName', '@marketplace.admin.field.carrier')->setRequired(false)->setColumns(4)->hideOnIndex();
        yield ImageField::new('thumbnail', '@marketplace.admin.field.thumbnail')->setRequired(false)->setColumns(4)->hideOnIndex();
        yield AttributeField::new('scopes', '@marketplace.admin.field.scopes')->setFilter(AbstractScopeAdapter::class)->hideOnIndex();
        yield AttributeField::new('rules', '@marketplace.admin.field.rules')->setFilter(AbstractRuleAdapter::class)->hideOnIndex();
    }
}
