# Try_on Magento Widget (`VirtualTryOn_FashionAI`)

Standalone Magento 2 Virtual Try-On & Virtual Fitting Room widget module (`app/code/VirtualTryOn/FashionAI`).

> **Zero storefront or admin core modifications.** This repository contains **only** the `VirtualTryOn_FashionAI` module. It does **not** include any storefront theme or admin catalog manager code.

## Features
- **Storefront Homepage:** Floating **`Try_on`** button that opens the Virtual Fitting Room with dynamic catalogue filters (color, size, category) and outfit discovery.
- **Product Detail Page (PDP):** **`Try_on`** button shown strictly on products enabled by Admin (`vto_tryon_required = 1`).
- **Admin Panel:** **`Enable for Try_on`** checkbox inside the Add / Edit Product form (both native Magento `Catalog → Products` via `ui_component/product_form.xml` and injected into the product modal).
- **REST API Endpoints:**
  - `/rest/V1/virtual-tryon/catalogue-filters`
  - `/rest/V1/virtual-tryon/recommendations`
  - `/rest/V1/virtual-tryon/products/:productId/eligibility`
- **Resilient DB & Save Handling:** Uses `VTO_PRODUCT_VIEWS` (matching `etc/db_schema.xml` case on Linux MariaDB) with a safe `try/catch` guard on upsert so standalone Admin product saves are never blocked.

## Installation
Copy `app/code/VirtualTryOn/FashionAI` into your Magento 2 installation's `app/code/VirtualTryOn/FashionAI`, then run:

```bash
php bin/magento module:enable VirtualTryOn_FashionAI
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento cache:clean
```

## Key Fixes Included (vs. Upstream `6a50498`)
- Fixed `product_form.xml` XSD validation by placing `<switcherConfig>` inside `<settings>`.
- Fixed `ImageValidator.php` table name casing (`vto_product_views` → `VTO_PRODUCT_VIEWS`) for case-sensitive Linux MariaDB and added a `try/catch` guard around `upsertViewRecord()`.
- Guarded `CatalogueInference::readAttributeLabel()` with `usesSource()` check and ensured non-nullable DI in `EligibilityManagement`.
- Native PHP catalogue matcher fallback in `RecommendationManagement` when the external AI service is offline.
- Rebranded UI to **`Try_on`** with responsive storefront/PDP buttons and removed the floating Admin checklist button in favor of the inline **`Enable for Try_on`** checkbox.
