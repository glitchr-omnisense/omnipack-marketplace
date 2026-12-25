<?php

namespace Tests\Base\Marketplace\Http;

use Base\Marketplace\Entity\Product\Option;
use Base\Marketplace\Entity\Product\OptionGroup;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/** The screens where a product is chosen open on a site that wrote no template of its own for a product in a list. */
final class ProductChoiceTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;

    public function testAQuoteAndAGroupOfOptionsWithAProductOpen(): void
    {
        $this->signInToTheBackOffice();
        $product = $this->goods('mug', 1900);
        $group = (new OptionGroup())->setProduct($product)->setLabel('Extras')->addOption(new Option('Engraving', 150));
        $this->entityManager->persist($group);
        $this->entityManager->flush();
        $quote = $this->sentQuote(new QuoteLine($product, 2, 1900));
        $title = $product->getTitle();

        foreach (['/admin/quotes/'.$quote->getId().'/edit', '/admin/option-groups/'.$group->getId().'/edit'] as $path) {
            $page = $this->open($path);
            self::assertSame(200, $page->getStatusCode(), $path.' '.$this->said($page));
            self::assertStringContainsString($title, (string) $page->getContent(), $path);
        }
    }
}
