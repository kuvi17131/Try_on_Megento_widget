<?php
declare(strict_types=1);

namespace VirtualTryOn\FashionAI\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Filesystem;
use VirtualTryOn\FashionAI\Api\Data\TryonJobInterface;
use VirtualTryOn\FashionAI\Api\Data\TryonJobInterfaceFactory;
use VirtualTryOn\FashionAI\Api\Data\TryonResultInterface;
use VirtualTryOn\FashionAI\Api\Data\TryonResultInterfaceFactory;
use VirtualTryOn\FashionAI\Api\EligibilityManagementInterface;
use VirtualTryOn\FashionAI\Api\TryonManagementInterface;
use VirtualTryOn\FashionAI\Model\ProductView\ImageValidator;

class TryonManagement implements TryonManagementInterface
{
    public function __construct(
        private readonly EligibilityManagementInterface $eligibilityManagement,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ImageValidator $imageValidator,
        private readonly TryonJobInterfaceFactory $jobFactory,
        private readonly TryonResultInterfaceFactory $resultFactory,
        private readonly ResourceConnection $resourceConnection,
        private readonly AiClient $aiClient,
        private readonly Config $config,
        private readonly PhotoroomClient $photoroomClient,
        private readonly Filesystem $filesystem
    ) {
    }

    public function startTryon(
        int $productId,
        string $sessionToken,
        string $modelCategory,
        ?string $selectedSize = null,
        ?string $selectedColor = null
    ): TryonJobInterface {
        /** @var TryonJobInterface $job */
        $job = $this->jobFactory->create();

        // Always re-verify full eligibility on backend
        $eligibility = $this->eligibilityManagement->getEligibility($productId);
        if (!$eligibility->getEligible()) {
            return $job
                ->setSuccess(false)
                ->setStatus(TryonJobInterface::STATUS_FAILED)
                ->setErrorCode($eligibility->getReasonCode() ?? 'TRYON_NOT_ENABLED')
                ->setMessage($eligibility->getMessage());
        }

        if ($this->config->isPhotoroomEnabled()) {
            return $this->runPhotoroomTryon($job, $productId, $sessionToken, $modelCategory, $selectedSize, $selectedColor);
        }

        $productViews = $this->imageValidator->getEncodedProductViews($productId);
        if (count($productViews) < 4) {
            return $job
                ->setSuccess(false)
                ->setStatus(TryonJobInterface::STATUS_FAILED)
                ->setErrorCode('PRODUCT_VIEW_IMAGES_MISSING')
                ->setMessage('This product is not eligible for virtual try-on because all four product views have not been uploaded.');
        }

        $product = $this->productRepository->getById($productId);

        $response = $this->aiClient->post('/internal/tryon', [
            'product_id' => $productId,
            'sku' => (string)$product->getSku(),
            'product_name' => (string)$product->getName(),
            'classification' => $eligibility->getClassification(),
            'garment_category' => $eligibility->getGarmentCategory(),
            'model_category' => strtoupper(trim($modelCategory)),
            'selected_size' => $selectedSize,
            'selected_color' => $selectedColor,
            'session_token' => $sessionToken,
            'product_views' => $productViews,
            'other_highlight_note' => (string)$product->getData('vto_other_highlight_note'),
        ]);

        if (!($response['success'] ?? false)) {
            return $job
                ->setSuccess(false)
                ->setStatus(TryonJobInterface::STATUS_FAILED)
                ->setErrorCode((string)($response['error_code'] ?? 'TRYON_FAILED'))
                ->setMessage((string)($response['message'] ?? 'Virtual try-on could not be started.'));
        }

        $jobId = (string)($response['job_id'] ?? '');
        $status = (string)($response['status'] ?? TryonJobInterface::STATUS_PENDING);

        $this->recordJob($jobId, $productId, $sessionToken, $modelCategory, $selectedSize, $status);

        return $job
            ->setSuccess(true)
            ->setJobId($jobId)
            ->setStatus($status)
            ->setProgressPercent((int)($response['progress_percent'] ?? 10))
            ->setMessage((string)($response['message'] ?? 'Virtual try-on job queued.'));
    }

