<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Avatar\AvatarImageProcessor;
use Novora\UserCenterBundle\Avatar\AvatarImageResponse;
use Novora\UserCenterBundle\Avatar\AvatarPresenter;
use Novora\UserCenterBundle\Avatar\AvatarProviderInterface;
use Novora\UserCenterBundle\Avatar\LocalAvatarStore;
use Novora\UserCenterBundle\Directory\UserRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class LocalAvatarStoreTest extends TestCase
{
    private string $directory;
    private LocalAvatarStore $store;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/novora-avatar-'.bin2hex(random_bytes(12));
        $this->store = new LocalAvatarStore($this->directory, 'fixture-a', new AvatarImageProcessor());
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testNormalizedImageIsPrivateAndIndependentOfIdentityFormat(): void
    {
        $id = '../../opaque/account';
        self::assertNull($this->store->read($id));
        $this->store->replace($id, $this->image());
        $png = $this->store->read($id);
        self::assertNotNull($png);
        $info = getimagesizefromstring($png);
        self::assertSame(256, $info[0]);
        self::assertSame(256, $info[1]);
        self::assertSame(IMAGETYPE_PNG, $info[2]);
        self::assertCount(1, glob($this->directory.'/*.png'));
        $other = new LocalAvatarStore($this->directory, 'fixture-b', new AvatarImageProcessor());
        self::assertNull($other->read($id));
        self::assertNull($this->store->read(strtoupper($id)));
        $response = AvatarImageResponse::create($png);
        self::assertSame($png, $response->getContent());
        self::assertSame('image/png', $response->headers->get('Content-Type'));
        self::assertSame('inline; filename="avatar.png"', $response->headers->get('Content-Disposition'));
        self::assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->store->remove($id);
        $this->store->remove($id);
        self::assertNull($this->store->read($id));
    }

    public function testLocalAvatarTakesPrecedenceAndInvalidUploadDoesNotOverwrite(): void
    {
        $this->store->replace('1', $this->image());
        $original = $this->store->read('1');
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/admin/users/avatar/image?id=1');
        $provider = $this->createMock(AvatarProviderInterface::class);
        $provider->expects(self::never())->method('url');
        $presenter = new AvatarPresenter('name', $urls, $this->store, $provider);
        self::assertSame('/admin/users/avatar/image?id=1', $presenter->present(new UserRecord('1', ['name' => 'Alex']))->url);

        try {
            $this->store->replace('1', '<svg></svg>');
            self::fail('Invalid avatar accepted.');
        } catch (\InvalidArgumentException) {
            self::assertSame($original, $this->store->read('1'));
        }
    }

    public function testPngReplacesExistingImageAndRetainsTransparency(): void
    {
        $this->store->replace('1', $this->image());
        $original = $this->store->read('1');
        $image = imagecreatetruecolor(300, 300);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 10, 20, 30, 127));
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        $this->store->replace('1', $bytes);
        $updated = $this->store->read('1');
        self::assertNotNull($updated);
        self::assertNotSame($original, $updated);
        self::assertCount(1, glob($this->directory.'/*.png'));
        $decoded = imagecreatefromstring($updated);
        self::assertNotFalse($decoded);
        $color = imagecolorsforindex($decoded, imagecolorat($decoded, 128, 128));
        self::assertSame(127, $color['alpha']);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidImages(): iterable
    {
        yield 'empty' => [''];
        yield 'not image' => ['not an image'];
        yield 'SVG' => ['<svg xmlns="http://www.w3.org/2000/svg"></svg>'];
        yield 'oversized bytes' => [str_repeat('x', AvatarImageProcessor::MAX_BYTES + 1)];
    }

    #[DataProvider('invalidImages')]
    public function testInvalidImageIsRejected(string $bytes): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->store->replace('1', $bytes);
    }

    public function testOversizedDimensionsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->store->replace('1', $this->image(2049, 1));
    }

    private function image(int $width = 400, int $height = 200): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 30, 80, 140));
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }
}
