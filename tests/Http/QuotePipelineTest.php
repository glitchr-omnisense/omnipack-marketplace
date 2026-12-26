<?php

namespace Tests\Base\Marketplace\Http;

use Base\Admin\Router\AdminRouteRegistry;
use Base\Marketplace\Controller\Admin\Crud\QuoteCrudController;
use Base\Marketplace\Controller\Admin\QuotePipelineController;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Symfony\Component\HttpFoundation\Request;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/** The quotes by status: each card opens its quote's form, the application's own screen where it has one. */
final class QuotePipelineTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInToTheBackOffice();
    }

    /** The harness has the routes of the CRUDs and of the shop: this page is asked by its controller. */
    private function pipeline(): string
    {
        $request = Request::create('/admin/quotes', 'GET', [], $this->cookies);
        $request->attributes->add(['_controller' => QuotePipelineController::class.'::index', '_route' => 'admin_crud_quotes_index', '_nest' => true]);
        $response = self::$kernel->handle($request);
        self::assertSame(200, $response->getStatusCode(), $this->said($response));

        return (string) $response->getContent();
    }

    public function testACardOpensItsQuotesForm(): void
    {
        $quote = $this->sentQuote(new QuoteLine($this->goods(), 1, 1900));

        self::assertStringContainsString('/admin/quotes/'.$quote->getId().'/edit', $this->pipeline());
    }

    public function testAnApplicationsOwnQuoteScreenIsTheOneOpened(): void
    {
        $quote = $this->sentQuote(new QuoteLine($this->goods(), 1, 1900));
        // As once an application's class extends the bundle's: it is the one registered, the bundle's no longer.
        \Closure::bind(function (string $own): void {
            $this->controllers = array_combine(array_map(static fn (string $crud) => QuoteCrudController::class === $crud ? $own : $crud, array_keys($this->controllers)), $this->controllers);
            $this->byEntity = null;
        }, AdminRouteRegistry::current(), AdminRouteRegistry::class)((new class() extends QuoteCrudController {})::class);

        self::assertStringContainsString('/admin/quotes/'.$quote->getId().'/edit', $this->pipeline());
    }
}