    /**
     * Resolve the exact garment image path for the selected color when the product has multiple color options.
     * Falls back to the default product FRONT image when single-color or no color mapping exists.
     *
     * @return array{path: string, color_used: ?string}
     */
    private function resolveGarmentImageForColor(int $productId, ?string $selectedColor): array
    {
        $mediaDir = $this->filesystem->getDirectoryRead(DirectoryList::MEDIA);
        $cleanColor = trim(ltrim((string)$selectedColor, ': '));
        $colorKey = strtolower($cleanColor);

        if ($colorKey !== '') {
            try {
                $product = $this->productRepository->getById($productId);
                $colorAttr = $this->config->getColorAttribute();
                $colorImagesAttr = $this->config->getColorImagesAttribute();

                $rawColors = trim((string)$product->getData($colorAttr));
                $colorList = array_filter(array_map('trim', explode(',', $rawColors)));

                // 1. Optional configured JSON color->image map attribute
                if ($colorImagesAttr !== '') {
                    $rawMap = trim((string)$product->getData($colorImagesAttr));
                    $decodedMap = $rawMap !== '' ? json_decode($rawMap, true) : null;
                    if (is_array($decodedMap) && (count($decodedMap) > 1 || count($colorList) > 1)) {
                        foreach ($decodedMap as $mapColor => $relFile) {
                            if (strtolower(trim((string)$mapColor)) === $colorKey) {
                                $relPath = 'catalog/product/' . ltrim(str_replace('\\/', '/', (string)$relFile), '/');
                                $absPath = $mediaDir->getAbsolutePath($relPath);
                                if (is_file($absPath)) {
                                    return ['path' => $absPath, 'color_used' => (string)$mapColor];
                                }
                            }
                        }
                    }
                }

                // 2. Standard Magento configurable product child image lookup
                if ($product->getTypeId() === \Magento\ConfigurableProduct\Model\Product\Type\Configurable::TYPE_CODE) {
                    $typeInstance = $product->getTypeInstance();
                    if (method_exists($typeInstance, 'getUsedProducts')) {
                        foreach ($typeInstance->getUsedProducts($product) as $child) {
                            $childColor = '';
                            $attrObj = $child->getResource()->getAttribute($colorAttr);
                            if ($attrObj && $attrObj->usesSource()) {
                                $txt = $child->getAttributeText($colorAttr);
                                $childColor = is_string($txt) ? trim($txt) : '';
                            } else {
                                $childColor = trim((string)$child->getData($colorAttr));
                            }
                            if (strtolower($childColor) === $colorKey) {
                                $img = trim((string)$child->getImage());
                                if ($img !== '' && $img !== 'no_selection') {
                                    $absPath = $mediaDir->getAbsolutePath('catalog/product/' . ltrim($img, '/'));
                                    if (is_file($absPath)) {
                                        return ['path' => $absPath, 'color_used' => $childColor];
                                    }
                                }
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                // Fall back to default product image below
            }
        }

        $views = $this->imageValidator->getProductViews($productId);
        $frontRel = (string)($views['FRONT']['image_path'] ?? '');
        $garmentPath = $frontRel !== '' ? $mediaDir->getAbsolutePath($frontRel) : '';
        return ['path' => $garmentPath, 'color_used' => null];
    }

    private function runPhotoroomTryon(
        TryonJobInterface $job,
        int $productId,
        string $sessionToken,
        string $modelCategory,
        ?string $selectedSize,
        ?string $selectedColor
    ): TryonJobInterface {
        $safeToken = preg_replace('/[^a-f0-9]/i', '', $sessionToken) ?: '';
        $sessionDir = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR)->getAbsolutePath('vto_sessions/' . $safeToken);
        $personMatches = $safeToken !== '' ? glob($sessionDir . '/FRONT.*') : [];
        $personPath = !empty($personMatches) ? (string)$personMatches[0] : '';

        if ($personPath === '' || !is_file($personPath)) {
            return $job
                ->setSuccess(false)
                ->setStatus(TryonJobInterface::STATUS_FAILED)
                ->setErrorCode('INVALID_IMAGE')
                ->setMessage('Customer photograph session expired or not found. Please re-upload your Front View photo.');
        }

        $resolved = $this->resolveGarmentImageForColor($productId, $selectedColor);
        $garmentPath = $resolved['path'];
        $colorUsed = $resolved['color_used'];

        if ($garmentPath === '' || !is_file($garmentPath)) {
            return $job
                ->setSuccess(false)
                ->setStatus(TryonJobInterface::STATUS_FAILED)
                ->setErrorCode('PRODUCT_VIEW_IMAGES_MISSING')
                ->setMessage('This product does not have a valid image uploaded for Virtual Try-On.');
        }

        $prResult = $this->photoroomClient->virtualTryOn($garmentPath, $personPath);
        if (!($prResult['success'] ?? false)) {
            return $job
                ->setSuccess(false)
                ->setStatus(TryonJobInterface::STATUS_FAILED)
                ->setErrorCode((string)($prResult['error_code'] ?? 'TRYON_FAILED'))
                ->setMessage((string)($prResult['message'] ?? 'PhotoRoom virtual try-on failed.'));
        }

        $jobId = 'pr_' . bin2hex(random_bytes(12));
        $ext = (string)($prResult['ext'] ?? 'jpg');
        $resultsDir = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR)->getAbsolutePath('vto_results');
        if (!is_dir($resultsDir)) {
            @mkdir($resultsDir, 0775, true);
        }

        $resultFile = $resultsDir . '/' . $jobId . '.' . $ext;
        file_put_contents($resultFile, (string)$prResult['image_bytes']);

        $colorNote = $colorUsed !== null
            ? 'Selected color matched: ' . $colorUsed . '.'
            : 'Using default product image.';

        $meta = [
            'job_id' => $jobId,
            'status' => TryonJobInterface::STATUS_COMPLETED,
            'file' => $resultFile,
            'mime' => (string)($prResult['mime'] ?? 'image/jpeg'),
            'provider_used' => (string)($prResult['provider_used'] ?? 'photoroom_virtual_tryon_sandbox'),
            'selected_color' => $colorUsed,
            'multi_view_limitation_note' => 'Generated via PhotoRoom Virtual Try-On API using your Front View photo. ' . $colorNote,
        ];
        file_put_contents($resultsDir . '/' . $jobId . '.meta.json', json_encode($meta));

        $this->recordJob($jobId, $productId, $safeToken, $modelCategory, $selectedSize, TryonJobInterface::STATUS_COMPLETED);

        return $job
            ->setSuccess(true)
            ->setJobId($jobId)
            ->setStatus(TryonJobInterface::STATUS_COMPLETED)
            ->setProgressPercent(100)
            ->setMessage('PhotoRoom virtual try-on completed' . ($colorUsed ? ' (' . $colorUsed . ')' : '') . '.');
    }

    public function getJobStatus(string $jobId): TryonJobInterface
    {
        /** @var TryonJobInterface $job */
        $job = $this->jobFactory->create();
        $job->setJobId($jobId);

        if (str_starts_with($jobId, 'pr_')) {
            $meta = $this->loadLocalMeta($jobId);
            if ($meta === null) {
                return $job
                    ->setSuccess(false)
                    ->setStatus(TryonJobInterface::STATUS_FAILED)
                    ->setErrorCode('TRYON_FAILED')
                    ->setMessage('PhotoRoom try-on job not found or expired.');
            }
            return $job
                ->setSuccess(true)
                ->setStatus(TryonJobInterface::STATUS_COMPLETED)
                ->setProgressPercent(100)
                ->setMessage('PhotoRoom virtual try-on completed.');
        }

        $response = $this->aiClient->get('/internal/jobs/' . rawurlencode($jobId));
        if (!($response['success'] ?? false) && empty($response['status'])) {
            return $job
                ->setSuccess(false)
                ->setStatus(TryonJobInterface::STATUS_FAILED)
                ->setErrorCode((string)($response['error_code'] ?? 'AI_SERVICE_UNAVAILABLE'))
                ->setMessage((string)($response['message'] ?? 'Unable to retrieve job status.'));
        }

        $status = (string)($response['status'] ?? TryonJobInterface::STATUS_PROCESSING);
        $this->updateJobStatus($jobId, $status, $response['error_code'] ?? null);

        return $job
            ->setSuccess((bool)($response['success'] ?? true))
            ->setStatus($status)
            ->setProgressPercent((int)($response['progress_percent'] ?? 0))
            ->setErrorCode(isset($response['error_code']) ? (string)$response['error_code'] : null)
            ->setMessage((string)($response['message'] ?? ''));
    }

    public function getJobResult(string $jobId): TryonResultInterface
    {
        /** @var TryonResultInterface $result */
        $result = $this->resultFactory->create();
        $result->setJobId($jobId);

        if (str_starts_with($jobId, 'pr_')) {
            $meta = $this->loadLocalMeta($jobId);
            if ($meta === null || !is_file((string)($meta['file'] ?? ''))) {
                return $result
                    ->setSuccess(false)
                    ->setStatus(TryonJobInterface::STATUS_FAILED)
                    ->setErrorCode('TRYON_FAILED')
                    ->setMessage('PhotoRoom try-on result not found or expired.');
            }
            $raw = file_get_contents((string)$meta['file']);
            if ($raw === false) {
                return $result
                    ->setSuccess(false)
                    ->setStatus(TryonJobInterface::STATUS_FAILED)
                    ->setErrorCode('TRYON_FAILED')
                    ->setMessage('Unable to read generated try-on image.');
            }
            return $result
                ->setSuccess(true)
                ->setStatus(TryonJobInterface::STATUS_COMPLETED)
                ->setResultImageBase64(base64_encode($raw))
                ->setMultiViewLimitationNote((string)($meta['multi_view_limitation_note'] ?? ''))
                ->setProviderUsed((string)($meta['provider_used'] ?? 'photoroom_virtual_tryon_sandbox'))
                ->setMessage('Virtual try-on completed via PhotoRoom.');
        }

        $response = $this->aiClient->get('/internal/jobs/' . rawurlencode($jobId) . '/result');
        if (!($response['success'] ?? false)) {
            return $result
                ->setSuccess(false)
                ->setStatus((string)($response['status'] ?? TryonJobInterface::STATUS_FAILED))
                ->setErrorCode((string)($response['error_code'] ?? 'TRYON_FAILED'))
                ->setMessage((string)($response['message'] ?? 'Virtual try-on result is not available.'));
        }

        $this->updateJobStatus($jobId, TryonJobInterface::STATUS_COMPLETED, null);

        return $result
            ->setSuccess(true)
            ->setStatus(TryonJobInterface::STATUS_COMPLETED)
            ->setResultImageBase64(isset($response['result_image_base64']) ? (string)$response['result_image_base64'] : null)
            ->setMultiViewLimitationNote(isset($response['multi_view_limitation_note']) ? (string)$response['multi_view_limitation_note'] : null)
            ->setProviderUsed(isset($response['provider_used']) ? (string)$response['provider_used'] : null)
            ->setMessage((string)($response['message'] ?? 'Virtual try-on completed.'));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadLocalMeta(string $jobId): ?array
    {
        $safeId = preg_replace('/[^a-z0-9_]/i', '', $jobId) ?: '';
        if ($safeId === '') {
            return null;
        }
        $metaFile = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR)->getAbsolutePath('vto_results/' . $safeId . '.meta.json');
        if (!is_file($metaFile)) {
            return null;
        }
        $decoded = json_decode((string)file_get_contents($metaFile), true);
        return is_array($decoded) ? $decoded : null;
    }

    private function recordJob(
        string $jobId,
        int $productId,
        string $sessionToken,
        string $modelCategory,
        ?string $selectedSize,
        string $status
    ): void {
        try {
            $conn = $this->resourceConnection->getConnection();
            $table = $this->resourceConnection->getTableName('VTO_TRYON_JOBS');
            $expiresAt = gmdate('Y-m-d H:i:s', time() + ($this->config->getRetentionHours() * 3600));
            $conn->insert($table, [
                'job_id' => $jobId,
                'product_id' => $productId,
                'customer_session_token' => $sessionToken,
                'model_category' => strtoupper(trim($modelCategory)),
                'selected_size' => $selectedSize,
                'status' => $status,
                'expires_at' => $expiresAt,
            ]);
        } catch (\Throwable) {
        }
    }

    private function updateJobStatus(string $jobId, string $status, ?string $errorCode): void
    {
        try {
            $conn = $this->resourceConnection->getConnection();
            $table = $this->resourceConnection->getTableName('VTO_TRYON_JOBS');
            $conn->update(
                $table,
                ['status' => $status, 'error_code' => $errorCode],
                ['job_id = ?' => $jobId]
            );
        } catch (\Throwable) {
        }
    }
}
