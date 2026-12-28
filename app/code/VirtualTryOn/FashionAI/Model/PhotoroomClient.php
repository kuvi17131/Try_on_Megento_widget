<?php
declare(strict_types=1);

namespace VirtualTryOn\FashionAI\Model;

use Psr\Log\LoggerInterface;

class PhotoroomClient
{
    public function __construct(
        private readonly Config $config,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Execute Virtual Try-On using PhotoRoom /v2/edit API.
     *
     * @return array<string, mixed>
     */
    public function virtualTryOn(string $garmentPath, string $personPath): array
    {
        $apiKey = $this->config->getPhotoroomApiKey();
        if ($apiKey === '') {
            return [
                'success' => false,
                'error_code' => 'PHOTOROOM_KEY_MISSING',
                'message' => 'PhotoRoom API key is not configured.',
            ];
        }

        if (!is_file($garmentPath) || !is_file($personPath)) {
            return [
                'success' => false,
                'error_code' => 'INVALID_IMAGE',
                'message' => 'Garment or customer photograph file is missing.',
            ];
        }

        $endpoint = $this->config->getPhotoroomEndpoint();
        $timeout = $this->config->getPhotoroomTimeoutSeconds();

        $ch = curl_init($endpoint);
        if ($ch === false) {
            return [
                'success' => false,
                'error_code' => 'CURL_INIT_FAILED',
                'message' => 'Unable to initialize HTTP client for PhotoRoom.',
            ];
        }

        $garmentMime = @mime_content_type($garmentPath) ?: 'image/jpeg';
        $personMime = @mime_content_type($personPath) ?: 'image/jpeg';

        $postFields = [
            'imageFile' => new \CURLFile($garmentPath, $garmentMime, basename($garmentPath)),
            'virtualModel.mode' => 'ai.auto',
            'virtualModel.model.custom.imageFile' => new \CURLFile($personPath, $personMime, basename($personPath)),
            'export.format' => 'jpeg',
            'background.color' => 'FFFFFF',
        ];

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_HTTPHEADER => [
                'x-api-key: ' . $apiKey,
                'Accept: image/jpeg, image/png, application/json',
            ],
            CURLOPT_POSTFIELDS => $postFields,
        ]);

        $body = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        unset($ch);

        if ($body === false || $curlError !== '') {
            $this->logger->error('PhotoRoom request failed', [
                'error' => $curlError,
                'http_code' => $httpCode,
            ]);
            return [
                'success' => false,
                'error_code' => 'PHOTOROOM_REQUEST_FAILED',
                'message' => 'PhotoRoom API request failed: ' . ($curlError ?: 'Unknown error'),
            ];
        }

        if ($httpCode !== 200) {
            $decoded = json_decode((string)$body, true);
            $rawErr = is_array($decoded) ? ($decoded['detail'] ?? $decoded['message'] ?? $decoded['error'] ?? $decoded) : substr((string)$body, 0, 300);
            $detail = is_string($rawErr) ? $rawErr : (json_encode($rawErr) ?: substr((string)$body, 0, 300));
            $this->logger->error('PhotoRoom API returned non-200 status', [
                'http_code' => $httpCode,
                'detail' => $detail,
            ]);
            return [
                'success' => false,
                'error_code' => 'PHOTOROOM_HTTP_' . $httpCode,
                'message' => 'PhotoRoom API error (HTTP ' . $httpCode . '): ' . $detail,
            ];
        }

        $ext = str_contains(strtolower($contentType), 'png') ? 'png' : 'jpg';
        $isSandbox = str_starts_with($apiKey, 'sandbox_');

        return [
            'success' => true,
            'image_bytes' => (string)$body,
            'ext' => $ext,
            'mime' => $ext === 'png' ? 'image/png' : 'image/jpeg',
            'provider_used' => $isSandbox ? 'photoroom_virtual_tryon_sandbox' : 'photoroom_virtual_tryon_live',
        ];
    }
}
