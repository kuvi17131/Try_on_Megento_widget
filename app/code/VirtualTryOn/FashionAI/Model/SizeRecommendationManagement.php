<?php
declare(strict_types=1);

namespace VirtualTryOn\FashionAI\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use VirtualTryOn\FashionAI\Api\Data\SizeRecommendationResultInterface;
use VirtualTryOn\FashionAI\Api\Data\SizeRecommendationResultInterfaceFactory;
use VirtualTryOn\FashionAI\Api\SizeRecommendationManagementInterface;

class SizeRecommendationManagement implements SizeRecommendationManagementInterface
{
    /**
     * Standard regular-fit reference midpoints (cm / kg) when a product has no custom size chart.
     */
    private const REGULAR_FIT_UPPER = [
        'XS'  => ['chest' => 86,  'waist' => 72,  'height' => 162, 'weight' => 52],
        'S'   => ['chest' => 92,  'waist' => 78,  'height' => 168, 'weight' => 60],
        'M'   => ['chest' => 98,  'waist' => 84,  'height' => 174, 'weight' => 70],
        'L'   => ['chest' => 104, 'waist' => 90,  'height' => 180, 'weight' => 80],
        'XL'  => ['chest' => 112, 'waist' => 98,  'height' => 184, 'weight' => 92],
        'XXL' => ['chest' => 120, 'waist' => 106, 'height' => 188, 'weight' => 104],
    ];

