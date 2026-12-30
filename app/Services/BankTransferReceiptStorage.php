<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class BankTransferReceiptStorage
{
    public function store(UploadedFile $file, string $reference): array
    {
        $bytes = $file->getContent();
        $path = 'private/bank-transfer-receipts/'.$reference.'/'.Str::uuid().'.enc';
        if (! Storage::disk('local')->put($path, Crypt::encryptString($bytes), ['visibility' => 'private'])) {
            throw \League\Flysystem\UnableToWriteFile::atLocation($path);
        }

        return [
            'path' => $path,
            'filename' => mb_substr(preg_replace('/[^\pL\pN ._-]/u', '_', basename(str_replace('\\', '/', $file->getClientOriginalName()))) ?: 'recibo', 0, 180),
            'mime_type' => $file->getMimeType(),
            'size' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
        ];
    }

    public function read(array $receipt): string
    {
        $path = $receipt['path'] ?? '';
        abort_unless(is_string($path) && preg_match('~^private/bank-transfer-receipts/[a-f0-9-]{36}/[a-f0-9-]{36}\.enc$~D', $path), 404);
        try {
            abort_unless(Storage::disk('local')->exists($path), 404);
            $bytes = Crypt::decryptString(Storage::disk('local')->get($path));
        } catch (\Illuminate\Contracts\Encryption\DecryptException|\League\Flysystem\FilesystemException) {
            abort(404, 'Recibo no disponible.');
        }
        abort_unless(strlen($bytes) === ($receipt['size'] ?? null)
            && hash_equals((string) ($receipt['sha256'] ?? ''), hash('sha256', $bytes)), 404);

        return $bytes;
    }

    public function delete(string $path): void
    {
        Storage::disk('local')->delete($path);
    }
}
