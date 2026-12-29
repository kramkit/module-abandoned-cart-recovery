<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Headless;

use Magento\Framework\Exception\InputException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;

class Mutation implements ResolverInterface
{
    public function __construct(private readonly Actions $actions)
    {
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null): array
    {
        $input = $args['input'];
        $input['cartId'] = $input['cart_id'] ?? '';
        $id = $context->getExtensionAttributes()->getIsCustomer() ? (int)$context->getUserId() : 0;
        try {
            return $this->actions->run($id, $input);
        } catch (InputException $error) {
            throw new GraphQlInputException(__($error->getMessage()));
        }
    }
}
