<?php

namespace Tests\Base\Marketplace\Http;

use Base\Marketplace\Entity\Product;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\ShopFixtureTrait;

/** A product's pictures, added and taken away on its form in the back office, and shown in the shop. */
final class ProductPicturesTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use ShopFixtureTrait;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInToTheBackOffice();
        $this->product = $this->goods('panneau', 8990);
    }

    /** A file as a browser sends it. */
    private function file(string $name, string $content, string $type): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'picture');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, $type, null, true);
    }

    private function picture(string $name): UploadedFile
    {
        return $this->file($name, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), 'image/png');
    }

    /**
     * The product's form sent as printed, with these files and these boxes ticked.
     *
     * @param list<UploadedFile> $files
     * @param list<int>          $remove
     */
    private function save(array $files = [], array $remove = []): Response
    {
        $path = '/admin/products/'.$this->product->getSlug().'/edit';
        [, $fields] = $this->form($path);
        if ($remove) {
            $fields['images']['remove'] = array_map('strval', $remove);
        }
        $request = Request::create($path, 'POST', ['crud_form' => $fields], $this->cookies, $files ? ['crud_form' => ['images' => ['add' => $files]]] : [], ['HTTP_ORIGIN' => 'http://localhost']);

        return self::$kernel->handle($request);
    }

    /** @return list<int> its pictures, as the database has them */
    private function pictures(): array
    {
        $this->entityManager->clear();

        return array_values(array_map(static fn (Product\Image $image) => $image->getId(), $this->entityManager->find(Product::class, $this->product->getId())->getImages()->toArray()));
    }

    public function testPicturesAreAddedKeptAndTakenAway(): void
    {
        $response = $this->save([$this->picture('un.png'), $this->picture('deux.png')]);
        self::assertSame(302, $response->getStatusCode(), $this->said($response));
        $pictures = $this->pictures();
        self::assertCount(2, $pictures);

        // The form sent back untouched: the same two.
        self::assertSame(302, $this->save()->getStatusCode());
        self::assertSame($pictures, $this->pictures());

        self::assertSame(302, $this->save([$this->picture('trois.png')], [$pictures[0]])->getStatusCode());
        $after = $this->pictures();
        self::assertCount(2, $after);
        self::assertSame($pictures[1], $after[0], 'the next one is the main picture now');
    }

    public function testAFileThatIsNoPictureIsRefusedOnItsField(): void
    {
        $response = $this->save([$this->file('notice.txt', 'Un mode d’emploi.', 'text/plain')]);

        self::assertSame(422, $response->getStatusCode(), $this->said($response));
        self::assertSame([], $this->pictures());
    }

    /** What the shop's page prints is an address a browser can ask for, not the file's path on the server. */
    public function testTheShopShowsThePicture(): void
    {
        $public = self::getContainer()->getParameter('kernel.project_dir').'/public/uploads';
        if (!file_exists($public)) {
            @symlink('../var/storage/uploads', $public);
        }
        self::assertSame(302, $this->save([$this->picture('un.png')])->getStatusCode());

        $page = $this->open('/boutique/'.$this->store()->getSlug().'/'.$this->product->getSlug());

        self::assertSame(200, $page->getStatusCode(), $this->said($page));
        self::assertSame(1, preg_match('~<div class="marketplace-product-media">\s*<img src="([^"]+)"~', (string) $page->getContent(), $image), 'a picture');
        self::assertStringStartsWith('/images/', (string) parse_url($image[1], \PHP_URL_PATH));
        self::assertStringNotContainsString(self::getContainer()->getParameter('kernel.project_dir'), $image[1]);
        $picture = $this->ask((string) parse_url($image[1], \PHP_URL_PATH));
        self::assertSame(200, $picture->getStatusCode());
        self::assertStringStartsWith('image/', (string) $picture->headers->get('Content-Type'));
    }
}
