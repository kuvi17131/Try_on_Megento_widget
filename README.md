# Try_on Magento Widget (`VirtualTryOn_FashionAI`)

Standalone Magento 2 Virtual Try-On & Virtual Fitting Room widget module (`app/code/VirtualTryOn/FashionAI`).

> **Zero storefront or admin core modifications.** This repository contains **only** the `VirtualTryOn_FashionAI` module. It does **not** include any storefront theme or admin catalog manager code, and contains **no** API keys or secrets.

## What's New in `v2.2.0`
- **100% Universal — Zero Store-Specific Hardcodes**
  - Removed all K-Cart–specific attribute names, category IDs, swatch selectors, and modal IDs from module code.
  - Added **Stores → Configuration → Virtual Try-On → Catalogue & Attribute Mapping** (`color_attribute`, `size_attribute`, `garment_type_attribute`, `color_images_attribute`, `male/female/kids/unisex_category_ids`, `custom_swatch_selectors`, `custom_admin_modal_id`).
  - Added standard Magento configurable product child image lookup when no custom JSON color-image map is set.
  - Auto-infers gender & garment type from category/product names when IDs or custom attributes are left blank.
- **Code Cleanup & `composer.json` Fixes**
  - Fixed invalid PSR-4 namespace (`VirtualTryOn\FashionAI\`), added PHP `8.4`/`8.5` support and `magento/module-media-storage`, synced version, and removed unused constructor injections across `SizeRecommendationManagement`, `ImageValidator`, and `RecommendationManagement`.
- **Reverted** the temporary Admin Color Picker Studio (`admin_widget.phtml` and `virtual-tryon-persistent.js` kept clean).

## What's New in `v2.1.0`
- **Multi-Stage Try-On Loading Bar**
  - Animated dual-ring gold/obsidian spinner, live percentage pill (`0%` → `100%`), glowing gradient track with sliding sheen, and 4-stage indicator (`Upload` → `Match Color` → `AI Render` → `Complete`).
- **Skeleton Loaders for Original & Result Images**
  - Both comparison slots display 3:4 shimmering skeleton placeholders (user silhouette / sparkle SVG) immediately on Try-On click and smoothly fade in each image on `onload` with safe fallback timers.
- **UI/UX Reliability Polish**
  - Explicit `.vto-modal [hidden]` CSS guard, smooth auto-scroll to progress bar/skeletons when generation starts, and unified `revealGeneratedImage()` handling across immediate and polled job responses.

## What's New in `v2.0.0`
- **PhotoRoom Virtual Try-On Integration (`Model/PhotoroomClient.php`)**
  - Direct native PHP cURL integration with `POST https://image-api.photoroom.com/v2/edit` (`virtualModel.mode=ai.auto`, `export.format=jpeg`, `background.color=FFFFFF`, HTTP/1.1, PHP 8.5 compatible — no separate Python AI server required).
  - Encrypted API key stored via Magento Admin (`Stores → Configuration → Virtual Try-On → PhotoRoom Virtual Try-On API`), with safe decrypt handling for Magento 2.4.9.
  - Requires only the **Front View** photo (Back/Sides optional).
- **Selected Color Detection**
  - Automatically detects the active color swatch chosen on multi-color product pages (e.g., Red vs. Navy/White/Black) and sends the matching garment image to PhotoRoom (`kcart_color_images`), falling back to the default product image for single-color items.
- **Smart Size Recommendation (`Model/SizeRecommendationManagement.php`)**
  - Native PHP engine: uses the product's custom `vto_size_chart` if present; otherwise falls back to a standard **regular-fit size chart** (upper vs. bottom garments) clamped to the product's available sizes, with a clear caution note.
  - Handles `Free Size` products automatically.
- **Related Products & Complete the Look**
  - Auto-loads related/compatible products inside the Try-On modal (excluding the current product) with 3:4 portrait thumbnails, color info, price, `Try_on Available` badges, and direct links.
- **UI/UX Redesign (`ui-ux-pro-max`)**
  - Editorial luxury palette (`#1C1917` / `#A16207` / `#FAFAF9`), `Cormorant` + `Montserrat` typography, glass backdrop blur, inline SVG icons, numbered steps (`01` / `02` / `03`), shimmer progress bar, and responsive mobile bottom-sheet layout.
  - Full keyboard accessibility (`Escape` to close, focus management, 2px `:focus-visible` rings, `44px` touch targets, `prefers-reduced-motion`).

## Features
- **Storefront Homepage:** Floating **`Try_on`** button opening the Virtual Fitting Room with dynamic catalogue filters.
- **Product Detail Page (PDP):** **`Try_on`** button shown strictly on products enabled by Admin (`vto_tryon_required = 1`).
- **Admin Panel:** **`Enable for Try_on`** checkbox inside the Add / Edit Product form.
- **REST API Endpoints:**
  - `/rest/V1/virtual-tryon/catalogue-filters`
  - `/rest/V1/virtual-tryon/recommendations`
  - `/rest/V1/virtual-tryon/products/:productId/eligibility`
  - `/rest/V1/virtual-tryon/customer-images`
  - `/rest/V1/virtual-tryon/size/recommend`
  - `/rest/V1/virtual-tryon/tryon`
  - `/rest/V1/virtual-tryon/jobs/:jobId`
  - `/rest/V1/virtual-tryon/jobs/:jobId/result`

## Installation
Copy `app/code/VirtualTryOn/FashionAI` into your Magento 2 installation's `app/code/VirtualTryOn/FashionAI`, then run:

```bash
php bin/magento module:enable VirtualTryOn_FashionAI
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento cache:clean
```

Configure your own PhotoRoom API key (Sandbox or Live) in **Stores → Configuration → Virtual Try-On → PhotoRoom Virtual Try-On API**.
