<?php
declare(strict_types=1);

namespace VirtualTryOn\FashionAI\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use VirtualTryOn\FashionAI\Model\Config;

class ProductToggle extends Template
{
    public function __construct(
        Context $context,
        private readonly CollectionFactory $productCollectionFactory,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getCustomAdminModalId(): string
    {
        return $this->config->getCustomAdminModalId();
    }

    public function getProductTryonMap(): array
    {
        $col = $this->productCollectionFactory->create();
        $col->addAttributeToSelect(['vto_tryon_required']);
        $map = [];
        foreach ($col as $p) {
            $map[(string)$p->getId()] = (int)$p->getData('vto_tryon_required') === 1 ? 1 : 0;
        }
        return $map;
    }

    public function getToggleUrl(): string
    {
        return $this->getUrl('vto_admin/toggle/save');
    }
}