    private const REGULAR_FIT_BOTTOM = [
        'XS'  => ['waist' => 70,  'chest' => 86,  'height' => 162, 'weight' => 52],
        'S'   => ['waist' => 76,  'chest' => 92,  'height' => 168, 'weight' => 60],
        'M'   => ['waist' => 82,  'chest' => 98,  'height' => 174, 'weight' => 70],
        'L'   => ['waist' => 88,  'chest' => 104, 'height' => 180, 'weight' => 80],
        'XL'  => ['waist' => 96,  'chest' => 112, 'height' => 184, 'weight' => 92],
        'XXL' => ['waist' => 104, 'chest' => 120, 'height' => 188, 'weight' => 104],
    ];

    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly SizeRecommendationResultInterfaceFactory $resultFactory,
        private readonly Config $config
    ) {
    }

    public function recommendSize(
        int $productId,
        ?float $waistCm = null,
        ?float $chestCm = null,
        ?float $heightCm = null,
        ?float $weightKg = null
    ): SizeRecommendationResultInterface {
        /** @var SizeRecommendationResultInterface $result */
        $result = $this->resultFactory->create();

        try {
            $product = $this->productRepository->getById($productId);
        } catch (NoSuchEntityException) {
            return $result
                ->setSuccess(false)
                ->setErrorCode('PRODUCT_NOT_FOUND')
                ->setReason('Product was not found.');
        }

        // Gather user inputs
        $inputs = array_filter([
            'chest' => ($chestCm !== null && $chestCm > 0) ? $chestCm : null,
            'waist' => ($waistCm !== null && $waistCm > 0) ? $waistCm : null,
            'height' => ($heightCm !== null && $heightCm > 0) ? $heightCm : null,
            'weight' => ($weightKg !== null && $weightKg > 0) ? $weightKg : null,
        ], fn($v) => $v !== null);

        // Extract available sizes from product
        $availableSizes = $this->extractAvailableSizes($product);
        if (count($availableSizes) === 1 && stripos($availableSizes[0], 'free') !== false) {
            return $result
                ->setSuccess(true)
                ->setRecommendedSize($availableSizes[0])
                ->setIsEstimate(false)
                ->setConfidence(1.0)
                ->setReason('This product comes in ' . $availableSizes[0] . ' (one size fits most).');
        }

        if (empty($inputs)) {
            return $result
                ->setSuccess(false)
                ->setErrorCode('SIZE_DATA_INSUFFICIENT')
                ->setReason('Please enter at least one body measurement (chest, waist, height, or weight) to get a size recommendation.');
        }

        // 1. Prefer product's custom size chart if mentioned on the site
        $sizeChartRaw = trim((string)$product->getData('vto_size_chart'));
        $customChart = null;
        if ($sizeChartRaw !== '') {
            $decoded = json_decode($sizeChartRaw, true);
            if (is_array($decoded) && !empty($decoded)) {
                $customChart = $this->normalizeChart($decoded);
            }
        }

        $isEstimate = false;
        if ($customChart !== null && !empty($customChart)) {
            $chart = $customChart;
        } else {
            if (!$this->config->isSizeFallbackEnabled()) {
                return $result
                    ->setSuccess(false)
                    ->setErrorCode('SIZE_CHART_MISSING')
                    ->setReason('This product does not have a size chart configured.');
            }
            $isEstimate = true;
            $chart = $this->getRegularFitChart($product);
        }

        // Filter chart to available product sizes when matching sizes exist
        if (!empty($availableSizes)) {
            $availUpper = array_map('strtoupper', $availableSizes);
            $filtered = [];
            foreach ($chart as $sz => $metrics) {
                if (in_array(strtoupper((string)$sz), $availUpper, true)) {
                    $filtered[$sz] = $metrics;
                }
            }
            if (!empty($filtered)) {
                $chart = $filtered;
            }
        }

        // Weighted distance scoring (prioritize chest for tops/upper, waist for bottoms)
        $isBottom = $this->isBottomGarment($product);
        $weights = [
            'chest'  => $isBottom ? 0.5 : 2.2,
            'waist'  => $isBottom ? 2.2 : 1.0,
            'height' => 0.7,
            'weight' => 1.0,
        ];

        $bestSize = null;
        $bestScore = PHP_FLOAT_MAX;
        $comparison = [];

        foreach ($chart as $sizeLabel => $ref) {
            $totalWeighted = 0.0;
            $weightSum = 0.0;
            $diffs = [];

            foreach ($inputs as $metric => $userVal) {
                if (!isset($ref[$metric]) || $ref[$metric] <= 0) {
                    continue;
                }
                $refVal = (float)$ref[$metric];
                $relDiff = abs($userVal - $refVal) / $refVal;
                $w = $weights[$metric] ?? 1.0;
                $totalWeighted += $relDiff * $w;
                $weightSum += $w;
                $diffs[$metric] = [
                    'entered' => $userVal,
                    'standard' => $refVal,
                    'diff' => round($userVal - $refVal, 1),
                ];
            }

            if ($weightSum <= 0.0) {
                continue;
            }

            $score = $totalWeighted / $weightSum;
            $comparison[$sizeLabel] = $diffs;
            if ($score < $bestScore) {
                $bestScore = $score;
                $bestSize = (string)$sizeLabel;
            }
        }

        if ($bestSize === null) {
            return $result
                ->setSuccess(false)
                ->setErrorCode('SIZE_DATA_INSUFFICIENT')
                ->setReason('Could not match your measurements to a size. Please enter chest or waist in cm.');
        }

        $confidence = round(max(0.45, min(0.98, 1.0 - $bestScore * 1.8)), 2);

        $enteredSummaryParts = [];
        foreach ($inputs as $k => $v) {
            $unit = ($k === 'weight') ? ' kg' : ' cm';
            $enteredSummaryParts[] = ucfirst($k) . ' ' . $v . $unit;
        }
        $summary = implode(', ', $enteredSummaryParts);

        if ($isEstimate) {
            $reason = 'Matched (' . $summary . ') against a standard regular-fit size chart. '
                . 'Caution: No product-specific size chart is listed on the site, so this is an estimate — please consider your preferred fit (slim, regular, or relaxed) before ordering.';
        } else {
            $reason = 'Matched (' . $summary . ') directly against this product\'s size chart.';
        }

        return $result
            ->setSuccess(true)
            ->setRecommendedSize($bestSize)
            ->setReason($reason)
            ->setIsEstimate($isEstimate)
            ->setConfidence($confidence)
            ->setMeasurementComparisonJson(json_encode($comparison[$bestSize] ?? []) ?: null);
    }

    /**
     * @param \Magento\Catalog\Api\Data\ProductInterface $product
     * @return string[]
     */
    private function extractAvailableSizes($product): array
    {
        $sizeAttr = $this->config->getSizeAttribute();
        $raw = trim((string)$product->getData($sizeAttr));
        if ($raw === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $raw)), fn($s) => $s !== ''));
    }

    /**
     * @param \Magento\Catalog\Api\Data\ProductInterface $product
     */
    private function isBottomGarment($product): bool
    {
        $text = strtolower(
            ($this->config->getGarmentTypeAttribute() !== '' ? (string)$product->getData($this->config->getGarmentTypeAttribute()) : '') . ' '
            . (string)$product->getData('vto_garment_category') . ' '
            . (string)$product->getName()
        );
        return (bool)preg_match('/\b(bottom|pant|pants|trouser|trousers|jean|jeans|short|shorts|skirt|chino)\b/', $text);
    }

    /**
     * @param \Magento\Catalog\Api\Data\ProductInterface $product
     * @return array<string, array<string, float>>
     */
    private function getRegularFitChart($product): array
    {
        return $this->isBottomGarment($product) ? self::REGULAR_FIT_BOTTOM : self::REGULAR_FIT_UPPER;
    }

    /**
     * Normalize custom product size chart JSON into ['S' => ['chest' => 92, ...], ...].
     *
     * @param array<string, mixed> $raw
     * @return array<string, array<string, float>>
     */
    private function normalizeChart(array $raw): array
    {
        $out = [];
        foreach ($raw as $size => $vals) {
            if (!is_array($vals)) {
                continue;
            }
            $row = [];
            foreach ($vals as $k => $v) {
                $lk = strtolower(str_replace(['_cm', '_kg', ' '], '', (string)$k));
                if (is_numeric($v)) {
                    $row[$lk] = (float)$v;
                } elseif (is_array($v) && count($v) === 2 && is_numeric($v[0]) && is_numeric($v[1])) {
                    $row[$lk] = ((float)$v[0] + (float)$v[1]) / 2.0;
                }
            }
            if (!empty($row)) {
                $out[(string)$size] = $row;
            }
        }
        return $out;
    }
}
