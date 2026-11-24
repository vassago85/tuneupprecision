<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Gotenberg;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;

/**
 * Issues a participation certificate PDF for one attendee. The PDF is written
 * to the public storage disk so Dirk can download it over HTTPS, and the
 * command prints the URL to copy-paste into WhatsApp or email.
 *
 * Interim workflow until the full Filament UI lands - see the plan at
 * .cursor/plans/participation-certificate-plan_*.plan.md
 *
 * Example:
 *   docker exec tuneupprecision-app php artisan certificate:issue \
 *     --attendee="Pieter Charsley" \
 *     --course="Applied Long Range" \
 *     --discipline="Precision Rifle" \
 *     --dates="15 - 16 March 2026" \
 *     --venue="Tune Up Range, Limpopo" \
 *     --format="2 days, 12 shooters"
 */
class IssueCertificate extends Command
{
    protected $signature = 'certificate:issue
        {--attendee= : Attendee full name (required)}
        {--course= : Course title, e.g. "Applied Long Range" (required)}
        {--discipline= : Optional discipline shown in copper, e.g. "Precision Rifle"}
        {--dates= : Event date or range, e.g. "15 - 16 March 2026" (required)}
        {--venue= : Where the event ran, e.g. "Tune Up Range, Limpopo" (required)}
        {--format= : Short descriptor, e.g. "2 days, 12 shooters" (required)}
        {--reference= : Override the auto-generated TU-C-yymmdd-XXXX reference}
        {--instructor=Dirk Pio : Printed instructor name}
        {--role=Lead Instructor : Printed instructor role}';

    protected $description = 'Render a participation certificate PDF for one attendee and print the download URL.';

    public function handle(): int
    {
        foreach (['attendee', 'course', 'dates', 'venue', 'format'] as $required) {
            if (trim((string) $this->option($required)) === '') {
                $this->error('--'.$required.' is required.');

                return self::FAILURE;
            }
        }

        $reference = (string) ($this->option('reference') ?: 'TU-C-'.now()->format('ymd').'-'.Str::upper(Str::random(4)));

        $logoFile = public_path('images/logo-print.png');
        if (! is_file($logoFile)) {
            $logoFile = public_path('images/logo.png');
        }
        $logoData = 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoFile));

        $data = [
            'attendee' => trim((string) $this->option('attendee')),
            'course' => trim((string) $this->option('course')),
            'discipline' => trim((string) $this->option('discipline')),
            'dates' => trim((string) $this->option('dates')),
            'venue' => trim((string) $this->option('venue')),
            'format' => trim((string) $this->option('format')),
            'reference' => $reference,
            'instructorName' => trim((string) $this->option('instructor')),
            'instructorRole' => trim((string) $this->option('role')),
            'issuedOn' => now()->format('j F Y'),
            'logo' => $logoData,
        ];

        $html = View::make('certificates.participation', $data)->render();

        $gotenberg = Gotenberg::fromConfig();
        if (! $gotenberg->isHealthy()) {
            $this->error('Gotenberg is not reachable. On the server make sure the "gotenberg" service is running:');
            $this->line('    docker compose ps gotenberg');
            $this->line('If it is missing, pull the latest compose file and restart the stack.');

            return self::FAILURE;
        }

        $pdf = $gotenberg->htmlToPdf($html);

        // Filename: TU-C-261124-A7F3-pieter-charsley.pdf (easy to grep + share)
        $slug = Str::slug($data['attendee']) ?: 'attendee';
        $filename = $reference.'-'.$slug.'.pdf';
        $path = 'certificates/'.$filename;

        Storage::disk('public')->put($path, $pdf);

        $url = (string) Storage::disk('public')->url($path);

        $this->info('Certificate issued.');
        $this->line('  Reference: '.$reference);
        $this->line('  Filename:  '.$filename);
        $this->line('  Download:  '.$url);

        return self::SUCCESS;
    }
}
