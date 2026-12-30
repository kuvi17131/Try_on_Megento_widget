<?php
declare(strict_types=1);

namespace VirtualTryOn\FashionAI\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    private const XML_PATH_ENABLED = 'virtual_tryon/general/enabled';
    private const XML_PATH_MAX_SIZE_MB = 'virtual_tryon/general/max_image_size_mb';
    private const XML_PATH_ALLOWED_FORMATS = 'virtual_tryon/general/allowed_formats';
    private const XML_PATH_RETENTION_HOURS = 'virtual_tryon/general/retention_hours';
    private const XML_PATH_REQUIRE_CONSENT = 'virtual_tryon/general/require_explicit_consent';

    private const XML_PATH_PR_ENABLED = 'virtual_tryon/photoroom/enabled';
    private const XML_PATH_PR_ENDPOINT = 'virtual_tryon/photoroom/endpoint';
    private const XML_PATH_PR_API_KEY = 'virtual_tryon/photoroom/api_key';
    private const XML_PATH_PR_TIMEOUT = 'virtual_tryon/photoroom/timeout_seconds';

    private const XML_PATH_AI_BASE_URL = 'virtual_tryon/ai_service/base_url';
    private const XML_PATH_AI_TOKEN = 'virtual_tryon/ai_service/api_token';
    private const XML_PATH_AI_TIMEOUT = 'virtual_tryon/ai_service/timeout_seconds';
    private const XML_PATH_VERIFY_SSL = 'virtual_tryon/ai_service/verify_ssl';
    private const XML_PATH_FOLDED_DETECTION = 'virtual_tryon/processing/enable_folded_detection';
    private const XML_PATH_VIEW_MISMATCH = 'virtual_tryon/processing/enable_view_mismatch_detection';
    private const XML_PATH_SIZE_FALLBACK = 'virtual_tryon/processing/enable_size_fallback';

    private const XML_PATH_COLOR_ATTR = 'virtual_tryon/category_mapping/color_attribute';
    private const XML_PATH_SIZE_ATTR = 'virtual_tryon/category_mapping/size_attribute';
    private const XML_PATH_GARMENT_TYPE_ATTR = 'virtual_tryon/category_mapping/garment_type_attribute';
    private const XML_PATH_COLOR_IMAGES_ATTR = 'virtual_tryon/category_mapping/color_images_attribute';
    private const XML_PATH_MALE_CATEGORIES = 'virtual_tryon/category_mapping/male_category_ids';
    private const XML_PATH_FEMALE_CATEGORIES = 'virtual_tryon/category_mapping/female_category_ids';
    private const XML_PATH_KIDS_CATEGORIES = 'virtual_tryon/category_mapping/kids_category_ids';
    private const XML_PATH_UNISEX_CATEGORIES = 'virtual_tryon/category_mapping/unisex_category_ids';
    private const XML_PATH_CUSTOM_SWATCH_SELECTORS = 'virtual_tryon/category_mapping/custom_swatch_selectors';
    private const XML_PATH_CUSTOM_ADMIN_MODAL_ID = 'virtual_tryon/category_mapping/custom_admin_modal_id';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    public function isEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED, ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function getMaxImageSizeMb(): int
    {
        return max(1, (int)$this->scopeConfig->getValue(self::XML_PATH_MAX_SIZE_MB));
    }

    /**
     * @return string[]
     */
    public function getAllowedFormats(): array
    {
        $raw = (string)$this->scopeConfig->getValue(self::XML_PATH_ALLOWED_FORMATS);
        $parts = array_filter(array_map('trim', explode(',', strtolower($raw))));
        return $parts ?: ['jpg', 'jpeg', 'png', 'webp'];
    }

    public function getRetentionHours(): int
    {
        return max(1, (int)$this->scopeConfig->getValue(self::XML_PATH_RETENTION_HOURS));
    }

    public function isExplicitConsentRequired(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_REQUIRE_CONSENT, ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function isPhotoroomEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_PR_ENABLED) && $this->getPhotoroomApiKey() !== '';
    }

    public function getPhotoroomEndpoint(): string
    {
        $url = trim((string)$this->scopeConfig->getValue(self::XML_PATH_PR_ENDPOINT));
        return $url !== '' ? $url : 'https://image-api.photoroom.com/v2/edit';
    }

    public function getPhotoroomApiKey(): string
    {
        $raw = trim((string)$this->scopeConfig->getValue(self::XML_PATH_PR_API_KEY));
        if ($raw === '') {
            return '';
        }
        if (preg_match('/^\d+:\d+:/', $raw)) {
            return trim($this->encryptor->decrypt($raw));
        }
        return $raw;
    }

    public function getPhotoroomTimeoutSeconds(): int
    {
        $val = (int)$this->scopeConfig->getValue(self::XML_PATH_PR_TIMEOUT);
        return $val > 0 ? max(15, $val) : 90;
    }

    public function getAiServiceBaseUrl(): string
    {
        return rtrim((string)$this->scopeConfig->getValue(self::XML_PATH_AI_BASE_URL), '/');
    }

    public function getAiServiceToken(): string
    {
        $encrypted = (string)$this->scopeConfig->getValue(self::XML_PATH_AI_TOKEN);
        if ($encrypted === '') {
            return '';
        }
        return $this->encryptor->decrypt($encrypted);
    }

    public function getAiTimeoutSeconds(): int
    {
        return max(5, (int)$this->scopeConfig->getValue(self::XML_PATH_AI_TIMEOUT));
    }

    public function shouldVerifySsl(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_VERIFY_SSL);
    }

    public function isFoldedDetectionEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_FOLDED_DETECTION);
    }

    public function isViewMismatchDetectionEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_VIEW_MISMATCH);
    }

    public function isSizeFallbackEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_SIZE_FALLBACK);
    }

    public function getColorAttribute(): string
    {
        $val = trim((string)$this->scopeConfig->getValue(self::XML_PATH_COLOR_ATTR));
        return $val !== '' ? $val : 'color';
    }

    public function getSizeAttribute(): string
    {
        $val = trim((string)$this->scopeConfig->getValue(self::XML_PATH_SIZE_ATTR));
        return $val !== '' ? $val : 'size';
    }

    public function getGarmentTypeAttribute(): string
    {
        return trim((string)$this->scopeConfig->getValue(self::XML_PATH_GARMENT_TYPE_ATTR));
    }

    public function getColorImagesAttribute(): string
    {
        return trim((string)$this->scopeConfig->getValue(self::XML_PATH_COLOR_IMAGES_ATTR));
    }

    /** @return int[] */
    public function getMaleCategoryIds(): array
    {
        return $this->parseIntCsv((string)$this->scopeConfig->getValue(self::XML_PATH_MALE_CATEGORIES));
    }

    /** @return int[] */
    public function getFemaleCategoryIds(): array
    {
        return $this->parseIntCsv((string)$this->scopeConfig->getValue(self::XML_PATH_FEMALE_CATEGORIES));
    }

    /** @return int[] */
    public function getKidsCategoryIds(): array
    {
        return $this->parseIntCsv((string)$this->scopeConfig->getValue(self::XML_PATH_KIDS_CATEGORIES));
    }

    /** @return int[] */
    public function getUnisexCategoryIds(): array
    {
        return $this->parseIntCsv((string)$this->scopeConfig->getValue(self::XML_PATH_UNISEX_CATEGORIES));
    }

    /** @return string[] */
    public function getCustomSwatchSelectors(): array
    {
        $raw = (string)$this->scopeConfig->getValue(self::XML_PATH_CUSTOM_SWATCH_SELECTORS);
        if (trim($raw) === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $raw)), fn(string $s) => $s !== ''));
    }

    public function getCustomAdminModalId(): string
    {
        return trim((string)$this->scopeConfig->getValue(self::XML_PATH_CUSTOM_ADMIN_MODAL_ID));
    }

    /** @return int[] */
    private function parseIntCsv(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }
        return array_values(array_filter(array_map('intval', explode(',', $raw)), fn(int $id) => $id > 0));
    }
}
