<?php

namespace App\Services;

use App\Models\Attachment;
use Aws\S3\S3Client;
use DateTimeInterface;
use Illuminate\Support\Facades\Storage;

class S3MultipartService
{
    private const MIN_PART_SIZE = 25 * 1024 * 1024;

    private const MAX_PARTS = 10000;

    private const PART_URL_TTL = '+1 hour';

    private const DOWNLOAD_URL_TTL_MINUTES = 5;

    /**
     * Plan multipart splitting for a declared size. S3 requires every
     * part except the last to be at least 5 MiB; we use 25 MiB minimum
     * so a 10 GiB file stays at ~410 parts with larger, more
     * throughput-efficient uploads.
     *
     * @return array{part_size: int, parts_count: int}
     */
    public function planParts(int $sizeBytes): array
    {
        if ($sizeBytes <= 0) {
            return ['part_size' => self::MIN_PART_SIZE, 'parts_count' => 0];
        }

        $partSize = max(self::MIN_PART_SIZE, (int) ceil($sizeBytes / self::MAX_PARTS));

        // Round the minimum up to whole MiB so part boundaries stay tidy.
        if ($partSize === self::MIN_PART_SIZE) {
            $partSize = self::MIN_PART_SIZE;
        }

        $partsCount = (int) ceil($sizeBytes / $partSize);

        return ['part_size' => $partSize, 'parts_count' => max(1, $partsCount)];
    }

    public function createUpload(string $key, string $contentType): string
    {
        $result = $this->client()->createMultipartUpload([
            'Bucket' => $this->bucket(),
            'Key' => $key,
            'ContentType' => $contentType !== '' ? $contentType : 'application/octet-stream',
        ]);

        return (string) $result['UploadId'];
    }

    public function presignPart(string $key, string $uploadId, int $partNumber): string
    {
        $client = $this->client();
        $command = $client->getCommand('UploadPart', [
            'Bucket' => $this->bucket(),
            'Key' => $key,
            'UploadId' => $uploadId,
            'PartNumber' => $partNumber,
        ]);
        $request = $client->createPresignedRequest($command, self::PART_URL_TTL);

        return (string) $request->getUri();
    }

    public function uploadPart(string $key, string $uploadId, int $partNumber, mixed $body): string
    {
        $result = $this->client()->uploadPart([
            'Bucket' => $this->bucket(),
            'Key' => $key,
            'UploadId' => $uploadId,
            'PartNumber' => $partNumber,
            'Body' => $body,
        ]);

        return trim((string) $result['ETag'], '"');
    }

    /**
     * @param  array<int, array{part_number: int, etag: string}>  $parts
     */
    public function completeUpload(string $key, string $uploadId, array $parts): void
    {
        $s3Parts = [];
        foreach ($parts as $part) {
            $s3Parts[] = [
                'PartNumber' => (int) $part['part_number'],
                // Browsers return ETags quoted from headers; S3 accepts either,
                // but trim defensively to the bare value.
                'ETag' => trim((string) $part['etag'], '"'),
            ];
        }
        usort($s3Parts, fn (array $a, array $b): int => $a['PartNumber'] <=> $b['PartNumber']);

        $this->client()->completeMultipartUpload([
            'Bucket' => $this->bucket(),
            'Key' => $key,
            'UploadId' => $uploadId,
            'MultipartUpload' => ['Parts' => $s3Parts],
        ]);
    }

    public function abortUpload(string $key, string $uploadId): void
    {
        $this->client()->abortMultipartUpload([
            'Bucket' => $this->bucket(),
            'Key' => $key,
            'UploadId' => $uploadId,
        ]);
    }

