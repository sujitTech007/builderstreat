<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

abstract class ApiController extends Controller
{
    protected function success(mixed $data, string $message, int $code = 200): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => $message,
            'data' => $data,
        ], $code);
    }

    protected function error(string $message, int $code, array $errors = []): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => $message,
            'errors' => $errors ?: (object) [],
        ], $code);
    }

    protected function storePublicUpload(UploadedFile $file, string $directory): string
    {
        $targetDirectory = public_path($directory);
        File::ensureDirectoryExists($targetDirectory);

        $filename = Str::uuid() . '.' . $file->getClientOriginalExtension();
        $file->move($targetDirectory, $filename);

        return $directory . '/' . $filename;
    }

    protected function storeBase64Upload(
        string $encodedFile,
        string $directory,
        array $allowedMimeTypes,
        int $maxKilobytes,
        string $field
    ): string {
        $encodedFile = preg_replace('/^data:[^;]+;base64,/', '', $encodedFile);
        $contents = base64_decode($encodedFile, true);
        if ($contents === false || $contents === '') {
            throw ValidationException::withMessages([
                $field => ['The file must contain valid base64-encoded data.'],
            ]);
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->buffer($contents);
        if (! in_array($mimeType, $allowedMimeTypes, true)) {
            throw ValidationException::withMessages([
                $field => ['The file type is not allowed.'],
            ]);
        }
        if (strlen($contents) > $maxKilobytes * 1024) {
            throw ValidationException::withMessages([
                $field => ["The file may not be greater than {$maxKilobytes} kilobytes."],
            ]);
        }

        $extension = match ($mimeType) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            'video/x-msvideo' => 'avi',
            'video/webm' => 'webm',
            default => throw ValidationException::withMessages([
                $field => ['The file type is not allowed.'],
            ]),
        };

        $targetDirectory = public_path($directory);
        File::ensureDirectoryExists($targetDirectory);
        $filename = Str::uuid().'.'.$extension;
        if (file_put_contents($targetDirectory.DIRECTORY_SEPARATOR.$filename, $contents, LOCK_EX) === false) {
            throw new \RuntimeException('The uploaded file could not be saved.');
        }

        return $directory.'/'.$filename;
    }
}
