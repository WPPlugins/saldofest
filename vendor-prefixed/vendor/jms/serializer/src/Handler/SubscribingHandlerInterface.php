<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\Handler;

use Saldofest\Vendor\JMS\Serializer\GraphNavigatorInterface;
interface SubscribingHandlerInterface
{
    /**
     * @return iterable<array{
     *     type: string,
     *     format: string,
     *     direction?: GraphNavigatorInterface::DIRECTION_*,
     *     method?: string,
     * }>
     *
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.TypeHintDeclaration.MissingReturnTypeHint
     */
    public static function getSubscribingMethods();
}
