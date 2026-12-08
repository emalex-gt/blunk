<?php

namespace Tests\Feature;

use App\Support\BusinessLogo;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Str;
use Tests\TestCase;

class PrintAssetTest extends TestCase
{
    public function test_print_logo_transforms_only_public_unmodified_delivery_for_configured_cloud(): void
    {
        config(['cloudinary.cloud_url' => 'cloudinary://test-key:test-secret@example-cloud']);
        $prefix = 'https://res.cloudinary.com/example-cloud/image/upload/';
        $original = $prefix.'v123/blunk/logos/logo.png';
        foreach (['ticket' => 'w_600,h_300', 'document' => 'w_1000,h_500'] as $format => $size) {
            $this->assertSame([
                'logo_url' => $prefix.'c_limit,'.$size.'/v123/blunk/logos/logo.png',
                'logo_original_url' => $original,
            ], BusinessLogo::printSources($original, $format));
        }
        $this->assertSame($prefix.'c_limit,w_600,h_300/logo.png', BusinessLogo::printSources($prefix.'logo.png', 'ticket')['logo_url']);
        foreach ([
            null, 'https://example.test/logo.png', 'http://res.cloudinary.com/example-cloud/image/upload/logo.png',
            'https://res.cloudinary.com/other-cloud/image/upload/logo.png',
            'https://res.cloudinary.com/example-cloud/image/private/logo.png',
            'https://res.cloudinary.com/example-cloud/image/authenticated/logo.png',
            $original.'?__cld_token__=signed', $original.'#fragment', $prefix.'s--signature--/v123/logo.png',
            $prefix.'c_crop,w_400/v123/logo.png', $prefix.'v123/logo.svg', $prefix.'v123/../logo.png',
            'https://res.cloudinary.com.example.test/example-cloud/image/upload/logo.png',
        ] as $url) {
            $this->assertSame(['logo_url' => $url, 'logo_original_url' => $url], BusinessLogo::printSources($url, 'ticket'));
        }
        config(['cloudinary.cloud_url' => null]);
        $this->assertSame($original, BusinessLogo::printSources($original, 'ticket')['logo_url']);
    }

    public function test_pdf_component_disables_only_its_vite_prefetch(): void
    {
        $entry = 'resources/js/print-pdf.js';
        $manifest = [
            $entry => ['file' => 'assets/print-pdf.js', 'src' => $entry, 'isEntry' => true, 'dynamicImports' => ['html2pdf.js']],
            'html2pdf.js' => ['file' => 'assets/html2pdf.js', 'isDynamicEntry' => true],
        ];
        $publicPath = $this->app->publicPath();
        $temporary = sys_get_temp_dir().DIRECTORY_SEPARATOR.'blunk-vite-'.Str::uuid();
        $this->assertTrue(mkdir($temporary));
        $manifestPath = $temporary.DIRECTORY_SEPARATOR.'manifest.json';
        file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
        $vite = clone $this->app->make(Vite::class);
        $vite->useBuildDirectory('.')->useHotFile($temporary.DIRECTORY_SEPARATOR.'hot');
        $this->app->instance(Vite::class, $vite);
        $this->app->usePublicPath($temporary);

        try {
            $before = (string) $vite($entry);
            $this->assertStringContainsString('html2pdf.js', str_replace('\\/', '/', $before));
            $this->assertStringContainsString('const loadNext', $before);
            $this->assertStringContainsString(', 3)', $before);
            $html = view('print.partials.pdf-download-button', [
                'target' => '.ticket', 'filename' => 'test.pdf', 'kind' => 'ticket', 'marginMm' => 4,
            ])->render();
            $this->assertStringContainsString('assets/print-pdf.js', $html);
            $this->assertStringNotContainsString('html2pdf.js', str_replace('\\/', '/', $html));
            $this->assertStringNotContainsString('const loadNext', $html);
            $this->assertSame($before, (string) $vite($entry));
            $this->assertStringContainsString("await import('html2pdf.js')", file_get_contents(resource_path('js/print-pdf.js')));
        } finally {
            $this->app->usePublicPath($publicPath);
            unlink($manifestPath);
            rmdir($temporary);
        }
    }
}
