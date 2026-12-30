<?php
declare(strict_types=1);

namespace VirtualTryOn\FashionAI\Model;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use VirtualTryOn\FashionAI\Model\Attribute\Source\CompatibilityClassification;

class CatalogueInference
{
    private array $categoryNameCache = [];

    public function __construct(
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly Config $config,
        private readonly ProductCollectionFactory $productCollectionFactory
    ) {
    }

    public function inferClassification(ProductInterface $product): string
    {
        $explicit = trim((string)$product->getData('vto_classification'));
        if ($explicit !== '') {
            return $explicit;
        }

        $productCatIds = array_map('intval', (array)$product->getCategoryIds());

        $kidsIds = $this->config->getKidsCategoryIds();
        if (!empty($kidsIds) && !empty(array_intersect($kidsIds, $productCatIds))) {
            return CompatibilityClassification::KIDS_EXCLUSIVE;
        }

        $femaleIds = $this->config->getFemaleCategoryIds();
        if (!empty($femaleIds) && !empty(array_intersect($femaleIds, $productCatIds))) {
            return CompatibilityClassification::FEMALE_EXCLUSIVE;
        }

        $maleIds = $this->config->getMaleCategoryIds();
        if (!empty($maleIds) && !empty(array_intersect($maleIds, $productCatIds))) {
            return CompatibilityClassification::MALE_EXCLUSIVE;
        }

        $unisexIds = $this->config->getUnisexCategoryIds();
        if (!empty($unisexIds) && !empty(array_intersect($unisexIds, $productCatIds))) {
            return CompatibilityClassification::UNISEX;
        }

        $text = strtolower($this->collectProductContextText($product, $productCatIds));
        if (preg_match('/\b(kids|kid|children|child|boys|boy|girls|girl|toddler|junior|infant)\b/', $text)) {
            return CompatibilityClassification::KIDS_EXCLUSIVE;
        }
        if (preg_match('/\b(women|woman|female|ladies|lady|saree|sari|chudidhar|churidar|kurti|handbag|blouse|lehenga)\b/', $text)) {
            return CompatibilityClassification::FEMALE_EXCLUSIVE;
        }
        if (preg_match('/\b(men|man|male|gents|gentleman|dhoti|veshti|sherwani|kurta\s*pajama)\b/', $text)) {
            return CompatibilityClassification::MALE_EXCLUSIVE;
        }

        return CompatibilityClassification::UNISEX;
    }

    public function inferGarmentCategory(ProductInterface $product): string
    {
        $explicit = trim((string)$product->getData('vto_garment_category'));
        if ($explicit !== '') {
            return strtolower($explicit);
        }

        $garmentTypeAttr = $this->config->getGarmentTypeAttribute();
        if ($garmentTypeAttr !== '') {
            $customType = $this->readAttributeLabel($product, $garmentTypeAttr);
            if ($customType !== '') {
                return strtolower($customType);
            }
        }

        $productCatIds = array_map('intval', (array)$product->getCategoryIds());
        $text = strtolower($this->collectProductContextText($product, $productCatIds));

        $keywordMap = [
            'sunglasses' => ['sunglass', 'shades'],
            'spectacles' => ['spectacle', 'eyeglass', 'reading glass', 'optical frame'],
            'handbag'    => ['handbag', 'tote bag', 'shoulder bag', 'clutch', 'purse'],
            'belt'       => ['belt', 'waistband'],
            'scarf'      => ['scarf', 'wrap'],
            'watch'      => ['watch', 'chronograph', 'timepiece'],
            'wallet'     => ['wallet', 'bifold'],
            'saree'      => ['saree', 'sari'],
            'kurti'      => ['kurti', 'kurta', 'anarkali'],
            'dress'      => ['dress', 'gown', 'frock'],
            'jeans'      => ['jeans', 'denim'],
            'trousers'   => ['trouser', 'pant', 'chino', 'slack'],
            'outerwear'  => ['coat', 'blazer', 'jacket', 'overshirt'],
            'tshirt'     => ['t-shirt', 'tshirt', 'tee', 'polo'],
            'shirt'      => ['shirt', 'blouse', 'top'],
        ];
        foreach ($keywordMap as $category => $keywords) {
            foreach ($keywords as $kw) {
                if (str_contains($text, $kw)) {
                    return $category;
                }
            }
        }
        return 'other';
    }

    public function extractProductColors(ProductInterface $product): array
    {
        $colors = [];
        $colorAttr = $this->config->getColorAttribute();

        if ($colorAttr !== '') {
            $this->appendColorsFromAttr($product, $colorAttr, $colors);
        }
        if ($colorAttr !== 'color') {
            $this->appendColorsFromAttr($product, 'color', $colors);
        }

        if ($product->getTypeId() === Configurable::TYPE_CODE) {
            $typeInstance = $product->getTypeInstance();
            if (method_exists($typeInstance, 'getUsedProducts')) {
                foreach ($typeInstance->getUsedProducts($product) as $child) {
                    $c = $this->readAttributeLabel($child, 'color');
                    if ($c !== '' && !in_array($c, $colors, true)) {
                        $colors[] = $c;
                    }
                    if ($colorAttr !== 'color') {
                        $cc = $this->readAttributeLabel($child, $colorAttr);
                        if ($cc !== '' && !in_array($cc, $colors, true)) {
                            $colors[] = $cc;
                        }
                    }
                }
            }
        }
        return $colors;
    }

