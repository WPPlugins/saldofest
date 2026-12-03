<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\GraphNavigator\Factory;

use Saldofest\Vendor\JMS\Serializer\GraphNavigatorInterface;
interface GraphNavigatorFactoryInterface
{
    public function getGraphNavigator(): GraphNavigatorInterface;
}
