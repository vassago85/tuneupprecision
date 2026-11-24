<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Gotenberg;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\View;

/**
 * Throwaway helper for previewing the participation certificate PDF locally.
 * Renders resources/views/certificates/participation.blade.php with mock data
 * via Gotenberg (headless Chromium) so the output matches what a browser shows.
 *
 * Gotenberg must be reachable at GOTENBERG_URL (default http://localhost:3000).
 * Start it locally with:
 *     docker run --rm -p 3000:3000 gotenberg/gotenberg:8
 *
 * Example:
 *     php artisan certificate:sample --open
 *     php artisan certificate:sample --attendee="Pieter Charsley" --open
 */
class SampleCertificate extends Command
{
    protected $signature = 'certificate:sample
        {--attendee=Jane Pretorius}
        {--course=Applied Long Range}
        {--discipline=Precision Rifle}
        {--dates=15 – 16 March 2026}
        {--venue=Tune Up Range, Limpopo}
        {--format=2 days · 12 shooters}
        {--reference=TU-C-261124-A7F3}
        {--instructor=Dirk Pio}
        {--role=Lead Instructor}
        {--out=}
        {--open : Open the generated PDF in the system default viewer (Windows only)}';

    protected $description = 'Render a sample participation certificate PDF via Gotenberg for visual review.';

    public function handle(): int
    {
        $logoFile = public_path('images/logo-print.png');
        if (! is_file($logoFile)) {
            $logoFile = public_path('images/logo.png');
        }
        $logoData = 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoFile));

        $data = [
            'attendee' => (string) $this->option('attendee'),
            'course' => (string) $this->option('course'),
            'discipline' => (string) $this->option('discipline'),
            'dates' => (string) $this->option('dates'),
            'venue' => (string) $this->option('venue'),
            'format' => (string) $this->option('format'),
            'reference' => (string) $this->option('reference'),
            'instructorName' => (string) $this->option('instructor'),
            'instructorRole' => (string) $this->option('role'),
            'issuedOn' => now()->format('j F Y'),
            'logo' => $logoData,
        ];

        $html = View::make('certificates.participation', $data)->render();

        $gotenberg = Gotenberg::fromConfig();
        if (! $gotenberg->isHealthy()) {
            $this->error('Gotenberg is not reachable. Start it with:');
            $this->line('    docker run --rm -p 3000:3000 gotenberg/gotenberg:8');

            return self::FAILURE;
        }

        $pdf = $gotenberg->htmlToPdf($html, [
            // Blade sets @page { size: A4 landscape } so preferCssPageSize
            // handles paper. No extra form fields needed.
        ]);

        $out = (string) ($this->option('out') ?: storage_path('app/private/certificates/sample.pdf'));
        $dir = dirname($out);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        // Windows PDF viewers lock the file. One retry, then fall back to a
        // timestamped filename so the preview keeps working.
        $written = @file_put_contents($out, $pdf);
        if ($written === false) {
            usleep(400_000);
            $written = @file_put_contents($out, $pdf);
        }
        if ($written === false) {
            $out = $dir.DIRECTORY_SEPARATOR.'sample-'.now()->format('His').'.pdf';
            $written = @file_put_contents($out, $pdf);
            if ($written === false) {
                $this->error('Could not write the PDF - is the previous sample.pdf still open in a viewer?');

                return self::FAILURE;
            }
            $this->warn('sample.pdf was locked by another process; wrote '.basename($out).' instead.');
        }

        $this->info('Wrote: '.$out.' ('.number_format(strlen($pdf) / 1024, 1).' KB)');

        if ($this->option('open') && PHP_OS_FAMILY === 'Windows') {
            exec('start "" "'.$out.'"');
        }

        return self::SUCCESS;
    }
}
