<?php

namespace App\Services\Media;

use App\Services\Settings\SettingService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Aws\Exception\AwsException;
use GuzzleHttp\Exception\ConnectException;

class R2ConnectionService
{
    public function __construct(private SettingService $settingService)
    {
    }

    public function isEnabled(): bool
    {
        return (bool) $this->settingService->get('r2_storage.r2_enabled', false);
    }

    /** Safe status only. Never return credentials or their ciphertext. */
    public function configurationStatus(): array
    {
        return $this->configurationStatusFor($this->configurationValues());
    }

    /** Validate candidate credentials without persisting them or changing the active disk. */
    public function testConnectionWithCredentials(string $key, string $secret): array
    {
        foreach (['r2_bucket', 'r2_endpoint', 'r2_public_url'] as $settingKey) {
            $this->settingService->forgetCache($settingKey, 'r2_storage');
        }
        $values = $this->configurationValues();
        $values['enabled'] = true;
        $values['key'] = trim($key);
        $values['secret'] = trim($secret);
        $status = $this->configurationStatusFor($values);

        if (! $status['valid']) {
            return [
                'success' => false,
                'code' => $status['code'],
                'operation' => 'configuration',
                'checks' => $status['checks'],
                'message' => $this->messageFor($status['code']),
            ];
        }

        try {
            $disk = Storage::build([
                'driver' => 's3',
                'key' => $values['key'],
                'secret' => $values['secret'],
                'region' => 'auto',
                'bucket' => $values['bucket'],
                'endpoint' => $values['endpoint'],
                'url' => $values['public_url'],
                'use_path_style_endpoint' => true,
                'throw' => true,
            ]);
            $disk->getClient()->headBucket(['Bucket' => $values['bucket']]);
            $status['checks']['bucket_access'] = 'passed';

            return [
                'success' => true,
                'code' => 'R2_BUCKET_ACCESS_OK',
                'operation' => 'HeadBucket',
                'checks' => $status['checks'],
                'message' => 'S3 API truy cập bucket thành công. Quyền upload/xóa và CDN chưa được kiểm tra.',
            ];
        } catch (\Throwable $error) {
            $code = $this->failureCode($error, 'HeadBucket');
            $status['checks']['bucket_access'] = $code;

            return [
                'success' => false,
                'code' => $code,
                'operation' => 'HeadBucket',
                'checks' => $status['checks'],
                'message' => $this->messageFor($code),
            ];
        }
    }

    private function configurationStatusFor(array $values): array
    {
        $endpointValid = $this->isValidEndpoint($values['endpoint']);
        $missing = [];
        foreach (['key', 'secret', 'bucket', 'endpoint'] as $field) {
            if ($values[$field] === '') $missing[] = $field;
        }
        $credentialSyntaxValid = ! str_contains($values['key'], '*')
            && ! str_contains($values['secret'], '*')
            && preg_match('/[\x00-\x20\x7f]/', $values['key'].$values['secret']) !== 1;
        $code = match (true) {
            ! $values['enabled'] => 'R2_DISABLED',
            $missing !== [] => 'R2_CONFIG_MISSING',
            ! $credentialSyntaxValid => 'R2_CREDENTIAL_FORMAT_INVALID',
            ! $endpointValid => 'R2_ENDPOINT_INVALID',
            preg_match('/[\x00-\x20\x7f\/]/', $values['bucket']) => 'R2_BUCKET_INVALID',
            default => 'R2_CONFIGURATION_VALID',
        };
        $publicUrlValid = $this->isValidPublicUrl($values['public_url']);

        return [
            'enabled' => $values['enabled'],
            'configured' => $missing === [],
            'valid' => $code === 'R2_CONFIGURATION_VALID',
            'code' => $code,
            'checks' => [
                'credentials_present' => $values['key'] !== '' && $values['secret'] !== '',
                'credential_syntax' => $credentialSyntaxValid ? 'valid' : 'invalid',
                'bucket' => $values['bucket'] !== '' ? 'configured' : 'missing',
                'endpoint' => $endpointValid ? 'valid' : 'invalid',
                'public_cdn' => match (true) {
                    $values['public_url'] === '' => 'not_configured',
                    $publicUrlValid => 'configured_not_tested',
                    default => 'invalid',
                },
                'bucket_access' => 'not_tested',
                'write_access' => 'not_tested',
                'delete_access' => 'not_tested',
            ],
            'endpoint_host' => $endpointValid ? parse_url($values['endpoint'], PHP_URL_HOST) : null,
        ];
    }

