<?php

namespace Tests\Base\Marketplace\Http;

use Base\Marketplace\Entity\Order\Method\PaymentMethod;
use Base\Marketplace\Entity\Product;
use Base\Marketplace\Entity\Product\Option;
use Base\Marketplace\Entity\Product\OptionGroup;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Marketplace\Entity\Sales\Fee;
use Base\Marketplace\Form\PriceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/** The amounts of the back office: typed as they are read (19,90), stored in cents as before. */
final class PriceFieldTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInToTheBackOffice();
    }

    private function price(Product $product): int
    {
        $this->entityManager->clear();

        return $this->entityManager->find(Product::class, $product->getId())->getUnitPrice();
    }

    public function testAPriceIsTypedAndReadInEuros(): void
    {
        $product = $this->goods('mug', 1990);
        $path = '/admin/products/'.$product->getSlug().'/edit';

        [$html, $fields] = $this->form($path);
        self::assertMatchesRegularExpression('/^19[.,]90$/', $fields['unitPrice']);
        self::assertStringContainsString('(€)', strip_tags(explode('name="crud_form[unitPrice]"', $html)[0]), 'its label says the currency');
        self::assertStringNotContainsStringIgnoringCase('cents', strip_tags((string) preg_replace('~<(style|script)\b.*?</\1>~s', '', $html)));

        // Sent back untouched, the price stays to the cent.
        self::assertSame(302, $this->send([], $path)->getStatusCode());
        self::assertSame(1990, $this->price($product));

        foreach (['24,50' => 2450, '24.5' => 2450, '25' => 2500, '1 234,56 €' => 123456, "1\u{202F}234" => 123400, '1.234,50' => 123450, '1,234.50' => 123450, '0,07' => 7, '1138,29' => 113829] as $typed => $cents) {
            $response = $this->send(['unitPrice' => (string) $typed], $path);
            self::assertSame(302, $response->getStatusCode(), $typed.': '.$this->said($response));
            self::assertSame($cents, $this->price($product), $typed);
        }

        // The list reads it as the shop does.
        $list = html_entity_decode(strip_tags((string) $this->open('/admin/products')->getContent()));
        self::assertMatchesRegularExpression('/1[,\s\x{202F}\x{00A0}]?138[.,]29/u', $list);
        self::assertStringNotContainsString('113829', $list);
    }

    public function testWhatIsNoAmountIsRefusedOnItsFieldAndNothingChanges(): void
    {
        $product = $this->goods('mug', 1990);
        $path = '/admin/products/'.$product->getSlug().'/edit';

        foreach (['24,505', 'vingt', '19,90,00', '1.900'] as $typed) {
            $response = $this->send(['unitPrice' => $typed], $path);
            self::assertSame(422, $response->getStatusCode(), $typed.': '.$this->said($response));
            $errors = $this->errors($response);
            self::assertSame(['unitPrice'], array_keys($errors), $typed);
            self::assertStringNotContainsString('@marketplace', implode(' ', $errors['unitPrice']));
            self::assertSame(1990, $this->price($product));
        }
    }

    public function testACurrencyWithoutCentsIsTypedInUnits(): void
    {
        $product = $this->goods('mug', 1990);
        $path = '/admin/products/'.$product->getSlug().'/edit';
        $fields = $this->form($path)[1];
        $yen = \is_array($fields['currency']) ? ['choice' => 'JPY'] : 'JPY';

        // The currency said in the same form is the one the price is read in.
        $response = $this->send(['currency' => $yen, 'unitPrice' => '1500'], $path);
        self::assertSame(302, $response->getStatusCode(), $this->said($response));
        self::assertSame(1500, $this->price($product));
        self::assertSame('1500', $this->form($path)[1]['unitPrice']);
    }

    public function testAMadeUpCurrencyIsTypedInUnits(): void
    {
        $product = $this->goods('hat', 40)->setCurrency('COINS');
        $form = self::getContainer()->get('form.factory')->createNamedBuilder('hat', \Symfony\Component\Form\Extension\Core\Type\FormType::class, $product, ['data_class' => Product::class, 'csrf_protection' => false])
            ->add('unitPrice', PriceType::class, ['label' => 'Price'])->add('title', TextType::class)->getForm();

        self::assertSame('40', $form->get('unitPrice')->getViewData());
        self::assertSame('Price (COINS)', $form->createView()['unitPrice']->vars['label']);
        $form->submit(['unitPrice' => '45', 'title' => 'Hat']);
        self::assertSame(45, $product->getUnitPrice());
    }

    public function testAQuotesLineAndAnOptionAreTypedInEuros(): void
    {
        $group = (new OptionGroup())->setProduct($this->goods('dish', 1200))->setLabel('Extras');
        $group->addOption(new Option('Egg', 150));
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        $quote = $this->sentQuote(new QuoteLine(null, 1, 84556, 1, 'Pose'));
        $path = '/admin/quotes/'.$quote->getId().'/edit';
        $lines = $this->form($path)[1]['lines'];
        self::assertMatchesRegularExpression('/^845[.,]56$/', $lines[0]['lotPrice']);
        $lines[0]['lotPrice'] = '912,30';
        $response = $this->send(['lines' => $lines], $path);
        self::assertSame(302, $response->getStatusCode(), $this->said($response));
        $this->entityManager->clear();
        self::assertSame(91230, $this->entityManager->find(Quote::class, $quote->getId())->getTotal());
        self::assertMatchesRegularExpression('/912[.,]30/', strip_tags((string) $this->open('/admin/quotes')->getContent()));

        $options = $this->form('/admin/option-groups/'.$group->getId().'/edit')[1]['options'];
        self::assertMatchesRegularExpression('/^1[.,]50$/', $options[0]['price']);
    }

    public function testAPaymentMethodsRefundFeeIsOneOfTheFees(): void
    {
        $method = (new PaymentMethod())->setLabel('Card')->setSlug('card-'.bin2hex(random_bytes(3)))->setGatewayFactory('manual');
        $fee = (new Fee())->setLabel('Refund');
        $this->entityManager->persist($fee);
        $this->entityManager->persist($method->setRefundFee($fee));
        $this->entityManager->flush();

        $response = $this->send([], '/admin/payment-methods/'.$method->getSlug().'/edit');

        self::assertSame(302, $response->getStatusCode(), $this->said($response));
        $this->entityManager->clear();
        $method = $this->entityManager->find(PaymentMethod::class, $method->getId());
        self::assertSame($fee->getId(), $method->getRefundFee()?->getId());

        // Gone with the test: others need a shop without a payment method.
        $this->entityManager->remove($method);
        $this->entityManager->flush();
    }
}