    public function extractProductSizes(ProductInterface $product): array
    {
        $sizeAttr = $this->config->getSizeAttribute();
        if ($sizeAttr !== '') {
            $raw = $this->readAttributeLabel($product, $sizeAttr);
            if ($raw !== '') {
                $parsed = array_values(array_filter(array_map('trim', explode(',', $raw))));
                if (!empty($parsed)) {
                    return $parsed;
                }
            }
        }

        $chartJson = (string)$product->getData('vto_size_chart');
        if ($chartJson !== '') {
            $decoded = json_decode($chartJson, true);
            if (is_array($decoded) && !empty($decoded)) {
                return array_values(array_map('strval', array_keys($decoded)));
            }
        }

        $sizes = [];
        if ($sizeAttr !== 'size') {
            $sizeText = $this->readAttributeLabel($product, 'size');
            if ($sizeText !== '') {
                $sizes[] = $sizeText;
            }
        }

        if ($product->getTypeId() === Configurable::TYPE_CODE) {
            $typeInstance = $product->getTypeInstance();
            if (method_exists($typeInstance, 'getUsedProducts')) {
                foreach ($typeInstance->getUsedProducts($product) as $child) {
                    $s = $this->readAttributeLabel($child, $sizeAttr);
                    if ($s === '' && $sizeAttr !== 'size') {
                        $s = $this->readAttributeLabel($child, 'size');
                    }
                    if ($s !== '' && !in_array($s, $sizes, true)) {
                        $sizes[] = $s;
                    }
                }
            }
        }

        return !empty($sizes) ? $sizes : ['XS', 'S', 'M', 'L', 'XL', 'XXL'];
    }

    public function getDynamicCatalogueFilters(): array
    {
        $attrs = [
            'name', 'short_description', 'description',
            'color', 'size',
            'vto_classification', 'vto_garment_category',
        ];
        foreach ([$this->config->getColorAttribute(), $this->config->getSizeAttribute(), $this->config->getGarmentTypeAttribute()] as $extra) {
            if ($extra !== '' && !in_array($extra, $attrs, true)) {
                $attrs[] = $extra;
            }
        }

        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToFilter('status', Status::STATUS_ENABLED);
        $collection->addAttributeToSelect($attrs);

        $colors = [];
        $sizes = [];
        $categories = [];

        foreach ($collection as $product) {
            foreach ($this->extractProductColors($product) as $c) {
                $colors[$c] = true;
            }
            foreach ($this->extractProductSizes($product) as $s) {
                $sizes[$s] = true;
            }
            $cat = $this->inferGarmentCategory($product);
            if ($cat !== '') {
                $categories[$cat] = true;
            }
        }

        $colorList = array_keys($colors);
        $categoryList = array_keys($categories);
        sort($colorList);
        sort($categoryList);

        return [
            'colors' => $colorList,
            'sizes' => array_keys($sizes),
            'categories' => $categoryList,
        ];
    }

    private function appendColorsFromAttr(ProductInterface $product, string $attrCode, array &$colors): void
    {
        $raw = $this->readAttributeLabel($product, $attrCode);
        if ($raw === '') {
            return;
        }
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if ($part !== '' && !in_array($part, $colors, true)) {
                $colors[] = $part;
            }
        }
    }

    private function collectProductContextText(ProductInterface $product, array $categoryIds): string
    {
        $parts = [
            (string)$product->getName(),
            strip_tags((string)$product->getData('description')),
            strip_tags((string)$product->getData('short_description')),
        ];
        foreach ($categoryIds as $catId) {
            $parts[] = $this->getCategoryName($catId);
        }
        return implode(' ', $parts);
    }

    private function getCategoryName(int $categoryId): string
    {
        if (isset($this->categoryNameCache[$categoryId])) {
            return $this->categoryNameCache[$categoryId];
        }
        try {
            $name = (string)$this->categoryRepository->get($categoryId)->getName();
        } catch (\Throwable) {
            $name = '';
        }
        $this->categoryNameCache[$categoryId] = $name;
        return $name;
    }

    private function readAttributeLabel(ProductInterface $product, string $attributeCode): string
    {
        if ($attributeCode === '') {
            return '';
        }
        try {
            $attr = $product->getResource()->getAttribute($attributeCode);
            if ($attr && $attr->usesSource() && method_exists($product, 'getAttributeText')) {
                $text = $product->getAttributeText($attributeCode);
                if (is_string($text) && trim($text) !== '') {
                    return trim($text);
                }
            }
        } catch (\Throwable) {
            // attribute does not exist or has no source
        }
        $val = $product->getData($attributeCode);
        return is_string($val) ? trim($val) : '';
    }
}
