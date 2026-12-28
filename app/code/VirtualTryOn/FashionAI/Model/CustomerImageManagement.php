<?php
declare(strict_types=1);

namespace VirtualTryOn\FashionAI\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use VirtualTryOn\FashionAI\Api\CustomerImageManagementInterface;
use VirtualTryOn\FashionAI\Api\Data\CustomerImageResultInterface;
use VirtualTryOn\FashionAI\Api\Data\CustomerImageResultInterfaceFactory;

class CustomerImageManagement implements CustomerImageManagementInterface
{
    public function __construct(
        private readonly CustomerImageResultInterfaceFactory $resultFactory,
        private readonly AiClient $aiClient,
        private readonly Config $config,
        private readonly Filesystem $filesystem
    ) {
    }

    public function uploadImages(
        bool $consentAccepted,
        string $modelCategory,
        string $frontImageBase64,
        string $backImageBase64,
        string $side1ImageBase64,
        string $side2ImageBase64
    ): CustomerImageResultInterface {
        /** @var CustomerImageResultInterface $result */
        $result = $this->resultFactory->create();

        if (!$this->config->isEnabled()) {
            return $result
                ->setSuccess(false)
                ->setErrorCode('AI_SERVICE_UNAVAILABLE')
                ->setMessage('Virtual Try-On is currently disabled.');
        }

        if ($this->config->isExplicitConsentRequired() && !$consentAccepted) {
            return $result
                ->setSuccess(false)
                ->setErrorCode('INVALID_IMAGE')
                ->setMessage('Explicit customer consent is required before uploading photographs.');
        }

        if ($this->config->isPhotoroomEnabled()) {
            return $this->storeCustomerSessionLocally(
                $result,
                $frontImageBase64,
                $backImageBase64,
                $side1ImageBase64,
                $side2ImageBase64
            );
        }

        $response = $this->aiClient->post('/internal/customer-images', [
            'model_category' => strtoupper(trim($modelCategory)),
            'retention_hours' => $this->config->getRetentionHours(),
            'max_image_size_mb' => $this->config->getMaxImageSizeMb(),
            'enable_view_mismatch_detection' => $this->config->isViewMismatchDetectionEnabled(),
            'views' => [
                'FRONT' => $frontImageBase64,
                'BACK' => $backImageBase64,
                'SIDE_1' => $side1ImageBase64,
                'SIDE_2' => $side2ImageBase64,
            ],
        ]);

        if (!($response['success'] ?? false)) {
            return $result
                ->setSuccess(false)
                ->setErrorCode((string)($response['error_code'] ?? 'INVALID_IMAGE'))
                ->setMessage((string)($response['message'] ?? 'Customer photograph validation failed.'));
        }

        return $result
            ->setSuccess(true)
            ->setSessionToken((string)($response['session_token'] ?? ''))
            ->setValidatedViews((array)($response['validated_views'] ?? ['FRONT', 'BACK', 'SIDE_1', 'SIDE_2']))
            ->setMessage((string)($response['message'] ?? 'Customer photographs validated successfully.'));
    }

    private function storeCustomerSessionLocally(
        CustomerImageResultInterface $result,
        string $front,
        string $back,
        string $side1,
        string $side2
    ): CustomerImageResultInterface {
        $views = [
            'FRONT' => $front,
            'BACK' => $back,
            'SIDE_1' => $side1,
            'SIDE_2' => $side2,
        ];

        $frontBytes = $this->decodeImageDataUrl($front);
        if ($frontBytes === null) {
            return $result
                ->setSuccess(false)
                ->setErrorCode('INVALID_IMAGE')
                ->setMessage('Please upload a valid Front View photograph (JPG, PNG, or WebP).');
        }

        $maxBytes = $this->config->getMaxImageSizeMb() * 1024 * 1024;
        if (strlen($frontBytes) > $maxBytes) {
            return $result
                ->setSuccess(false)
                ->setErrorCode('INVALID_IMAGE')
                ->setMessage('Front View image exceeds maximum allowed size of ' . $this->config->getMaxImageSizeMb() . ' MB.');
        }

        $token = bin2hex(random_bytes(16));
        $varPath = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR)->getAbsolutePath('vto_sessions/' . $token);
        if (!is_dir($varPath) && !@mkdir($varPath, 0775, true) && !is_dir($varPath)) {
            return $result
                ->setSuccess(false)
                ->setErrorCode('STORAGE_ERROR')
                ->setMessage('Unable to store customer photograph session temporarily.');
        }

        $validated = [];
        foreach ($views as $viewKey => $dataUrl) {
            if (trim($dataUrl) === '') {
                continue;
            }
            $bytes = ($viewKey === 'FRONT') ? $frontBytes : $this->decodeImageDataUrl($dataUrl);
            if ($bytes === null || strlen($bytes) > $maxBytes) {
                continue;
            }
            $ext = $this->detectExtension($bytes);
            file_put_contents($varPath . '/' . $viewKey . '.' . $ext, $bytes);
            $validated[] = $viewKey;
        }

        return $result
            ->setSuccess(true)
            ->setSessionToken($token)
            ->setValidatedViews($validated)
            ->setMessage('Customer photograph ready for PhotoRoom Virtual Try-On.');
    }

    private function decodeImageDataUrl(string $input): ?string
    {
        $trimmed = trim($input);
        if ($trimmed === '') {
            return null;
        }
        if (str_contains($trimmed, ',')) {
            [, $trimmed] = explode(',', $trimmed, 2);
        }
        $bytes = base64_decode($trimmed, true);
        if ($bytes === false || strlen($bytes) < 64) {
            return null;
        }
        return $bytes;
    }

    private function detectExtension(string $bytes): string
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'png';
        }
        if (str_starts_with($bytes, "RIFF") && substr($bytes, 8, 4) === "WEBP") {
            return 'webp';
        }
        return 'jpg';
    }
}
