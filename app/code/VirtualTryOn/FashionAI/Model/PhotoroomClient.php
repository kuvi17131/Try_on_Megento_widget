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
                'message' => 'Virtual Try-On is not configured yet. Please contact the store administrator.',
            ];
        }

        if (!is_file($garmentPath) || !is_file($personPath)) {
            return [
                'success' => false,
                'error_code' => 'INVALID_IMAGE',
                'message' => 'Please upload a clear Front View photo and try again.',
            ];
        }

        $endpoint = $this->config->getPhotoroomEndpoint();
        $timeout = min(60, max(20, $this->config->getPhotoroomTimeoutSeconds()));
        $garmentMime = @mime_content_type($garmentPath) ?: 'image/jpeg';
        $personMime = @mime_content_type($personPath) ?: 'image/jpeg';

        $postFields = [
            'imageFile' => new \CURLFile($garmentPath, $garmentMime, basename($garmentPath)),
            'virtualModel.mode' => 'ai.auto',
            'virtualModel.model.custom.imageFile' => new \CURLFile($personPath, $personMime, basename($personPath)),
            'export.format' => 'jpeg',
            'background.color' => 'FFFFFF',
        ];

        // Try up to 2 times for transient network stalls / timeouts
        $maxAttempts = 2;
        $lastResult = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $ch = curl_init($endpoint);
            if ($ch === false) {
                return [
                    'success' => false,
                    'error_code' => 'CURL_INIT_FAILED',
                    'message' => 'Virtual Try-On is temporarily unavailable. Please try again shortly.',
                ];
            }

            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TCP_KEEPALIVE => 1,
                CURLOPT_LOW_SPEED_LIMIT => 1024,
                CURLOPT_LOW_SPEED_TIME => 25,
                CURLOPT_HTTPHEADER => [
                    'x-api-key: ' . $apiKey,
                    'Accept: image/jpeg, image/png, application/json',
                    'Connection: keep-alive',
                ],
                CURLOPT_POSTFIELDS => $postFields,
            ]);

            $body = curl_exec($ch);
            $curlErrno = curl_errno($ch);
            $curlError = curl_error($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $contentType = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            unset($ch);

            if ($body !== false && $curlErrno === 0 && $httpCode === 200) {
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

            if ($body === false || $curlErrno !== 0) {
                $this->logger->error('PhotoRoom request failed', [
                    'attempt' => $attempt,
                    'errno' => $curlErrno,
                    'error' => $curlError,
                    'http_code' => $httpCode,
                ]);
                $isTimeout = ($curlErrno === CURLE_OPERATION_TIMEDOUT || $curlErrno === CURLE_OPERATION_TIMEOUTED);
                $lastResult = [
                    'success' => false,
                    'error_code' => $isTimeout ? 'TRYON_TIMEOUT' : 'TRYON_NETWORK_ERROR',
                    'message' => $isTimeout
                        ? 'The Virtual Try-On took too long due to a slow connection. Please try again in a moment.'
                        : 'We couldn\'t connect to the Virtual Try-On service right now. Please check your connection and try again.',
                ];
                if ($attempt < $maxAttempts && $isTimeout) {
                    continue;
                }
                return $lastResult;
            }

            // Non-200 HTTP response — log technical details, return clear user message
            $decoded = json_decode((string)$body, true);
            $rawErr = is_array($decoded)
                ? ($decoded['detail'] ?? $decoded['message'] ?? $decoded['error'] ?? $decoded)
                : substr((string)$body, 0, 300);
            $detail = is_string($rawErr) ? $rawErr : (json_encode($rawErr) ?: substr((string)$body, 0, 300));

            $this->logger->error('PhotoRoom API returned non-200 status', [
                'attempt' => $attempt,
                'http_code' => $httpCode,
                'detail' => $detail,
            ]);

            $friendlyMessage = match (true) {
                $httpCode === 429 => 'Virtual Try-On is busy right now (request limit reached). Please wait a moment and try again.',
                $httpCode === 401 || $httpCode === 403 => 'Virtual Try-On is temporarily unavailable due to a service configuration issue. Please try again later.',
                $httpCode === 400 || $httpCode === 422 => 'We couldn\'t process this photo. Please upload a clear, well-lit Front View photo (JPG, PNG, or WebP) and try again.',
                $httpCode === 408 || $httpCode === 504 => 'The Virtual Try-On took too long to respond. Please try again in a moment.',
                default => 'The Virtual Try-On service is temporarily unavailable. Please try again shortly.',
            };

            return [
                'success' => false,
                'error_code' => 'TRYON_HTTP_' . $httpCode,
                'message' => $friendlyMessage,
            ];
        }

        return $lastResult ?? [
            'success' => false,
            'error_code' => 'TRYON_FAILED',
            'message' => 'Something went wrong while generating your Virtual Try-On. Please try again.',
        ];
    }
}
