<?php

namespace App\Services\Media;

use Aws\Exception\AwsException;
use Illuminate\Filesystem\AwsS3V3Adapter;

class R2ObjectWriter
{
    /**
     * Create a remote object only while its key is absent.
     *
     * A failed precondition means another writer won the race. The caller
     * must read and compare that committed object before recording success.
     */
    public function createIfAbsent(AwsS3V3Adapter $disk, string $key, mixed $stream, ?string $mimeType = null): bool
    {
        if (! is_resource($stream)) {
            throw new \InvalidArgumentException('R2_UPLOAD_STREAM_INVALID');
        }

        $bucket = $disk->getConfig()['bucket'] ?? null;
        if (! is_string($bucket) || $bucket === '' || $key === '') {
            throw new \InvalidArgumentException('R2_UPLOAD_TARGET_INVALID');
        }

        $request = [
            'Bucket' => $bucket,
            'Key' => $key,
            'Body' => $stream,
            'IfNoneMatch' => '*',
        ];
        if (filled($mimeType)) {
            $request['ContentType'] = $mimeType;
        }

        try {
            $disk->getClient()->putObject($request);
            return true;
        } catch (AwsException $error) {
            if ($error->getStatusCode() === 412 || $error->getAwsErrorCode() === 'PreconditionFailed') {
                return false;
            }
            throw $error;
        }
    }
}
