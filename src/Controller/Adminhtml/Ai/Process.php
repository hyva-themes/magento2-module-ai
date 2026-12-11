<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Hyva\Ai\Controller\Adminhtml\Ai;

use Hyva\Ai\Api\HandlerInterface;
use Hyva\Ai\Api\ProviderPoolInterface;
use Hyva\Ai\Api\ProviderResolverInterface;
use Hyva\Ai\Exception\ConcurrencyLimitExceededException;
use Hyva\Ai\Model\ErrorHandler;
use Hyva\Ai\Model\ConcurrencyGuard;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;

/**
 * Generic endpoint that sends the data of a registered handler to the AI provider of the handler's model.
 *
 * The request is paid for with the merchant's provider account, so it needs the Hyva_Ai::process ACL resource,
 * plus the ACL resource registered for the handler in the handlerAclResources argument, if any. Only POST
 * requests are accepted; like all admin actions, they need a valid form key. The JSON in the data POST field is
 * limited to maxDataSize bytes (512 KB by default).
 */
class Process extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Hyva_Ai::process';

    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly JsonSerializer $jsonSerializer,
        private readonly ErrorHandler $errorHandler,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ProviderResolverInterface $providerResolver,
        private readonly ProviderPoolInterface $providerPool,
        private readonly ConcurrencyGuard $concurrencyGuard,
        private readonly array $handlers = [],
        private readonly array $handlerAclResources = [],
        private readonly int $maxDataSize = 512 * 1024
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $result = $this->resultJsonFactory->create();

        try {
            $lockName = '';
            $handler = $this->getRequest()->getParam('handler');

            if (!$handler) {
                throw new LocalizedException(__('Handler parameter is required.'));
            }

            $this->authorizeHandler($handler);
            $handlerInstance = $this->getHandler($handler);
            $provider = $this->determineProviderFromHandler($handlerInstance);
            $providerInstance = $this->getProvider($provider);

            if (!$providerInstance->isConfigured()) {
                throw new LocalizedException(__('AI provider "%1" is not properly configured.', $provider));
            }

            $requestData = $this->getRequestData();

            try {
                $lockName = $this->concurrencyGuard->acquire();
                $this->_session->writeClose();

                $handlerData = $handlerInstance->getData($requestData);
                $providerResponse = $providerInstance->process($handlerData, $handlerInstance->getOptions());

                $processedData = method_exists($handlerInstance, 'processResponse')
                    ? $handlerInstance->processResponse($providerResponse, $handlerData)
                    : $providerResponse;

                return $result->setData([
                    'success' => true,
                    'provider' => $provider,
                    'handler' => $handler,
                    'data' => $processedData,
                    'count' => is_countable($processedData) ? count($processedData) : 1,
                    'message' => __('AI processing completed successfully.')
                ]);
            } finally {
                if ($lockName !== '') {
                    $this->concurrencyGuard->release($lockName);
                }
            }

        } catch (AuthorizationException $e) {
            $this->errorHandler->logWarning($e->getMessage());
            return $result->setHttpResponseCode(403)->setData([
                'success' => false,
                'message' => $e->getMessage()
            ]);
        } catch (ConcurrencyLimitExceededException $e) {
            $this->errorHandler->logError($e);
            return $result->setData([
                'success' => false,
                'code' => 429,
                'message' => $e->getMessage()
            ]);
        } catch (LocalizedException $e) {
            $this->errorHandler->logError($e);
            return $result->setData([
                'success' => false,
                'message' => $e->getMessage()
            ]);
        } catch (\Throwable $e) {
            $this->errorHandler->logError($e);
            return $result->setData([
                'success' => false,
                'message' => __('An error occurred while processing the AI request: %1', $e->getMessage())
            ]);
        }
    }

    private function getProvider(string $providerName): \Hyva\Ai\Api\ProviderInterface
    {
        return $this->providerPool->get($providerName);
    }

    private function getHandler(string $handlerName): HandlerInterface
    {
        if (!isset($this->handlers[$handlerName])) {
            throw new LocalizedException(__('AI handler "%1" is not available.', $handlerName));
        }

        return $this->handlers[$handlerName];
    }

    private function determineProviderFromHandler(HandlerInterface $handler): string
    {
        $options = $handler->getOptions();
        $model = $options['model'] ?? null;

        if (!$model) {
            throw new LocalizedException(__('Handler does not specify a model.'));
        }

        return $this->providerResolver->resolveProviderFromModel($model);
    }

    /**
     * Check the ACL resource registered for the handler, if any.
     *
     * @param string $handlerName
     * @return void
     * @throws AuthorizationException
     */
    private function authorizeHandler(string $handlerName): void
    {
        $aclResource = (string) ($this->handlerAclResources[$handlerName] ?? '');

        if ($aclResource !== '' && !$this->_authorization->isAllowed($aclResource)) {
            throw new AuthorizationException(__('You are not allowed to use the AI handler "%1".', $handlerName));
        }
    }

    /**
     * Return the decoded JSON data from the POST body.
     *
     * @return array
     * @throws LocalizedException
     */
    private function getRequestData(): array
    {
        $data = $this->getRequest()->getPost('data');

        if (!is_string($data) || $data === '') {
            throw new LocalizedException(__('Missing data parameter.'));
        }

        if (strlen($data) > $this->maxDataSize) {
            throw new LocalizedException(
                __('The AI request data is too large. The maximum size is %1 KB.', round($this->maxDataSize / 1024, 1))
            );
        }

        $requestData = $this->jsonSerializer->unserialize($data);

        if (!is_array($requestData)) {
            throw new LocalizedException(__('The data parameter has to be a JSON object or array.'));
        }

        return $requestData;
    }
}