    /**
     * Parts uploaded so far for a multipart upload, keyed by part number
     * with trimmed ETags, their byte sizes, plus the latest part
     * completion timestamp.
     *
     * @return array{parts: array<int, string>, sizes: array<int, int>, last_activity_at: int|null}
     */
    public function uploadedParts(string $key, string $uploadId): array
    {
        $parts = [];
        $sizes = [];
        $lastActivityAt = null;
        $partNumberMarker = 0;

        do {
            $result = $this->client()->listParts([
                'Bucket' => $this->bucket(),
                'Key' => $key,
                'UploadId' => $uploadId,
                'PartNumberMarker' => $partNumberMarker,
            ]);

            foreach (($result->get('Parts') ?? []) as $part) {
                $partNumber = (int) $part['PartNumber'];
                $parts[$partNumber] = trim((string) ($part['ETag'] ?? ''), '"');
                $sizes[$partNumber] = (int) ($part['Size'] ?? 0);
                $lastModified = $part['LastModified'] ?? null;
                if ($lastModified instanceof DateTimeInterface) {
                    $lastActivityAt = max($lastActivityAt ?? 0, $lastModified->getTimestamp());
                }
            }

            $partNumberMarker = (int) ($result->get('NextPartNumberMarker') ?? 0);
        } while ($result->get('IsTruncated') && $partNumberMarker > 0);

        ksort($parts);
        ksort($sizes);

        return ['parts' => $parts, 'sizes' => $sizes, 'last_activity_at' => $lastActivityAt];
    }

    /**
     * @return array{size: int|null, content_type: string|null}
     */
    public function head(string $key): array
    {
        try {
            $result = $this->client()->headObject([
                'Bucket' => $this->bucket(),
                'Key' => $key,
            ]);
        } catch (\Throwable) {
            return ['size' => null, 'content_type' => null];
        }

        return [
            'size' => isset($result['ContentLength']) ? (int) $result['ContentLength'] : null,
            'content_type' => isset($result['ContentType']) ? (string) $result['ContentType'] : null,
        ];
    }

    /**
     * Read the first $length bytes via an S3 Range request, so verifying
     * a multi-GB file never downloads the whole object.
     */
    public function firstBytes(string $key, int $length): string
    {
        return $this->readRange($key, 0, $length);
    }

    /**
     * Read an exact byte range via an S3 Range request. Used to stream
     * downloads chunk-by-chunk without pulling the whole object into
     * PHP memory (or a temporary stream) first.
     */
    public function readRange(string $key, int $start, int $length): string
    {
        $result = $this->client()->getObject([
            'Bucket' => $this->bucket(),
            'Key' => $key,
            'Range' => 'bytes='.$start.'-'.($start + $length - 1),
        ]);

        $body = $result['Body'];
        $data = '';
        while (strlen($data) < $length && ! $body->eof()) {
            $chunk = $body->read(min(8192, $length - strlen($data)));
            if ($chunk === '') {
                break;
            }
            $data .= $chunk;
        }

        return $data;
    }

    public function downloadUrl(string $key, bool $inline, string $filename, ?string $mimeType): string
    {
        $disposition = $this->contentDisposition($inline, $filename);

        $options = ['ResponseContentDisposition' => $disposition];
        if ($mimeType !== null && $mimeType !== '') {
            $options['ResponseContentType'] = $mimeType;
        }

        return Storage::disk(Attachment::disk())->temporaryUrl(
            $key,
            now()->addMinutes(self::DOWNLOAD_URL_TTL_MINUTES),
            $options,
        );
    }

    /**
     * S3 rejects header values outside ISO-8859-1, so a raw Arabic
     * filename in `filename=` fails with InvalidArgument. Send an
     * ASCII fallback plus the real name as RFC 5987 `filename*`
     * (percent-encoded UTF-8), which modern browsers prefer.
     */
    private function contentDisposition(bool $inline, string $filename): string
    {
        $type = $inline ? 'inline' : 'attachment';
        $fallback = preg_replace('/[^\x20-\x7E]/u', '_', $filename) ?? $filename;
        $fallback = str_replace('"', '', $fallback);

        return $type.'; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode($filename);
    }

    private function client(): S3Client
    {
        $disk = config('filesystems.disks.s3', []);

        return new S3Client([
            'version' => 'latest',
            'region' => $disk['region'] ?? config('filesystems.default'),
            'credentials' => [
                'key' => $disk['key'] ?? null,
                'secret' => $disk['secret'] ?? null,
            ],
            'endpoint' => $disk['endpoint'] ?? null,
            'use_path_style_endpoint' => (bool) ($disk['use_path_style_endpoint'] ?? false),
        ]);
    }

    private function bucket(): string
    {
        return (string) config('filesystems.disks.s3.bucket');
    }
}
