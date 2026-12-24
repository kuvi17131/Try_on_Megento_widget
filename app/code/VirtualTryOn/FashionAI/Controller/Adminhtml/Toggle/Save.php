<?php
declare(strict_types=1);

namespace VirtualTryOn\FashionAI\Controller\Adminhtml\Toggle;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Catalog\Model\Product\Action as ProductAction;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\Controller\Result\JsonFactory;

class Save extends Action
{
    public const ADMIN_RESOURCE = 'Magento_Backend::admin';

    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly ProductAction $productAction,
        private readonly TypeListInterface $cacheTypeList
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $result = $this->jsonFactory->create();
        $productId = (int)$this->getRequest()->getParam('product_id');
        $enabled = (int)$this->getRequest()->getParam('enabled') === 1 ? 1 : 0;

        if ($productId <= 0) {
            return $result->setData(['success' => false, 'message' => 'Invalid product ID.']);
        }

        try {
            $this->productAction->updateAttributes([$productId], ['vto_tryon_required' => $enabled], 0);
            foreach (['full_page', 'block_html'] as $type) {
                $this->cacheTypeList->cleanType($type);
            }
            return $result->setData([
                'success' => true,
                'product_id' => $productId,
                'enabled' => $enabled,
                'message' => $enabled ? 'Try_on enabled' : 'Try_on disabled',
            ]);
        } catch (\Throwable $e) {
            return $result->setData(['success' => false, 'message' => $e->getMessage()]);
        }
    }
}