    public function testConnection(): array
    {
        $status = $this->configurationStatus();
        if (! $status['valid']) {
            return [
                'success' => false,
                'code' => $status['code'],
                'operation' => 'configuration',
                'checks' => $status['checks'],
                'message' => $this->messageFor($status['code']),
            ];
        }

        try {
            $disk = $this->getDisk();
            if (! $disk) {
                return ['success' => false, 'code' => 'R2_DISABLED', 'operation' => 'configuration', 'checks' => $status['checks'], 'message' => $this->messageFor('R2_DISABLED')];
            }
            $disk->getClient()->headBucket(['Bucket' => $this->configurationValues()['bucket']]);
            $status['checks']['bucket_access'] = 'passed';

            return [
                'success' => true,
                'code' => 'R2_BUCKET_ACCESS_OK',
                'operation' => 'HeadBucket',
                'checks' => $status['checks'],
                'message' => 'S3 API truy cập bucket thành công. Quyền upload/xóa và CDN chưa được kiểm tra.',
            ];
        } catch (\Throwable $e) {
            $failureCode = $this->failureCode($e);
            $status['checks']['bucket_access'] = $failureCode;
            return [
                'success' => false,
                'code' => $failureCode,
                'operation' => 'HeadBucket',
                'checks' => $status['checks'],
                'message' => $this->messageFor($failureCode),
            ];
        }
    }

    public function getDisk(): ?FilesystemAdapter
    {
        $this->refreshFilesystemConfiguration(reloadSettings: true);
        $status = $this->configurationStatus();
        if (! $status['enabled']) {
            return null;
        }
        if (! $status['valid']) {
            throw new \InvalidArgumentException($status['code']);
        }
        return Storage::disk('r2');
    }

    /** Apply the canonical database settings to the Laravel R2 disk cache. */
    public function refreshFilesystemConfiguration(bool $reloadSettings = false): void
    {
        if ($reloadSettings) {
            foreach (['r2_enabled', 'r2_access_key_id', 'r2_secret_access_key', 'r2_bucket', 'r2_endpoint', 'r2_public_url'] as $key) {
                $this->settingService->forgetCache($key, 'r2_storage');
            }
        }
        $values = $this->configurationValues();
        $status = $this->configurationStatus();
        if (! app()->bound('r2.base_filesystem_default')) {
            $baseDefault = config('filesystems.default');
            $configuredFallback = config('media.disk', 'public');
            $safeFallback = $configuredFallback === 'r2' ? 'public' : $configuredFallback;
            app()->instance('r2.base_filesystem_default', $baseDefault === 'r2' ? $safeFallback : $baseDefault);
        }
        if (! app()->bound('r2.base_filament_filesystem_default')) {
            $baseFilamentDefault = config('filament.default_filesystem_disk');
            $safeFilamentFallback = $baseFilamentDefault === 'r2' ? app('r2.base_filesystem_default') : $baseFilamentDefault;
            app()->instance('r2.base_filament_filesystem_default', $safeFilamentFallback);
        }
        Config::set('filesystems.disks.r2', [
            'driver' => 's3',
            'key' => $values['key'],
            'secret' => $values['secret'],
            'region' => 'auto',
            'bucket' => $values['bucket'],
            'endpoint' => $values['endpoint'],
            'url' => $values['public_url'],
            'use_path_style_endpoint' => true,
            'throw' => true,
        ]);
        $useR2 = $status['enabled'] && $status['valid'];
        Config::set('filesystems.default', $useR2 ? 'r2' : app('r2.base_filesystem_default'));
        Config::set('filament.default_filesystem_disk', $useR2 ? 'r2' : app('r2.base_filament_filesystem_default'));
        Storage::forgetDisk('r2');
    }

    public function failureCode(\Throwable $error, ?string $operation = null): string
    {
        if (preg_match('/^(R2_[A-Z_]+)/D', $error->getMessage(), $match)) {
            return $match[1];
        }
        $aws = $error;
        while ($aws !== null && ! $aws instanceof AwsException) $aws = $aws->getPrevious();
        $awsCode = $aws?->getAwsErrorCode();
        $httpStatus = $aws?->getStatusCode();
        if (in_array($awsCode, ['InvalidAccessKeyId', 'SignatureDoesNotMatch', 'InvalidToken'], true)) return 'R2_CREDENTIAL_INVALID';
        if ($awsCode === 'NoSuchBucket') return 'R2_BUCKET_NOT_FOUND';
        if ($httpStatus === 403) return 'R2_BUCKET_PERMISSION_DENIED';
        if ($httpStatus === 404) return 'R2_BUCKET_NOT_FOUND';
        $current = $error;
        while ($current !== null) {
            if ($current instanceof ConnectException) {
                return stripos($current->getMessage(), 'ssl') !== false || stripos($current->getMessage(), 'tls') !== false
                    ? 'R2_TLS_ERROR'
                    : 'R2_NETWORK_TIMEOUT';
            }
            $current = $current->getPrevious();
        }
        if ($operation === 'local_read') return 'LOCAL_READ_FAILED';
        if ($operation === 'local_delete') return 'LOCAL_DELETE_FAILED';
        if ($operation === 'r2_upload') return 'R2_UPLOAD_FAILED';
        if ($operation === 'r2_read' || $operation === 'r2_verify') return 'R2_READ_FAILED';
        return 'R2_CONNECTION_FAILED';
    }

