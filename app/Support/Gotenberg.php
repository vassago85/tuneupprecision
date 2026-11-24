<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin client for the Gotenberg Chromium "convert HTML to PDF" endpoint.
 * Runs as a separate docker service (see docker-compose) so the PHP app never
 * ships a Chrome binary. Locally, `docker run --rm -p 3000:3000
 * gotenberg/gotenberg:8` is enough.
 *
 * Configure via GOTENBERG_URL in .env. Default: http://localhost:3000.
 */
final class Gotenberg
{
    private const string FORM_ENDPOINT = '/forms/chromium/convert/html';

    public function __construct(
        private readonly string $baseUrl,
        private readonly int $timeoutSeconds = 30,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            baseUrl: (string) config('services.gotenberg.url', env('GOTENBERG_URL', 'http://localhost:3000')),
            timeoutSeconds: (int) config('services.gotenberg.timeout', 30),
        );
    }

    /**
     * Render an HTML string to a PDF, returning the raw PDF bytes.
     *
     * @param  array<string, string>  $options  Extra Gotenberg form fields.
     *     Common keys: paperWidth, paperHeight, marginTop/.../Bottom (all in
     *     inches), landscape ("true"), preferCssPageSize ("true"), scale,
     *     printBackground ("true"). See https://gotenberg.dev/.
     */
    public function htmlToPdf(string $html, array $options = []): string
    {
        $defaults = [
            // Respect @page rules in the HTML (so A4 landscape in the Blade wins).
            'preferCssPageSize' => 'true',
            'printBackground' => 'true',
        ];

        $form = array_replace($defaults, $options);

        $request = Http::timeout($this->timeoutSeconds)
            ->asMultipart()
            ->attach('files', $html, 'index.html', ['Content-Type' => 'text/html']);

        foreach ($form as $name => $value) {
            $request = $request->attach($name, (string) $value);
        }

        try {
            $response = $request->post(rtrim($this->baseUrl, '/').self::FORM_ENDPOINT);
        } catch (ConnectionException $e) {
            throw new RuntimeException(
                "Could not reach Gotenberg at {$this->baseUrl}. Is the container running? ".
                "Try: docker run --rm -p 3000:3000 gotenberg/gotenberg:8",
                previous: $e,
            );
        }

        if ($response->failed()) {
            throw new RuntimeException(
                'Gotenberg returned '.$response->status().': '.$response->body(),
                previous: new RequestException($response),
            );
        }

        return $response->body();
    }

    public function isHealthy(): bool
    {
        try {
            return Http::timeout(2)->get(rtrim($this->baseUrl, '/').'/health')->successful();
        } catch (ConnectionException) {
            return false;
        }
    }
}
