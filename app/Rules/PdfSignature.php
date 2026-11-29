<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * The file really is a PDF: it starts with "%PDF-" within its first kilobyte
 * (the extension and the browser's MIME type are only claims). Files read on
 * the site only must be PDFs the reader can draw.
 */
class PdfSignature implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! self::isPdf((string) $value->getRealPath())) {
            $fail(__('Only a PDF file can be read on the site. Export the document as PDF, or choose Download.'));
        }
    }

    public static function isPdf(string $path): bool
    {
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            return false;
        }

        $head = (string) file_get_contents($path, false, null, 0, 1024);

        return str_contains($head, '%PDF-');
    }
}
