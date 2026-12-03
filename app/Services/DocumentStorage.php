<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Attachments on sales, purchases and expenses.
 *
 * They used to be saved under public/images/{type}_documents with the
 * uploader's own file name and extension and no type check — a user with edit
 * rights could upload `x.php` and run it on the server. Now:
 * - only document / image / spreadsheet types are accepted (content-sniffed),
 * - the stored name is random with a server-chosen extension,
 * - files live in storage/app/documents (not web-served) and are streamed
 *   only through the authorised download endpoints.
 * Files uploaded before this change keep their recorded `images/...` path and
 * are still found in public/ (which now refuses to run scripts).
 */
final class DocumentStorage
{
    /** Extensions accepted, checked against the file's detected content type. */
    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt'];

    /** Validation rules for each uploaded file (10 MB). */
    public static function rules(): array
    {
        return ['required', 'file', 'max:10240', function (string $attribute, $file, \Closure $fail) {
            if (! $file instanceof UploadedFile || ! self::allowed($file)) {
                $fail(__('validation.mimes', ['attribute' => $attribute, 'values' => implode(', ', self::EXTENSIONS)]));
            }
        }];
    }

    /**
     * Content-sniffed type must be on the allow-list. Older libmagic builds on
     * shared hosts report .docx/.xlsx as plain zip, so a zip whose name says
     * docx/xlsx is accepted when it carries the Office package marker.
     */
    public static function allowed(UploadedFile $file): bool
    {
        $guessed = strtolower((string) $file->guessExtension());
        if (in_array($guessed, self::EXTENSIONS, true)) {
            return true;
        }
        $client = strtolower((string) $file->getClientOriginalExtension());
        if ($guessed === 'zip' && in_array($client, ['docx', 'xlsx'], true) && class_exists(\ZipArchive::class)) {
            $zip = new \ZipArchive();
            if ($zip->open($file->getRealPath()) === true) {
                $isOffice = $zip->locateName('[Content_Types].xml') !== false;
                $zip->close();

                return $isOffice;
            }
        }

        return false;
    }

    /** Store an upload; returns the relative path to record ("documents/sale/…"). */
    public static function store(UploadedFile $file, string $folder): string
    {
        $folder = preg_replace('/[^a-z0-9_-]/', '', strtolower($folder));
        $extension = strtolower((string) $file->guessExtension());
        if (! in_array($extension, self::EXTENSIONS, true)) {
            // Content check passed validation but the guess is unusual (e.g. a
            // CSV detected as txt): fall back to the client extension only when
            // it is itself on the allow-list.
            $client = strtolower((string) $file->getClientOriginalExtension());
            $extension = in_array($client, self::EXTENSIONS, true) ? $client : 'bin';
        }

        $relative = 'documents/'.$folder.'/'.now()->format('Y/m').'/'.Str::random(40).'.'.$extension;
        $file->move(dirname(storage_path('app/'.$relative)), basename($relative));

        return $relative;
    }

    /** Absolute path for a recorded document path, new (private) or legacy (public). */
    public static function absolutePath(string $relative): ?string
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        if (str_contains($relative, '..')) {
            return null;
        }
        if (str_starts_with($relative, 'documents/')) {
            return storage_path('app/'.$relative);
        }
        if (str_starts_with($relative, 'images/') && str_contains($relative, '_documents/')) {
            return public_path($relative); // uploaded before the move to private storage
        }

        return null;
    }
}
