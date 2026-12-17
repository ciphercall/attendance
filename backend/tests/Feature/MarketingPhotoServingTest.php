<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Marketing photos are URLs the report tables and the mobile app load directly.
 * nginx serves them from the `public/storage` symlink whenever it exists — but
 * the symlink is gitignored and the server's GitHub updater deletes it on every
 * apply (rsync --delete), which is exactly why every photo 404'd in production.
 *
 * This suite runs without a symlink too, so it proves the `/storage/marketing`
 * fallback route serves the files on its own.
 */
class MarketingPhotoServingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    public function test_marketing_photos_are_served_without_a_storage_symlink(): void
    {
        Storage::disk('public')->put('marketing/party/7/shed.webp', 'webp-bytes');

        $response = $this->get('/storage/marketing/party/7/shed.webp');

        $response->assertOk();
        $response->assertHeader('content-type', 'image/webp');
        $this->assertSame('webp-bytes', $response->streamedContent());
    }

    public function test_missing_marketing_photos_are_a_404(): void
    {
        $this->get('/storage/marketing/party/7/nope.webp')->assertNotFound();
    }

    public function test_files_outside_marketing_are_not_served(): void
    {
        Storage::disk('public')->put('secrets/plan.txt', 'nope');

        $response = $this->get('/storage/secrets/plan.txt');

        // The fallback route is scoped to marketing/. Anything else falls to
        // the framework's own local-disk route, which refuses unsigned
        // requests (403 in tests, 404 in production) — either way the file is
        // never served.
        $this->assertNotSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('nope', (string) $response->getContent());
    }
}
