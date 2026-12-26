<?php

namespace Base\Marketplace\Form;

use Base\Field\MoneyField;
use Base\Marketplace\Entity\Product\OptionGroup;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An amount typed as it is read - 19,90 - and kept as it is stored: an
 * integer in the currency's smallest unit (1990). The currency is the
 * record's own, or the one its form just said (its field goes first); one
 * without decimals (JPY), or made up (a game's coins), is typed in units.
 *
 * No price is negative, but for what is added to one ("negative": an option that takes 2 € off).
 *
 * omnibase's money field types cents (its script reads "19" as 0,19), counts
 * every currency by hundredths and refuses a made-up one: not used here.
 *
 * @internal
 */
final class PriceType extends AbstractType
{
    public function __construct(
        #[Autowire('%marketplace.default_currency%')] private readonly ?string $defaultCurrency = null,
        private readonly ?TranslatorInterface $translator = null,
    ) {
    }

    /** The field of a back-office screen: typed here, printed in its currency on the list and the detail page. */
    public static function field(string $property, string $label): MoneyField
    {
        return MoneyField::new($property, $label)->setFormType(self::class)->setTemplatePath('@Marketplace/admin/field/price.html.twig');
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $currency = null;
        $read = function (FormEvent $event) use (&$currency): void {
            $currency = $this->currency($event->getForm());
        };
        $builder->addEventListener(FormEvents::PRE_SET_DATA, $read)->addEventListener(FormEvents::PRE_SUBMIT, $read);
        $builder->addViewTransformer(new CallbackTransformer(
            static function (mixed $amount) use (&$currency): string {
                return self::written($amount, self::digits($currency));
            },
            static function (mixed $typed) use (&$currency, $options): ?int {
                $amount = self::read((string) $typed, self::digits($currency));
                if ($amount < 0 && !$options['negative']) {
                    throw new TransformationFailedException(sprintf('"%s" is negative.', $typed), 0, null, '@marketplace.admin.price_negative');
                }

                return $amount;
            },
        ));
    }

    /** The label says which currency is typed: "Price (€)". */
    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        $currency = $this->currency($form);
        $label = $view->vars['label'] ?? null;
        if (null === $currency || !\is_string($label) || '' === $label) {
            return;
        }
        $label = $this->translator?->trans($label, $view->vars['label_translation_parameters'] ?? [], $view->vars['translation_domain'] ?: null) ?? $label;
        $view->vars['label'] = sprintf('%s (%s)', $label, Currencies::exists($currency) ? Currencies::getSymbol($currency) : $currency);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'negative' => false,
            'invalid_message' => '@marketplace.admin.price_invalid',
            'attr' => ['inputmode' => 'decimal', 'autocomplete' => 'off'],
        ]);
        $resolver->setAllowedTypes('negative', 'bool');
    }

    public function getParent(): string
    {
        return TextType::class;
    }

    /** The first currency met going up: said by a field just submitted, or the record's. */
    private function currency(FormInterface $form): ?string
    {
        for ($up = $form->getParent(); null !== $up; $up = $up->getParent()) {
            foreach (['currency', 'currencyCode'] as $name) {
                if ($up->has($name) && $up->get($name)->isSubmitted() && \is_string($said = $up->get($name)->getData()) && '' !== $said) {
                    return $said;
                }
            }
            $record = $up->getData();
            // A product's options are priced in its currency.
            $record = $record instanceof OptionGroup ? $record->getProduct() : $record;
            if (\is_object($record) && method_exists($record, 'getCurrency') && null !== $currency = $record->getCurrency()) {
                return $currency;
            }
        }

        return $this->defaultCurrency;
    }

    private static function digits(?string $currency): int
    {
        if (null === $currency) {
            return 2;
        }

        return Currencies::exists($currency) ? Currencies::getFractionDigits($currency) : 0;
    }

    /** 1990 => "19,90", with the decimal mark of the language of the page. */
    private static function written(mixed $amount, int $digits): string
    {
        if (null === $amount || '' === $amount) {
            return '';
        }
        $mark = (new \NumberFormatter(\Locale::getDefault(), \NumberFormatter::DECIMAL))->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);

        return number_format((int) $amount / 10 ** $digits, $digits, $mark, '');
    }

    /**
     * "19,90", "19.9", "1 234,50 €", "١٩٫٩٠" => cents. More decimals than the currency has are refused, not rounded: a
     * lone mark is a decimal one, but where there are none ("1,200" yen).
     */
    private static function read(string $typed, int $digits): ?int
    {
        $asked = $typed;
        // The blanks, the thousands' marks nobody takes for another, the currency, and the marks of a right-to-left text.
        $typed = (string) preg_replace('/[\s\x{00A0}\x{202F}\'’٬\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]|\p{Sc}/u', '', $typed);
        if ('' === $typed) {
            return null;
        }
        // As Arabic and Persian write numbers, and as this field prints them there.
        $typed = strtr($typed, ['٫' => '.', '−' => '-'] + array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'), [...range(0, 9), ...range(0, 9)]));
        // Both marks: the first one groups the thousands (1.234,50 and 1,234.50).
        if (str_contains($typed, ',') && str_contains($typed, '.')) {
            $typed = str_replace(strrpos($typed, ',') > strrpos($typed, '.') ? '.' : ',', '', $typed);
        }
        if (0 === $digits && preg_match('/^(-?\d{1,3}(?:[.,]\d{3})+|-?\d+)(?:[.,]0{0,2})?$/', $typed, $whole)) {
            $typed = str_replace([',', '.'], '', $whole[1]);
        }
        if (!preg_match('/^(-?)(\d{1,12})(?:[.,](\d*))?$/', $typed, $match) || \strlen($match[3] ?? '') > $digits) {
            // An example in this currency, as this page writes it: "19,90", "1500".
            $example = self::written(0 === $digits ? 1500 : 199 * 10 ** ($digits - 1), $digits);
            throw new TransformationFailedException(sprintf('"%s" is not an amount.', $asked), 0, null, '@marketplace.admin.price_invalid', ['{example}' => $example]);
        }
        $amount = (int) ($match[2].str_pad($match[3] ?? '', $digits, '0'));

        return '-' === $match[1] ? -$amount : $amount;
    }
}
