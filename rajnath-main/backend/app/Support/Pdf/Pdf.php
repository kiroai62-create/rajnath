<?php

namespace App\Support\Pdf;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Server-side PDFs printed by headless Chromium from self-contained HTML (inline CSS and SVG).
 * Chromium shapes Devanagari correctly, so Hindi reports and invoices print as on screen.
 * The HTML carries a Content-Security-Policy that blocks every network and file load, and
 * the browser runs with a throw-away profile; the temporary files are always deleted.
 */
class Pdf
{
    private const CSP = "default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:";

    public function available(): bool
    {
        return is_executable((string) config('pdf.binary'));
    }

    /** @param  string  $html  full HTML document (from resources/views/pdf/*) */
    public function render(string $html): string
    {
        $bin = (string) config('pdf.binary');
        if (! is_executable($bin)) {
            throw new RuntimeException('PDF printing is not installed (set PDF_CHROME_BINARY).');
        }
        // Each print starts a full Chromium (200-300 MB): only a few run at the same time on the server,
        // the rest wait briefly for a free slot.
        $slot = $this->slot();
        try {
            return $this->print($bin, $html);
        } finally {
            $slot->release();
        }
    }

    /** Waits up to pdf.slot_wait seconds for one of pdf.concurrency print slots (shared by web and queue). */
    private function slot(): Lock
    {
        $slots = max(1, (int) config('pdf.concurrency', 2));
        // a slot frees itself if the process dies: two print attempts plus a margin
        $ttl = 2 * (int) config('pdf.timeout', 45) + 15;
        $deadline = microtime(true) + (int) config('pdf.slot_wait', 30);
        do {
            for ($i = 0; $i < $slots; $i++) {
                $lock = Cache::lock('pdf:print-slot:'.$i, $ttl);
                if ($lock->get()) {
                    return $lock;
                }
            }
            usleep(250_000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('PDF printing is busy, please try again in a minute.');
    }

    private function print(string $bin, string $html): string
    {
        $meta = '<meta http-equiv="Content-Security-Policy" content="'.self::CSP.'">';
        $html = preg_replace('/<head>/i', '<head>'.$meta, $html, 1) ?? $html;
        $dir = storage_path('app/pdf-tmp/'.Str::random(24));
        if (! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Cannot create PDF work folder.');
        }
        try {
            file_put_contents($dir.'/in.html', $html);
            $common = ['--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage',
                '--disable-extensions', '--disable-background-networking', '--disable-sync', '--no-first-run', '--hide-scrollbars',
                '--user-data-dir='.$dir.'/profile', '--no-pdf-header-footer', '--print-to-pdf='.$dir.'/out.pdf', 'file://'.$dir.'/in.html'];
            // Single-process mode saves memory on a small server; newer Chrome builds may crash in it, so a crash
            // is retried once in the normal mode.
            $pdf = '';
            foreach ([['--no-zygote', '--single-process'], []] as $extra) {
                $p = new Process([$bin, ...$extra, ...$common], null, ['HOME' => $dir], null, (float) config('pdf.timeout'));
                try {
                    $p->run();
                } catch (\Symfony\Component\Process\Exception\RuntimeException) {
                    continue;
                }
                $pdf = is_file($dir.'/out.pdf') ? (string) file_get_contents($dir.'/out.pdf') : '';
                if (str_starts_with($pdf, '%PDF')) {
                    break;
                }
            }
            if (! str_starts_with($pdf, '%PDF')) {
                throw new RuntimeException('PDF printing failed: '.mb_substr(trim($p->getErrorOutput()), -300));
            }

            return $pdf;
        } finally {
            (new Filesystem)->deleteDirectory($dir);
        }
    }
}