    public function messageFor(string $code): string
    {
        return match ($code) {
            'R2_DISABLED' => 'R2 đang tắt. Media tiếp tục dùng local storage.',
            'R2_CONFIG_MISSING' => 'Thiếu Access Key, Secret, Bucket hoặc Endpoint trong Cài đặt website.',
            'R2_CREDENTIAL_FORMAT_INVALID' => 'Thông tin credential có định dạng placeholder hoặc ký tự không hợp lệ.',
            'R2_ENDPOINT_INVALID' => 'Endpoint không đúng dạng HTTPS của S3 API Cloudflare R2.',
            'R2_BUCKET_INVALID' => 'Bucket có ký tự khoảng trắng, điều khiển hoặc dấu gạch chéo.',
            'R2_CREDENTIAL_INVALID' => 'Cloudflare không chấp nhận credential đã lưu.',
            'R2_BUCKET_PERMISSION_DENIED' => 'Credential không có quyền truy cập bucket qua HeadBucket.',
            'R2_BUCKET_NOT_FOUND' => 'Bucket không tồn tại hoặc không khả dụng với credential này.',
            'R2_TLS_ERROR' => 'Không thiết lập được TLS tới S3 API endpoint.',
            'R2_NETWORK_TIMEOUT' => 'Không kết nối được S3 API endpoint do lỗi mạng hoặc timeout.',
            default => 'S3 API không hoàn tất được thao tác kiểm tra bucket.',
        };
    }

    private function configurationValues(): array
    {
        return [
            'enabled' => $this->isEnabled(),
            'key' => trim((string) $this->settingService->get('r2_storage.r2_access_key_id', '')),
            'secret' => trim((string) $this->settingService->get('r2_storage.r2_secret_access_key', '')),
            'bucket' => trim((string) $this->settingService->get('r2_storage.r2_bucket', '')),
            'endpoint' => trim((string) $this->settingService->get('r2_storage.r2_endpoint', '')),
            'public_url' => trim((string) $this->settingService->get('r2_storage.r2_public_url', '')),
        ];
    }

    public function hasValidConfiguration(): bool
    {
        return $this->configurationStatus()['valid'];
    }

    private function isValidEndpoint(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if (! is_array($parts)) return false;
        $host = strtolower($parts['host'] ?? '');
        return ($parts['scheme'] ?? '') === 'https'
            && preg_match('/^[a-f0-9]{32}(?:\.(?:eu|fedramp))?\.r2\.cloudflarestorage\.com$/D', $host) === 1
            && ! isset($parts['user'], $parts['pass'], $parts['port'])
            && empty($parts['query'])
            && empty($parts['fragment'])
            && in_array($parts['path'] ?? '', ['', '/'], true);
    }

    public function isValidPublicUrl(?string $url): bool
    {
        if (blank($url)) return false;
        $parts = parse_url($url);
        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && filled($parts['host'] ?? null)
            && ! isset($parts['user'], $parts['pass'])
            && empty($parts['query'])
            && empty($parts['fragment']);
    }

    public function publicUrlForKey(string $key): ?string
    {
        $url = $this->settingService->get('r2_storage.r2_public_url');
        return $this->publicUrlForKeyAtBase((string) $url, $key);
    }

    public function publicUrlForKeyAtBase(string $url, string $key): ?string
    {
        if (! $this->isValidPublicUrl($url)) return null;
        $keySegments = array_values(array_filter(explode('/', trim($key, '/')), static fn (string $segment): bool => $segment !== ''));
        if ($keySegments === []) return null;
        foreach ($keySegments as $segment) {
            if ($segment === '.' || $segment === '..' || str_contains($segment, '\\')
                || preg_match('/[\x00-\x1f\x7f]/', $segment) === 1) {
                return null;
            }
        }

        $urlPath = trim((string) (parse_url($url, PHP_URL_PATH) ?? ''), '/');
        $prefixSegments = $urlPath === '' ? [] : array_map('rawurldecode', explode('/', $urlPath));
        if ($prefixSegments !== [] && array_slice($keySegments, 0, count($prefixSegments)) === $prefixSegments) {
            $keySegments = array_slice($keySegments, count($prefixSegments));
        }
        if ($keySegments === []) return rtrim($url, '/');

        $segments = array_map('rawurlencode', $keySegments);

        return rtrim($url, '/').'/'.implode('/', $segments);
    }

}
