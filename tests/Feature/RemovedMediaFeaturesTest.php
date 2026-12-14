<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RemovedMediaFeaturesTest extends TestCase
{
    public function test_gallery_and_reels_routes_pages_and_navigation_are_removed(): void
    {
        $uris = collect(Route::getRoutes())->map(fn ($route) => $route->uri());
        $this->assertFalse($uris->contains(fn (string $uri) => str_contains($uri, 'plant-reels') || str_contains($uri, 'gallery')));
        // Plant photo inspection tasks used from attendance stay available.
        $this->assertTrue($uris->contains('api/plant-photos/tasks'));
        $this->assertTrue($uris->contains('api/plant-photos/upload'));

        foreach ([
            'resources/js/solar/pages/GalleryPage.jsx',
            'resources/js/solar/pages/ReelsPage.jsx',
            'app/Http/Controllers/PlantReelController.php',
            'app/Models/PlantReel.php',
        ] as $path) {
            $this->assertFileDoesNotExist(base_path($path));
        }

        foreach ([
            'resources/js/solar/App.jsx',
            'resources/js/solar/components/AppShell.jsx',
            'resources/js/solar/components/MobileAppView.jsx',
        ] as $path) {
            $source = file_get_contents(base_path($path));
            $this->assertStringNotContainsString("'gallery'", $source);
            $this->assertStringNotContainsString("'reels'", $source);
        }
    }
}
