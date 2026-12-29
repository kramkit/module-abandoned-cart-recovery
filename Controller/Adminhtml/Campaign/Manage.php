<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Controller\Adminhtml\Campaign;

use KramKit\AbandonedCartRecovery\Model\Campaign\{Publication, Repository, Rules};
use KramKit\AbandonedCartRecovery\ViewModel\Campaign\Admin;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator;
use Psr\Log\LoggerInterface;

class Manage extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;

    public function __construct(
        Action\Context $context,
        private readonly Admin $admin,
        private readonly Repository $repo,
        private readonly Publication $publication,
        private readonly Validator $formKey,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $store = $this->getRequest()->getParam('store') === null ? 0 : $this->admin->storeId();
        $id = $this->getRequest()->getParam('campaign_id');
        $revision = $this->getRequest()->getParam('revision');
        $action = $this->getRequest()->getParam('operation');
        $result = $this->resultRedirectFactory->create();
        if (!$store || !$this->formKey->validate($this->getRequest()) || !is_scalar($id)
            || !ctype_digit((string)$id) || !is_scalar($revision) || !ctype_digit((string)$revision)
        ) {
            $this->messageManager->addErrorMessage(__('Reload the campaign in the selected store view.'));
            return $result->setPath('*/campaign/index');
        }
        $id = (int)$id;
        $revision = (int)$revision;
        try {
            switch ($action) {
                case 'save':
                    $name = $this->getRequest()->getParam('name');
                    $draft = $this->getRequest()->getParam('draft');
                    $stepCount = $this->getRequest()->getParam('step_count');
                    if (!is_string($name) || !is_array($draft) || !is_array($draft['steps'] ?? null)
                        || !is_scalar($stepCount) || !ctype_digit((string)$stepCount) || (int)$stepCount < 1
                        || (int)$stepCount > Rules::MAX_STEPS
                    ) {
                        throw new \DomainException('Enter valid campaign settings.');
                    }
                    $draft['steps'] = array_slice($draft['steps'], 0, (int)$stepCount);
                    $id = $this->repo->save($store, $id, $revision, $name, $draft);
                    $this->messageManager->addSuccessMessage(__('Campaign settings saved.'));
                    break;
                case 'compare':
                    $this->publication->compare($store, $id, $revision);
                    $this->messageManager->addSuccessMessage(__('Audience comparison refreshed.'));
                    break;
                case 'seed':
                    $email = $this->getRequest()->getParam('seed_email');
                    $this->publication->test($store, $id, $revision, is_string($email) ? trim($email) : '');
                    $this->messageManager->addSuccessMessage(__('The seed messages were submitted. Verify them in the inbox.'));
                    break;
                case 'publish':
                    $previewKey = $this->getRequest()->getParam('audience_key');
                    if ($this->getRequest()->getParam('seed_confirmed') !== '1' || !is_string($previewKey)) {
                        throw new \DomainException('Review the audience comparison and confirm receipt of the seed messages.');
                    }
                    $this->repo->publish($store, $id, $revision, $previewKey);
                    $this->messageManager->addSuccessMessage(__('Campaign published.'));
                    break;
                case 'pause':
                    $this->repo->pause($store, $id, $revision);
                    $this->messageManager->addSuccessMessage(__('Campaign paused. Previous enrollments cannot resume.'));
                    break;
                default:
                    throw new \DomainException('Choose a valid campaign operation.');
            }
        } catch (\DomainException $error) {
            $this->messageManager->addErrorMessage(__($error->getMessage()));
        } catch (\Throwable $error) {
            $this->logger->error('Cart campaign operation failed.', ['type' => $error::class]);
            $this->messageManager->addErrorMessage(__('We could not complete this campaign operation.'));
        }
        return $result->setPath('*/campaign/index', ['store' => $store, 'campaign_id' => $id]);
    }
}
