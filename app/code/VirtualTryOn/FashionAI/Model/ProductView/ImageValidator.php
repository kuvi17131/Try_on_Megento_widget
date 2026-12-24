<?php
declare(strict_types=1);

namespace VirtualTryOn\FashionAI\Model\ProductView;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Filesystem;
use VirtualTryOn\FashionAI\Model\AiClient;
use VirtualTryOn\FashionAI\Model\Config;

class ImageValidator
{
    public const VIEW_ATTRIBUTES = [
        'FRONT' => 'vto_view_front',
        'BACK' => 'vto_view_back',
        'SIDE_1' => 'vto_view_side1',
        'SIDE_2' => 'vto_view_side2',
    ];

    public const OPTIONAL_VIEW_ATTRIBUTES = [
        'OTHER' => 'vto_view_other',
    ];

    public const STATUS_VALID = 'VALID';
    public const STATUS_INVALID = 'INVALID';
    public const STATUS_PENDING = 'PENDING';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Filesystem $filesystem,
        private readonly Config $config,
        private readonly AiClient $aiClient,
        private readonly ProductRepositoryInterface $productRepository
    ) {
    }

    private function resolveFromGallery(ProductInterface $product): array
    {
        $mediaDir = $this->filesystem->getDirectoryRead(DirectoryList::MEDIA);
        $resolved = [];
        foreach (self::VIEW_ATTRIBUTES as $viewType => $attrCode) {
            $rel = trim((string)$product->getData($attrCode));
            if ($rel !== '' && $rel !== 'no_selection' && $mediaDir->isExist('catalog/product/' . ltrim($rel, '/'))) {
                $resolved[$viewType] = 'catalog/product/' . ltrim($rel, '/');
            }
        }
        $galleryFiles = [];
        try {
            $full = $this->productRepository->getById((int)$product->getId());
            foreach ($full->getMediaGalleryEntries() ?: [] as $entry) {
                $f = ltrim((string)$entry->getFile(), '/');
                if ($f !== '' && $mediaDir->isExist('catalog/product/' . $f)) {
                    $galleryFiles[] = 'catalog/product/' . $f;
                }
            }
        } catch (\Throwable) {}
        if (empty($galleryFiles)) {
            $main = trim((string)$product->getImage());
            if ($main !== '' && $main !== 'no_selection' && $mediaDir->isExist('catalog/product/' . ltrim($main, '/'))) {
                $galleryFiles[] = 'catalog/product/' . ltrim($main, '/');
            }
        }
        if (!empty($galleryFiles)) {
            foreach (['FRONT', 'BACK', 'SIDE_1', 'SIDE_2'] as $idx => $vt) {
                if (empty($resolved[$vt])) {
                    $resolved[$vt] = $galleryFiles[$idx] ?? $galleryFiles[0];
                }
            }
        }
        return $resolved;
    }

    public function validateAndSyncProductViews(ProductInterface $product): array
    {
        $productId = (int)$product->getId();
        $sku = (string)$product->getSku();
        $mediaDir = $this->filesystem->getDirectoryRead(DirectoryList::MEDIA);
        $resolved = $this->resolveFromGallery($product);
        $missing = [];
        $invalid = [];
        foreach (array_keys(self::VIEW_ATTRIBUTES) as $viewType) {
            $path = $resolved[$viewType] ?? '';
            if ($path === '' || !$mediaDir->isExist($path)) {
                $missing[] = $viewType;
                $this->upsertViewRecord($productId, $sku, $viewType, '', self::STATUS_INVALID, 'PRODUCT_VIEW_IMAGES_MISSING');
                continue;
            }
            $this->upsertViewRecord($productId, $sku, $viewType, $path, self::STATUS_VALID, null);
        }
        return ['valid' => empty($missing) && empty($invalid), 'missing' => $missing, 'invalid' => $invalid];
    }

    public function getProductViews(int $productId): array
    {
        $conn = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('VTO_PRODUCT_VIEWS');
        $rows = [];
        try {
            $rows = $conn->fetchAll($conn->select()->from($table)->where('product_id = ?', $productId));
        } catch (\Throwable) {}
        $mapped = [];
        foreach ($rows as $row) {
            if (!empty($row['image_path'])) {
                $mapped[(string)$row['view_type']] = $row;
            }
        }
        if (count($mapped) < 4) {
            try {
                $product = $this->productRepository->getById($productId);
                $resolved = $this->resolveFromGallery($product);
                foreach (array_keys(self::VIEW_ATTRIBUTES) as $viewType) {
                    if (empty($mapped[$viewType]['image_path']) && !empty($resolved[$viewType])) {
                        $mapped[$viewType] = [
                            'product_id' => $productId,
                            'sku' => (string)$product->getSku(),
                            'view_type' => $viewType,
                            'image_path' => $resolved[$viewType],
                            'validation_status' => self::STATUS_VALID,
                            'validation_error' => null,
                        ];
                    }
                }
            } catch (\Throwable) {}
        }
        return $mapped;
    }

    public function getEncodedProductViews(int $productId): array
    {
        $mediaDir = $this->filesystem->getDirectoryRead(DirectoryList::MEDIA);
        $records = $this->getProductViews($productId);
        $encoded = [];
        foreach (array_merge(array_keys(self::VIEW_ATTRIBUTES), array_keys(self::OPTIONAL_VIEW_ATTRIBUTES)) as $viewType) {
            $path = (string)($records[$viewType]['image_path'] ?? '');
            if ($path !== '' && $mediaDir->isExist($path)) {
                $raw = @file_get_contents($mediaDir->getAbsolutePath($path));
                if ($raw !== false) {
                    $encoded[$viewType] = base64_encode($raw);
                }
            }
        }
        return $encoded;
    }

    private function upsertViewRecord(int $productId, string $sku, string $viewType, string $imagePath, string $status, ?string $error): void
    {
        try {
            $conn = $this->resourceConnection->getConnection();
            $table = $this->resourceConnection->getTableName('VTO_PRODUCT_VIEWS');
            $conn->insertOnDuplicate(
                $table,
                ['product_id' => $productId, 'sku' => $sku, 'view_type' => $viewType, 'image_path' => $imagePath, 'validation_status' => $status, 'validation_error' => $error],
                ['sku', 'image_path', 'validation_status', 'validation_error']
            );
        } catch (\Throwable) {
            // Never block standalone Admin product saves if the widget tracking table is unavailable.
        }
    }
}
