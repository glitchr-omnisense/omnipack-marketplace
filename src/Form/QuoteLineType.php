<?php

namespace Base\Marketplace\Form;

use Base\Marketplace\Entity\Product;
use Base\Marketplace\Entity\Quote\AbstractQuote;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Field\Type\SelectType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * One line of a quote in the back office: a product or a free label, lots, units per lot, the price of a lot (typed as
 * it is read, kept in cents). Left empty beside a product, its label and its price are the catalogue's; a free line
 * needs its price, 0 when it is given away.
 */
class QuoteLineType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // Read without opening a help, in the two fields their product fills once saved.
        $empty = ['placeholder' => '@marketplace.quote.line.from_product'];
        $builder
            ->add('product', SelectType::class, ['class' => Product::class, 'label' => '@marketplace.quote.line.product', 'required' => false, 'placeholder' => '@marketplace.quote.line.free', 'help' => '@marketplace.quote.line.product_help'])
            ->add('label', TextType::class, ['label' => '@marketplace.quote.line.label', 'required' => false, 'help' => '@marketplace.quote.line.label_help', 'attr' => $empty])
            ->add('quantity', IntegerType::class, ['label' => '@marketplace.quote.line.quantity', 'attr' => ['min' => 1]])
            ->add('lotSize', IntegerType::class, ['label' => '@marketplace.quote.line.lot_size', 'attr' => ['min' => 1]])
            ->add('lotPrice', PriceType::class, [
                'label' => '@marketplace.quote.line.price',
                'help' => '@marketplace.quote.line.lot_price_help',
                'attr' => $empty + ['inputmode' => 'decimal', 'autocomplete' => 'off'], // PriceType's own
                'required' => false,
                // A line just added has no price yet: an empty field, not "0,00".
                'getter' => static fn (QuoteLine $line): ?int => null === $line->getId() && 0 === $line->getLotPrice() ? null : $line->getLotPrice(),
                'setter' => static function (QuoteLine $line, ?int $price): void {
                    $line->setLotPrice($price ?? 0);
                },
                'constraints' => [new Callback(static function (mixed $price, ExecutionContextInterface $context): void {
                    $field = $context->getObject();
                    if (null === $price && $field instanceof FormInterface && null === self::cataloguePrice($field->getParent())) {
                        $context->addViolation('@marketplace.quote.line.price_missing');
                    }
                })],
            ])
            ->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event): void {
                $line = $event->getData();
                if (!$line instanceof QuoteLine || null === $line->getProduct()) {
                    return;
                }
                if ('' === trim($line->getLabel())) {
                    $line->setLabel((string) $line->getProduct());
                }
                $price = $event->getForm()->get('lotPrice');
                if ($price->isSynchronized() && null === $price->getData() && null !== $catalogue = self::cataloguePrice($event->getForm())) {
                    $line->setLotPrice($catalogue);
                }
            });
    }

    /** What the product chosen on this line costs, by as many as the line sells it: none without a product, a price on it, or in another currency than the quote's. */
    private static function cataloguePrice(FormInterface $form): ?int
    {
        $line = $form->getData();
        $product = $line instanceof QuoteLine ? $line->getProduct() : null;
        $quote = $form->getRoot()->getData();
        if (null === $product || !$product->getUnitPrice() || $quote instanceof AbstractQuote && $quote->getCurrency() !== $product->getCurrency()) {
            return null;
        }

        return $product->getUnitPrice() * $line->getLotSize();
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => QuoteLine::class,
            'empty_data' => fn () => new QuoteLine(),
            'translation_domain' => 'marketplace',
        ]);
    }
}
