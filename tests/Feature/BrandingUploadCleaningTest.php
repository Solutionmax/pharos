<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Setting;
use App\Models\User;
use App\Services\ImageCleaner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GrantsBrandPack;
use Tests\TestCase;

/**
 * The logos and the favicon are downloaded by every visitor of the status page.
 * They are drawn again before they are stored, so what a camera or an editor
 * wrote into the file (EXIF with the camera and GPS, text chunks) and anything
 * appended after the picture never reach a visitor.
 */
class BrandingUploadCleaningTest extends TestCase
{
    use GrantsBrandPack, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->grantBrandPack();
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
    }

    public function test_a_jpeg_logo_loses_its_exif_with_the_camera_and_gps(): void
    {
        $upload = $this->jpegWithExif();
        $sent = (string) file_get_contents($upload->getPathname());
        // The fixture really carries what a phone writes.
        $this->assertStringContainsString('QA-Camera', $sent);
        if (function_exists('exif_read_data')) {
            $this->assertArrayHasKey('GPSLatitude', (array) @exif_read_data($upload->getPathname()));
        }

        $stored = $this->upload('logo', $upload);

        $this->assertStringNotContainsString('Exif', $stored);
        $this->assertStringNotContainsString('QA-Camera', $stored);
        $this->assertStringNotContainsString("\xFF\xE1", $stored, 'no APP1 segment is left');
        [$width, $height, $type] = (array) getimagesizefromstring($stored);
        $this->assertSame([120, 40, IMAGETYPE_JPEG], [$width, $height, $type]);
        $this->assertStringEndsWith('.jpg', (string) Setting::get('brand.logo_path'));
    }

    public function test_a_png_logo_loses_its_text_and_what_follows_it_but_keeps_its_transparency(): void
    {
        $stored = $this->upload('logo_dark', $this->pngWithTextAndTrailer());

        $this->assertStringNotContainsString('<?php', $stored);
        $this->assertStringNotContainsString('tEXt', $stored);
        $this->assertStringNotContainsString('Jane Doe', $stored);
        $this->assertStringEndsWith("IEND\xAE\x42\x60\x82", $stored);

        $image = imagecreatefromstring($stored);
        $this->assertNotFalse($image);
        $this->assertSame([64, 32], [imagesx($image), imagesy($image)]);
        $this->assertSame(127, imagecolorsforindex($image, imagecolorat($image, 2, 2))['alpha'], 'the clear corner stays clear');
        $this->assertSame(['red' => 0x1F, 'green' => 0x6F, 'blue' => 0xEB, 'alpha' => 0], imagecolorsforindex($image, imagecolorat($image, 40, 20)));
    }

    public function test_a_webp_favicon_loses_its_exif(): void
    {
        $upload = $this->webpWithExif();
        $this->assertStringContainsString('QA-Camera', (string) file_get_contents($upload->getPathname()));

        $stored = $this->upload('favicon', $upload);

        $this->assertStringNotContainsString('EXIF', $stored);
        $this->assertStringNotContainsString('QA-Camera', $stored);
        [$width, $height, $type] = (array) getimagesizefromstring($stored);
        $this->assertSame([64, 64, IMAGETYPE_WEBP], [$width, $height, $type]);
        $this->assertStringEndsWith('.webp', (string) Setting::get('brand.favicon_path'));
    }

    public function test_a_noisy_jpeg_steps_down_in_quality_instead_of_growing_past_the_limit(): void
    {
        $noisy = $this->draw(function ($image) {
            mt_srand(7);
            for ($i = 0; $i < 12000; $i++) {
                imagesetpixel($image, mt_rand(0, 299), mt_rand(0, 99), (int) imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
            }
            imagejpeg($image, null, 75);
        }, 300, 100);
        $cleaner = new ImageCleaner;

        $this->assertGreaterThan(strlen($noisy), strlen($cleaner->clean($noisy)), 'without a limit it is written at quality 90');
        $limited = $cleaner->clean($noisy, strlen($noisy));
        $this->assertLessThanOrEqual(strlen($noisy), strlen($limited));
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($limited)[2] ?? null);
    }

    public function test_a_picture_that_cannot_be_drawn_is_refused_and_nothing_is_saved(): void
    {
        // A valid header with broken pixels passes the size and type checks.
        $broken = "\x89PNG\r\n\x1a\n"
            .$this->chunk('IHDR', pack('NNCCCCC', 64, 64, 8, 6, 0, 0, 0))
            .$this->chunk('IDAT', 'not deflate data at all')
            .$this->chunk('IEND', '');

        $this->actingAs($this->admin)->put('/admin/branding', [
            'name' => 'Northwind', 'accent' => '#b8532f', 'logo' => $this->file('logo.png', $broken),
        ])->assertSessionHasErrors(['logo' => __('This picture could not be read. Save it again from an image editor and upload that.')]);

        $this->assertNull(Setting::get('brand.logo_path'));
        $this->assertNotSame('Northwind', Setting::get('brand.name'));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_a_server_without_gd_for_the_format_refuses_instead_of_storing_the_original(): void
    {
        $this->app->instance(ImageCleaner::class, new class extends ImageCleaner
        {
            protected function canDraw(string $reader, string $writer): bool
            {
                return false;
            }
        });

        $this->actingAs($this->admin)->put('/admin/branding', [
            'name' => 'Northwind', 'accent' => '#b8532f', 'logo' => $this->jpegWithExif(),
        ])->assertSessionHasErrors(['logo' => __('This server cannot clean :format pictures: its PHP needs the GD extension with :format support. Upload another format, or ask whoever runs the server to add it.', ['format' => 'JPEG'])]);

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_an_ico_favicon_is_kept_as_it_was_sent(): void
    {
        // GD has no ICO codec; an icon file carries no EXIF.
        $png = $this->draw(fn ($image) => imagepng($image), 32, 32);
        $ico = pack('vvv', 0, 1, 1).pack('CCCCvvVV', 32, 32, 0, 0, 1, 32, strlen($png), 22).$png;

        $this->assertSame($ico, $this->upload('favicon', $this->file('favicon.ico', $ico)));
    }

    /** Uploads one field and returns the bytes a visitor would download. */
    private function upload(string $field, UploadedFile $file): string
    {
        $this->actingAs($this->admin)->put('/admin/branding', [
            'name' => 'Northwind', 'accent' => '#b8532f', $field => $file,
        ])->assertSessionHasNoErrors();

        $path = (string) Setting::get('brand.'.$field.'_path');
        Storage::disk('public')->assertExists($path);

        return (string) Storage::disk('public')->get($path);
    }

    private function jpegWithExif(): UploadedFile
    {
        $jpeg = $this->draw(fn ($image) => imagejpeg($image, null, 85), 120, 40);
        $app1 = "Exif\0\0".$this->tiffWithCameraAndGps();
        // Right after the start of image marker, where a camera puts it.
        $bytes = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg, 2);

        return $this->file('photo.jpg', $bytes);
    }

    private function pngWithTextAndTrailer(): UploadedFile
    {
        $png = $this->draw(function ($image) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefilledrectangle($image, 0, 0, 9, 9, imagecolorallocatealpha($image, 0, 0, 0, 127));
            imagepng($image);
        }, 64, 32);
        // A text chunk right after IHDR (8 signature + 25 IHDR), and a script after IEND.
        $bytes = substr($png, 0, 33).$this->chunk('tEXt', "Author\0Jane Doe, 52.37N 4.89E").substr($png, 33).'<?php echo 1;?>';

        return $this->file('logo.png', $bytes);
    }

    private function webpWithExif(): UploadedFile
    {
        $webp = $this->draw(fn ($image) => imagewebp($image, null, 80), 64, 64);
        $this->assertSame('VP8 ', substr($webp, 12, 4), 'GD writes a simple lossy WebP');

        // The extended format: VP8X with the EXIF flag, the picture, then the EXIF chunk.
        $vp8x = pack('C', 0x08)."\0\0\0".substr(pack('V', 63), 0, 3).substr(pack('V', 63), 0, 3);
        $exif = $this->tiffWithCameraAndGps();
        $chunks = 'VP8X'.pack('V', 10).$vp8x
            .substr($webp, 12)
            .'EXIF'.pack('V', strlen($exif)).$exif.(strlen($exif) % 2 ? "\0" : '');

        return $this->file('icon.webp', 'RIFF'.pack('V', 4 + strlen($chunks)).'WEBP'.$chunks);
    }

    /** A little endian TIFF block with IFD0 (Make, GPS pointer) and a GPS IFD (latitude). */
    private function tiffWithCameraAndGps(): string
    {
        $make = "QA-Camera\0";
        $gpsAt = 8 + 2 + 2 * 12 + 4 + strlen($make);
        $rationalsAt = $gpsAt + 2 + 2 * 12 + 4;

        return 'II'.pack('vV', 42, 8)
            .pack('v', 2)
            .pack('vvVV', 0x010F, 2, strlen($make), 38)
            .pack('vvVV', 0x8825, 4, 1, $gpsAt)
            .pack('V', 0)
            .$make
            .pack('v', 2)
            .pack('vvV', 0x0001, 2, 2)."N\0\0\0"
            .pack('vvVV', 0x0002, 5, 3, $rationalsAt)
            .pack('V', 0)
            .pack('V6', 52, 1, 22, 1, 1234, 100);
    }

    private function draw(callable $encode, int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 0x1F, 0x6F, 0xEB));
        ob_start();
        $encode($image);

        return (string) ob_get_clean();
    }

    private function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    private function file(string $name, string $bytes): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'brand');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, null, true);
    }
}
