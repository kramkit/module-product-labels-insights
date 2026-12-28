<?php

declare(strict_types=1);

namespace KramKit\ProductLabelsInsights\Controller\Adminhtml\Dashboard;

use KramKit\ProductLabels\Model\Storage\Operator;
use KramKit\ProductLabelsInsights\Model\AdminStudies;
use KramKit\ProductLabelsInsights\Model\Config;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductLabelsInsights::manage';
    public function __construct(Action\Context $context, private readonly Operator $operator,
        private readonly AdminStudies $studies, private readonly Config $config,
        private readonly StoreManagerInterface $stores, private readonly LoggerInterface $logger) { parent::__construct($context); }
    public function execute()
    {
        $store = (int)$this->getRequest()->getParam('store');
        try {
            if ($store < 1 || (int)$this->stores->getStore($store)->getId() !== $store) {
                throw new LocalizedException(__('Choose an existing store view.'));
            }
            $this->operator->check('admin-' . (int)$this->_auth->getUser()->getId(), 'publish', [$store]);
            if ($this->config->schedule($store) === null || $this->config->rawSchedule($store) !== $this->studies->raw($store)) {
                throw new LocalizedException(__('The effective schedule is invalid or inherited. Correct it in store configuration first.'));
            }
            $this->studies->save($store, (string)$this->getRequest()->getParam('revision'),
                (array)$this->getRequest()->getParam('study', []), (string)$this->getRequest()->getParam('remove', ''));
            $this->_eventManager->dispatch('admin_system_config_changed_section_kramkit_productlabels', [
                'store' => $store,
                'changed_paths' => ['kramkit_productlabels/insights/study'],
            ]);
            $this->messageManager->addSuccessMessage(__('The study schedule was saved.'));
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Could not save label insights schedule', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('The schedule could not be saved. Reload and try again.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', ['store' => $store]);
    }
}
