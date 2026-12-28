<?php
declare(strict_types=1);

namespace VirtualTryOn\FashionAI\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use VirtualTryOn\FashionAI\Api\EligibilityManagementInterface;
use VirtualTryOn\FashionAI\Api\RecommendationManagementInterface;
use VirtualTryOn\FashionAI\Model\Attribute\Source\CompatibilityClassification;

class RecommendationManagement implements RecommendationManagementInterface
{
    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly EligibilityManagementInterface $eligibilityManagement,
        private readonly CatalogueInference $catalogueInference,
        private readonly AiClient $aiClient,
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly ProductCollectionFactory $productCollectionFactory
    ) {
    }

    public function recommend(
        string $modelCategory,
        ?string $occasion = null,
        ?string $theme = null,
        ?string $colorPreference = null,
        ?string $stylePreference = null,
        ?string $sizePreference = null,
        ?string $productCategory = null,
        ?string $sessionToken = null,
        ?int $currentProductId = null
    ): array {
        if (!$this->config->isEnabled()) {
            return ['success' => false, 'error_code' => 'AI_SERVICE_UNAVAILABLE', 'message' => 'Try_on is currently disabled.', 'recommendations' => []];
        }

        $productList = $this->productCollectionFactory->create()
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToSelect(['name', 'price', 'small_image', 'short_description', 'description', 'kcart_colors', 'kcart_sizes', 'kcart_garment_type', 'vto_classification', 'vto_garment_category', 'vto_tryon_required']);

        $mediaBase = $this->storeManager->getStore()->getBaseUrl(UrlInterface::URL_TYPE_MEDIA) . 'catalog/product';
        $targetModel = strtoupper(trim($modelCategory ?: 'MALE'));
        $colorFilter = strtolower(trim((string)$colorPreference));
        $catFilter = strtolower(trim((string)$productCategory));
        $sizeFilter = strtolower(trim((string)$sizePreference));
        $excludeId = (int)($currentProductId ?? 0);

        $catalogueItems = [];
        $relatedIds = [];
        if ($excludeId > 0) {
            try {
                $currentProduct = $this->productRepository->getById($excludeId);
                foreach ($currentProduct->getRelatedProducts() as $rel) {
                    $relatedIds[(int)$rel->getId()] = true;
                }
            } catch (\Throwable) {
            }
        }

        foreach ($productList as $product) {
            $productId = (int)$product->getId();
            if ($excludeId > 0 && $productId === $excludeId) {
                continue;
            }
            $classification = $this->catalogueInference->inferClassification($product);
            $garmentCategory = $this->catalogueInference->inferGarmentCategory($product);
            $colors = $this->catalogueInference->extractProductColors($product);
            $sizes = $this->catalogueInference->extractProductSizes($product);
            $eligibility = $this->eligibilityManagement->getEligibility($productId);
            $smallImg = (string)$product->getSmallImage();
            $imgUrl = ($smallImg && $smallImg !== 'no_selection') ? $mediaBase . $smallImg : '';

            $catalogueItems[] = [
                'product_id' => $productId,
                'sku' => (string)$product->getSku(),
                'name' => (string)$product->getName(),
                'price' => (float)$product->getPrice(),
                'url' => (string)$product->getProductUrl(),
                'image_url' => $imgUrl,
                'classification' => $classification,
                'garment_category' => $garmentCategory,
                'color' => implode(', ', $colors),
                'colors' => $colors,
                'tryon_eligible' => $eligibility->getEligible(),
                'is_related' => isset($relatedIds[$productId]),
                'available_sizes' => $sizes,
            ];
        }

        if (!$this->config->isPhotoroomEnabled()) {
            $response = $this->aiClient->post('/internal/recommendations', [
                'model_category' => $targetModel,
                'occasion' => $occasion,
                'theme' => $theme,
                'color_preference' => $colorPreference,
                'style_preference' => $stylePreference,
                'size_preference' => $sizePreference,
                'product_category' => $productCategory,
                'session_token' => $sessionToken,
                'catalogue' => $catalogueItems,
            ]);
            if (($response['success'] ?? false) && !empty($response['recommendations'])) {
                return $response;
            }
        }

        $matched = array_values(array_filter($catalogueItems, function (array $item) use ($targetModel, $colorFilter, $catFilter, $sizeFilter): bool {
            if (!empty($item['is_related'])) {
                return true;
            }
            $cls = $item['classification'];
            $modelOk = match ($targetModel) {
                'MALE'   => in_array($cls, [CompatibilityClassification::MALE_EXCLUSIVE, CompatibilityClassification::UNISEX], true),
                'FEMALE' => in_array($cls, [CompatibilityClassification::FEMALE_EXCLUSIVE, CompatibilityClassification::UNISEX], true),
                'KIDS'   => in_array($cls, [CompatibilityClassification::KIDS_EXCLUSIVE, CompatibilityClassification::UNISEX], true),
                default  => true,
            };
            if (!$modelOk) {
                return false;
            }
            if ($catFilter !== '' && strtolower($item['garment_category']) !== $catFilter) {
                return false;
            }
            if ($colorFilter !== '' && !str_contains(strtolower($item['color'] . ' ' . $item['name']), $colorFilter)) {
                return false;
            }
            if ($sizeFilter !== '' && !in_array($sizeFilter, array_map('strtolower', $item['available_sizes']), true)) {
                return false;
            }
            return true;
        }));

        // If strict category filter yielded too few items on a PDP, broaden to related same-gender/unisex products
        if ($excludeId > 0 && count($matched) < 4) {
            $seen = array_flip(array_column($matched, 'product_id'));
            foreach ($catalogueItems as $item) {
                if (isset($seen[$item['product_id']])) {
                    continue;
                }
                $cls = $item['classification'];
                $modelOk = match ($targetModel) {
                    'MALE'   => in_array($cls, [CompatibilityClassification::MALE_EXCLUSIVE, CompatibilityClassification::UNISEX], true),
                    'FEMALE' => in_array($cls, [CompatibilityClassification::FEMALE_EXCLUSIVE, CompatibilityClassification::UNISEX], true),
                    default  => true,
                };
                if ($modelOk) {
                    $matched[] = $item;
                    $seen[$item['product_id']] = true;
                }
                if (count($matched) >= 8) {
                    break;
                }
            }
        }

        usort($matched, function (array $a, array $b) use ($colorFilter): int {
            $aColorMatch = ($colorFilter !== '' && str_contains(strtolower($a['color']), $colorFilter)) ? 1 : 0;
            $bColorMatch = ($colorFilter !== '' && str_contains(strtolower($b['color']), $colorFilter)) ? 1 : 0;
            return ($b['is_related'] <=> $a['is_related'])
                ?: ($b['tryon_eligible'] <=> $a['tryon_eligible'])
                ?: ($bColorMatch <=> $aColorMatch)
                ?: ($a['product_id'] <=> $b['product_id']);
        });

        $matched = array_slice($matched, 0, 12);

        return [
            'success' => true,
            'message' => empty($matched) ? 'No compatible products found for these filters.' : 'Found ' . count($matched) . ' related & compatible item(s).',
            'recommendations' => $matched,
        ];
    }
}
